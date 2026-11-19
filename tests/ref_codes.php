<?php

declare(strict_types=1);

/**
 * Reference-code allocation checks. These need a database, so they live apart from
 * `tests/run.php`, which stays connection-free by design.
 *
 * Everything runs inside a transaction that is rolled back, so the ledger and the counters are
 * left exactly as they were found. Run it against the same database the app uses:
 *
 *   php tests/ref_codes.php
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../ledger_store.php';

$checks = 0;
$failures = 0;

function ref_check(bool $ok, string $label): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        return;
    }
    $failures++;
    fwrite(STDERR, 'FAIL: ' . $label . PHP_EOL);
}

function ref_number(string $code): int
{
    return (int)substr($code, (int)strrpos($code, '-') + 1);
}

$db = ledger_database_connection();
$office = trim((string)$db->query('SELECT office_code FROM offices ORDER BY office_code LIMIT 1')->fetchColumn());
if ($office === '') {
    fwrite(STDERR, 'No office is seeded, so nothing can be numbered.' . PHP_EOL);
    exit(1);
}
$year = (int)$db->query('SELECT fiscal_year FROM fiscal_years ORDER BY is_active DESC, fiscal_year DESC LIMIT 1')->fetchColumn();

ref_check((bool)$db->query("SHOW TABLES LIKE 'aip_ref_counters'")->fetchColumn(), 'the counter table exists');

// Consecutive numbers for one office, formatted AIP-{OFFICE}-{NNNN}.
$db->beginTransaction();
$first = allocate_aip_ref_code($db, $office, $year);
$second = allocate_aip_ref_code($db, $office, $year);
$db->rollBack();
ref_check(preg_match('/^AIP-' . preg_quote(strtoupper($office), '/') . '-\d{4}$/', $first) === 1, 'a code is AIP-{OFFICE}-{NNNN}: ' . $first);
ref_check(ref_number($second) === ref_number($first) + 1, 'two allocations are consecutive');

// A rolled-back allocation gives its number back: the increment went with the transaction.
$db->beginTransaction();
$before = allocate_aip_ref_code($db, $office, $year);
$db->rollBack();
$db->beginTransaction();
$after = allocate_aip_ref_code($db, $office, $year);
$db->rollBack();
ref_check($before === $after, 'a rolled-back allocation does not consume its number');

// A code already in the year is stepped over rather than issued twice.
$db->beginTransaction();
$db->prepare('INSERT IGNORE INTO aip_ref_counters (office_code, last_number) VALUES (?, 0)')->execute([$office]);
$counter = $db->prepare('SELECT last_number FROM aip_ref_counters WHERE office_code = ?');
$counter->execute([$office]);
$blocked = (int)$counter->fetchColumn() + 1;
$blocking = 'AIP-' . $office . '-' . str_pad((string)$blocked, 4, '0', STR_PAD_LEFT);
$db->prepare('INSERT INTO ledger_entries (ledger_entry_identifier, office_code, fiscal_year, ledger_entry_data, revision) VALUES (?, ?, ?, ?, 1)')
    ->execute(['ref-code-probe-' . bin2hex(random_bytes(6)), $office, $year, json_encode(['aipRefCode' => $blocking])]);
$issued = allocate_aip_ref_code($db, $office, $year);
$db->rollBack();
ref_check($issued !== $blocking, 'the allocator skips a code that is already used');
ref_check(ref_number($issued) === $blocked + 1, 'and moves to the next number: ' . $issued);

// A code written before the counter existed is still a valid identity.
$db->beginTransaction();
$legacyAccepted = true;
try {
    assert_ref_code_unique($db, '1000-001-1-1-01', null, $year);
} catch (ValidationException $exception) {
    $legacyAccepted = false;
}
$db->rollBack();
ref_check($legacyAccepted, 'legacy reference codes are still accepted');

echo $checks . '/' . $checks . ' reference code checks passed' . ($failures === 0 ? '' : ' (' . $failures . ' failed)') . PHP_EOL;
exit($failures === 0 ? 0 : 1);
