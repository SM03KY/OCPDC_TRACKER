<?php

declare(strict_types=1);

/**
 * Fiscal-year management.
 *
 * Requirement: the AIP ledger, the Executive Budget, the CPDO obligation register, analytics,
 * approvals, imports, exports and reports all belong to a fiscal year. This module owns the one
 * piece of state that makes that work -- the `fiscal_years` table, its single active year and its
 * open/closed status -- and the resolution rule every reader shares: a request that names no year
 * is answered with the active one, and a request that names a year the table does not hold is
 * refused rather than quietly served the active year instead.
 *
 * The table itself is created by schema.php; this module only reads and writes rows.
 */

require_once __DIR__ . '/exceptions.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/permissions.php';

/** Every fiscal year, newest first, with the active one flagged. */
function store_fiscal_years(PDO $db): array
{
    $activeYear = store_active_fiscal_year($db);
    $rows = $db->query('SELECT fiscal_year, year_label, status, is_active FROM fiscal_years ORDER BY fiscal_year DESC')->fetchAll();
    $years = [];
    foreach ($rows as $row) {
        $year = (int)$row['fiscal_year'];
        $years[] = [
            'year' => $year,
            'label' => (string)$row['year_label'] !== '' ? (string)$row['year_label'] : aip_fiscal_year_label($year),
            'status' => $year < $activeYear ? 'CLOSED' : (string)$row['status'],
            'isActive' => (int)$row['is_active'] === 1,
        ];
    }
    return $years;
}

/** The active fiscal year, repairing a missing active row from the latest year or baseline. */
function store_active_fiscal_year(PDO $db): int
{
    $value = $db->query('SELECT fiscal_year FROM fiscal_years WHERE is_active = 1 ORDER BY fiscal_year DESC LIMIT 1')->fetchColumn();
    if ($value !== false) {
        return (int)$value;
    }
    $any = $db->query('SELECT fiscal_year FROM fiscal_years ORDER BY fiscal_year DESC LIMIT 1')->fetchColumn();
    $year = $any === false ? aip_baseline_fiscal_year() : (int)$any;
    if ($any === false) {
        store_ensure_fiscal_year($db, $year);
    }
    $db->exec('UPDATE fiscal_years SET is_active = 0 WHERE is_active <> 0');
    $activate = $db->prepare('UPDATE fiscal_years SET is_active = 1 WHERE fiscal_year = ?');
    $activate->execute([$year]);
    return $year;
}

function store_fiscal_year_exists(PDO $db, int $year): bool
{
    $statement = $db->prepare('SELECT COUNT(*) FROM fiscal_years WHERE fiscal_year = ?');
    $statement->execute([$year]);
    return (int)$statement->fetchColumn() > 0;
}

/**
 * Resolves the year a read or write should use.
 *
 * A null or empty request (which is what an old client sends) answers with the active year, so
 * every existing endpoint keeps working. A named year must exist: serving a year the ledger has
 * never heard of would look like an empty program rather than a mistake.
 */
function store_resolve_fiscal_year(PDO $db, mixed $requested): int
{
    if ($requested === null || $requested === '' || $requested === 'active') {
        return store_active_fiscal_year($db);
    }
    if (!aip_valid_fiscal_year($requested)) {
        throw new ValidationException('Choose a valid fiscal year.');
    }
    $year = (int)$requested;
    if (!store_fiscal_year_exists($db, $year)) {
        throw new ValidationException('That fiscal year does not exist yet.');
    }
    return $year;
}

// ---------------------------------------------------------------------------------------------
// Closing a year: the freeze every write path goes through.
// ---------------------------------------------------------------------------------------------

/** The statuses a fiscal year carries. CLOSED is read-only, not hidden. */
function aip_fiscal_year_statuses(): array
{
    return ['OPEN', 'CLOSED'];
}

/** Is this a status the fiscal_years table knows? */
function aip_valid_fiscal_year_status(mixed $value): bool
{
    return is_string($value) && in_array(strtoupper($value), aip_fiscal_year_statuses(), true);
}

/**
 * The status of one year.
 *
 * A year the table does not hold answers OPEN, because nothing that is not in the table has been
 * closed and the callers of this function are about to refuse the operation on other grounds.
 */
function store_fiscal_year_status(PDO $db, int $year): string
{
    if ($year < store_active_fiscal_year($db)) {
        return 'CLOSED';
    }
    $statement = $db->prepare('SELECT status FROM fiscal_years WHERE fiscal_year = ?');
    $statement->execute([$year]);
    $status = $statement->fetchColumn();
    return $status === false ? 'OPEN' : (string)$status;
}

function store_fiscal_year_is_open(PDO $db, int $year): bool
{
    return store_fiscal_year_status($db, $year) === 'OPEN';
}

/**
 * Refuses a write into a closed fiscal year.
 *
 * Requirement: closing a year freezes it. The year stays perfectly usable for its purpose -- it is
 * still listed, still selectable, and still reads, reports, exports and audits exactly as before
 * -- but no write may land in it. This is the single guard every write path calls, which is what
 * makes the rule hold for the API, for the approval queue (whose dry run and apply both reach it)
 * and for any caller that never passes through the browser at all.
 *
 * 409 rather than 403 on purpose: the caller usually holds every permission the write needs, and
 * what refused it is the state of the year, not who is asking.
 */
function assert_fiscal_year_open(PDO $db, ?int $year): void
{
    if ($year === null || store_fiscal_year_is_open($db, $year)) {
        return;
    }
    throw new ValidationException(
        aip_fiscal_year_label($year) . ' is closed and read-only. Reopen it before making changes.',
        409
    );
}

/**
 * Closes or reopens a fiscal year.
 *
 * The caller is an administrator (the API guards this with `fiscal.manage`). The active year
 * cannot be closed: new work defaults to the active year, so leaving it active and frozen would
 * turn every unnamed write into the same puzzling refusal. Opening the next year first is the
 * order the ledger expects -- make it active, then close the one that is finished.
 */
function store_set_fiscal_year_status(PDO $db, array $user, int $year, string $status): array
{
    aip_require($user, 'fiscal.manage', 'Only administrators can close or reopen a fiscal year.');
    if (!aip_valid_fiscal_year($year)) {
        throw new ValidationException('Choose a valid fiscal year.');
    }
    $status = strtoupper($status);
    if (!aip_valid_fiscal_year_status($status)) {
        throw new ValidationException('A fiscal year is either open or closed.');
    }
    if (!store_fiscal_year_exists($db, $year)) {
        throw new ValidationException('That fiscal year does not exist yet.');
    }
    if ($status === 'OPEN' && $year < store_active_fiscal_year($db)) {
        throw new ValidationException(
            aip_fiscal_year_label($year) . ' is an old fiscal year and must remain view-only.',
            409
        );
    }
    if ($status === 'CLOSED' && $year === store_active_fiscal_year($db)) {
        throw new ValidationException(
            'Make another fiscal year active before closing ' . aip_fiscal_year_label($year) . '. The active year is where new work is written.',
            409
        );
    }
    if (store_fiscal_year_status($db, $year) === $status) {
        // Saying "close" twice is not a change, so it is not audited twice either.
        return ['year' => $year, 'status' => $status, 'changed' => false, 'years' => store_fiscal_years($db)];
    }
    $db->beginTransaction();
    try {
        $update = $db->prepare('UPDATE fiscal_years SET status = ? WHERE fiscal_year = ?');
        $update->execute([$status, $year]);
        add_audit(
            $db,
            $user,
            $status === 'CLOSED' ? 'CLOSE_FISCAL_YEAR' : 'REOPEN_FISCAL_YEAR',
            (string)$year,
            ($status === 'CLOSED' ? 'Closed ' : 'Reopened ') . aip_fiscal_year_label($year) . ($status === 'CLOSED' ? '. It is now read-only.' : '.')
        );
        record_ledger_event($db, 'status', null, 0, $user['id'], $user['name'], ['fiscalYear' => $year, 'fiscalYearStatus' => $status]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return ['year' => $year, 'status' => $status, 'changed' => true, 'years' => store_fiscal_years($db)];
}

/** Creates a year row when it is absent; idempotent. */
function store_ensure_fiscal_year(PDO $db, int $year, string $label = '', string $status = 'OPEN'): void
{
    $insert = $db->prepare('INSERT INTO fiscal_years (fiscal_year, year_label, status, is_active) VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE fiscal_year = fiscal_year');
    $insert->execute([$year, $label === '' ? aip_fiscal_year_label($year) : substr($label, 0, 40), $status]);
}

/**
 * Sets the one active fiscal year.
 *
 * The caller is an administrator (the API guards this with `fiscal.manage`). A year that does
 * not exist yet is created, so opening next year's program is one action rather than a database
 * edit; the previous active year is cleared in the same transaction so exactly one row is ever
 * active.
 */
function store_set_active_fiscal_year(PDO $db, array $user, int $year, ?int $expectedActiveYear = null): array
{
    aip_require($user, 'fiscal.manage', 'Only administrators can change the active fiscal year.');
    if (!aip_valid_fiscal_year($year)) {
        throw new ValidationException('Choose a valid fiscal year.');
    }
    if ($expectedActiveYear !== null && !aip_valid_fiscal_year($expectedActiveYear)) {
        throw new ValidationException('The previously active fiscal year is invalid.');
    }
    $db->beginTransaction();
    try {
        $active = $db->query('SELECT fiscal_year FROM fiscal_years WHERE is_active = 1 ORDER BY fiscal_year DESC LIMIT 1 FOR UPDATE')->fetchColumn();
        if ($active === false) {
            store_active_fiscal_year($db);
            $active = $db->query('SELECT fiscal_year FROM fiscal_years WHERE is_active = 1 ORDER BY fiscal_year DESC LIMIT 1 FOR UPDATE')->fetchColumn();
        }
        if ($active === false) {
            throw new RuntimeException('The active fiscal year could not be established.');
        }
        $currentActiveYear = (int)$active;
        if ($expectedActiveYear !== null && $expectedActiveYear !== $currentActiveYear) {
            throw new ConflictException('The active Proposed Budget Year changed while you were confirming. Review the current year and try again.');
        }
        if ($year < $currentActiveYear) {
            throw new ValidationException('The proposed budget year cannot move backwards. Old fiscal years remain view-only.', 409);
        }

        // A new year is created open, so this only ever refuses a year an administrator closed
        // deliberately -- reactivating one would silently lift its freeze.
        store_ensure_fiscal_year($db, $year);
        if (!store_fiscal_year_is_open($db, $year)) {
            throw new ValidationException(
                aip_fiscal_year_label($year) . ' is closed. Reopen it before making it the active year.',
                409
            );
        }
        $db->exec('UPDATE fiscal_years SET is_active = 0 WHERE is_active = 1');
        $closeOldYears = $db->prepare('UPDATE fiscal_years SET status = ? WHERE fiscal_year < ? AND status <> ?');
        $closeOldYears->execute(['CLOSED', $year, 'CLOSED']);
        $update = $db->prepare('UPDATE fiscal_years SET is_active = 1 WHERE fiscal_year = ?');
        $update->execute([$year]);
        add_audit($db, $user, 'SET_FISCAL_YEAR', (string)$year, 'Set the active fiscal year to ' . aip_fiscal_year_label($year) . '.');
        record_ledger_event($db, 'status', null, 0, $user['id'], $user['name'], ['fiscalYear' => $year]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return ['activeYear' => $year, 'years' => store_fiscal_years($db)];
}
