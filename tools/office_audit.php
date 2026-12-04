<?php

declare(strict_types=1);

/**
 * Read-only audit of the office identity of the stored data.
 *
 * The canonical office code is what scopes a department encoder and what every reference code
 * embeds, but the code is derived from a free-text office name when a row is written. A name the
 * resolver cannot match, or a row the resolver now maps to a different office, therefore detaches
 * a row from its encoder without any visible error. This tool reads the database and reports
 * those rows; it changes nothing.
 *
 *   php tools/office_audit.php
 *
 * Re-deriving is only meaningful for an unambiguous spelling, so a row whose stored code the
 * current list no longer derives is reported as a problem, and a row with no resolvable office at
 * all is reported as unassigned (those are the rows the planning office repairs by hand).
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../offices.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Run this audit from the command line: php tools/office_audit.php\n";
    exit;
}

try {
    $database = new PDO(
        'mysql:host=' . DATABASE_HOST . ';dbname=' . DATABASE_NAME . ';charset=utf8mb4',
        DATABASE_USER,
        DATABASE_PASSWORD,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $exception) {
    fwrite(STDERR, 'Could not connect using config.php: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

$problems = 0;
$problem = static function (string $message) use (&$problems): void {
    $problems++;
    echo '  PROBLEM  ' . $message . PHP_EOL;
};
$section = static function (string $title): void {
    echo PHP_EOL . $title . PHP_EOL . str_repeat('-', strlen($title)) . PHP_EOL;
};

// --- the canonical list and how each of its own spellings resolves ------------------------------
$section('Canonical offices (' . count(aip_offices()) . ')');
printf("  %-10s %-18s %-12s %s\n", 'CODE', 'SECTOR', 'CODE SPELT', 'TITLE SPELT');
foreach (aip_offices() as $office) {
    $byCode = office_code_for_department($office['code']);
    $byTitle = office_code_for_department($office['name']);
    printf(
        "  %-10s %-18s %-12s %s\n",
        $office['code'],
        $office['sector'],
        $byCode === $office['code'] ? 'itself' : ($byCode ?? 'nothing'),
        $byTitle === $office['code'] ? 'itself' : ($byTitle ?? 'nothing')
    );
    if ($byCode !== $office['code']) {
        $problem('the code ' . $office['code'] . ' resolves to ' . ($byCode ?? 'nothing') . ' instead of itself');
    }
    if ($byTitle !== $office['code']) {
        $problem('the title of ' . $office['code'] . ' resolves to ' . ($byTitle ?? 'nothing') . ' instead of itself');
    }
}

// --- the seeded offices table must hold the same list -----------------------------------------
$section('Seeded offices table');
$seeded = [];
foreach ($database->query('SELECT office_code, office_name FROM offices ORDER BY office_code')->fetchAll() as $row) {
    $seeded[(string)$row['office_code']] = (string)$row['office_name'];
}
echo '  rows: ' . count($seeded) . ' (canonical: ' . count(aip_offices()) . ')' . PHP_EOL;
foreach (aip_offices() as $office) {
    if (!isset($seeded[$office['code']])) {
        $problem('the offices table is missing ' . $office['code'] . '; run php migrate.php');
    } elseif ($seeded[$office['code']] !== $office['name']) {
        $problem('the offices table titles ' . $office['code'] . ' "' . $seeded[$office['code']] . '"; run php migrate.php');
    }
}
foreach (array_keys($seeded) as $code) {
    if (!aip_office_exists((string)$code)) {
        echo '  note: the offices table holds ' . $code . ', which the code no longer lists' . PHP_EOL;
    }
}

// --- workbook abbreviations -------------------------------------------------------------------
$section('AIP reference-code acronyms (' . count(aip_office_aliases()) . ')');
foreach (aip_office_aliases() as $alias => $code) {
    $resolved = office_code_for_department($alias);
    printf("  %-10s -> %-8s %s\n", $alias, $code, $resolved === $code ? 'ok' : 'resolves to ' . ($resolved ?? 'nothing'));
    if ($resolved !== $code) {
        $problem('the alias ' . $alias . ' should point at ' . $code . ' but resolves to ' . ($resolved ?? 'nothing'));
    }
}

// --- accounts ---------------------------------------------------------------------------------
$section('Account office assignments');
$accounts = $database->query('SELECT username, role, office_code FROM users ORDER BY username')->fetchAll();
foreach ($accounts as $account) {
    $code = (string)($account['office_code'] ?? '');
    if ($code === '') {
        if ((string)$account['role'] === 'ENCODER') {
            $problem('the encoder ' . $account['username'] . ' has no office, so it can author nothing');
        }
        continue;
    }
    if (!aip_office_exists($code)) {
        $problem('the account ' . $account['username'] . ' is assigned to ' . $code . ', which is not a canonical office');
    }
}
echo '  accounts: ' . count($accounts) . PHP_EOL;

// --- ledger rows ------------------------------------------------------------------------------
$section('Ledger rows');
$unassignedLedger = 0;
$ledgerRows = $database->query('SELECT ledger_entry_identifier, fiscal_year, office_code, ledger_entry_data FROM ledger_entries ORDER BY fiscal_year, ledger_entry_identifier')->fetchAll();
foreach ($ledgerRows as $row) {
    $stored = (string)($row['office_code'] ?? '');
    $data = json_decode((string)($row['ledger_entry_data'] ?? ''), true);
    $department = is_array($data) ? trim((string)($data['officeDepartment'] ?? '')) : '';
    $derived = $department === '' ? null : office_code_for_department($department);
    if ($derived === null) {
        $unassignedLedger++;
        echo '  unassigned  ' . $row['fiscal_year'] . ' ' . $row['ledger_entry_identifier'] . ' "' . $department . '"' . PHP_EOL;
        if ($stored !== '') {
            $problem('the row ' . $row['ledger_entry_identifier'] . ' stores ' . $stored . ' but its office "' . $department . '" no longer resolves');
        }
        continue;
    }
    if ($stored !== $derived) {
        $problem('the row ' . $row['ledger_entry_identifier'] . ' stores ' . ($stored === '' ? 'no office' : $stored) . ' but its office "' . $department . '" derives ' . $derived);
    }
}
echo '  rows: ' . count($ledgerRows) . ', unresolved: ' . $unassignedLedger . PHP_EOL;

// --- obligation requests ----------------------------------------------------------------------
$section('Obligation requests');
$obrRows = $database->query(
    'SELECT obligation_requests.obr_number, obligation_requests.office_code AS request_office, ledger_entries.office_code AS entry_office
       FROM obligation_requests
       LEFT JOIN ledger_entries ON ledger_entries.ledger_entry_identifier = obligation_requests.aip_entry_identifier
      ORDER BY obligation_requests.obr_number'
)->fetchAll();
foreach ($obrRows as $row) {
    $requestOffice = (string)($row['request_office'] ?? '');
    $entryOffice = (string)($row['entry_office'] ?? '');
    if ($entryOffice !== '' && $requestOffice !== $entryOffice) {
        $problem('the request ' . $row['obr_number'] . ' is filed under ' . $requestOffice . ' but its AIP entry belongs to ' . $entryOffice);
    }
    if (aip_is_legacy_office_code($requestOffice)) {
        echo '  note: the request ' . $row['obr_number'] . ' retains retired office code ' . $requestOffice . ' and is excluded from office selectors' . PHP_EOL;
        continue;
    }
    if ($requestOffice !== '' && !aip_office_exists($requestOffice)) {
        $problem('the request ' . $row['obr_number'] . ' is filed under ' . $requestOffice . ', which is not a canonical office');
    }
}
echo '  requests: ' . count($obrRows) . PHP_EOL;

// --- executive budget rows (free text only, for now) -------------------------------------------
// The budget row has no office code column yet, so there is nothing to compare; the audit only
// reports which spellings would fail to resolve, which is the list Phase D has to code.
$section('Executive budget rows (free text, no code column)');
$budgetRows = $database->query('SELECT budget_entry_identifier, fiscal_year, implementing_office FROM executive_budget_entries ORDER BY fiscal_year, budget_entry_identifier')->fetchAll();
$budgetUnresolved = 0;
foreach ($budgetRows as $row) {
    $office = trim((string)($row['implementing_office'] ?? ''));
    if (office_code_for_department($office) !== null) {
        continue;
    }
    $budgetUnresolved++;
    echo '  unresolved  ' . $row['fiscal_year'] . ' ' . $row['budget_entry_identifier'] . ' "' . $office . '"' . PHP_EOL;
}
echo '  rows: ' . count($budgetRows) . ', unresolved: ' . $budgetUnresolved . PHP_EOL;

// --- verdict ----------------------------------------------------------------------------------
echo PHP_EOL;
if ($problems === 0) {
    echo 'Office identity is consistent: no stored code contradicts the canonical list.' . PHP_EOL;
    exit(0);
}
echo $problems . ' problem(s) found; nothing was changed.' . PHP_EOL;
exit(1);
