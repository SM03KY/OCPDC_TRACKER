<?php

declare(strict_types=1);

/**
 * Domain read/write operations.
 *
 * The router (api.php) owns HTTP; everything that touches the database lives here. The same
 * behaviour the original single-file API had is preserved: the same SQL, the same revision
 * preconditions, the same audit rows and change-feed events -- with field errors raised as
 * ValidationException so the router and the tests can both see them.
 *
 * Writes that may be nested (the bulk importer calls the single-entry save) only open a
 * transaction when one is not already open.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/import.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/fiscal.php';
require_once __DIR__ . '/reviews.php';
require_once __DIR__ . '/carry_forward.php';

const AIP_LOGIN_WINDOW_SECONDS = 900;
const AIP_LOGIN_MAX_ATTEMPTS = 5;
const AIP_TEMP_PASSWORD_SECONDS = 172800; // 48 hours

// ---------------------------------------------------------------------------------------------
// Ledger reads
// ---------------------------------------------------------------------------------------------

function store_ledger_entries(PDO $db, ?int $fiscalYear = null, ?string $officeCode = null): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $sql = 'SELECT ledger_entry_data, revision, office_code, fiscal_year FROM ledger_entries WHERE fiscal_year = ?';
    $params = [$year];
    if ($officeCode !== null) {
        $sql .= ' AND office_code = ?';
        $params[] = $officeCode;
    }
    $sql .= ' ORDER BY updated_at DESC, ledger_entry_identifier ASC';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $entries = [];
    foreach ($statement->fetchAll() as $row) {
        $entry = json_decode((string)$row['ledger_entry_data'], true);
        if (!is_array($entry)) {
            continue;
        }
        $entries[] = entry_with_fiscal_year(entry_with_office(with_revision(entry_payload($entry), (int)$row['revision']), $row['office_code']), (int)$row['fiscal_year']);
    }
    return $entries;
}

/** Attaches the row's fiscal year as transport metadata, alongside the derived office code. */
function entry_with_fiscal_year(array $entry, int $fiscalYear): array
{
    $entry['fiscalYear'] = $fiscalYear;
    return $entry;
}

/**
 * Attaches the row's derived office code as transport metadata.
 *
 * It is the only way the browser can know which rows an office-scoped account may edit without
 * asking the server entry by entry. The server never trusts the value back (entry_payload strips
 * it), so it is a hint for the UI, not part of the record.
 */
function entry_with_office(array $entry, ?string $officeCode): array
{
    $entry['officeCode'] = $officeCode === null || $officeCode === '' ? null : (string)$officeCode;
    return $entry;
}

function store_entries_by_ids(PDO $db, array $ids, ?string $officeCode = null): array
{
    $clean = [];
    foreach (array_slice($ids, 0, 500) as $id) {
        if (is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            $clean[] = $id;
        }
    }
    if ($clean === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($clean), '?'));
    $sql = "SELECT ledger_entry_identifier, ledger_entry_data, revision, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier IN ($placeholders)";
    if ($officeCode !== null) {
        $sql .= ' AND office_code = ?';
        $clean[] = $officeCode;
    }
    $statement = $db->prepare($sql);
    $statement->execute($clean);
    $entries = [];
    foreach ($statement->fetchAll() as $row) {
        $entry = json_decode((string)$row['ledger_entry_data'], true);
        if (is_array($entry)) {
            $entries[] = entry_with_fiscal_year(entry_with_office(with_revision(entry_payload($entry), (int)$row['revision']), $row['office_code']), (int)$row['fiscal_year']);
        }
    }
    return $entries;
}

function store_get_entry(PDO $db, string $id, ?string $officeCode = null): ?array
{
    $sql = 'SELECT ledger_entry_data, revision, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ?';
    $params = [$id];
    if ($officeCode !== null) {
        $sql .= ' AND office_code = ?';
        $params[] = $officeCode;
    }
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }
    $entry = json_decode((string)$row['ledger_entry_data'], true);
    if (!is_array($entry)) {
        return null;
    }
    return ['entry' => entry_with_fiscal_year(entry_with_office(with_revision(entry_payload($entry), (int)$row['revision']), $row['office_code']), (int)$row['fiscal_year']), 'revision' => (int)$row['revision']];
}

function store_last_event_identifier(PDO $db, ?string $officeCode = null): int
{
    if ($officeCode === null) {
        return last_event_identifier($db);
    }
    $statement = $db->prepare('SELECT COALESCE(MAX(e.event_identifier), 0) FROM ledger_events e INNER JOIN ledger_entries l ON l.ledger_entry_identifier = e.entry_identifier WHERE l.office_code = ?');
    $statement->execute([$officeCode]);
    return (int)$statement->fetchColumn();
}

function store_audit_logs(PDO $db, int $limit = 500, ?string $beforeIdentifier = null): array
{
    $limit = max(1, min($limit, 501));
    $sql = 'SELECT audit_log_identifier AS id, created_at AS timestamp, username AS user, role, action, reference_code AS refCode, details FROM audit_logs';
    if ($beforeIdentifier !== null) {
        $sql .= ' WHERE audit_log_identifier < ?';
    }
    $sql .= ' ORDER BY audit_log_identifier DESC LIMIT ?';
    $statement = $db->prepare($sql);
    $bindIndex = 1;
    if ($beforeIdentifier !== null) {
        $statement->bindValue($bindIndex++, $beforeIdentifier, PDO::PARAM_STR);
    }
    $statement->bindValue($bindIndex, $limit, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

function store_events_since(PDO $db, int $since, int $limit = 200, ?string $officeCode = null): array
{
    $limit = max(1, min($limit, 500));
    $sql = 'SELECT e.event_identifier AS id, e.entry_identifier AS entryId, e.event_type AS type, e.revision, e.actor_name AS actor, e.created_at AS createdAt FROM ledger_events e';
    if ($officeCode !== null) {
        $sql .= ' INNER JOIN ledger_entries l ON l.ledger_entry_identifier = e.entry_identifier';
    }
    $sql .= ' WHERE e.event_identifier > ?';
    if ($officeCode !== null) {
        $sql .= ' AND l.office_code = ?';
    }
    $sql .= ' ORDER BY e.event_identifier ASC LIMIT ?';
    $statement = $db->prepare($sql);
    $statement->bindValue(1, $since, PDO::PARAM_INT);
    if ($officeCode !== null) {
        $statement->bindValue(2, $officeCode, PDO::PARAM_STR);
        $statement->bindValue(3, $limit + 1, PDO::PARAM_INT);
    } else {
        $statement->bindValue(2, $limit + 1, PDO::PARAM_INT);
    }
    $statement->execute();
    $events = $statement->fetchAll();
    $truncated = count($events) > $limit;
    if ($truncated) {
        $events = array_slice($events, 0, $limit);
    }
    foreach ($events as &$event) {
        $event['id'] = (int)$event['id'];
        $event['revision'] = (int)$event['revision'];
    }
    unset($event);
    return ['events' => $events, 'lastEventId' => store_last_event_identifier($db, $officeCode), 'truncated' => $truncated];
}

// ---------------------------------------------------------------------------------------------
// Ledger writes
// ---------------------------------------------------------------------------------------------

/**
 * Rejects a duplicate AIP reference code (case-insensitive). Checked in PHP rather than with a
 * JSON generated column so it behaves identically on MySQL and MariaDB; the ledger is small.
 */
function assert_ref_code_unique(PDO $db, string $refCode, ?string $exceptId, ?int $fiscalYear = null): void
{
    $needle = strtoupper(trim($refCode));
    if ($needle === '') {
        return;
    }
    // Requirement: reference codes are unique within a fiscal year, not across the whole table,
    // so the same code can be reused in a later year without a false duplicate.
    $sql = 'SELECT ledger_entry_identifier, ledger_entry_data FROM ledger_entries';
    $params = [];
    if ($fiscalYear !== null) {
        $sql .= ' WHERE fiscal_year = ?';
        $params[] = $fiscalYear;
    }
    $statement = $db->prepare($sql);
    $statement->execute($params);
    foreach ($statement->fetchAll() as $row) {
        if ($exceptId !== null && $row['ledger_entry_identifier'] === $exceptId) {
            continue;
        }
        $data = json_decode((string)$row['ledger_entry_data'], true);
        if (is_array($data) && strtoupper(trim((string)($data['aipRefCode'] ?? ''))) === $needle) {
            throw new ValidationException('AIP Ref Code "' . $refCode . '" is already used by another ledger entry in this fiscal year. Choose a different reference code.');
        }
    }
}

/** The AIP content fields: what "editing the AIP" means, as opposed to the review layer. */
/** Is this reference code already used by an entry in the fiscal year? */
function ref_code_exists(PDO $db, string $refCode, ?int $fiscalYear = null): bool
{
    try {
        assert_ref_code_unique($db, $refCode, null, $fiscalYear);
        return false;
    } catch (ValidationException $exception) {
        return true;
    }
}

/**
 * The next reference code for an office: AIP-{OFFICE}-{NNNN}.
 *
 * The number comes from a per-office counter row locked `FOR UPDATE` inside the caller's
 * transaction. Two clerks saving at the same moment therefore get consecutive numbers instead of
 * the same one, and an insert that rolls back gives its number back, because the increment rolled
 * back with it. A number is spent only when the entry that claimed it commits, or when a claim
 * collided with a code written before the counter existed and the allocator moved past it.
 */
function allocate_aip_ref_code(PDO $db, string $officeCode, ?int $fiscalYear = null): string
{
    $officeCode = strtoupper(trim($officeCode));
    if ($officeCode === '') {
        throw new ValidationException('An AIP needs an implementing office before it can be numbered.');
    }
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $db->prepare('INSERT IGNORE INTO aip_ref_counters (office_code, last_number) VALUES (?, 0)')->execute([$officeCode]);
    $read = $db->prepare('SELECT last_number FROM aip_ref_counters WHERE office_code = ? FOR UPDATE');
    $bump = $db->prepare('UPDATE aip_ref_counters SET last_number = ? WHERE office_code = ?');
    for ($attempt = 0; $attempt < 1000; $attempt++) {
        $read->execute([$officeCode]);
        $next = (int)$read->fetchColumn() + 1;
        $bump->execute([$next, $officeCode]);
        $digits = (string)$next;
        $code = 'AIP-' . $officeCode . '-' . str_pad($digits, max(4, strlen($digits)), '0', STR_PAD_LEFT);
        if (!ref_code_exists($db, $code, $year)) {
            return $code;
        }
    }
    throw new ConflictException('The reference code sequence for ' . $officeCode . ' is blocked by existing codes. Ask an administrator to check the aip_ref_counters table.');
}

/** The AIP content fields: what "editing the AIP" means, as opposed to the review layer. */
function entry_content_fields(): array
{
    return [
        'aipRefCode', 'ppaDescription', 'officeDepartment', 'startDate', 'completionDate', 'createdBy',
        'expectedOutputs', 'majorFinalOutput', 'performanceIndicators', 'outputUnit',
        'fundingSource', 'psAmount', 'mooeAmount', 'feAmount', 'coAmount',
        'ccAdaptation', 'ccMitigation', 'ccTypologyCode',
    ];
}

/**
 * field => the capability that owns it.
 *
 * One line per field instead of a hand-written branch per role, so a field cannot exist with no
 * rule: anything absent from this map is refused rather than silently writable. Content belongs
 * to `aip.edit` (which is office-scoped), the review layer to the review capabilities.
 */
function entry_field_capabilities(): array
{
    $content = array_fill_keys(entry_content_fields(), 'aip.edit');
    foreach (['ccAdaptation', 'ccMitigation', 'ccTypologyCode'] as $field) {
        $content[$field] = 'aip.climate';
    }
    return $content + [
        'budgetPlan' => 'aip.plan',
        'budgetPerformance' => 'aip.performance',
        'physicalPerformance' => 'aip.physical.performance',
        'adminRemarks' => 'aip.remarks',
        'approvedBy' => 'aip.review',
    ];
}

/**
 * Value comparison that tolerates the JSON round trip.
 *
 * A stored 100.0 comes back from the browser as 100. A strict `!==` would call that a change,
 * which would make a no-op save look like an edit and, worse, report a field the caller never
 * touched.
 */
function entry_values_equal(mixed $left, mixed $right): bool
{
    if (is_array($left) && is_array($right)) {
        if (array_keys($left) !== array_keys($right)) {
            return false;
        }
        foreach ($left as $key => $value) {
            if (!entry_values_equal($value, $right[$key])) {
                return false;
            }
        }
        return true;
    }
    if (is_array($left) || is_array($right)) {
        return false;
    }
    if (is_numeric($left) && is_numeric($right) && !is_string($left) && !is_string($right)) {
        return (float)$left === (float)$right;
    }
    return $left === $right;
}

/** The fields that differ between the stored row and the submitted one. */
function entry_changed_fields(array $old, array $new): array
{
    $changed = [];
    foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $field) {
        if (!entry_values_equal($old[$field] ?? null, $new[$field] ?? null)) {
            $changed[] = $field;
        }
    }
    return $changed;
}

/**
 * The row-level rule for changing an existing entry.
 *
 * The office code is passed twice on purpose: the stored one decides which department owns the
 * row, the submitted one is where the write would move it. Everything else is the capability
 * matrix -- the same one the API guards and the browser read -- applied field by field.
 */
function assert_entry_change_allowed(array $user, array $old, array $new, ?string $storedOfficeCode, ?string $newOfficeCode, bool $allowIncomplete = false, bool $allowPostedBlankFieldRepair = false): void
{
    if (($old['cpdoRegister'] ?? null) !== ($new['cpdoRegister'] ?? null)) {
        throw new ValidationException('The CPDO obligation register must be updated from the Budget Dashboard register editor.', 403);
    }
    $unassignedOfficeAllowed = $allowIncomplete
        && $storedOfficeCode === null
        && $newOfficeCode === null
        && trim((string)($new['officeDepartment'] ?? '')) === ''
        && (string)($user['role'] ?? '') === 'CPDC_ADMIN';
    if ($newOfficeCode === null && !$unassignedOfficeAllowed) {
        throw new ValidationException('Choose an implementing office from the official office list.');
    }
    $provisionalOfficeRepair = (string)($user['role'] ?? '') === 'CPDC_ADMIN'
        && str_starts_with($storedOfficeCode ?? '', 'IMP');
    if ($storedOfficeCode !== null && $newOfficeCode !== null && strcasecmp($storedOfficeCode, $newOfficeCode) !== 0 && !$provisionalOfficeRepair) {
        throw new ValidationException('The implementing office of an existing AIP cannot be reassigned. Ask ' . aip_office_name($newOfficeCode) . ' to encode its own project.', 403);
    }
    // A stored row whose implementing office is not in the canonical list has no department
    // encoder to own it, so the system administrator may still repair it. That is the only way
    // `aip.edit` is granted outside an office match.
    $context = ['officeCode' => $newOfficeCode, 'legacy' => $storedOfficeCode === null];
    $changed = entry_changed_fields($old, $new);
    $oldStatus = (string)($old['status'] ?? '');
    $newStatus = (string)($new['status'] ?? '');
    $postedBlankFieldRepair = false;
    if ($allowPostedBlankFieldRepair) {
        $postedBlankFieldRepair = (string)($user['role'] ?? '') === 'CPDC_ADMIN'
            && $oldStatus === 'POSTED'
            && $newStatus === 'POSTED'
            && $changed !== []
            && array_diff($changed, ['ppaDescription', 'officeDepartment']) === [];
        foreach ($changed as $field) {
            if (trim((string)($old[$field] ?? '')) !== '' || trim((string)($new[$field] ?? '')) === '') {
                $postedBlankFieldRepair = false;
                break;
            }
        }
        if (!$postedBlankFieldRepair) {
            throw new ValidationException('Only a CPDC administrator may fill blank Program/Office fields on a posted AIP.', 403);
        }
    }

    foreach ($changed as $field) {
        if ($field === 'status') {
            continue; // review state is a transition, checked as one below
        }
        $capability = entry_field_capabilities()[$field] ?? null;
        if ($capability === null) {
            throw new ValidationException('The field "' . $field . '" cannot be changed from the ledger editor.', 403);
        }
        aip_require($user, $capability, 'Your role cannot change "' . $field . '" on this AIP.', $context);
    }

    if ($oldStatus !== $newStatus) {
        $permitted = match ([$oldStatus, $newStatus]) {
            ['DRAFT', 'PENDING'] => aip_can($user, 'aip.submit', $context),
            // A review role may post a draft directly; the button only offers it for PENDING,
            // but the API has always accepted it and a superuser correcting the register needs it.
            ['DRAFT', 'POSTED'] => aip_role_allows($user, 'aip.review'),
            ['PENDING', 'POSTED'], ['PENDING', 'REJECTED'], ['PENDING', 'CHANGES_REQUESTED'] => aip_role_allows($user, 'aip.review'),
            // Requirement: an encoder revises a returned entry and resubmits it. The transition is
            // the same capability that submits a draft, scoped to the office the row belongs to.
            ['CHANGES_REQUESTED', 'PENDING'], ['REJECTED', 'PENDING'] => aip_can($user, 'aip.submit', $context),
            // A returned entry may also be pulled back to a plain draft to keep working on it.
            ['CHANGES_REQUESTED', 'DRAFT'], ['REJECTED', 'DRAFT'] => aip_can($user, 'aip.edit', $context),
            default => false,
        };
        if (!$permitted) {
            throw new ValidationException('That review step is not available to your role, or is not a valid transition from ' . $oldStatus . '.', 403);
        }
    }

    // AIP content is editable only before posting. The separate import-repair path may fill
    // approved rows' blank Program/Office fields, but ordinary ledger saves cannot alter them.
    if (array_intersect($changed, entry_content_fields()) !== [] && !in_array($oldStatus, ['DRAFT', 'PENDING', 'CHANGES_REQUESTED', 'REJECTED'], true) && !$postedBlankFieldRepair) {
        throw new ValidationException('Draft, pending or returned entries only: this AIP has already been posted.', 403);
    }
    if (in_array('budgetPlan', $changed, true) && ($oldStatus !== 'POSTED' || $newStatus !== 'POSTED')) {
        throw new ValidationException('Quarterly budget planning is available only after CPDC approves the AIP.', 403);
    }

    if ((string)$user['role'] === 'ENCODER'
        && in_array('physicalPerformance', $changed, true)
        && ($oldStatus !== 'POSTED' || $newStatus !== 'POSTED')) {
        throw new ValidationException('Encoders may update physical performance only on a posted AIP.', 403);
    }
}

function audit_change_paths(array $old, array $new, string $prefix = ''): array
{
    $changes = [];
    $labels = [
        'aipRefCode' => 'AIP reference',
        'ppaDescription' => 'PPA description',
        'officeDepartment' => 'implementing office',
        'startDate' => 'start date',
        'completionDate' => 'completion date',
        'expectedOutputs' => 'expected outputs',
        'majorFinalOutput' => 'major final output',
        'performanceIndicators' => 'performance indicators',
        'outputUnit' => 'output unit',
        'fundingSource' => 'funding source',
        'psAmount' => 'personnel services amount',
        'mooeAmount' => 'MOOE amount',
        'feAmount' => 'financial expenses amount',
        'coAmount' => 'capital outlay amount',
        'ccAdaptation' => 'climate adaptation amount',
        'ccMitigation' => 'climate mitigation amount',
        'ccTypologyCode' => 'climate typology code',
        'budgetPlan' => 'quarterly budget plan',
        'spendingAllocations' => 'spending allocations',
        'budgetPerformance' => 'budget performance',
        'physicalPerformance' => 'physical performance',
        'adminRemarks' => 'administrator remarks',
        'approvedBy' => 'approver',
        'status' => 'status',
        'aipEntryId' => 'linked AIP',
        'description' => 'description',
        'remarks' => 'remarks',
    ];
    foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
        if ($prefix === '' && $key === 'updatedAt') {
            continue;
        }
        $before = $old[$key] ?? null;
        $after = $new[$key] ?? null;
        if ($before === $after && array_key_exists($key, $old) === array_key_exists($key, $new)) {
            continue;
        }
        $label = $labels[$key] ?? preg_replace('/([a-z])([A-Z])/', '$1 $2', (string)$key);
        $path = $prefix === '' ? $label : $prefix . '.' . $label;
        if (is_array($before) && is_array($after)) {
            $nested = audit_change_paths($before, $after, $path);
            array_push($changes, ...($nested === [] ? [$path . ': updated'] : $nested));
            continue;
        }
        $format = static function (mixed $value): string {
            if ($value === null) {
                return '(empty)';
            }
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $text = $encoded === false ? '[unavailable]' : $encoded;
            return strlen($text) > 120 ? substr($text, 0, 117) . '...' : $text;
        };
        $changes[] = $path . ': ' . $format($before) . ' -> ' . $format($after);
    }
    return $changes;
}

function audit_change_summary(array $old, array $new): string
{
    $changes = audit_change_paths($old, $new);
    if ($changes === []) {
        return '';
    }
    $shown = array_slice($changes, 0, 30);
    if (count($changes) > count($shown)) {
        $shown[] = (count($changes) - count($shown)) . ' additional field change(s)';
    }
    return ' Changed fields: ' . substr(implode('; ', $shown), 0, 3500) . '.';
}

/** Audit rows for a changed entry, matching the wording the whole-array save loop produced. */
function add_entry_change_audit(PDO $db, array $user, array $old, array $new, string $id, string $reviewMessage = ''): void
{
    $oldStatus = $old['status'] ?? '';
    $newStatus = $new['status'] ?? '';
    $budgetPerformanceChanged = ($old['budgetPerformance'] ?? null) !== ($new['budgetPerformance'] ?? null);
    $physicalPerformanceChanged = ($old['physicalPerformance'] ?? null) !== ($new['physicalPerformance'] ?? null);
    $budgetPlanChanged = ($old['budgetPlan'] ?? null) !== ($new['budgetPlan'] ?? null);
    $spendingAllocationsChanged = ($old['spendingAllocations'] ?? null) !== ($new['spendingAllocations'] ?? null);
    $adminRemarksChanged = ($old['adminRemarks'] ?? '') !== ($new['adminRemarks'] ?? '');
    $changeSummary = audit_change_summary($old, $new);
    $reviewDetails = $reviewMessage === '' ? '' : ' Review note: ' . substr($reviewMessage, 0, 1000) . '.';
    if ($budgetPlanChanged) {
        add_audit($db, $user, 'UPDATE_BUDGET_PLAN', (string)($new['aipRefCode'] ?? $id), 'Updated quarterly AIP budget allocations.' . $reviewDetails . $changeSummary);
    }
    if ($spendingAllocationsChanged) {
        add_audit($db, $user, 'UPDATE_SPENDING_ALLOCATION', (string)($new['aipRefCode'] ?? $id), 'Updated itemized spending allocations for the AIP.' . $reviewDetails . $changeSummary);
    }
    $auditAction = $adminRemarksChanged && $user['role'] === 'CPDC_ADMIN'
        ? 'UPDATE_ADMIN_REMARK'
        : ($budgetPerformanceChanged && $oldStatus === 'POSTED' && $newStatus === 'POSTED'
            ? 'UPDATE_BUDGET_PERFORMANCE'
            : ($physicalPerformanceChanged && $oldStatus === 'POSTED' && $newStatus === 'POSTED'
                ? 'UPDATE_PHYSICAL_PERFORMANCE'
                : (($budgetPlanChanged || $spendingAllocationsChanged) && $oldStatus === $newStatus
                    ? null
                    : match ([$oldStatus, $newStatus]) {
                        ['DRAFT', 'PENDING'] => 'SUBMIT_APPROVAL',
                        ['PENDING', 'POSTED'] => 'APPROVE_POST',
                        ['PENDING', 'REJECTED'] => 'REJECT_ENTRY',
                        default => 'UPDATE_ENTRY',
                    })));
    if ($auditAction !== null) {
        $auditDetails = match ($auditAction) {
            'UPDATE_ADMIN_REMARK' => 'Updated the encoder-facing administrator remark.',
            'UPDATE_BUDGET_PERFORMANCE' => 'Updated quarterly budget performance.',
            'UPDATE_PHYSICAL_PERFORMANCE' => 'Updated quarterly physical performance.',
            default => 'Saved changes to an AIP ledger entry.',
        } . $reviewDetails . $changeSummary;
        add_audit($db, $user, $auditAction, (string)($new['aipRefCode'] ?? $id), $auditDetails);
    }
}

function physical_performance_quarter_cutoff_date(int $fiscalYear, string $quarter): string
{
    $cutoffs = [
        'Q1' => [0, 4],
        'Q2' => [0, 7],
        'Q3' => [0, 10],
        'Q4' => [1, 1],
    ];
    if ($fiscalYear < 1 || !isset($cutoffs[$quarter])) {
        throw new ValidationException('A valid fiscal year and physical performance quarter are required.');
    }
    [$yearOffset, $month] = $cutoffs[$quarter];
    return sprintf('%04d-%02d-01', $fiscalYear + $yearOffset, $month);
}

function physical_performance_quarter_is_locked(int $fiscalYear, string $quarter): bool
{
    $timezone = new DateTimeZone('Asia/Manila');
    $cutoff = new DateTimeImmutable(
        physical_performance_quarter_cutoff_date($fiscalYear, $quarter) . ' 00:00:00',
        $timezone
    );
    return new DateTimeImmutable('now', $timezone) >= $cutoff;
}

function physical_performance_lock_value(mixed $value): string
{
    if (!is_scalar($value) && $value !== null) {
        return '';
    }
    if ($value === null || (is_string($value) && trim($value) === '')) {
        return '';
    }
    if (is_numeric($value) && is_finite((float)$value)) {
        $number = (float)$value;
        if ($number === 0.0) {
            return '';
        }
        return 'number:' . sprintf('%.15g', $number);
    }
    return 'text:' . trim((string)$value);
}

function physical_performance_quarter_rows(mixed $performance, string $quarter): array
{
    $rows = [];
    $indicators = is_array($performance) && is_array($performance['indicators'] ?? null)
        ? $performance['indicators']
        : [];
    foreach ($indicators as $indicator) {
        if (!is_array($indicator)) {
            continue;
        }
        $values = is_array($indicator[$quarter] ?? null) ? $indicator[$quarter] : [];
        $target = physical_performance_lock_value($values['target'] ?? '');
        $actual = physical_performance_lock_value($values['actual'] ?? '');
        if ($target === '' && $actual === '') {
            continue;
        }
        $rows[] = [trim((string)($indicator['label'] ?? '')), $target, $actual];
    }
    usort($rows, static fn(array $left, array $right): int => strcmp(json_encode($left), json_encode($right)));
    return $rows;
}

function physical_performance_quarter_aggregate(mixed $performance, string $quarter, string $field): string
{
    $indicators = is_array($performance) ? ($performance['indicators'] ?? null) : null;
    if (!is_array($indicators)) {
        return physical_performance_lock_value($performance[$quarter][$field] ?? '');
    }
    $values = [];
    $numericTotal = 0.0;
    $allNumeric = true;
    foreach ($indicators as $indicator) {
        $quarterValues = is_array($indicator) && is_array($indicator[$quarter] ?? null)
            ? $indicator[$quarter]
            : [];
        $value = is_array($indicator) ? ($quarterValues[$field] ?? '') : '';
        $normalized = physical_performance_lock_value($value);
        if ($normalized === '') {
            continue;
        }
        $values[] = $normalized;
        if (!is_numeric($value) || !is_finite((float)$value)) {
            $allNumeric = false;
        } else {
            $numericTotal += (float)$value;
        }
    }
    if ($values === []) {
        return '';
    }
    if ($allNumeric) {
        return physical_performance_lock_value($numericTotal);
    }
    sort($values, SORT_STRING);
    return count($values) === 1 ? $values[0] : 'text-list:' . json_encode($values);
}

function assert_physical_performance_quarter_locks(array $old, array $new, int $fiscalYear): void
{
    $oldPerformance = is_array($old['physicalPerformance'] ?? null) ? $old['physicalPerformance'] : [];
    $newPerformance = is_array($new['physicalPerformance'] ?? null) ? $new['physicalPerformance'] : [];
    $quarters = ['Q1', 'Q2', 'Q3', 'Q4'];
    foreach ($quarters as $quarter) {
        if (!physical_performance_quarter_is_locked($fiscalYear, $quarter)) {
            continue;
        }
        $oldIndicators = $oldPerformance['indicators'] ?? null;
        $newIndicators = $newPerformance['indicators'] ?? null;
        if (is_array($oldIndicators) && is_array($newIndicators)) {
            $unchanged = physical_performance_quarter_rows($oldPerformance, $quarter)
                === physical_performance_quarter_rows($newPerformance, $quarter);
        } else {
            $unchanged = physical_performance_quarter_aggregate($oldPerformance, $quarter, 'target')
                    === physical_performance_quarter_aggregate($newPerformance, $quarter, 'target')
                && physical_performance_quarter_aggregate($oldPerformance, $quarter, 'actual')
                    === physical_performance_quarter_aggregate($newPerformance, $quarter, 'actual');
        }
        if (!$unchanged) {
            $cutoff = physical_performance_quarter_cutoff_date($fiscalYear, $quarter);
            throw new ValidationException(
                $quarter . ' is locked as of ' . $cutoff . ' at 12:00 AM Manila time. Its Physical Performance cannot be changed.'
            );
        }
    }
}

/**
 * Saves one ledger entry (create or update) inside the surrounding transaction, if any.
 *
 * `$fiscalYear` is the year the caller intends. A create adopts it (or the active year when the
 * caller names none); an update may only ever stay in the year the row already belongs to, so an
 * AIP cannot be moved between fiscal years by editing it.
 */
function store_save_entry(PDO $db, array $user, array $entry, ?int $baseRevision, ?int $fiscalYear = null, bool $allowIncomplete = false, bool $alreadyApprovedImport = false, bool $allowPostedBlankFieldRepair = false): array
{
    $id = (string)$entry['id'];
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $find = $db->prepare('SELECT ledger_entry_data, revision, owner_user_identifier, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
        $find->execute([$id]);
        $row = $find->fetch();
        $newOfficeCode = office_code_for_department((string)($entry['officeDepartment'] ?? ''));
        $resultFiscalYear = null;
        if (!$row) {
            if ($allowPostedBlankFieldRepair) {
                throw new ConflictException('The existing AIP no longer exists. Preview the file again.');
            }
            // An entry that names no office the canonical list knows cannot be scoped to any
            // department encoder, so it is a payload error rather than an authorization one. Say
            // so before the capability check, which would otherwise report it as a scope denial
            // for an account that simply mistyped or invented an office.
            if ($newOfficeCode === null && !($allowIncomplete && (string)($user['role'] ?? '') === 'CPDC_ADMIN')) {
                throw new ValidationException('Choose an implementing office from the official office list.');
            }
            // Requirement: an AIP is authored by the encoder of its implementing office, so the
            // administrator may create one only for an office it is itself assigned to.
            if ($newOfficeCode === null) {
                aip_require($user, 'import.aip', 'Only an administrator can import an entry without an implementing office.');
            } else {
                aip_require($user, 'aip.create', 'Your account must be assigned to this implementing office to create its AIP entries.', ['officeCode' => $newOfficeCode]);
            }
            $approvedImportAllowed = $alreadyApprovedImport
                && ($entry['status'] ?? '') === 'POSTED'
                && aip_role_allows($user, 'aip.review');
            if (!$approvedImportAllowed && (($entry['status'] ?? 'DRAFT') !== 'DRAFT' || trim((string)($entry['adminRemarks'] ?? '')) !== '')) {
                throw new ValidationException('A new entry is created as a draft; it enters review when it is submitted.', 403);
            }
            if (!aip_role_allows($user, 'aip.climate')) {
                $typology = strtoupper(trim((string)($entry['ccTypologyCode'] ?? '')));
                if ((float)($entry['ccAdaptation'] ?? 0) !== 0.0
                    || (float)($entry['ccMitigation'] ?? 0) !== 0.0
                    || !in_array($typology, ['', 'N/A'], true)) {
                    throw new ValidationException('Only a CPDC administrator may set Climate Change tagging on an AIP.', 403);
                }
                $entry['ccAdaptation'] = 0;
                $entry['ccMitigation'] = 0;
                $entry['ccTypologyCode'] = 'N/A';
            }
            if (array_key_exists('cpdoRegister', $entry)) {
                throw new ValidationException('The CPDO obligation register can only be created from the Budget Dashboard register editor.', 403);
            }
            $targetYear = $fiscalYear ?? store_active_fiscal_year($db);
            if (!store_fiscal_year_exists($db, $targetYear)) {
                throw new ValidationException('That fiscal year does not exist yet.');
            }
            // A closed year is frozen: it reads and reports, but nothing new is written into it.
            assert_fiscal_year_open($db, $targetYear);
            if (trim((string)($entry['aipRefCode'] ?? '')) === '') {
                $entry['aipRefCode'] = allocate_aip_ref_code($db, (string)$newOfficeCode, $targetYear);
            }
            assert_ref_code_unique($db, (string)($entry['aipRefCode'] ?? ''), null, $targetYear);
            if (empty($entry['status'])) {
                $entry['status'] = 'DRAFT';
            }
            if ($approvedImportAllowed) {
                $entry['approvedBy'] = (string)$user['name'];
            }
            $revision = 1;
            // The fiscal year lives in its own column and is never copied into the JSON payload;
            // doing so would make every later save look like a field change to the row-level
            // rules (a change to a field no role is allowed to touch).
            $resultFiscalYear = $targetYear;
            $owner = null;
            if ((string)$user['role'] === 'ENCODER') {
                $entry['createdBy'] = $user['name'];
                $owner = $user['id'];
            } elseif (empty($entry['createdBy'])) {
                $entry['createdBy'] = $user['name'];
            }
            $entry = stamp_entry($entry, $user);
            $insert = $db->prepare('INSERT INTO ledger_entries (ledger_entry_identifier, owner_user_identifier, office_code, fiscal_year, updated_by, ledger_entry_data, revision) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([$id, $owner, $newOfficeCode, $targetYear, $user['id'], json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $revision]);
            add_audit(
                $db,
                $user,
                'CREATE_ENTRY',
                (string)($entry['aipRefCode'] ?? $id),
                'Created AIP "' . (string)($entry['ppaDescription'] ?? '') . '" for ' . (string)($entry['officeDepartment'] ?? 'unspecified office') . ' (' . (string)($entry['status'] ?? 'DRAFT') . ', FY ' . $targetYear . ').'
            );
            record_ledger_event($db, 'created', $id, $revision, $user['id'], $user['name'], $entry);
            if ($approvedImportAllowed) {
                $reference = (string)($entry['aipRefCode'] ?? $id);
                add_audit($db, $user, 'APPROVE_POST', $reference, 'Imported AIP as previously approved outside the system and posted it without a quarterly budget plan.');
                record_ledger_event($db, 'status', $id, $revision, $user['id'], $user['name'], $entry);
                record_review_event($db, $id, $targetYear, 'APPROVE', 'Imported as already approved outside the system.', 'DRAFT', 'POSTED', $revision, $user);
            }
        } else {
            $old = json_decode((string)$row['ledger_entry_data'], true);
            if (!is_array($old)) {
                throw new RuntimeException('The stored ledger entry could not be read.');
            }
            $storedOfficeCode = $row['office_code'] !== null
                ? (string)$row['office_code']
                : office_code_for_department((string)($old['officeDepartment'] ?? ''));
            if (aip_assigned_office_scope($user) !== null && !aip_office_matches($user, $storedOfficeCode)) {
                throw new ValidationException('That ledger entry is not available to this office.', 403);
            }
            if (trim((string)($entry['aipRefCode'] ?? '')) === '') {
                $entry['aipRefCode'] = (string)($old['aipRefCode'] ?? '');
            }
            assert_revision_matches($baseRevision, (int)$row['revision'], with_revision(entry_payload($old), (int)$row['revision']));
            // Requirement: a record cannot be linked or moved across fiscal years. An update keeps
            // the year the row already carries, and a caller that names a different one is refused.
            $storedYear = (int)$row['fiscal_year'];
            $resultFiscalYear = $storedYear;
            if ($fiscalYear !== null && $fiscalYear !== $storedYear) {
                throw new ValidationException('An existing AIP cannot be moved to another fiscal year. Create a new entry in ' . aip_fiscal_year_label($fiscalYear) . ' instead.', 403);
            }
            // A closed year cannot be edited either, including by the monitoring role recording
            // performance on a posted AIP: the freeze covers the whole year, not just new rows.
            assert_fiscal_year_open($db, $storedYear);
            // updatedAt belongs to the server alone, so it can never make an otherwise identical
            // payload look like a change, and a client clock can never reach the stored row.
            if (array_key_exists('updatedAt', $entry) || array_key_exists('updatedAt', $old)) {
                $entry['updatedAt'] = $old['updatedAt'] ?? null;
            }
            assert_ref_code_unique($db, (string)($entry['aipRefCode'] ?? ''), $id, $storedYear);
            $revision = (int)$row['revision'];
            if ($entry !== $old) {
                assert_entry_change_allowed($user, $old, $entry, $storedOfficeCode, $newOfficeCode, $allowIncomplete, $allowPostedBlankFieldRepair);
                assert_physical_performance_quarter_locks($old, $entry, $storedYear);
                $entry = stamp_entry($entry, $user);
                $revision++;
                // The office is recomputed from the (unchanged) department, which also adopts a
                // row that was written before the column existed.
                $update = $db->prepare('UPDATE ledger_entries SET ledger_entry_data = ?, revision = ?, updated_by = ?, office_code = ? WHERE ledger_entry_identifier = ?');
                $update->execute([json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $revision, $user['id'], $newOfficeCode, $id]);
                add_entry_change_audit($db, $user, $old, $entry, $id);
                record_ledger_event($db, ($old['status'] ?? '') !== ($entry['status'] ?? '') ? 'status' : 'updated', $id, $revision, $user['id'], $user['name'], $entry);
            }
        }
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    // The office code is transport metadata the shell needs to decide this row's controls; a write
    // answer without it made the row's Edit and Submit actions disappear until the next full load.
    $responseOfficeCode = $newOfficeCode !== null
        ? $newOfficeCode
        : (is_array($row) ? ($row['office_code'] ?? null) : null);
    return ['entry' => entry_with_fiscal_year(entry_with_office(with_revision($entry, $revision), $responseOfficeCode), $resultFiscalYear), 'revision' => $revision];
}

/**
 * Applies a review transition (and, optionally, a message) to one entry.
 *
 * `$extra['message']` is the reviewer's reason or note. A request for changes and a rejection
 * must carry one -- the encoder has to be told what to fix -- which is enforced here as well as
 * in the router, so a direct store caller cannot record a reasonless refusal. A message on its
 * own, with no status change, is a comment: it is recorded in the thread, audited, and leaves the
 * row (and its revision) untouched.
 */
function store_entry_status(PDO $db, array $user, string $id, string $status, ?int $baseRevision, array $extra): array
{
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT ledger_entry_data, revision, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
        $find->execute([$id]);
        $row = $find->fetch();
        if (!$row) {
            throw new ValidationException('That ledger entry no longer exists.', 403);
        }
        $old = json_decode((string)$row['ledger_entry_data'], true);
        if (!is_array($old)) {
            throw new RuntimeException('The stored ledger entry could not be read.');
        }
        $storedOfficeCode = $row['office_code'] !== null
            ? (string)$row['office_code']
            : office_code_for_department((string)($old['officeDepartment'] ?? ''));
        if (aip_assigned_office_scope($user) !== null && !aip_office_matches($user, $storedOfficeCode)) {
            throw new ValidationException('That ledger entry is not available to this office.', 403);
        }
        $fiscalYear = (int)$row['fiscal_year'];
        // Reviewing, commenting, resubmitting and posting are writes into the year of the row, so
        // a closed year refuses them; the thread itself stays readable through review-history.
        assert_fiscal_year_open($db, $fiscalYear);
        $message = trim((string)($extra['message'] ?? ''));
        if (strlen($message) > 4000) {
            throw new ValidationException('A review message must be 4,000 characters or fewer.');
        }
        assert_revision_matches($baseRevision, (int)$row['revision'], with_revision(entry_payload($old), (int)$row['revision']));
        $priorStatus = (string)($old['status'] ?? '');
        $new = $old;
        $new['status'] = $status;
        if (array_key_exists('approvedBy', $extra)) {
            $new['approvedBy'] = $extra['approvedBy'];
        }
        $action = review_action_for_transition($priorStatus, $status);
        if (in_array($action, ['REQUEST_CHANGES', 'REJECT'], true) && $message === '') {
            throw new ValidationException('A reason is required when requesting changes or rejecting an AIP.');
        }
        $changed = $new !== $old;
        if ($changed) {
            assert_entry_change_allowed($user, $old, $new, $storedOfficeCode, $storedOfficeCode);
            $new = stamp_entry($new, $user);
        } elseif ($message === '') {
            // Nothing to do: same status, no note. Answer with the row the caller already holds.
            $db->commit();
            return ['entry' => with_revision(entry_payload($old), (int)$row['revision']), 'revision' => (int)$row['revision']];
        }
        $revision = (int)$row['revision'];
        if ($changed) {
            $revision++;
            $update = $db->prepare('UPDATE ledger_entries SET ledger_entry_data = ?, revision = ?, updated_by = ? WHERE ledger_entry_identifier = ?');
            $update->execute([json_encode($new, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $revision, $user['id'], $id]);
            add_entry_change_audit($db, $user, $old, $new, $id, $message);
            record_ledger_event($db, 'status', $id, $revision, $user['id'], $user['name'], $new);
        }
        record_review_event($db, $id, $fiscalYear, $action, $message === '' ? null : $message, $priorStatus, $status, $revision, $user);
        if (!$changed && $action === 'COMMENT') {
            add_audit($db, $user, 'REVIEW_COMMENT', (string)($old['aipRefCode'] ?? $id), 'Left a review comment on a submission: ' . substr($message, 0, 3500));
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return ['entry' => with_revision(entry_with_fiscal_year(entry_with_office(entry_payload($new), $storedOfficeCode), $fiscalYear), $revision), 'revision' => $revision];
}

/**
 * Carries a finished year's posted program into another fiscal year as drafts.
 *
 * Requirement: the year that just ended is the starting point for the next one, so a planner
 * adjusts the program instead of retyping it. Every posted row of the source year becomes a draft
 * in the target year -- which must exist and be open, because a draft is a write -- and the rows
 * that are not the finished program (drafts, submissions, returned or rejected entries) stay
 * where they are.
 *
 * Reference codes are unique within a year and not across years, so a carried row keeps its code
 * and a code the target year already uses is skipped: running the carry twice adds nothing, which
 * is what makes it safe to try again after an interruption. What the two years already hold is
 * never touched -- the source is only read, and the target only gains rows.
 *
 * The rows are written here rather than through store_save_entry() because this is a
 * program-level act by an administrator across every office: the single-entry create path is
 * office-scoped, so re-applying it per row would refuse every office the administrator is not
 * assigned to. The authority for the act is `fiscal.manage`, which only the administrator holds.
 */
function store_carry_forward(PDO $db, array $user, int $fromYear, int $toYear): array
{
    aip_require($user, 'fiscal.manage', 'Only administrators can carry a fiscal year\'s program forward.');
    if (!aip_valid_fiscal_year($fromYear) || !aip_valid_fiscal_year($toYear)) {
        throw new ValidationException('Choose a valid fiscal year.');
    }
    if ($fromYear === $toYear) {
        throw new ValidationException(aip_fiscal_year_label($fromYear) . ' cannot be carried into itself. Choose the year the program should be carried into.');
    }
    if (!store_fiscal_year_exists($db, $fromYear)) {
        throw new ValidationException(aip_fiscal_year_label($fromYear) . ' does not exist in the ledger, so it holds no program to carry.');
    }
    if (!store_fiscal_year_exists($db, $toYear)) {
        throw new ValidationException(aip_fiscal_year_label($toYear) . ' does not exist yet. Open it first, then carry the program into it.');
    }
    // The freeze belongs to the year being written into, and the source may well be closed: a
    // finished year is the normal thing to carry from, and reading it is what a closed year is for.
    assert_fiscal_year_open($db, $toYear);

    $existing = $db->prepare('SELECT ledger_entry_data FROM ledger_entries WHERE fiscal_year = ?');
    $existing->execute([$toYear]);
    $targetRefCodes = [];
    foreach ($existing->fetchAll() as $row) {
        $data = json_decode((string)$row['ledger_entry_data'], true);
        if (is_array($data)) {
            $targetRefCodes[] = (string)($data['aipRefCode'] ?? '');
        }
    }
    $plan = carry_forward_plan(store_ledger_entries($db, $fromYear), $fromYear, $toYear, $targetRefCodes);

    $carriedRefs = [];
    if ($plan['carried'] !== []) {
        $db->beginTransaction();
        try {
            $insert = $db->prepare('INSERT INTO ledger_entries (ledger_entry_identifier, owner_user_identifier, office_code, fiscal_year, updated_by, ledger_entry_data, revision) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($plan['carried'] as $item) {
                $entry = $item['entry'];
                // The draft's author is the account that carried it, not the encoder of the year
                // it came from: this is a row someone just created, and the audit trail says so.
                $entry['createdBy'] = (string)$user['name'];
                $entry = stamp_entry($entry, $user);
                $insert->execute([
                    $entry['id'],
                    null,
                    $item['officeCode'],
                    $toYear,
                    $user['id'],
                    json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    1,
                ]);
                // One audit row per carried AIP, named by its reference code, so the origin of a
                // draft that appears in next year's register is answerable from the trail alone.
                add_audit(
                    $db,
                    $user,
                    'CARRY_FORWARD',
                    (string)($entry['aipRefCode'] ?? $entry['id']),
                    'Carried the ' . aip_fiscal_year_label($fromYear) . ' posted AIP forward into ' . aip_fiscal_year_label($toYear) . ' as a draft.'
                );
                record_ledger_event($db, 'created', $entry['id'], 1, $user['id'], (string)$user['name'], $entry);
                $carriedRefs[] = (string)($entry['aipRefCode'] ?? '');
            }
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    $labels = carry_forward_skip_reasons();
    $skippedRefs = [];
    foreach ($plan['skipped'] as $item) {
        $skippedRefs[] = [
            'refCode' => $item['refCode'],
            'reason' => $item['reason'],
            'label' => $labels[$item['reason']] ?? $item['reason'],
            'message' => $item['message'],
        ];
    }
    return [
        'fromYear' => $fromYear,
        'toYear' => $toYear,
        'carried' => count($plan['carried']),
        'skipped' => count($plan['skipped']),
        'carriedRefs' => $carriedRefs,
        'skippedRefs' => $skippedRefs,
    ];
}

/**
 * Removes the active year's AIPs and their linked test records as one audited operation.
 * The confirmed year is checked again server-side to prevent clearing a newly active year.
 */
function store_clear_active_aips(PDO $db, array $user, int $expectedYear): array
{
    aip_require($user, 'aip.delete', 'Only CPDC administrators can clear AIP ledger entries.');
    $year = store_active_fiscal_year($db);
    if ($expectedYear !== $year) {
        throw new ConflictException('The active fiscal year changed. Refresh the page and confirm the current year before clearing AIPs.');
    }
    assert_fiscal_year_open($db, $year);

    $db->beginTransaction();
    try {
        $count = $db->prepare('SELECT COUNT(*) FROM ledger_entries WHERE fiscal_year = ?');
        $count->execute([$year]);
        $aipCount = (int)$count->fetchColumn();

        $obligations = $db->prepare('DELETE r FROM obligation_requests r JOIN ledger_entries l ON l.ledger_entry_identifier = r.aip_entry_identifier WHERE l.fiscal_year = ?');
        $obligations->execute([$year]);
        $obligationCount = $obligations->rowCount();

        $budgets = $db->prepare(
            'DELETE b FROM executive_budget_entries b
             JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
             WHERE l.fiscal_year = ?'
        );
        $budgets->execute([$year]);
        $budgetCount = $budgets->rowCount();

        $annualBudgets = $db->prepare(
            'DELETE b FROM aip_annual_budgets b
             JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
             WHERE l.fiscal_year = ?'
        );
        $annualBudgets->execute([$year]);
        $annualBudgetCount = $annualBudgets->rowCount();

        $reviews = $db->prepare(
            'DELETE r FROM review_events r
             JOIN ledger_entries l ON l.ledger_entry_identifier = r.entry_identifier
             WHERE l.fiscal_year = ?'
        );
        $reviews->execute([$year]);
        $reviewCount = $reviews->rowCount();

        $events = $db->prepare(
            'DELETE e FROM ledger_events e
             JOIN ledger_entries l ON l.ledger_entry_identifier = e.entry_identifier
             WHERE l.fiscal_year = ?'
        );
        $events->execute([$year]);

        $entries = $db->prepare('DELETE FROM ledger_entries WHERE fiscal_year = ?');
        $entries->execute([$year]);
        $deletedAips = $entries->rowCount();
        if ($deletedAips !== $aipCount) {
            throw new RuntimeException('The active-year AIP count changed while clearing entries; the operation was rolled back.');
        }

        add_audit(
            $db,
            $user,
            'CLEAR_ACTIVE_AIPS',
            (string)$year,
            'Cleared ' . $deletedAips . ' AIP entr' . ($deletedAips === 1 ? 'y' : 'ies')
                . ', ' . $budgetCount . ' linked budget entr' . ($budgetCount === 1 ? 'y' : 'ies')
                . ', ' . $annualBudgetCount . ' legacy AIP budget record(s)'
                . ', ' . $obligationCount . ' obligation request(s), and '
                . $reviewCount . ' review event(s) from FY ' . $year . '.'
        );
        record_ledger_event($db, 'reset', null, 0, (int)$user['id'], (string)$user['name'], [
            'fiscalYear' => $year,
            'aips' => $deletedAips,
        ]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }

    return [
        'fiscalYear' => $year,
        'deletedAips' => $deletedAips,
        'deletedBudgets' => $budgetCount,
        'deletedAipAnnualBudgets' => $annualBudgetCount,
        'deletedObligationRequests' => $obligationCount,
        'deletedReviewEvents' => $reviewCount,
    ];
}

/**
 * Removes the active year's budget objects and their attached office-budget requests.
 * The confirmed year is checked again server-side to prevent clearing a newly active year.
 */
function store_clear_active_budgets(PDO $db, array $user, int $expectedYear): array
{
    aip_require($user, 'budget.delete.bulk', 'Only Budget administrators can clear the active-year budget.');
    $year = store_active_fiscal_year($db);
    if ($expectedYear !== $year) {
        throw new ConflictException('The active fiscal year changed. Refresh the page and confirm the current year before clearing the budget.');
    }
    assert_fiscal_year_open($db, $year);

    $db->beginTransaction();
    try {
        $budgetRows = $db->prepare('SELECT budget_entry_identifier FROM executive_budget_entries WHERE fiscal_year = ? FOR UPDATE');
        $budgetRows->execute([$year]);
        $lockedBudgets = $budgetRows->fetchAll();
        $budgetCount = count($lockedBudgets);
        $officeObjectRows = $db->prepare('SELECT office_expenditure_object_identifier FROM office_expenditure_objects WHERE fiscal_year = ? FOR UPDATE');
        $officeObjectRows->execute([$year]);
        $lockedOfficeObjects = $officeObjectRows->fetchAll();
        $officeObjectCount = count($lockedOfficeObjects);

        $officeRequests = $db->prepare(
            "DELETE FROM obligation_requests
             WHERE fiscal_year = ?
               AND (budget_basis = 'OFFICE_BUDGET' OR aip_entry_identifier IS NULL)"
        );
        $officeRequests->execute([$year]);
        $deletedOfficeBudgetRequests = $officeRequests->rowCount();

        $events = $db->prepare(
            "DELETE e FROM ledger_events e
             JOIN executive_budget_entries b ON b.budget_entry_identifier = e.entry_identifier
             WHERE b.fiscal_year = ? AND e.event_type = 'budget'"
        );
        $events->execute([$year]);
        $officeObjectEvents = $db->prepare(
            "DELETE e FROM ledger_events e
             JOIN office_expenditure_objects o
               ON e.entry_identifier = CONCAT('office-object-', o.office_expenditure_object_identifier)
             WHERE o.fiscal_year = ? AND e.event_type = 'budget'"
        );
        $officeObjectEvents->execute([$year]);

        $budgetAugmentations = $db->prepare('DELETE FROM budget_object_augmentations WHERE fiscal_year = ?');
        $budgetAugmentations->execute([$year]);
        $legacyAugmentations = $db->prepare('DELETE FROM executive_budget_augmentations WHERE fiscal_year = ?');
        $legacyAugmentations->execute([$year]);
        $deletedAugmentations = $budgetAugmentations->rowCount() + $legacyAugmentations->rowCount();

        $entries = $db->prepare('DELETE FROM executive_budget_entries WHERE fiscal_year = ?');
        $entries->execute([$year]);
        $deletedBudgets = $entries->rowCount();
        if ($deletedBudgets !== $budgetCount) {
            throw new RuntimeException('The active-year budget count changed while clearing entries; the operation was rolled back.');
        }
        $officeObjects = $db->prepare('DELETE FROM office_expenditure_objects WHERE fiscal_year = ?');
        $officeObjects->execute([$year]);
        $deletedOfficeObjects = $officeObjects->rowCount();
        if ($deletedOfficeObjects !== $officeObjectCount) {
            throw new RuntimeException('The active-year office budget count changed while clearing entries; the operation was rolled back.');
        }
        $annualBudgetEvents = $db->prepare(
            "DELETE e FROM ledger_events e
             JOIN aip_annual_budgets b ON b.aip_entry_identifier = e.entry_identifier
             WHERE b.fiscal_year = ? AND e.event_type = 'budget'"
        );
        $annualBudgetEvents->execute([$year]);
        $annualBudgets = $db->prepare('DELETE FROM aip_annual_budgets WHERE fiscal_year = ?');
        $annualBudgets->execute([$year]);
        $deletedAipAnnualBudgets = $annualBudgets->rowCount();

        add_audit(
            $db,
            $user,
            'CLEAR_ACTIVE_BUDGETS',
            (string)$year,
            'Cleared ' . $deletedBudgets . ' Executive Budget entr' . ($deletedBudgets === 1 ? 'y' : 'ies')
                . ', ' . $deletedOfficeObjects . ' office expenditure object(s), '
                . $deletedAugmentations . ' augmentation record(s), '
                . $deletedOfficeBudgetRequests . ' office-budget ObR request(s), and '
                . $deletedAipAnnualBudgets . ' legacy AIP budget record(s) from FY ' . $year . '.'
        );
        record_ledger_event($db, 'reset', null, 0, (int)$user['id'], (string)$user['name'], [
            'fiscalYear' => $year,
            'budgets' => $deletedBudgets,
            'officeObjects' => $deletedOfficeObjects,
            'augmentations' => $deletedAugmentations,
            'officeBudgetRequests' => $deletedOfficeBudgetRequests,
        ]);
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }

    return [
        'fiscalYear' => $year,
        'deletedBudgets' => $deletedBudgets,
        'deletedOfficeObjects' => $deletedOfficeObjects,
        'deletedAugmentations' => $deletedAugmentations,
        'deletedOfficeBudgetRequests' => $deletedOfficeBudgetRequests,
        'deletedApprovalRequests' => $deletedOfficeBudgetRequests,
        'deletedAipAnnualBudgets' => $deletedAipAnnualBudgets,
    ];
}

function store_delete_entry(PDO $db, array $user, string $id, ?int $baseRevision): array
{
    aip_require($user, 'aip.delete.entry', 'Your role cannot delete individual AIP entries.');
    $db->beginTransaction();
    try {
        $find = $db->prepare('SELECT ledger_entry_data, revision, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
        $find->execute([$id]);
        $row = $find->fetch();
        if (!$row) {
            throw new ValidationException('That ledger entry no longer exists.', 403);
        }
        $old = json_decode((string)$row['ledger_entry_data'], true);
        if (!is_array($old)) {
            throw new RuntimeException('The stored ledger entry could not be read.');
        }
        assert_fiscal_year_open($db, (int)$row['fiscal_year']);
        assert_revision_matches($baseRevision, (int)$row['revision'], with_revision(entry_payload($old), (int)$row['revision']));
        $linkedBudgetsQuery = $db->prepare(
            'SELECT budget_entry_identifier FROM executive_budget_entries WHERE aip_entry_identifier = ? FOR UPDATE'
        );
        $linkedBudgetsQuery->execute([$id]);
        $linkedBudgets = $linkedBudgetsQuery->fetchAll();
        $budgetCount = count($linkedBudgets);
        $linkedAugmentations = $db->prepare(
            'SELECT COUNT(*)
             FROM executive_budget_augmentations a
             INNER JOIN executive_budget_entries b
                ON b.budget_entry_identifier = a.lender_budget_entry_identifier
                OR b.budget_entry_identifier = a.borrower_budget_entry_identifier
             WHERE b.aip_entry_identifier = ?'
        );
        $linkedAugmentations->execute([$id]);
        if ((int)$linkedAugmentations->fetchColumn() > 0) {
            throw new ConflictException('This AIP has Executive Budget objects with budget augmenting records. Resolve those transfers before deleting the AIP.');
        }
        $annualBudgetQuery = $db->prepare('SELECT aip_entry_identifier FROM aip_annual_budgets WHERE aip_entry_identifier = ? FOR UPDATE');
        $annualBudgetQuery->execute([$id]);
        $annualBudget = $annualBudgetQuery->fetch();

        $obligations = $db->prepare('DELETE FROM obligation_requests WHERE aip_entry_identifier = ?');
        $obligations->execute([$id]);
        $obligationCount = $obligations->rowCount();

        store_review_history_delete($db, $id);
        $aipEvents = $db->prepare('DELETE FROM ledger_events WHERE entry_identifier = ?');
        $aipEvents->execute([$id]);
        $budgetEvents = $db->prepare(
            "DELETE e FROM ledger_events e
             WHERE e.event_type = 'budget' AND e.entry_identifier IN (
                 SELECT b.budget_entry_identifier
                 FROM executive_budget_entries b
                 WHERE b.aip_entry_identifier = ?
             )"
        );
        $budgetEvents->execute([$id]);

        $budgets = $db->prepare('DELETE FROM executive_budget_entries WHERE aip_entry_identifier = ?');
        $budgets->execute([$id]);
        if ($budgets->rowCount() !== $budgetCount) {
            throw new RuntimeException('The linked Executive Budget entries changed during AIP deletion; the operation was rolled back.');
        }
        if ($annualBudget) {
            $deleteAnnualBudget = $db->prepare('DELETE FROM aip_annual_budgets WHERE aip_entry_identifier = ?');
            $deleteAnnualBudget->execute([$id]);
        }
        $delete = $db->prepare('DELETE FROM ledger_entries WHERE ledger_entry_identifier = ?');
        $delete->execute([$id]);
        if ($delete->rowCount() !== 1) {
            throw new ConflictException('The AIP changed while it was being deleted. Reload and try again.');
        }
        add_audit(
            $db,
            $user,
            'DELETE_ENTRY',
            (string)($old['aipRefCode'] ?? $id),
            'Deleted AIP "' . (string)($old['ppaDescription'] ?? '') . '" for ' . (string)($old['officeDepartment'] ?? 'unspecified office') . ' (' . (string)($old['status'] ?? 'unknown status') . ', FY ' . (int)$row['fiscal_year'] . '); removed ' . $budgetCount . ' linked Executive Budget entr' . ($budgetCount === 1 ? 'y' : 'ies') . ' and ' . $obligationCount . ' ObR request(s).'
        );
        record_ledger_event($db, 'deleted', $id, (int)$row['revision'], $user['id'], $user['name'], null);
        $db->commit();
        return [
            'deletedBudgetEntries' => $budgetCount,
            'deletedObligationRequests' => $obligationCount,
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

// ---------------------------------------------------------------------------------------------
// Executive budget
// ---------------------------------------------------------------------------------------------

function store_budget_object_augmentations(PDO $db, int $fiscalYear): array
{
    $statement = $db->prepare(
        'SELECT a.augmentation_identifier AS id, a.fiscal_year AS fiscalYear,
                a.lender_type AS lenderType,
                COALESCE(a.lender_budget_entry_identifier, CAST(a.lender_office_expenditure_object_identifier AS CHAR)) AS lenderId,
                COALESCE(lender_budget.implementing_office, lender_office.office_name) AS lenderOffice,
                COALESCE(lender_budget.budget_description, lender_object.account_expense) AS lenderDescription,
                COALESCE(lender_budget.account_code, lender_object.account_code) AS lenderAccountCode,
                a.borrower_type AS borrowerType,
                COALESCE(a.borrower_budget_entry_identifier, CAST(a.borrower_office_expenditure_object_identifier AS CHAR)) AS borrowerId,
                COALESCE(borrower_budget.implementing_office, borrower_office.office_name) AS borrowerOffice,
                COALESCE(borrower_budget.budget_description, borrower_object.account_expense) AS borrowerDescription,
                COALESCE(borrower_budget.account_code, borrower_object.account_code) AS borrowerAccountCode,
                a.expenditure_category AS category, a.amount, a.remarks, a.status,
                a.created_at AS createdAt, creator.display_name AS createdBy,
                a.decided_at AS decidedAt, decider.display_name AS decidedBy
         FROM budget_object_augmentations a
         LEFT JOIN executive_budget_entries lender_budget
            ON a.lender_type = \'EXECUTIVE\'
            AND lender_budget.budget_entry_identifier = a.lender_budget_entry_identifier
         LEFT JOIN office_expenditure_objects lender_object
            ON a.lender_type = \'OFFICE\'
            AND lender_object.office_expenditure_object_identifier = a.lender_office_expenditure_object_identifier
         LEFT JOIN offices lender_office ON lender_office.office_code = lender_object.office_code
         LEFT JOIN executive_budget_entries borrower_budget
            ON a.borrower_type = \'EXECUTIVE\'
            AND borrower_budget.budget_entry_identifier = a.borrower_budget_entry_identifier
         LEFT JOIN office_expenditure_objects borrower_object
            ON a.borrower_type = \'OFFICE\'
            AND borrower_object.office_expenditure_object_identifier = a.borrower_office_expenditure_object_identifier
         LEFT JOIN offices borrower_office ON borrower_office.office_code = borrower_object.office_code
         LEFT JOIN users creator ON creator.user_identifier = a.created_by
         LEFT JOIN users decider ON decider.user_identifier = a.decided_by
         WHERE a.fiscal_year = ?
           AND a.expenditure_category IN (\'mooeAmount\', \'feAmount\', \'coAmount\')
         ORDER BY a.created_at, a.augmentation_identifier'
    );
    $statement->execute([$fiscalYear]);
    $augmentations = $statement->fetchAll();
    foreach ($augmentations as &$augmentation) {
        $augmentation['id'] = 'object:' . (string)$augmentation['id'];
        $augmentation['fiscalYear'] = (int)$augmentation['fiscalYear'];
        $augmentation['lenderId'] = (string)$augmentation['lenderId'];
        $augmentation['borrowerId'] = (string)$augmentation['borrowerId'];
        $augmentation['amount'] = (float)$augmentation['amount'];
    }
    unset($augmentation);
    return $augmentations;
}

function store_budgets(
    PDO $db,
    ?int $fiscalYear = null,
    ?string $officeScope = null,
    bool $includeAugmentations = true
): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $statement = $db->prepare('SELECT budget_entry_identifier AS id, aip_entry_identifier AS aipEntryId, recap_aip_entry_identifier AS recapAipEntryId, fiscal_year AS fiscalYear, implementing_office AS office, budget_description AS description, account_code AS accountCode, aip_ref_office AS aipRefOffice, funding_source AS fundingSource, personal_services AS psAmount, maintenance_operating AS mooeAmount, financial_expenses AS feAmount, capital_outlay AS coAmount, special_purpose_amount AS specialPurposeAmount, remarks, expenditure_indexes AS expenditureIndexesJson, adopted_at AS adoptedAt, adopted_by AS adoptedBy, revision, updated_at AS updatedAt FROM executive_budget_entries WHERE fiscal_year = ? ORDER BY implementing_office, funding_source, budget_description, budget_entry_identifier');
    $statement->execute([$year]);
    $rows = $statement->fetchAll();
    $aipRows = $db->query('SELECT ledger_entry_identifier, ledger_entry_data FROM ledger_entries')->fetchAll();
    $aipReferences = [];
    foreach ($aipRows as $aipRow) {
        $aipData = json_decode($aipRow['ledger_entry_data'], true);
        if (is_array($aipData)) {
            $aipReferences[$aipRow['ledger_entry_identifier']] = (string)($aipData['aipRefCode'] ?? '');
        }
    }
    foreach ($rows as &$row) {
        $row['officeCode'] = office_code_for_department(trim((string)$row['office'])) ?? '';
        $row['aipRefCode'] = $row['aipEntryId'] !== null ? ($aipReferences[$row['aipEntryId']] ?? '') : '';
        $row['recapAipRefCode'] = $row['recapAipEntryId'] !== null ? ($aipReferences[$row['recapAipEntryId']] ?? '') : '';
        $rawIndexes = $row['expenditureIndexesJson'];
        $decodedIndexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
        if (!is_array($decodedIndexes)) {
            throw new RuntimeException('An Executive Budget object has invalid saved Index of Expenditure data.');
        }
        $row['expenditureIndexes'] = $decodedIndexes;
        $row['isAdopted'] = $row['adoptedAt'] !== null;
        unset($row['expenditureIndexesJson']);
    }
    unset($row);
    $augmentationsByEntry = [];
    if ($includeAugmentations) {
        $augmentationStatement = $db->prepare(
        'SELECT a.augmentation_identifier AS id, a.fiscal_year AS fiscalYear,
                a.lender_budget_entry_identifier AS lenderId,
                a.borrower_budget_entry_identifier AS borrowerId,
                a.expenditure_category AS category, a.amount, a.remarks, a.status,
                a.created_at AS createdAt, u.display_name AS createdBy,
                a.decided_at AS decidedAt, decision_user.display_name AS decidedBy,
                lender.implementing_office AS lenderOffice,
                lender.budget_description AS lenderDescription,
                lender.account_code AS lenderAccountCode,
                borrower.implementing_office AS borrowerOffice,
                borrower.budget_description AS borrowerDescription,
                borrower.account_code AS borrowerAccountCode
         FROM executive_budget_augmentations a
         INNER JOIN executive_budget_entries lender
            ON lender.budget_entry_identifier = a.lender_budget_entry_identifier
         INNER JOIN executive_budget_entries borrower
            ON borrower.budget_entry_identifier = a.borrower_budget_entry_identifier
         LEFT JOIN users u ON u.user_identifier = a.created_by
         LEFT JOIN users decision_user ON decision_user.user_identifier = a.decided_by
         WHERE a.fiscal_year = ?
           AND a.expenditure_category IN (\'mooeAmount\', \'feAmount\', \'coAmount\')
         ORDER BY a.created_at, a.augmentation_identifier'
        );
        $augmentationStatement->execute([$year]);
        foreach ($augmentationStatement->fetchAll() as $augmentation) {
            $augmentation['id'] = (string)$augmentation['id'];
            $augmentation['fiscalYear'] = (int)$augmentation['fiscalYear'];
            $augmentation['amount'] = (float)$augmentation['amount'];
            $augmentation['lenderType'] = 'EXECUTIVE';
            $augmentation['borrowerType'] = 'EXECUTIVE';
            $augmentationsByEntry[(string)$augmentation['lenderId']][] = $augmentation;
            $augmentationsByEntry[(string)$augmentation['borrowerId']][] = $augmentation;
        }
        foreach (store_budget_object_augmentations($db, $year) as $augmentation) {
            if ($augmentation['lenderType'] === 'EXECUTIVE') {
                $augmentationsByEntry[(string)$augmentation['lenderId']][] = $augmentation;
            }
            if ($augmentation['borrowerType'] === 'EXECUTIVE') {
                $augmentationsByEntry[(string)$augmentation['borrowerId']][] = $augmentation;
            }
        }
    }
    foreach ($rows as &$row) {
        $row['budgetAugmentations'] = $augmentationsByEntry[(string)$row['id']] ?? [];
    }
    unset($row);
    if ($officeScope !== null) {
        $rows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => $row['officeCode'] === $officeScope
        ));
    }
    return $rows;
}

function store_budget_augmentation_net(PDO $db, string $budgetEntryId, string $category, int $fiscalYear): float
{
    $statement = $db->prepare(
        'SELECT
            COALESCE(SUM(CASE WHEN borrower_budget_entry_identifier = ? THEN amount ELSE 0 END), 0) AS borrowed,
            COALESCE(SUM(CASE WHEN lender_budget_entry_identifier = ? THEN amount ELSE 0 END), 0) AS lent
         FROM executive_budget_augmentations
         WHERE fiscal_year = ? AND expenditure_category = ?
           AND status = \'APPROVED\'
           AND (borrower_budget_entry_identifier = ? OR lender_budget_entry_identifier = ?)'
    );
    $statement->execute([$budgetEntryId, $budgetEntryId, $fiscalYear, $category, $budgetEntryId, $budgetEntryId]);
    $totals = $statement->fetch();
    $generic = $db->prepare(
        'SELECT
            COALESCE(SUM(CASE WHEN borrower_type = \'EXECUTIVE\'
                AND borrower_budget_entry_identifier = ? THEN amount ELSE 0 END), 0) AS borrowed,
            COALESCE(SUM(CASE WHEN lender_type = \'EXECUTIVE\'
                AND lender_budget_entry_identifier = ? THEN amount ELSE 0 END), 0) AS lent
         FROM budget_object_augmentations
         WHERE fiscal_year = ? AND expenditure_category = ? AND status = \'APPROVED\'
           AND ((borrower_type = \'EXECUTIVE\' AND borrower_budget_entry_identifier = ?)
             OR (lender_type = \'EXECUTIVE\' AND lender_budget_entry_identifier = ?))'
    );
    $generic->execute([$budgetEntryId, $budgetEntryId, $fiscalYear, $category, $budgetEntryId, $budgetEntryId]);
    $genericTotals = $generic->fetch();
    return (float)($totals['borrowed'] ?? 0) - (float)($totals['lent'] ?? 0)
        + (float)($genericTotals['borrowed'] ?? 0) - (float)($genericTotals['lent'] ?? 0);
}

function store_office_object_augmentation_net(PDO $db, string $officeObjectId, string $category, int $fiscalYear): float
{
    $statement = $db->prepare(
        'SELECT
            COALESCE(SUM(CASE WHEN borrower_type = \'OFFICE\'
                AND borrower_office_expenditure_object_identifier = ? THEN amount ELSE 0 END), 0) AS borrowed,
            COALESCE(SUM(CASE WHEN lender_type = \'OFFICE\'
                AND lender_office_expenditure_object_identifier = ? THEN amount ELSE 0 END), 0) AS lent
         FROM budget_object_augmentations
         WHERE fiscal_year = ? AND expenditure_category = ? AND status = \'APPROVED\'
           AND ((borrower_type = \'OFFICE\' AND borrower_office_expenditure_object_identifier = ?)
             OR (lender_type = \'OFFICE\' AND lender_office_expenditure_object_identifier = ?))'
    );
    $statement->execute([$officeObjectId, $officeObjectId, $fiscalYear, $category, $officeObjectId, $officeObjectId]);
    $totals = $statement->fetch();
    return (float)($totals['borrowed'] ?? 0) - (float)($totals['lent'] ?? 0);
}

function store_lock_budget_augmentation_object(PDO $db, string $type, string $id): array
{
    if ($type === 'EXECUTIVE') {
        $statement = $db->prepare(
            'SELECT budget_entry_identifier AS id, fiscal_year AS fiscalYear,
                    implementing_office AS office, budget_description AS description,
                    account_code AS accountCode, funding_source AS fundingSource,
                    personal_services AS psAmount, maintenance_operating AS mooeAmount,
                    financial_expenses AS feAmount, capital_outlay AS coAmount,
                    special_purpose_amount AS specialPurposeAmount,
                    expenditure_indexes AS expenditureIndexesJson,
                    adopted_at AS adoptedAt, revision
             FROM executive_budget_entries
             WHERE budget_entry_identifier = ?
             FOR UPDATE'
        );
        $statement->execute([$id]);
        $object = $statement->fetch();
        if (!$object) {
            throw new ValidationException('A linked Executive Budget object no longer exists. Reload the budget list.', 404);
        }
        $indexes = $object['expenditureIndexesJson'] === null || $object['expenditureIndexesJson'] === ''
            ? []
            : json_decode((string)$object['expenditureIndexesJson'], true);
        if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)) {
            throw new RuntimeException('An Executive Budget object has invalid saved index data.');
        }
        $object['objectType'] = 'EXECUTIVE';
        $object['id'] = (string)$object['id'];
        $object['fiscalYear'] = (int)$object['fiscalYear'];
        $object['revision'] = (int)$object['revision'];
        $object['officeCode'] = office_code_for_department(trim((string)$object['office'])) ?? '';
        $object['expenditureIndexes'] = $indexes;
        unset($object['expenditureIndexesJson']);
        return $object;
    }

    if ($type !== 'OFFICE' || !preg_match('/^[1-9][0-9]{0,19}$/', $id)) {
        throw new ValidationException('Choose a valid budget object for augmentation.');
    }
    $statement = $db->prepare(
        'SELECT o.office_expenditure_object_identifier AS id, o.fiscal_year AS fiscalYear,
                o.office_code AS officeCode, d.office_name AS office,
                o.expense_line AS officeCategory, o.funding_source AS fundingSource,
                o.account_code AS accountCode, o.account_expense AS description,
                o.annual_budget AS annualBudget, o.expenditure_indexes AS expenditureIndexesJson,
                o.adopted_at AS adoptedAt, o.revision
         FROM office_expenditure_objects o
         INNER JOIN offices d ON d.office_code = o.office_code
         WHERE o.office_expenditure_object_identifier = ?
         FOR UPDATE'
    );
    $statement->execute([$id]);
    $object = $statement->fetch();
    if (!$object) {
        throw new ValidationException('A linked office Object of Expenditure no longer exists. Reload the budget list.', 404);
    }
    $indexes = $object['expenditureIndexesJson'] === null || $object['expenditureIndexesJson'] === ''
        ? []
        : json_decode((string)$object['expenditureIndexesJson'], true);
    if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)) {
        throw new RuntimeException('An office Object of Expenditure has invalid saved index data.');
    }
    $typeDetails = office_expenditure_object_type_details((string)$object['officeCategory']);
    $category = (string)($typeDetails['indexCategory'] ?? '');
    if ($category === '') {
        throw new RuntimeException('An office Object of Expenditure has an invalid expenditure type.');
    }
    foreach (['psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'specialPurposeAmount'] as $amountField) {
        $object[$amountField] = 0.0;
    }
    $object[$category] = (float)$object['annualBudget'];
    $object['objectType'] = 'OFFICE';
    $object['id'] = (string)$object['id'];
    $object['fiscalYear'] = (int)$object['fiscalYear'];
    $object['revision'] = (int)$object['revision'];
    $object['expenditureIndexes'] = $indexes;
    unset($object['expenditureIndexesJson']);
    return $object;
}

function store_budget_augmentation_object_balance(PDO $db, array $object, string $category): array
{
    if (($object['objectType'] ?? '') === 'OFFICE') {
        $typeDetails = office_expenditure_object_type_details((string)$object['officeCategory']);
        if (($typeDetails['indexCategory'] ?? '') !== $category) {
            throw new ValidationException('The office object does not have an allocation in the selected expenditure type.');
        }
    }
    return store_budget_augmentation_balance($db, $object, $category);
}

function store_budget_augmentation_nets(PDO $db, int $fiscalYear): array
{
    $statement = $db->prepare(
        'SELECT lender_budget_entry_identifier AS lenderId,
                borrower_budget_entry_identifier AS borrowerId,
                expenditure_category AS category, amount
         FROM executive_budget_augmentations
         WHERE fiscal_year = ? AND status = \'APPROVED\'
           AND expenditure_category IN (\'mooeAmount\', \'feAmount\', \'coAmount\')'
    );
    $statement->execute([$fiscalYear]);
    $nets = [];
    foreach ($statement->fetchAll() as $row) {
        $amount = (float)$row['amount'];
        $category = (string)$row['category'];
        $lenderId = (string)$row['lenderId'];
        $borrowerId = (string)$row['borrowerId'];
        $nets[$lenderId][$category] = ($nets[$lenderId][$category] ?? 0.0) - $amount;
        $nets[$borrowerId][$category] = ($nets[$borrowerId][$category] ?? 0.0) + $amount;
    }
    $generic = $db->prepare(
        'SELECT lender_budget_entry_identifier AS lenderId,
                borrower_budget_entry_identifier AS borrowerId,
                lender_type AS lenderType, borrower_type AS borrowerType,
                expenditure_category AS category, amount
         FROM budget_object_augmentations
         WHERE fiscal_year = ? AND status = \'APPROVED\'
           AND expenditure_category IN (\'mooeAmount\', \'feAmount\', \'coAmount\')
           AND (lender_type = \'EXECUTIVE\' OR borrower_type = \'EXECUTIVE\')'
    );
    $generic->execute([$fiscalYear]);
    foreach ($generic->fetchAll() as $row) {
        $amount = (float)$row['amount'];
        $category = (string)$row['category'];
        if ($row['lenderType'] === 'EXECUTIVE') {
            $lenderId = (string)$row['lenderId'];
            $nets[$lenderId][$category] = ($nets[$lenderId][$category] ?? 0.0) - $amount;
        }
        if ($row['borrowerType'] === 'EXECUTIVE') {
            $borrowerId = (string)$row['borrowerId'];
            $nets[$borrowerId][$category] = ($nets[$borrowerId][$category] ?? 0.0) + $amount;
        }
    }
    return $nets;
}

function store_budget_augmentation_balance(PDO $db, array $entry, string $category): array
{
    $categoryLines = [
        'mooeAmount' => 'MOOE',
        'feAmount' => 'FE',
        'coAmount' => 'CO',
    ];
    if (!isset($categoryLines[$category])) {
        throw new ValidationException('Choose a valid expenditure type.');
    }
    $fiscalYear = (int)($entry['fiscalYear'] ?? 0);
    $entryId = (string)($entry['id'] ?? '');
    $officeCode = trim((string)($entry['officeCode'] ?? ''))
        ?: office_code_for_department(trim((string)($entry['office'] ?? '')));
    $accountCode = trim((string)($entry['accountCode'] ?? ''));
    $description = trim((string)($entry['description'] ?? ''));
    if ($fiscalYear <= 0 || $entryId === '' || $officeCode === null || $accountCode === '' || $description === '') {
        throw new ValidationException('This Object of Expenditure needs a fiscal year, office, account code, and description before budget augmenting.');
    }

    $rawIndexes = $entry['expenditureIndexes'] ?? [];
    if (!is_array($rawIndexes)) {
        throw new RuntimeException('The saved Index of Expenditure data is invalid.');
    }
    $indexedRecords = [];
    foreach ($rawIndexes as $index) {
        if (($index['category'] ?? '') !== $category) {
            continue;
        }
        foreach (($index['transactions'] ?? []) as $transaction) {
            $indexedRecords[] = [
                'date' => (string)($transaction['date'] ?? ''),
                'obreNumber' => (string)($transaction['obreNumber'] ?? ''),
                'description' => (string)($transaction['description'] ?? ''),
                'amount' => max(0.0, (float)($transaction['amount'] ?? 0)),
            ];
        }
    }
    $recordKey = static function (string $date, string $obreNumber, float $amount, string $details): string {
        $identity = trim($obreNumber) !== '' ? strtolower(trim($obreNumber)) : strtolower(trim($details));
        return $date . '|' . $identity . '|' . number_format($amount, 2, '.', '');
    };
    $seen = [];
    $obligated = 0.0;
    foreach ($indexedRecords as $record) {
        $key = $recordKey($record['date'], $record['obreNumber'], $record['amount'], $record['description']);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $obligated += $record['amount'];
    }

    $requests = $db->prepare(
        "SELECT request_date, obr_number, particulars, amount, status
         FROM obligation_requests
         WHERE fiscal_year = ? AND office_code = ? AND expense_line = ?
           AND account_code = ? AND account_expense = ?
           AND status IN ('PENDING','APPROVED','DISBURSED')"
    );
    $requests->execute([$fiscalYear, $officeCode, $categoryLines[$category], $accountCode, $description]);
    $reserved = 0.0;
    foreach ($requests->fetchAll() as $request) {
        $amount = max(0.0, (float)$request['amount']);
        $key = $recordKey(
            (string)$request['request_date'],
            (string)$request['obr_number'],
            $amount,
            (string)$request['particulars']
        );
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $status = strtoupper((string)$request['status']);
        if ($status === 'PENDING') {
            $reserved += $amount;
        } elseif (in_array($status, ['APPROVED', 'DISBURSED'], true)) {
            $obligated += $amount;
        }
    }

    $annualBudget = max(0.0, (float)($entry[$category] ?? 0));
    $augmentation = ($entry['objectType'] ?? 'EXECUTIVE') === 'OFFICE'
        ? store_office_object_augmentation_net($db, $entryId, $category, $fiscalYear)
        : store_budget_augmentation_net($db, $entryId, $category, $fiscalYear);
    return [
        'annualBudget' => $annualBudget,
        'obligated' => $obligated,
        'reserved' => $reserved,
        'augmentation' => $augmentation,
        'available' => max(0.0, $annualBudget + $augmentation - $obligated - $reserved),
    ];
}

function store_budget_aip_annual_amount_values(array $values): array
{
    $fields = [
        'psAmount' => 'personal_services',
        'mooeAmount' => 'maintenance_operating',
        'feAmount' => 'financial_expenses',
        'coAmount' => 'capital_outlay',
        'developmentFund' => 'development_fund',
        'ldrrmf' => 'ldrrmf',
        'gad' => 'gad',
        'otherSpas' => 'other_spas',
    ];
    $amounts = [];
    foreach ($fields as $field => $column) {
        $value = $values[$field] ?? 0;
        if (!aip_amount_is_valid($value)
            || abs((float)$value - round((float)$value, 2)) > 0.000001) {
            throw new ValidationException('AIP Annual Budget amounts must be valid non-negative values with no more than two decimal places.');
        }
        $amounts[$column] = number_format((float)$value, 2, '.', '');
    }
    if (array_sum(array_map('floatval', $amounts)) <= 0) {
        throw new ValidationException('Enter at least one positive AIP Annual Budget amount.');
    }
    return $amounts;
}

function store_budget_aip_annual_write(
    PDO $db,
    array $user,
    array $aip,
    string $aipEntryId,
    int $fiscalYear,
    array $amounts,
    ?int $baseRevision = null,
    bool $checkRevision = false
): array {
    $lock = $db->prepare('SELECT revision, adopted_at FROM aip_annual_budgets WHERE aip_entry_identifier = ? AND fiscal_year = ? FOR UPDATE');
    $lock->execute([$aipEntryId, $fiscalYear]);
    $existing = $lock->fetch();
    if ($existing && $existing['adopted_at'] !== null) {
        throw new ConflictException('This AIP Annual Budget has been adopted and is locked.');
    }
    if ($checkRevision && $existing && ($baseRevision === null || (int)$existing['revision'] !== $baseRevision)) {
        throw new ConflictException('This AIP Annual Budget changed before it was saved. Reload and try again.');
    }
    if ($checkRevision && !$existing && $baseRevision !== null) {
        throw new ConflictException('This AIP Annual Budget was not found. Reload and try again.');
    }
    $revision = $existing ? (int)$existing['revision'] + 1 : 1;
    $save = $db->prepare(
        'INSERT INTO aip_annual_budgets
            (aip_entry_identifier, fiscal_year, personal_services, maintenance_operating,
             financial_expenses, capital_outlay, development_fund, ldrrmf, gad, other_spas,
             revision, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE personal_services = VALUES(personal_services),
             maintenance_operating = VALUES(maintenance_operating),
             financial_expenses = VALUES(financial_expenses),
             capital_outlay = VALUES(capital_outlay),
             development_fund = VALUES(development_fund), ldrrmf = VALUES(ldrrmf),
             gad = VALUES(gad), other_spas = VALUES(other_spas),
             revision = VALUES(revision), updated_by = VALUES(updated_by)'
    );
    $save->execute([
        $aipEntryId, $fiscalYear, $amounts['personal_services'], $amounts['maintenance_operating'],
        $amounts['financial_expenses'], $amounts['capital_outlay'], $amounts['development_fund'],
        $amounts['ldrrmf'], $amounts['gad'], $amounts['other_spas'], $revision,
        $existing ? null : (int)$user['id'], (int)$user['id'],
    ]);

    $reference = (string)($aip['aipRefCode'] ?? $aipEntryId);
    $amountSummary = implode(', ', [
        'PS ' . $amounts['personal_services'],
        'MOOE ' . $amounts['maintenance_operating'],
        'FE ' . $amounts['financial_expenses'],
        'CO ' . $amounts['capital_outlay'],
        'Development Fund ' . $amounts['development_fund'],
        'LDRRMF ' . $amounts['ldrrmf'],
        'GAD ' . $amounts['gad'],
        'Other SPAs ' . $amounts['other_spas'],
    ]);
    add_audit(
        $db,
        $user,
        $existing ? 'UPDATE_AIP_ANNUAL_BUDGET' : 'CREATE_AIP_ANNUAL_BUDGET',
        $reference,
        'Saved the Budget Office annual budget for AIP ' . $reference
            . ' (FY ' . $fiscalYear . '): ' . $amountSummary . '.'
    );
    record_ledger_event($db, 'budget', $aipEntryId, $revision, (int)$user['id'], (string)$user['name'], [
        'aipEntryId' => $aipEntryId,
        'fiscalYear' => $fiscalYear,
        'aipAnnualBudget' => [
            'psAmount' => $amounts['personal_services'],
            'mooeAmount' => $amounts['maintenance_operating'],
            'feAmount' => $amounts['financial_expenses'],
            'coAmount' => $amounts['capital_outlay'],
            'developmentFund' => $amounts['development_fund'],
            'ldrrmf' => $amounts['ldrrmf'],
            'gad' => $amounts['gad'],
            'otherSpas' => $amounts['other_spas'],
        ],
        'revision' => $revision,
    ]);
    return ['revision' => $revision, 'created' => !$existing];
}

function store_budget_aip_annual_budgets(PDO $db, int $fiscalYear, ?string $officeScope = null): array
{
    $sql = 'SELECT b.aip_entry_identifier AS aipEntryId, b.fiscal_year AS fiscalYear,
                   b.personal_services AS psAmount, b.maintenance_operating AS mooeAmount,
                   b.financial_expenses AS feAmount, b.capital_outlay AS coAmount,
                   b.development_fund AS developmentFund, b.ldrrmf AS ldrrmf,
                   b.gad AS gad, b.other_spas AS otherSpas,
                   b.revision, b.adopted_at AS adoptedAt, b.adopted_by AS adoptedBy,
                   l.office_code AS officeCode
            FROM aip_annual_budgets b
            INNER JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
            WHERE b.fiscal_year = ?';
    $params = [$fiscalYear];
    if ($officeScope !== null) {
        $sql .= ' AND l.office_code = ?';
        $params[] = $officeScope;
    }
    $sql .= ' ORDER BY b.aip_entry_identifier';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $budgets = $statement->fetchAll();
    foreach ($budgets as &$budget) {
        $budget['fiscalYear'] = (int)$budget['fiscalYear'];
        $budget['revision'] = (int)$budget['revision'];
        foreach (['psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'developmentFund', 'ldrrmf', 'gad', 'otherSpas'] as $field) {
            $budget[$field] = (float)$budget[$field];
        }
        $budget['totalAmount'] = array_sum(array_intersect_key($budget, array_flip([
            'psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'developmentFund', 'ldrrmf', 'gad', 'otherSpas',
        ])));
        $budget['isAdopted'] = $budget['adoptedAt'] !== null;
        unset($budget['adoptedBy']);
    }
    unset($budget);
    return $budgets;
}

function store_budget_aip_annual_save(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.write', 'Your role cannot set AIP Annual Budget amounts.');
    $aipEntryId = trim((string)($payload['aipEntryId'] ?? ''));
    $baseRevision = isset($payload['baseRevision']) ? (int)$payload['baseRevision'] : null;
    if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $aipEntryId)) {
        throw new ValidationException('Choose a valid AIP for its Annual Budget.');
    }
    $amounts = store_budget_aip_annual_amount_values($payload);

    $db->beginTransaction();
    try {
        $aipQuery = $db->prepare('SELECT ledger_entry_data, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
        $aipQuery->execute([$aipEntryId]);
        $aipRow = $aipQuery->fetch();
        $aip = $aipRow ? json_decode((string)$aipRow['ledger_entry_data'], true) : null;
        if (!is_array($aip) || strtoupper((string)($aip['status'] ?? '')) !== 'POSTED') {
            throw new ValidationException('AIP Annual Budgets can be set only for an approved AIP.');
        }
        $fiscalYear = (int)$aipRow['fiscal_year'];
        assert_fiscal_year_open($db, $fiscalYear);
        $officeScope = aip_assigned_office_scope($user);
        if ($officeScope !== null && (string)$aipRow['office_code'] !== $officeScope) {
            throw new ValidationException('You cannot set the Annual Budget for another office.', 403);
        }

        $savedBudget = store_budget_aip_annual_write(
            $db,
            $user,
            $aip,
            $aipEntryId,
            $fiscalYear,
            $amounts,
            $baseRevision,
            true
        );
        $db->commit();
        return ['aipEntryId' => $aipEntryId, 'fiscalYear' => $fiscalYear, ...$savedBudget];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_aip_annual_adopt(PDO $db, array $user, string $aipEntryId, ?int $baseRevision): array
{
    aip_require($user, 'budget.adopt', 'Your role cannot approve AIP Annual Budget amounts.');
    if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $aipEntryId)) {
        throw new ValidationException('Choose a valid AIP Annual Budget.');
    }
    $db->beginTransaction();
    try {
        $find = $db->prepare(
            'SELECT b.fiscal_year, b.revision, b.adopted_at, l.ledger_entry_data
             FROM aip_annual_budgets b
             INNER JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
             WHERE b.aip_entry_identifier = ?
             FOR UPDATE'
        );
        $find->execute([$aipEntryId]);
        $budget = $find->fetch();
        if (!$budget) {
            throw new ValidationException('Save the AIP Annual Budget before adopting it.', 404);
        }
        assert_fiscal_year_open($db, (int)$budget['fiscal_year']);
        if ($budget['adopted_at'] !== null) {
            throw new ConflictException('This AIP Annual Budget is already adopted.');
        }
        if ($baseRevision === null || $baseRevision !== (int)$budget['revision']) {
            throw new ConflictException('This AIP Annual Budget changed before approval. Reload and try again.');
        }
        $aip = json_decode((string)$budget['ledger_entry_data'], true);
        if (!is_array($aip) || strtoupper((string)($aip['status'] ?? '')) !== 'POSTED') {
            throw new ConflictException('The linked AIP is no longer approved.');
        }
        $revision = (int)$budget['revision'] + 1;
        $adopt = $db->prepare(
            'UPDATE aip_annual_budgets
             SET adopted_at = CURRENT_TIMESTAMP, adopted_by = ?, revision = ?, updated_by = ?
             WHERE aip_entry_identifier = ? AND revision = ? AND adopted_at IS NULL'
        );
        $adopt->execute([(int)$user['id'], $revision, (int)$user['id'], $aipEntryId, (int)$budget['revision']]);
        if ($adopt->rowCount() !== 1) {
            throw new ConflictException('The AIP Annual Budget changed while it was being approved.');
        }
        add_audit(
            $db,
            $user,
            'ADOPT_AIP_ANNUAL_BUDGET',
            (string)($aip['aipRefCode'] ?? $aipEntryId),
            'Approved and locked the separate Budget-assigned Annual Budget for AIP '
                . (string)($aip['aipRefCode'] ?? $aipEntryId) . ' (FY ' . (int)$budget['fiscal_year'] . ').'
        );
        record_ledger_event($db, 'budget', $aipEntryId, $revision, (int)$user['id'], (string)$user['name'], [
            'aipEntryId' => $aipEntryId,
            'fiscalYear' => (int)$budget['fiscal_year'],
            'aipAnnualBudgetAdopted' => true,
            'revision' => $revision,
        ]);
        $db->commit();
        return ['aipEntryId' => $aipEntryId, 'revision' => $revision];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_obligation_totals(PDO $db, int $fiscalYear, ?string $officeScope = null, ?array $budgetRows = null): array
{
    $budgetRows ??= store_budgets($db, $fiscalYear, $officeScope);
    $budgetsByOffice = [];
    foreach ($budgetRows as $budget) {
        $budgetsByOffice[(string)$budget['officeCode']][] = $budget;
    }

    $sql = "SELECT r.office_code AS officeCode, r.expense_line AS expenseLine,
                   r.account_code AS accountCode, r.account_expense AS accountExpense,
                   r.amount, r.status, l.ledger_entry_data AS aipData
            FROM obligation_requests r
            LEFT JOIN ledger_entries l ON l.ledger_entry_identifier = r.aip_entry_identifier
            WHERE r.fiscal_year = ? AND r.status IN ('PENDING','APPROVED','DISBURSED')";
    $params = [$fiscalYear];
    if ($officeScope !== null) {
        $sql .= ' AND r.office_code = ?';
        $params[] = $officeScope;
    }
    $statement = $db->prepare($sql);
    $statement->execute($params);

    $totals = [];
    foreach ($statement->fetchAll() as $request) {
        $officeCode = (string)$request['officeCode'];
        $expenseLine = strtoupper((string)$request['expenseLine']);
        $status = strtoupper((string)$request['status']);
        $aip = is_string($request['aipData']) ? json_decode($request['aipData'], true) : null;
        $fundingSource = is_array($aip) ? trim((string)($aip['fundingSource'] ?? '')) : '';
        $fundingSource = preg_replace('/^(?:AIP:\s*)+/i', '', $fundingSource) ?? $fundingSource;

        if ($fundingSource === '') {
            $field = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][$expenseLine] ?? '';
            $matches = [];
            foreach ($budgetsByOffice[$officeCode] ?? [] as $budget) {
                if ($field === '' || (float)($budget[$field] ?? 0) <= 0) {
                    continue;
                }
                $accountCode = trim((string)($request['accountCode'] ?? ''));
                $accountExpense = trim((string)($request['accountExpense'] ?? ''));
                if (($accountCode !== '' && $accountCode !== trim((string)$budget['accountCode']))
                    || ($accountExpense !== '' && $accountExpense !== trim((string)$budget['description']))) {
                    continue;
                }
                $matchedSource = preg_replace('/^(?:AIP:\s*)+/i', '', (string)$budget['fundingSource']);
                $matches[$matchedSource ?? (string)$budget['fundingSource']] = true;
            }
            if (count($matches) === 1) {
                $matchedSources = array_keys($matches);
                $fundingSource = (string)$matchedSources[0];
            }
        }

        if (!in_array($fundingSource, aip_funding_sources(), true)) {
            $fundingSource = 'Unclassified';
        }
        $key = $officeCode . "\0" . $fundingSource . "\0" . $expenseLine;
        if (!isset($totals[$key])) {
            $totals[$key] = [
                'officeCode' => $officeCode,
                'fundingSource' => $fundingSource,
                'expenseLine' => $expenseLine,
                'obligated' => 0.0,
                'pending' => 0.0,
            ];
        }
        if ($status === 'PENDING') {
            $totals[$key]['pending'] += max(0.0, (float)$request['amount']);
        } else {
            $totals[$key]['obligated'] += max(0.0, (float)$request['amount']);
        }
    }

    return array_values($totals);
}

/**
 * Returns Budget Office annual budgets, falling back to linked Executive Budget amounts.
 *
 * The PPA Monitoring dashboard needs source totals without exposing budget object details.
 */
function store_ppa_budget_totals(PDO $db, ?int $fiscalYear = null, ?string $officeScope = null): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $postedAipIds = [];
    foreach (store_ledger_entries($db, $year, $officeScope) as $entry) {
        if (($entry['status'] ?? '') === 'POSTED' && is_string($entry['id'] ?? null)) {
            $postedAipIds[$entry['id']] = true;
        }
    }

    if ($postedAipIds === []) {
        return [];
    }

    $statement = $db->prepare('SELECT aip_entry_identifier AS aipEntryId, SUM(personal_services) AS psAmount, SUM(maintenance_operating) AS mooeAmount, SUM(financial_expenses) AS feAmount, SUM(capital_outlay) AS coAmount FROM executive_budget_entries WHERE fiscal_year = ? AND aip_entry_identifier IS NOT NULL GROUP BY aip_entry_identifier');
    $statement->execute([$year]);
    $totals = [];
    foreach ($statement->fetchAll() as $row) {
        $aipEntryId = (string)$row['aipEntryId'];
        if (!isset($postedAipIds[$aipEntryId])) {
            continue;
        }
        $totals[$aipEntryId] = [
            'psAmount' => (float)$row['psAmount'],
            'mooeAmount' => (float)$row['mooeAmount'],
            'feAmount' => (float)$row['feAmount'],
            'coAmount' => (float)$row['coAmount'],
            'developmentFund' => 0.0,
            'ldrrmf' => 0.0,
            'gad' => 0.0,
            'otherSpas' => 0.0,
            'isAssignedAnnualBudget' => false,
        ];
    }
    $annualBudgets = $db->prepare(
        'SELECT aip_entry_identifier AS aipEntryId, personal_services AS psAmount,
                maintenance_operating AS mooeAmount, financial_expenses AS feAmount,
                capital_outlay AS coAmount, development_fund AS developmentFund,
                ldrrmf, gad, other_spas AS otherSpas
         FROM aip_annual_budgets WHERE fiscal_year = ?'
    );
    $annualBudgets->execute([$year]);
    foreach ($annualBudgets->fetchAll() as $row) {
        $aipEntryId = (string)$row['aipEntryId'];
        if (!isset($postedAipIds[$aipEntryId])) {
            continue;
        }
        $totals[$aipEntryId] = [
            'psAmount' => (float)$row['psAmount'],
            'mooeAmount' => (float)$row['mooeAmount'],
            'feAmount' => (float)$row['feAmount'],
            'coAmount' => (float)$row['coAmount'],
            'developmentFund' => (float)$row['developmentFund'],
            'ldrrmf' => (float)$row['ldrrmf'],
            'gad' => (float)$row['gad'],
            'otherSpas' => (float)$row['otherSpas'],
            'isAssignedAnnualBudget' => true,
        ];
    }
    foreach ($totals as &$amounts) {
        $amounts['totalAmount'] = array_sum([
            $amounts['psAmount'], $amounts['mooeAmount'], $amounts['feAmount'], $amounts['coAmount'],
            $amounts['developmentFund'], $amounts['ldrrmf'], $amounts['gad'], $amounts['otherSpas'],
        ]);
    }
    unset($amounts);
    return $totals;
}

function store_budget_save(PDO $db, array $user, array $payload, bool $allowIncomplete = false): array
{
    aip_require($user, 'budget.write', 'Your role cannot add or edit Executive Budget entries.');
    $entry = $payload['entry'] ?? null;
    $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
    if (!is_array($entry)) {
        throw new ValidationException('Enter a valid budget entry.');
    }
    if (isset($entry['description']) && !is_string($entry['description'])) {
        throw new ValidationException('Enter a valid budget description.');
    }
    if (isset($entry['accountCode']) && !is_string($entry['accountCode'])) {
        throw new ValidationException('Enter a valid account code.');
    }
    if (array_key_exists('objectCategory', $entry) && !is_string($entry['objectCategory'])) {
        throw new ValidationException('Choose one valid AIP fund category for this object.');
    }
    if (array_key_exists('aipEntryId', $entry) && $entry['aipEntryId'] !== null && !is_string($entry['aipEntryId'])) {
        throw new ValidationException('Choose a valid AIP link or leave the AIP blank for an office-level budget entry.');
    }
    if (isset($entry['id']) && !is_string($entry['id'])) {
        throw new ValidationException('Invalid budget entry identifier.');
    }
    if (isset($entry['remarks']) && !is_string($entry['remarks'])) {
        throw new ValidationException('Budget remarks must be text.');
    }
    if (array_key_exists('aipRefOffice', $entry) && !is_string($entry['aipRefOffice'])) {
        throw new ValidationException('AIP Ref / Office must be text.');
    }
    if (array_key_exists('expenditureIndexes', $entry)
        && !valid_expenditure_indexes($entry['expenditureIndexes'])) {
        throw new ValidationException('Enter valid Index of Expenditure details and transactions.');
    }
    $id = trim((string)($entry['id'] ?? ''));
    $aipEntryId = trim((string)($entry['aipEntryId'] ?? ''));
    $office = trim((string)($entry['office'] ?? ''));
    $fundingSource = trim((string)($entry['fundingSource'] ?? ''));
    $description = trim((string)($entry['description'] ?? ''));
    $accountCode = trim((string)($entry['accountCode'] ?? ''));
    $aipRefOffice = trim((string)($entry['aipRefOffice'] ?? ''));
    $remarks = trim((string)($entry['remarks'] ?? ''));
    $objectCategory = strtoupper(trim((string)($entry['objectCategory'] ?? '')));
    if ($objectCategory !== '' && !in_array($objectCategory, ['PS', 'MOOE', 'FE', 'CO'], true)) {
        throw new ValidationException('Choose one valid AIP fund category for this object.');
    }
    if (($id !== '' && !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) || (!$allowIncomplete && $description === '') || strlen($description) > 240 || strlen($accountCode) > 80 || strlen($aipRefOffice) > 160 || strlen($remarks) > 1000) {
        throw new ValidationException('Enter a valid budget description and remarks.');
    }

    $aip = null;
    $aipRow = null;
    $fiscalYear = store_active_fiscal_year($db);
    if ($aipEntryId !== '') {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $aipEntryId)) {
            throw new ValidationException('Choose a valid approved AIP before assigning a budget.');
        }
        $aipQuery = $db->prepare('SELECT ledger_entry_data, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ?');
        $aipQuery->execute([$aipEntryId]);
        $aipRow = $aipQuery->fetch();
        $aip = $aipRow ? json_decode((string)$aipRow['ledger_entry_data'], true) : null;
        if (!is_array($aip) || ($aip['status'] ?? '') !== 'POSTED' || !is_string($aip['aipRefCode'] ?? null) || trim($aip['aipRefCode']) === '') {
            throw new ValidationException('The selected AIP is unavailable or is not approved and posted. Select an approved AIP before assigning a budget.');
        }
        $office = trim((string)($aip['officeDepartment'] ?? ''));
        $fundingSource = (string)($aip['fundingSource'] ?? '');
        if ($office === '' || strlen($office) > 160 || !aip_valid_funding_source($fundingSource)) {
            throw new ValidationException('The selected AIP is missing a valid implementing office or funding source. Update the AIP before assigning a budget.');
        }
        $fiscalYear = (int)$aipRow['fiscal_year'];
    } else {
        if ($office === '' || strlen($office) > 160) {
            throw new ValidationException('Enter the implementing office for this office-level budget entry.');
        }
        if ($fundingSource === '' || !aip_valid_funding_source($fundingSource)) {
            throw new ValidationException('Choose a valid funding source for this office-level budget entry.');
        }
    }
    $amountFields = ['psAmount', 'mooeAmount', 'feAmount', 'coAmount'];
    $amounts = [];
    foreach ($amountFields as $field) {
        if (!aip_amount_is_valid($entry[$field] ?? null)) {
            throw new ValidationException('Budget amounts must be valid non-negative numbers.');
        }
        $amounts[$field] = number_format((float)$entry[$field], 2, '.', '');
    }
    $independentSpaSources = [
        '20% Development Fund',
        'LDRRMF (5% Calamity)',
        'GAD Fund',
        'Other Special Purpose Appropriation',
    ];
    $specialPurposeAmount = 0.0;
    if (array_key_exists('specialPurposeAmount', $entry)) {
        if (!aip_amount_is_valid($entry['specialPurposeAmount'])) {
            throw new ValidationException('The independent Special Purpose Appropriation amount must be a valid non-negative number.');
        }
        $specialPurposeAmount = (float)number_format((float)$entry['specialPurposeAmount'], 2, '.', '');
    }
    if ($specialPurposeAmount > 0 && ($aipEntryId !== '' || !in_array($fundingSource, $independentSpaSources, true))) {
        throw new ValidationException('An independent Special Purpose Appropriation amount must use an office-level SPA funding source.');
    }
    assert_fiscal_year_open($db, $fiscalYear);
    $isNew = $id === '';
    if ($isNew) {
        $id = 'budget-' . bin2hex(random_bytes(16));
    } else {
        $exists = $db->prepare('SELECT COUNT(*) FROM executive_budget_entries WHERE budget_entry_identifier = ?');
        $exists->execute([$id]);
        if ((int)$exists->fetchColumn() === 0) {
            throw new ValidationException('Budget entry was not found. Reload the dashboard and try again.', 404);
        }
    }
    $save = $db->prepare('INSERT INTO executive_budget_entries (budget_entry_identifier, aip_entry_identifier, fiscal_year, implementing_office, budget_description, account_code, aip_ref_office, funding_source, personal_services, maintenance_operating, financial_expenses, capital_outlay, special_purpose_amount, revision, remarks, expenditure_indexes, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE aip_entry_identifier = VALUES(aip_entry_identifier), fiscal_year = VALUES(fiscal_year), implementing_office = VALUES(implementing_office), budget_description = VALUES(budget_description), account_code = VALUES(account_code), aip_ref_office = VALUES(aip_ref_office), funding_source = VALUES(funding_source), personal_services = VALUES(personal_services), maintenance_operating = VALUES(maintenance_operating), financial_expenses = VALUES(financial_expenses), capital_outlay = VALUES(capital_outlay), special_purpose_amount = VALUES(special_purpose_amount), revision = VALUES(revision), remarks = VALUES(remarks), expenditure_indexes = VALUES(expenditure_indexes), updated_by = VALUES(updated_by)');
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $previous = null;
        $expenditureIndexes = is_array($entry['expenditureIndexes'] ?? null) ? $entry['expenditureIndexes'] : [];
        if ($isNew) {
            $revision = 1;
        } else {
            $lock = $db->prepare('SELECT aip_entry_identifier, budget_description, account_code, aip_ref_office, funding_source, personal_services, maintenance_operating, financial_expenses, capital_outlay, special_purpose_amount, remarks, expenditure_indexes, adopted_at, revision, fiscal_year FROM executive_budget_entries WHERE budget_entry_identifier = ? FOR UPDATE');
            $lock->execute([$id]);
            $locked = $lock->fetch();
            if (!$locked) {
                throw new ValidationException('Budget entry was not found. Reload the dashboard and try again.', 404);
            }
            if ($baseRevision === null || (int)$locked['revision'] !== $baseRevision) {
                throw new ConflictException('This budget entry was changed by someone else. Reload the dashboard to see the current version.');
            }
            if (!array_key_exists('specialPurposeAmount', $entry)) {
                $specialPurposeAmount = (float)$locked['special_purpose_amount'];
            }
            if (!array_key_exists('aipRefOffice', $entry)) {
                $aipRefOffice = trim((string)$locked['aip_ref_office']);
            }
            if (!array_key_exists('expenditureIndexes', $entry)) {
                $decodedIndexes = $locked['expenditure_indexes'] === null || $locked['expenditure_indexes'] === ''
                    ? []
                    : json_decode((string)$locked['expenditure_indexes'], true);
                if (!is_array($decodedIndexes)) {
                    throw new RuntimeException('The saved Index of Expenditure data is invalid.');
                }
                $expenditureIndexes = $decodedIndexes;
            }
            $fiscalYear = (int)$locked['fiscal_year'];
            $revision = (int)$locked['revision'] + 1;
            $previous = [
                'aipEntryId' => (string)$locked['aip_entry_identifier'],
                'description' => (string)$locked['budget_description'],
                'accountCode' => (string)$locked['account_code'],
                'aipRefOffice' => (string)$locked['aip_ref_office'],
                'fundingSource' => (string)$locked['funding_source'],
                'psAmount' => (string)$locked['personal_services'],
                'mooeAmount' => (string)$locked['maintenance_operating'],
                'feAmount' => (string)$locked['financial_expenses'],
                'coAmount' => (string)$locked['capital_outlay'],
                'specialPurposeAmount' => (string)$locked['special_purpose_amount'],
                'remarks' => (string)$locked['remarks'],
                'expenditureIndexes' => $locked['expenditure_indexes'] === null || $locked['expenditure_indexes'] === ''
                    ? []
                    : (json_decode((string)$locked['expenditure_indexes'], true) ?: []),
                'isAdopted' => $locked['adopted_at'] !== null,
            ];
        }
        if ($objectCategory !== '') {
            if (!$isNew || $aipEntryId === '') {
                throw new ValidationException('A new Object of Expenditure must link to one approved AIP.');
            }
            $categoryFields = [
                'PS' => ['amount' => 'psAmount', 'column' => 'personal_services'],
                'MOOE' => ['amount' => 'mooeAmount', 'column' => 'maintenance_operating'],
                'FE' => ['amount' => 'feAmount', 'column' => 'financial_expenses'],
                'CO' => ['amount' => 'coAmount', 'column' => 'capital_outlay'],
            ];
            $selectedCategory = $categoryFields[$objectCategory];
            foreach ($amounts as $field => $value) {
                $number = (float)$value;
                if ($field === $selectedCategory['amount'] ? $number <= 0 : $number > 0) {
                    throw new ValidationException('Enter an amount in only the selected AIP fund category.');
                }
            }
            $lockedAipQuery = $db->prepare('SELECT ledger_entry_data, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
            $lockedAipQuery->execute([$aipEntryId]);
            $lockedAipRow = $lockedAipQuery->fetch();
            $lockedAip = $lockedAipRow ? json_decode((string)$lockedAipRow['ledger_entry_data'], true) : null;
            if (!is_array($lockedAip)
                || ($lockedAip['status'] ?? '') !== 'POSTED'
                || !is_string($lockedAip['aipRefCode'] ?? null)
                || trim($lockedAip['aipRefCode']) === ''
                || (int)$lockedAipRow['fiscal_year'] !== $fiscalYear) {
                throw new ConflictException('The selected AIP changed before this object could be saved. Reload and select it again.');
            }
            $office = trim((string)($lockedAip['officeDepartment'] ?? ''));
            $fundingSource = (string)($lockedAip['fundingSource'] ?? '');
            if ($office === '' || !aip_valid_funding_source($fundingSource)) {
                throw new ConflictException('The selected AIP no longer has a valid office and funding source. Reload and select it again.');
            }
            $annualBudgetQuery = $db->prepare(
                'SELECT ' . $selectedCategory['column'] . '
                 FROM aip_annual_budgets
                 WHERE aip_entry_identifier = ? AND fiscal_year = ?'
            );
            $annualBudgetQuery->execute([$aipEntryId, $fiscalYear]);
            $assignedCategoryBudget = $annualBudgetQuery->fetchColumn();
            $aipCategoryAllocation = max(0.0, $assignedCategoryBudget !== false
                ? (float)$assignedCategoryBudget
                : (float)($lockedAip[$selectedCategory['amount']] ?? 0));
            $allocatedQuery = $db->prepare('SELECT COALESCE(SUM(' . $selectedCategory['column'] . '), 0) FROM executive_budget_entries WHERE aip_entry_identifier = ?');
            $allocatedQuery->execute([$aipEntryId]);
            $alreadyAllocated = max(0.0, (float)$allocatedQuery->fetchColumn());
            $remainingCategoryAllocation = max(0.0, $aipCategoryAllocation - $alreadyAllocated);
            if ((float)$amounts[$selectedCategory['amount']] > $remainingCategoryAllocation + 0.00001) {
                throw new ValidationException('The amount exceeds the remaining ' . $objectCategory . ' allocation of the selected AIP (' . number_format($remainingCategoryAllocation, 2, '.', ',') . ').');
            }
            $aip = $lockedAip;
        }
        if (!valid_expenditure_indexes($expenditureIndexes, $amounts)) {
            throw new ValidationException('Index appropriations and obligations must fit within the Object of Expenditure budget.');
        }
        $linkedAipId = $aipEntryId === '' ? null : $aipEntryId;
        if (!$isNew && ($previous['isAdopted'] ?? false)) {
            throw new ValidationException('This approved and adopted Executive Budget entry is fully locked and cannot be edited.', 403);
        }
        if ($specialPurposeAmount > 0 && ($aipEntryId !== '' || !in_array($fundingSource, $independentSpaSources, true))) {
            throw new ValidationException('An independent Special Purpose Appropriation amount must use an office-level SPA funding source.');
        }
        $indexesJson = json_encode($expenditureIndexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($indexesJson)) {
            throw new RuntimeException('The Index of Expenditure data could not be encoded.');
        }
        $save->execute([$id, $linkedAipId, $fiscalYear, $office, $description, $accountCode, $aipRefOffice !== '' ? $aipRefOffice : null, $fundingSource, $amounts['psAmount'], $amounts['mooeAmount'], $amounts['feAmount'], $amounts['coAmount'], number_format($specialPurposeAmount, 2, '.', ''), $revision, $remarks, $indexesJson, $isNew ? $user['id'] : null, $user['id']]);
        $budgetValues = [
            'aipEntryId' => $aipEntryId,
            'description' => $description,
            'accountCode' => $accountCode,
            'aipRefOffice' => $aipRefOffice,
            'fundingSource' => $fundingSource,
            'psAmount' => $amounts['psAmount'],
            'mooeAmount' => $amounts['mooeAmount'],
            'feAmount' => $amounts['feAmount'],
            'coAmount' => $amounts['coAmount'],
            'specialPurposeAmount' => number_format($specialPurposeAmount, 2, '.', ''),
            'remarks' => $remarks,
            'expenditureIndexes' => $expenditureIndexes,
        ];
        $budgetChangeSummary = audit_change_summary($previous ?? [], $budgetValues);
        $aipRefCode = $aip['aipRefCode'] ?? '';
        add_audit(
            $db,
            $user,
            $isNew ? 'CREATE_EXEC_BUDGET' : 'UPDATE_EXEC_BUDGET',
            $id,
            ($isNew ? 'Added' : 'Updated') . ' executive budget entry' . ($aipRefCode !== '' ? ' for AIP ' . $aipRefCode : '') . ': ' . $description . ' (' . $office . ').' . $budgetChangeSummary
        );
        record_ledger_event($db, 'budget', $id, $revision, $user['id'], $user['name'], [
            'id' => $id,
            'aipEntryId' => $linkedAipId,
            'aipRefCode' => (string)$aipRefCode,
            'office' => $office,
            'description' => $description,
            'accountCode' => $accountCode,
            'aipRefOffice' => $aipRefOffice,
            'fundingSource' => $fundingSource,
            'psAmount' => $amounts['psAmount'],
            'mooeAmount' => $amounts['mooeAmount'],
            'feAmount' => $amounts['feAmount'],
            'coAmount' => $amounts['coAmount'],
            'specialPurposeAmount' => number_format($specialPurposeAmount, 2, '.', ''),
            'remarks' => $remarks,
            'expenditureIndexes' => $expenditureIndexes,
            'revision' => $revision,
        ]);
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return ['id' => $id, 'revision' => $revision];
}

function store_budget_adopt(PDO $db, array $user, string $id, ?int $baseRevision): array
{
    aip_require($user, 'budget.adopt', 'Your role cannot approve or adopt Executive Budget entries.');
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $lock = $db->prepare('SELECT fiscal_year, implementing_office, budget_description, funding_source, revision, adopted_at FROM executive_budget_entries WHERE budget_entry_identifier = ? FOR UPDATE');
        $lock->execute([$id]);
        $entry = $lock->fetch();
        if (!$entry) {
            throw new ValidationException('Executive Budget entry was not found. Reload the dashboard and try again.', 404);
        }
        $year = (int)$entry['fiscal_year'];
        if ($year !== store_active_fiscal_year($db)) {
            throw new ValidationException('Only entries in the active Proposed Budget Year can be approved and adopted.', 403);
        }
        assert_fiscal_year_open($db, $year);
        if ($baseRevision === null || $baseRevision !== (int)$entry['revision']) {
            throw new ConflictException('This Executive Budget entry changed before adoption. Reload the dashboard and try again.');
        }
        if ($entry['adopted_at'] !== null) {
            throw new ConflictException('This Executive Budget entry has already been adopted.');
        }
        $revision = (int)$entry['revision'] + 1;
        $adopt = $db->prepare('UPDATE executive_budget_entries SET adopted_at = CURRENT_TIMESTAMP, adopted_by = ?, revision = ?, updated_by = ? WHERE budget_entry_identifier = ? AND revision = ? AND adopted_at IS NULL');
        $adopt->execute([(int)$user['id'], $revision, (int)$user['id'], $id, (int)$entry['revision']]);
        if ($adopt->rowCount() !== 1) {
            throw new ConflictException('This Executive Budget entry changed while being adopted. Reload the dashboard and try again.');
        }
        add_audit($db, $user, 'ADOPT_EXEC_BUDGET', $id, 'Approved and adopted Executive Budget entry "' . (string)$entry['budget_description'] . '" for ' . (string)$entry['implementing_office'] . ' (' . (string)$entry['funding_source'] . '). Budget details and existing Index of Expenditure records are locked; new index records may be appended.');
        record_ledger_event($db, 'budget', $id, $revision, (int)$user['id'], (string)$user['name'], [
            'id' => $id,
            'adopted' => true,
            'revision' => $revision,
        ]);
        if ($ownsTransaction) {
            $db->commit();
        }
        return ['id' => $id, 'revision' => $revision, 'adopted' => true];
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_recap_save(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.write', 'Your role cannot create an Executive Budget Recapitulation.');

    $fiscalYear = filter_var($payload['fiscalYear'] ?? null, FILTER_VALIDATE_INT);
    if ($fiscalYear === false || $fiscalYear === null || (int)$fiscalYear !== store_active_fiscal_year($db)) {
        throw new ValidationException('Create a Budget Office amount only for the active fiscal year.');
    }
    assert_fiscal_year_open($db, (int)$fiscalYear);

    $recapAipEntryId = trim((string)($payload['recapAipEntryId'] ?? ''));
    if ($recapAipEntryId === '' || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $recapAipEntryId)) {
        throw new ValidationException('Choose a valid approved AIP to receive the annual budget.');
    }
    $remarks = $payload['remarks'] ?? '';
    if (!is_string($remarks) || strlen($remarks) > 1000) {
        throw new ValidationException('Budget remarks must be text of no more than 1,000 characters.');
    }
    $rawAmounts = $payload['amounts'] ?? null;
    if (!is_array($rawAmounts)) {
        throw new ValidationException('Enter the Budget Office amounts.');
    }
    $amount = static function (string $field) use ($rawAmounts): float {
        $value = $rawAmounts[$field] ?? null;
        if (!aip_amount_is_valid($value) || abs((float)$value - round((float)$value, 2)) > 0.000001) {
            throw new ValidationException('Budget amounts must be valid non-negative values with no more than two decimal places.');
        }
        return (float)number_format((float)$value, 2, '.', '');
    };

    $zeroAmounts = ['psAmount' => 0.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0];
    $generalFund = [
        'psAmount' => $amount('generalFundPs'),
        'mooeAmount' => $amount('generalFundMooe'),
        'feAmount' => $amount('generalFundFe'),
        'coAmount' => $amount('generalFundCo'),
    ];
    $specialPurposeAmounts = [
        'developmentFund' => $amount('developmentFund'),
        'ldrrmf' => $amount('ldrrmf'),
        'gad' => $amount('gad'),
        'otherSpas' => $amount('otherSpas'),
    ];
    $annualBudgetAmounts = $recapAipEntryId !== ''
        ? store_budget_aip_annual_amount_values(array_merge($generalFund, $specialPurposeAmounts))
        : null;
    $fundEntries = [[
        'fundingSource' => 'General Fund',
        'description' => 'Executive Budget Recapitulation — General Fund',
        'amounts' => $generalFund,
        'specialPurposeAmount' => 0.0,
    ]];
    foreach ([
        'developmentFund' => ['20% Development Fund', '20% Development Fund'],
        'ldrrmf' => ['LDRRMF (5% Calamity)', 'LDRRMF'],
        'gad' => ['GAD Fund', 'GAD'],
        'otherSpas' => ['Other Special Purpose Appropriation', 'Other SPAs'],
    ] as $field => [$fundingSource, $label]) {
        $fundEntries[] = [
            'fundingSource' => $fundingSource,
            'description' => 'Executive Budget Recapitulation — ' . $label,
            'amounts' => $zeroAmounts,
            'specialPurposeAmount' => $specialPurposeAmounts[$field],
        ];
    }
    $fundEntries = array_values(array_filter($fundEntries, static function (array $fundEntry): bool {
        return (float)$fundEntry['specialPurposeAmount'] > 0.0
            || array_sum(array_map('floatval', $fundEntry['amounts'])) > 0.0;
    }));
    if ($fundEntries === []) {
        throw new ValidationException('Enter at least one positive Budget Office amount.');
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        if ((int)$fiscalYear !== store_active_fiscal_year($db)) {
            throw new ConflictException('The active fiscal year changed. Reload the page before creating this budget.');
        }
        assert_fiscal_year_open($db, (int)$fiscalYear);
        $recapAip = null;
        $aipQuery = $db->prepare('SELECT ledger_entry_data, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
        $aipQuery->execute([$recapAipEntryId]);
        $aipRow = $aipQuery->fetch();
        $recapAip = $aipRow ? json_decode((string)$aipRow['ledger_entry_data'], true) : null;
        if (!is_array($recapAip)
            || strtoupper((string)($recapAip['status'] ?? '')) !== 'POSTED'
            || (int)$aipRow['fiscal_year'] !== (int)$fiscalYear) {
            throw new ValidationException('The selected AIP must be approved and belong to the active fiscal year.');
        }
        $officeCode = (string)$aipRow['office_code'];
        if (!aip_office_exists($officeCode)) {
            throw new ValidationException('The selected AIP has no valid implementing office.');
        }
        $officeScope = aip_assigned_office_scope($user);
        if ($officeScope !== null && $officeScope !== $officeCode) {
            throw new ValidationException('You cannot assign a budget to an AIP from another office.', 403);
        }
        $office = aip_office_name($officeCode);
        $savedAnnualBudget = null;
        $savedAnnualBudget = store_budget_aip_annual_write(
            $db,
            $user,
            $recapAip,
            $recapAipEntryId,
            (int)$fiscalYear,
            $annualBudgetAmounts
        );
        if ($savedAnnualBudget === null) {
            throw new RuntimeException('The AIP Annual Budget could not be saved.');
        }
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }

    return [
        'fiscalYear' => (int)$fiscalYear,
        'officeCode' => $officeCode,
        'office' => $office,
        'recapAipEntryId' => $recapAipEntryId !== '' ? $recapAipEntryId : null,
        'recapAipRefCode' => is_array($recapAip) ? (string)($recapAip['aipRefCode'] ?? '') : '',
        'assignedAipBudget' => $recapAip !== null,
        'revision' => $savedAnnualBudget['revision'] ?? null,
        'entryCount' => 0,
    ];
}

function store_budget_append_expenditure_indexes(PDO $db, array $user, string $id, ?int $baseRevision, mixed $newIndexes): array
{
    aip_require($user, 'budget.write', 'Your role cannot add Index of Expenditure records.');
    if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)
        || !is_array($newIndexes)
        || $newIndexes === []
        || !valid_expenditure_indexes($newIndexes)) {
        throw new ValidationException('Enter at least one valid new Index of Expenditure.');
    }

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, expenditure_indexes, adopted_at, revision,
                    personal_services AS psAmount, maintenance_operating AS mooeAmount,
                    financial_expenses AS feAmount, capital_outlay AS coAmount,
                    implementing_office, budget_description
             FROM executive_budget_entries
             WHERE budget_entry_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $entry = $lock->fetch();
        if (!$entry) {
            throw new ValidationException('Executive Budget entry was not found. Reload the dashboard and try again.', 404);
        }
        if ($entry['adopted_at'] === null) {
            throw new ConflictException('This append-only action is available only for approved and adopted entries.');
        }
        assert_fiscal_year_open($db, (int)$entry['fiscal_year']);
        if ($baseRevision === null || $baseRevision !== (int)$entry['revision']) {
            throw new ConflictException('This Executive Budget entry changed before the new index was saved. Reload the dashboard and try again.');
        }

        $existingIndexes = $entry['expenditure_indexes'] === null || $entry['expenditure_indexes'] === ''
            ? []
            : json_decode((string)$entry['expenditure_indexes'], true);
        $budgetAmounts = [
            'psAmount' => (float)$entry['psAmount'],
            'mooeAmount' => (float)$entry['mooeAmount'],
            'feAmount' => (float)$entry['feAmount'],
            'coAmount' => (float)$entry['coAmount'],
        ];
        $effectiveBudgetAmounts = $budgetAmounts;
        foreach (array_keys($effectiveBudgetAmounts) as $category) {
            $effectiveBudgetAmounts[$category] += store_budget_augmentation_net(
                $db,
                $id,
                $category,
                (int)$entry['fiscal_year']
            );
        }
        if (!is_array($existingIndexes) || !valid_expenditure_indexes($existingIndexes, $effectiveBudgetAmounts)) {
            throw new RuntimeException('The saved Index of Expenditure data is invalid.');
        }
        $indexes = array_values($existingIndexes);
        $addedTransactions = 0;
        foreach ($newIndexes as $index) {
            if (($index['transactions'] ?? []) === []) {
                throw new ValidationException('Each new Index of Expenditure record must include an obligation transaction.');
            }
            $existingIndex = null;
            foreach ($indexes as $position => $candidate) {
                if (($candidate['source'] ?? '') === $index['source']) {
                    $existingIndex = $position;
                    break;
                }
            }
            if ($existingIndex === null) {
                $indexes[] = $index;
                $addedTransactions += count($index['transactions']);
                continue;
            }

            $savedIndex = $indexes[$existingIndex];
            $sameAllocation = (string)($savedIndex['accountCode'] ?? '') === (string)$index['accountCode']
                && (string)($savedIndex['expense'] ?? '') === (string)$index['expense']
                && (string)($savedIndex['category'] ?? '') === (string)$index['category']
                && (int)round((float)($savedIndex['appropriation'] ?? 0) * 100) === (int)round((float)$index['appropriation'] * 100)
                && (string)($savedIndex['cpdoExcelReference'] ?? '') === (string)($index['cpdoExcelReference'] ?? '');
            if (!$sameAllocation) {
                throw new ValidationException('An adopted Index of Expenditure allocation cannot be changed.');
            }

            $transactionKeys = [];
            foreach ($savedIndex['transactions'] as $transaction) {
                $transactionKeys[hash('sha256', (string)$transaction['date'] . '|' . (string)$transaction['obreNumber'] . '|' . strtolower(trim((string)$transaction['description'])) . '|' . number_format((float)$transaction['amount'], 2, '.', ''))] = true;
            }
            foreach ($index['transactions'] as $transaction) {
                $key = hash('sha256', (string)$transaction['date'] . '|' . (string)$transaction['obreNumber'] . '|' . strtolower(trim((string)$transaction['description'])) . '|' . number_format((float)$transaction['amount'], 2, '.', ''));
                if (isset($transactionKeys[$key])) {
                    throw new ValidationException('This obligation transaction is already saved under the adopted index.');
                }
                $transactionKeys[$key] = true;
                $indexes[$existingIndex]['transactions'][] = $transaction;
                $addedTransactions++;
            }
        }
        if (count($indexes) > 100 || !valid_expenditure_indexes($indexes, $effectiveBudgetAmounts)) {
            throw new ValidationException('New index obligations must fit within the approved Object of Expenditure budget.');
        }

        $indexesJson = json_encode($indexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($indexesJson)) {
            throw new RuntimeException('The new Index of Expenditure data could not be encoded.');
        }
        $revision = (int)$entry['revision'] + 1;
        $save = $db->prepare(
            'UPDATE executive_budget_entries
             SET expenditure_indexes = ?, revision = ?, updated_by = ?
             WHERE budget_entry_identifier = ? AND revision = ? AND adopted_at IS NOT NULL'
        );
        $save->execute([$indexesJson, $revision, (int)$user['id'], $id, (int)$entry['revision']]);
        if ($save->rowCount() !== 1) {
            throw new ConflictException('The Executive Budget entry changed while the new index was being saved. Reload the dashboard and try again.');
        }

        add_audit(
            $db,
            $user,
            'ADD_ADOPTED_EXEC_BUDGET_INDEX',
            $id,
            'Added ' . $addedTransactions . ' Index of Expenditure obligation record(s) to approved and adopted entry "' . (string)$entry['budget_description'] . '" for ' . (string)$entry['implementing_office'] . '.'
        );
        record_ledger_event($db, 'budget', $id, $revision, (int)$user['id'], (string)$user['name'], [
            'id' => $id,
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ]);
        $db->commit();
        return ['id' => $id, 'revision' => $revision, 'addedIndexes' => $addedTransactions];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_edit_expenditure_transaction(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.write', 'Your role cannot edit Index of Expenditure records.');
    $id = trim((string)($payload['id'] ?? ''));
    $indexPosition = $payload['indexPosition'] ?? null;
    $transactionPosition = $payload['transactionPosition'] ?? null;
    $indexSource = $payload['indexSource'] ?? null;
    $baseRevision = isset($payload['baseRevision']) ? (int)$payload['baseRevision'] : null;
    $transaction = $payload['transaction'] ?? null;
    if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)
        || !is_int($indexPosition) || $indexPosition < 0
        || !is_int($transactionPosition) || $transactionPosition < 0
        || !is_string($indexSource) || trim($indexSource) === '' || strlen($indexSource) > 160
        || $baseRevision === null
        || !is_array($transaction)) {
        throw new ValidationException('Choose a valid saved Index of Expenditure transaction to edit.');
    }

    $date = trim((string)($transaction['date'] ?? ''));
    $obreNumber = trim((string)($transaction['obreNumber'] ?? ''));
    $description = trim((string)($transaction['description'] ?? ''));
    $amountValue = $transaction['amount'] ?? null;
    if (!valid_iso_date($date)
        || strlen($obreNumber) > 80
        || $description === '' || strlen($description) > 1000
        || !is_numeric($amountValue) || !is_finite((float)$amountValue)
        || (float)$amountValue <= 0 || (float)$amountValue > 9999999999999.99
        || abs((float)$amountValue - round((float)$amountValue, 2)) > 0.000001) {
        throw new ValidationException('Enter a valid obligation date, ObRe number, description, and amount.');
    }
    $amount = (float)number_format((float)$amountValue, 2, '.', '');

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, expenditure_indexes, revision,
                    personal_services AS psAmount, maintenance_operating AS mooeAmount,
                    financial_expenses AS feAmount, capital_outlay AS coAmount,
                    budget_description, implementing_office
             FROM executive_budget_entries
             WHERE budget_entry_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $entry = $lock->fetch();
        if (!$entry) {
            throw new ValidationException('Executive Budget entry was not found. Reload and try again.', 404);
        }
        if ((int)$entry['revision'] !== $baseRevision) {
            throw new ConflictException('This Object of Expenditure changed before the transaction could be edited. Reload and try again.');
        }
        assert_fiscal_year_open($db, (int)$entry['fiscal_year']);
        $indexes = $entry['expenditure_indexes'] === null || $entry['expenditure_indexes'] === ''
            ? []
            : json_decode((string)$entry['expenditure_indexes'], true);
        if (!is_array($indexes)
            || !isset($indexes[$indexPosition])
            || (string)($indexes[$indexPosition]['source'] ?? '') !== $indexSource
            || !isset($indexes[$indexPosition]['transactions'][$transactionPosition])) {
            throw new ConflictException('The saved Index of Expenditure transaction could not be found. Reload and try again.');
        }

        $previous = $indexes[$indexPosition]['transactions'][$transactionPosition];
        $indexes[$indexPosition]['transactions'][$transactionPosition] = [
            'date' => $date,
            'obreNumber' => $obreNumber,
            'description' => $description,
            'amount' => $amount,
        ];
        foreach ($indexes as $candidateIndexPosition => $candidateIndex) {
            foreach (($candidateIndex['transactions'] ?? []) as $candidateTransactionPosition => $candidateTransaction) {
                if ($candidateIndexPosition === $indexPosition && $candidateTransactionPosition === $transactionPosition) continue;
                if ((string)($candidateTransaction['date'] ?? '') === $date
                    && strcasecmp(trim((string)($candidateTransaction['obreNumber'] ?? '')), $obreNumber) === 0
                    && strcasecmp(trim((string)($candidateTransaction['description'] ?? '')), $description) === 0
                    && (int)round((float)($candidateTransaction['amount'] ?? 0) * 100) === (int)round($amount * 100)) {
                    throw new ValidationException('An identical obligation transaction is already recorded for this Object of Expenditure.');
                }
            }
        }
        $effectiveBudget = [
            'psAmount' => (float)$entry['psAmount'],
            'mooeAmount' => (float)$entry['mooeAmount'],
            'feAmount' => (float)$entry['feAmount'],
            'coAmount' => (float)$entry['coAmount'],
        ];
        foreach (array_keys($effectiveBudget) as $category) {
            $effectiveBudget[$category] += store_budget_augmentation_net($db, $id, $category, (int)$entry['fiscal_year']);
        }
        if (!valid_expenditure_indexes($indexes, $effectiveBudget)) {
            throw new ValidationException('The edited obligation would exceed this Object of Expenditure\'s available category allocation.');
        }
        $indexesJson = json_encode($indexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($indexesJson)) {
            throw new RuntimeException('The edited Index of Expenditure could not be encoded.');
        }
        $revision = $baseRevision + 1;
        $save = $db->prepare(
            'UPDATE executive_budget_entries
             SET expenditure_indexes = ?, revision = ?, updated_by = ?
             WHERE budget_entry_identifier = ? AND revision = ?'
        );
        $save->execute([$indexesJson, $revision, (int)$user['id'], $id, $baseRevision]);
        if ($save->rowCount() !== 1) {
            throw new ConflictException('The Object of Expenditure changed while the transaction was being edited. Reload and try again.');
        }
        add_audit(
            $db,
            $user,
            'EDIT_EXEC_BUDGET_INDEX_TRANSACTION',
            $id,
            'Edited an Index of Expenditure obligation record for "' . (string)$entry['budget_description']
                . '" (' . (string)$entry['implementing_office'] . '), FY ' . (int)$entry['fiscal_year']
                . '. Previous ObRe ' . (string)($previous['obreNumber'] ?? '') . ' dated ' . (string)($previous['date'] ?? '')
                . '; updated ObRe ' . $obreNumber . ' dated ' . $date . '.'
        );
        record_ledger_event($db, 'budget', $id, $revision, (int)$user['id'], (string)$user['name'], [
            'id' => $id,
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ]);
        $db->commit();
        return ['id' => $id, 'revision' => $revision];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_augment(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.write', 'Your role cannot transfer available Executive Budget balances.');

    $lenderType = strtoupper(trim((string)($payload['lenderType'] ?? 'EXECUTIVE')));
    $borrowerType = strtoupper(trim((string)($payload['borrowerType'] ?? 'EXECUTIVE')));
    if (!in_array($lenderType, ['EXECUTIVE', 'OFFICE'], true)
        || !in_array($borrowerType, ['EXECUTIVE', 'OFFICE'], true)) {
        throw new ValidationException('Choose valid lending and borrowing budget objects.');
    }
    if ($lenderType === 'OFFICE' || $borrowerType === 'OFFICE') {
        return store_budget_object_augment($db, $user, $payload, $lenderType, $borrowerType);
    }

    $lenderId = trim((string)($payload['lenderId'] ?? ''));
    $borrowerId = trim((string)($payload['borrowerId'] ?? ''));
    $category = trim((string)($payload['category'] ?? ''));
    $remarks = trim((string)($payload['remarks'] ?? ''));
    $amountValue = $payload['amount'] ?? null;
    $categories = ['mooeAmount', 'feAmount', 'coAmount'];
    if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $lenderId)
        || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $borrowerId)
        || $lenderId === $borrowerId
        || !in_array($category, $categories, true)
        || !is_numeric($amountValue)
        || !is_finite((float)$amountValue)
        || (float)$amountValue <= 0
        || (float)$amountValue > 9999999999999.99
        || abs((float)$amountValue - round((float)$amountValue, 2)) > 0.000001
        || $remarks === ''
        || strlen($remarks) > 1000) {
        throw new ValidationException('Choose a valid lending object, expenditure type, positive amount, and remarks.');
    }
    $amount = (float)number_format((float)$amountValue, 2, '.', '');
    $lenderRevision = isset($payload['lenderRevision']) ? (int)$payload['lenderRevision'] : null;
    $borrowerRevision = isset($payload['borrowerRevision']) ? (int)$payload['borrowerRevision'] : null;
    if ($lenderRevision === null || $borrowerRevision === null) {
        throw new ValidationException('Reload the budget objects before submitting a proposal.');
    }

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT budget_entry_identifier AS id, fiscal_year AS fiscalYear,
                    implementing_office AS office, budget_description AS description,
                    account_code AS accountCode, funding_source AS fundingSource,
                    personal_services AS psAmount, maintenance_operating AS mooeAmount,
                    financial_expenses AS feAmount, capital_outlay AS coAmount,
                    expenditure_indexes AS expenditureIndexesJson,
                    adopted_at AS adoptedAt, revision
             FROM executive_budget_entries
             WHERE budget_entry_identifier IN (?, ?)
             ORDER BY budget_entry_identifier
             FOR UPDATE'
        );
        $lock->execute([$lenderId, $borrowerId]);
        $entries = [];
        foreach ($lock->fetchAll() as $row) {
            $rawIndexes = $row['expenditureIndexesJson'];
            $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
            if (!is_array($indexes)) {
                throw new RuntimeException('An Object of Expenditure has invalid saved index data.');
            }
            $row['id'] = (string)$row['id'];
            $row['fiscalYear'] = (int)$row['fiscalYear'];
            $row['revision'] = (int)$row['revision'];
            $row['expenditureIndexes'] = $indexes;
            unset($row['expenditureIndexesJson']);
            $entries[$row['id']] = $row;
        }
        if (!isset($entries[$lenderId], $entries[$borrowerId])) {
            throw new ValidationException('The lending or borrowing Object of Expenditure no longer exists. Reload the budget list.', 404);
        }
        $lender = $entries[$lenderId];
        $borrower = $entries[$borrowerId];
        if ($lenderRevision !== $lender['revision'] || $borrowerRevision !== $borrower['revision']) {
            throw new ConflictException('One of these budget objects changed. Reload the dashboard and try again.');
        }
        if ($lender['fiscalYear'] !== $borrower['fiscalYear']) {
            throw new ValidationException('Budget balances can be transferred only within the same fiscal year.');
        }
        assert_fiscal_year_open($db, $lender['fiscalYear']);
        if ($lender['adoptedAt'] === null || $borrower['adoptedAt'] === null) {
            throw new ConflictException('Both Objects of Expenditure must be approved and adopted before budget augmenting.');
        }
        $lenderOfficeCode = office_code_for_department(trim((string)$lender['office']));
        $borrowerOfficeCode = office_code_for_department(trim((string)$borrower['office']));
        if ($lenderOfficeCode === null || $lenderOfficeCode !== $borrowerOfficeCode) {
            throw new ValidationException('Budget augmenting is limited to Objects of Expenditure in the same office.');
        }
        if ((string)$lender['fundingSource'] !== (string)$borrower['fundingSource']) {
            throw new ValidationException('Budget augmenting is limited to the same funding source.');
        }
        if ((float)$lender[$category] <= 0 || (float)$borrower[$category] <= 0) {
            throw new ValidationException('Both Objects of Expenditure must have an allocation in the selected expenditure type.');
        }

        $lenderBalance = store_budget_augmentation_balance($db, $lender, $category);
        if ($amount > $lenderBalance['available'] + 0.005) {
            throw new ValidationException(
                'The requested amount exceeds the lending object’s available balance of '
                . number_format($lenderBalance['available'], 2, '.', ',') . '.'
            );
        }

        $insert = $db->prepare(
            'INSERT INTO executive_budget_augmentations
                (fiscal_year, lender_budget_entry_identifier, borrower_budget_entry_identifier,
                 expenditure_category, amount, remarks, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, \'PENDING\', ?)'
        );
        $insert->execute([
            $lender['fiscalYear'],
            $lenderId,
            $borrowerId,
            $category,
            number_format($amount, 2, '.', ''),
            $remarks,
            (int)$user['id'],
        ]);
        $augmentationId = (string)$db->lastInsertId();
        $revisions = [];
        foreach ([$lenderId, $borrowerId] as $entryId) {
            $saveRevision = $db->prepare(
                'UPDATE executive_budget_entries
                 SET revision = revision + 1, updated_by = ?
                 WHERE budget_entry_identifier = ? AND revision = ?'
            );
            $saveRevision->execute([(int)$user['id'], $entryId, $entries[$entryId]['revision']]);
            if ($saveRevision->rowCount() !== 1) {
                throw new ConflictException('A budget object changed while the proposal was being submitted. Reload and try again.');
            }
            $revisions[$entryId] = $entries[$entryId]['revision'] + 1;
        }

        $createdAt = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $augmentation = [
            'id' => $augmentationId,
            'fiscalYear' => $lender['fiscalYear'],
            'lenderId' => $lenderId,
            'borrowerId' => $borrowerId,
            'category' => $category,
            'amount' => $amount,
            'remarks' => $remarks,
            'status' => 'PENDING',
            'createdAt' => $createdAt,
            'createdBy' => (string)($user['name'] ?? ''),
            'decidedAt' => null,
            'decidedBy' => null,
            'lenderOffice' => (string)$lender['office'],
            'lenderDescription' => (string)$lender['description'],
            'lenderAccountCode' => (string)$lender['accountCode'],
            'borrowerOffice' => (string)$borrower['office'],
            'borrowerDescription' => (string)$borrower['description'],
            'borrowerAccountCode' => (string)$borrower['accountCode'],
        ];
        add_audit(
            $db,
            $user,
            'PROPOSE_BUDGET_AUGMENTATION',
            $augmentationId,
            'Proposed a budget augmentation of ' . number_format($amount, 2, '.', ',') . ' from "'
                . (string)$lender['description'] . '" to "' . (string)$borrower['description']
                . '" (' . $category . ', FY ' . $lender['fiscalYear'] . '), pending Budget Admin review.'
        );
        foreach ([$lenderId, $borrowerId] as $entryId) {
            record_ledger_event($db, 'budget', $entryId, $revisions[$entryId], (int)$user['id'], (string)$user['name'], [
                'id' => $entryId,
                'budgetAugmentation' => $augmentation,
                'revision' => $revisions[$entryId],
            ]);
        }
        $db->commit();
        return [
            'augmentation' => $augmentation,
            'lenderRevision' => $revisions[$lenderId],
            'borrowerRevision' => $revisions[$borrowerId],
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_bump_budget_augmentation_object_revision(PDO $db, array $user, array $object): int
{
    if ($object['objectType'] === 'EXECUTIVE') {
        $save = $db->prepare(
            'UPDATE executive_budget_entries
             SET revision = revision + 1, updated_by = ?
             WHERE budget_entry_identifier = ? AND revision = ?'
        );
        $save->execute([(int)$user['id'], $object['id'], $object['revision']]);
    } else {
        $save = $db->prepare(
            'UPDATE office_expenditure_objects
             SET revision = revision + 1
             WHERE office_expenditure_object_identifier = ? AND revision = ?'
        );
        $save->execute([$object['id'], $object['revision']]);
    }
    if ($save->rowCount() !== 1) {
        throw new ConflictException('A linked Object of Expenditure changed while its augmentation was being saved. Reload and try again.');
    }
    return $object['revision'] + 1;
}

function store_budget_object_augment(
    PDO $db,
    array $user,
    array $payload,
    string $lenderType,
    string $borrowerType
): array {
    $lenderId = trim((string)($payload['lenderId'] ?? ''));
    $borrowerId = trim((string)($payload['borrowerId'] ?? ''));
    $category = trim((string)($payload['category'] ?? ''));
    $remarks = trim((string)($payload['remarks'] ?? ''));
    $amountValue = $payload['amount'] ?? null;
    $categories = ['mooeAmount', 'feAmount', 'coAmount'];
    $validId = static fn(string $type, string $id): bool => $type === 'OFFICE'
        ? (bool)preg_match('/^[1-9][0-9]{0,19}$/', $id)
        : (bool)preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id);
    if (!$validId($lenderType, $lenderId)
        || !$validId($borrowerType, $borrowerId)
        || ($lenderType === $borrowerType && $lenderId === $borrowerId)
        || ($lenderType === 'OFFICE' && $borrowerType === 'OFFICE' && $lenderId === $borrowerId)
        || !in_array($category, $categories, true)
        || !is_numeric($amountValue)
        || !is_finite((float)$amountValue)
        || (float)$amountValue <= 0
        || (float)$amountValue > 9999999999999.99
        || abs((float)$amountValue - round((float)$amountValue, 2)) > 0.000001
        || $remarks === ''
        || strlen($remarks) > 1000) {
        throw new ValidationException('Choose valid budget objects, an expenditure type, a positive amount, and remarks.');
    }
    $amount = (float)number_format((float)$amountValue, 2, '.', '');
    $lenderRevision = isset($payload['lenderRevision']) ? (int)$payload['lenderRevision'] : null;
    $borrowerRevision = isset($payload['borrowerRevision']) ? (int)$payload['borrowerRevision'] : null;
    if ($lenderRevision === null || $borrowerRevision === null) {
        throw new ValidationException('Reload the budget objects before submitting a proposal.');
    }

    $db->beginTransaction();
    try {
        $objectsToLock = [
            ['type' => $lenderType, 'id' => $lenderId],
            ['type' => $borrowerType, 'id' => $borrowerId],
        ];
        usort($objectsToLock, static fn(array $left, array $right): int =>
            strcmp($left['type'] . ':' . $left['id'], $right['type'] . ':' . $right['id']));
        $lockedObjects = [];
        foreach ($objectsToLock as $reference) {
            $key = $reference['type'] . ':' . $reference['id'];
            $lockedObjects[$key] = store_lock_budget_augmentation_object($db, $reference['type'], $reference['id']);
        }
        $lender = $lockedObjects[$lenderType . ':' . $lenderId];
        $borrower = $lockedObjects[$borrowerType . ':' . $borrowerId];
        if ($lender['revision'] !== $lenderRevision || $borrower['revision'] !== $borrowerRevision) {
            throw new ConflictException('One of these budget objects changed. Reload the dashboard and try again.');
        }
        if ($lender['fiscalYear'] !== $borrower['fiscalYear']) {
            throw new ValidationException('Budget balances can be transferred only within the same fiscal year.');
        }
        assert_fiscal_year_open($db, $lender['fiscalYear']);
        if ($lender['adoptedAt'] === null || $borrower['adoptedAt'] === null) {
            throw new ConflictException('Both Objects of Expenditure must be approved and adopted before budget augmenting.');
        }
        if ($lender['officeCode'] === '' || $lender['officeCode'] !== $borrower['officeCode']) {
            throw new ValidationException('Budget augmenting is limited to Objects of Expenditure in the same office.');
        }
        if ((string)$lender['fundingSource'] !== (string)$borrower['fundingSource']) {
            throw new ValidationException('Budget augmenting is limited to the same funding source.');
        }
        if ((float)$lender[$category] <= 0 || (float)$borrower[$category] <= 0) {
            throw new ValidationException('Both Objects of Expenditure must have an allocation in the selected expenditure type.');
        }
        $lenderBalance = store_budget_augmentation_object_balance($db, $lender, $category);
        if ($amount > $lenderBalance['available'] + 0.005) {
            throw new ValidationException(
                'The requested amount exceeds the lending object’s available balance of '
                . number_format($lenderBalance['available'], 2, '.', ',') . '.'
            );
        }

        $insert = $db->prepare(
            'INSERT INTO budget_object_augmentations
                (fiscal_year, lender_type, lender_budget_entry_identifier, lender_office_expenditure_object_identifier,
                 borrower_type, borrower_budget_entry_identifier, borrower_office_expenditure_object_identifier,
                 expenditure_category, amount, remarks, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'PENDING\', ?)'
        );
        $insert->execute([
            $lender['fiscalYear'],
            $lenderType,
            $lenderType === 'EXECUTIVE' ? $lenderId : null,
            $lenderType === 'OFFICE' ? $lenderId : null,
            $borrowerType,
            $borrowerType === 'EXECUTIVE' ? $borrowerId : null,
            $borrowerType === 'OFFICE' ? $borrowerId : null,
            $category,
            number_format($amount, 2, '.', ''),
            $remarks,
            (int)$user['id'],
        ]);
        $augmentationId = 'object:' . (string)$db->lastInsertId();
        $revisions = [];
        foreach ([$lender, $borrower] as $object) {
            $key = $object['objectType'] . ':' . $object['id'];
            $revisions[$key] = store_bump_budget_augmentation_object_revision($db, $user, $object);
        }

        $createdAt = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $augmentation = [
            'id' => $augmentationId,
            'fiscalYear' => $lender['fiscalYear'],
            'lenderType' => $lenderType,
            'lenderId' => $lenderId,
            'borrowerType' => $borrowerType,
            'borrowerId' => $borrowerId,
            'category' => $category,
            'amount' => $amount,
            'remarks' => $remarks,
            'status' => 'PENDING',
            'createdAt' => $createdAt,
            'createdBy' => (string)($user['name'] ?? ''),
            'decidedAt' => null,
            'decidedBy' => null,
            'lenderOffice' => (string)$lender['office'],
            'lenderDescription' => (string)$lender['description'],
            'lenderAccountCode' => (string)$lender['accountCode'],
            'borrowerOffice' => (string)$borrower['office'],
            'borrowerDescription' => (string)$borrower['description'],
            'borrowerAccountCode' => (string)$borrower['accountCode'],
        ];
        add_audit(
            $db,
            $user,
            'PROPOSE_BUDGET_AUGMENTATION',
            $augmentationId,
            'Proposed a budget augmentation of ' . number_format($amount, 2, '.', ',') . ' from "'
                . (string)$lender['description'] . '" to "' . (string)$borrower['description']
                . '" (' . $category . ', FY ' . $lender['fiscalYear'] . '), pending Budget Admin review.'
        );
        foreach ([$lender, $borrower] as $object) {
            $entityId = $object['objectType'] === 'OFFICE'
                ? 'office-object-' . $object['id']
                : $object['id'];
            $revisionKey = $object['objectType'] . ':' . $object['id'];
            record_ledger_event($db, 'budget', $entityId, $revisions[$revisionKey], (int)$user['id'], (string)$user['name'], [
                'budgetAugmentation' => $augmentation,
                'revision' => $revisions[$revisionKey],
            ]);
        }
        $db->commit();
        return [
            'augmentation' => $augmentation,
            'lenderRevision' => $revisions[$lenderType . ':' . $lenderId],
            'borrowerRevision' => $revisions[$borrowerType . ':' . $borrowerId],
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_augmentation_decide(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.augmentation.decide', 'Only Budget Admins can decide budget augmentation proposals.');
    $augmentationId = trim((string)($payload['id'] ?? ''));
    $decision = strtoupper(trim((string)($payload['decision'] ?? '')));
    if (preg_match('/^object:([1-9][0-9]*)$/', $augmentationId, $match)) {
        if (!in_array($decision, ['APPROVED', 'REJECTED'], true)) {
            throw new ValidationException('Choose a valid budget augmentation decision.');
        }
        return store_budget_object_augmentation_decide($db, $user, $match[1], $decision);
    }
    if (!ctype_digit($augmentationId) || !in_array($decision, ['APPROVED', 'REJECTED'], true)) {
        throw new ValidationException('Choose a valid budget augmentation proposal and decision.');
    }

    $db->beginTransaction();
    try {
        $augmentationLock = $db->prepare(
            'SELECT augmentation_identifier AS id, fiscal_year AS fiscalYear,
                    lender_budget_entry_identifier AS lenderId,
                    borrower_budget_entry_identifier AS borrowerId,
                    expenditure_category AS category, amount, remarks, status
             FROM executive_budget_augmentations
             WHERE augmentation_identifier = ?
             FOR UPDATE'
        );
        $augmentationLock->execute([$augmentationId]);
        $augmentation = $augmentationLock->fetch();
        if (!$augmentation) {
            throw new ValidationException('The budget augmentation proposal was not found. Reload and try again.', 404);
        }
        if ((string)$augmentation['status'] !== 'PENDING') {
            throw new ConflictException('This budget augmentation proposal has already been decided.');
        }

        $augmentation['id'] = (string)$augmentation['id'];
        $augmentation['fiscalYear'] = (int)$augmentation['fiscalYear'];
        $augmentation['amount'] = (float)$augmentation['amount'];
        $lenderId = (string)$augmentation['lenderId'];
        $borrowerId = (string)$augmentation['borrowerId'];
        $category = (string)$augmentation['category'];
        if ($lenderId === $borrowerId || !in_array($category, ['mooeAmount', 'feAmount', 'coAmount'], true)) {
            throw new RuntimeException('The saved budget augmentation proposal has invalid linked objects or expenditure category.');
        }

        $lock = $db->prepare(
            'SELECT budget_entry_identifier AS id, fiscal_year AS fiscalYear,
                    implementing_office AS office, budget_description AS description,
                    account_code AS accountCode, funding_source AS fundingSource,
                    personal_services AS psAmount, maintenance_operating AS mooeAmount,
                    financial_expenses AS feAmount, capital_outlay AS coAmount,
                    expenditure_indexes AS expenditureIndexesJson,
                    adopted_at AS adoptedAt, revision
             FROM executive_budget_entries
             WHERE budget_entry_identifier IN (?, ?)
             ORDER BY budget_entry_identifier
             FOR UPDATE'
        );
        $lock->execute([$lenderId, $borrowerId]);
        $entries = [];
        foreach ($lock->fetchAll() as $row) {
            $rawIndexes = $row['expenditureIndexesJson'];
            $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
            if (!is_array($indexes)) {
                throw new RuntimeException('An Object of Expenditure has invalid saved index data.');
            }
            $row['id'] = (string)$row['id'];
            $row['fiscalYear'] = (int)$row['fiscalYear'];
            $row['revision'] = (int)$row['revision'];
            $row['expenditureIndexes'] = $indexes;
            unset($row['expenditureIndexesJson']);
            $entries[$row['id']] = $row;
        }
        if (!isset($entries[$lenderId], $entries[$borrowerId])) {
            throw new ConflictException('A linked Object of Expenditure is no longer available.');
        }
        $lender = $entries[$lenderId];
        $borrower = $entries[$borrowerId];
        if ($lender['fiscalYear'] !== $augmentation['fiscalYear']
            || $borrower['fiscalYear'] !== $augmentation['fiscalYear']) {
            throw new ConflictException('The linked budget objects no longer match the proposal fiscal year.');
        }

        if ($decision === 'APPROVED') {
            assert_fiscal_year_open($db, $augmentation['fiscalYear']);
            if ($lender['adoptedAt'] === null || $borrower['adoptedAt'] === null) {
                throw new ConflictException('Both Objects of Expenditure must remain approved and adopted before approval.');
            }
            $lenderOfficeCode = office_code_for_department(trim((string)$lender['office']));
            $borrowerOfficeCode = office_code_for_department(trim((string)$borrower['office']));
            if ($lenderOfficeCode === null || $lenderOfficeCode !== $borrowerOfficeCode) {
                throw new ConflictException('The linked Objects of Expenditure no longer belong to the same office.');
            }
            if ((string)$lender['fundingSource'] !== (string)$borrower['fundingSource']) {
                throw new ConflictException('The linked Objects of Expenditure no longer have the same funding source.');
            }
            if ((float)$lender[$category] <= 0 || (float)$borrower[$category] <= 0) {
                throw new ConflictException('Both Objects of Expenditure must retain an allocation in the selected expenditure type.');
            }

            $lenderBalance = store_budget_augmentation_balance($db, $lender, $category);
            if ($augmentation['amount'] > $lenderBalance['available'] + 0.005) {
                throw new ConflictException(
                    'The proposal exceeds the lending object’s current available balance of '
                    . number_format($lenderBalance['available'], 2, '.', ',') . '.'
                );
            }
        }

        $decide = $db->prepare(
            'UPDATE executive_budget_augmentations
             SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP
             WHERE augmentation_identifier = ? AND status = \'PENDING\''
        );
        $decide->execute([$decision, (int)$user['id'], $augmentationId]);
        if ($decide->rowCount() !== 1) {
            throw new ConflictException('This budget augmentation proposal changed while it was being decided. Reload and try again.');
        }

        $revisions = [];
        foreach ([$lenderId, $borrowerId] as $entryId) {
            $saveRevision = $db->prepare(
                'UPDATE executive_budget_entries
                 SET revision = revision + 1, updated_by = ?
                 WHERE budget_entry_identifier = ? AND revision = ?'
            );
            $saveRevision->execute([(int)$user['id'], $entryId, $entries[$entryId]['revision']]);
            if ($saveRevision->rowCount() !== 1) {
                throw new ConflictException('A budget object changed while the proposal was being decided. Reload and try again.');
            }
            $revisions[$entryId] = $entries[$entryId]['revision'] + 1;
        }

        $augmentation['status'] = $decision;
        $augmentation['decidedAt'] = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $augmentation['decidedBy'] = (string)($user['name'] ?? '');
        add_audit(
            $db,
            $user,
            $decision === 'APPROVED' ? 'APPROVE_BUDGET_AUGMENTATION' : 'REJECT_BUDGET_AUGMENTATION',
            $augmentationId,
            ($decision === 'APPROVED' ? 'Approved and applied' : 'Rejected')
                . ' budget augmentation of ' . number_format($augmentation['amount'], 2, '.', ',')
                . ' from "' . (string)$lender['description'] . '" to "' . (string)$borrower['description']
                . '" (' . $category . ', FY ' . $augmentation['fiscalYear'] . ').'
        );
        foreach ([$lenderId, $borrowerId] as $entryId) {
            record_ledger_event($db, 'budget', $entryId, $revisions[$entryId], (int)$user['id'], (string)$user['name'], [
                'id' => $entryId,
                'budgetAugmentation' => $augmentation,
                'revision' => $revisions[$entryId],
            ]);
        }
        $db->commit();
        return [
            'augmentation' => $augmentation,
            'lenderRevision' => $revisions[$lenderId],
            'borrowerRevision' => $revisions[$borrowerId],
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_object_augmentation_decide(PDO $db, array $user, string $augmentationId, string $decision): array
{
    $db->beginTransaction();
    try {
        $augmentationLock = $db->prepare(
            'SELECT augmentation_identifier AS id, fiscal_year AS fiscalYear,
                    lender_type AS lenderType,
                    COALESCE(lender_budget_entry_identifier, CAST(lender_office_expenditure_object_identifier AS CHAR)) AS lenderId,
                    borrower_type AS borrowerType,
                    COALESCE(borrower_budget_entry_identifier, CAST(borrower_office_expenditure_object_identifier AS CHAR)) AS borrowerId,
                    expenditure_category AS category, amount, remarks, status
             FROM budget_object_augmentations
             WHERE augmentation_identifier = ?
             FOR UPDATE'
        );
        $augmentationLock->execute([$augmentationId]);
        $augmentation = $augmentationLock->fetch();
        if (!$augmentation) {
            throw new ValidationException('The budget augmentation proposal was not found. Reload and try again.', 404);
        }
        if ((string)$augmentation['status'] !== 'PENDING') {
            throw new ConflictException('This budget augmentation proposal has already been decided.');
        }
        $augmentation['id'] = 'object:' . (string)$augmentation['id'];
        $augmentation['fiscalYear'] = (int)$augmentation['fiscalYear'];
        $augmentation['amount'] = (float)$augmentation['amount'];
        $lenderType = (string)$augmentation['lenderType'];
        $borrowerType = (string)$augmentation['borrowerType'];
        $lenderId = (string)$augmentation['lenderId'];
        $borrowerId = (string)$augmentation['borrowerId'];
        $category = (string)$augmentation['category'];
        if (!in_array($category, ['mooeAmount', 'feAmount', 'coAmount'], true)) {
            throw new RuntimeException('The saved budget augmentation has an invalid expenditure category.');
        }

        $references = [
            ['type' => $lenderType, 'id' => $lenderId],
            ['type' => $borrowerType, 'id' => $borrowerId],
        ];
        usort($references, static fn(array $left, array $right): int =>
            strcmp($left['type'] . ':' . $left['id'], $right['type'] . ':' . $right['id']));
        $objects = [];
        foreach ($references as $reference) {
            $key = $reference['type'] . ':' . $reference['id'];
            $objects[$key] = store_lock_budget_augmentation_object($db, $reference['type'], $reference['id']);
        }
        $lender = $objects[$lenderType . ':' . $lenderId];
        $borrower = $objects[$borrowerType . ':' . $borrowerId];
        if ($lender['fiscalYear'] !== $augmentation['fiscalYear']
            || $borrower['fiscalYear'] !== $augmentation['fiscalYear']) {
            throw new ConflictException('The linked budget objects no longer match the proposal fiscal year.');
        }

        if ($decision === 'APPROVED') {
            assert_fiscal_year_open($db, $augmentation['fiscalYear']);
            if ($lender['adoptedAt'] === null || $borrower['adoptedAt'] === null) {
                throw new ConflictException('Both Objects of Expenditure must remain approved and adopted before approval.');
            }
            if ($lender['officeCode'] === '' || $lender['officeCode'] !== $borrower['officeCode']) {
                throw new ConflictException('The linked Objects of Expenditure no longer belong to the same office.');
            }
            if ((string)$lender['fundingSource'] !== (string)$borrower['fundingSource']) {
                throw new ConflictException('The linked Objects of Expenditure no longer have the same funding source.');
            }
            if ((float)$lender[$category] <= 0 || (float)$borrower[$category] <= 0) {
                throw new ConflictException('Both Objects of Expenditure must retain an allocation in the selected expenditure type.');
            }
            $lenderBalance = store_budget_augmentation_object_balance($db, $lender, $category);
            if ($augmentation['amount'] > $lenderBalance['available'] + 0.005) {
                throw new ConflictException(
                    'The proposal exceeds the lending object’s current available balance of '
                    . number_format($lenderBalance['available'], 2, '.', ',') . '.'
                );
            }
        }

        $decide = $db->prepare(
            'UPDATE budget_object_augmentations
             SET status = ?, decided_by = ?, decided_at = CURRENT_TIMESTAMP
             WHERE augmentation_identifier = ? AND status = \'PENDING\''
        );
        $decide->execute([$decision, (int)$user['id'], $augmentationId]);
        if ($decide->rowCount() !== 1) {
            throw new ConflictException('This budget augmentation proposal changed while it was being decided. Reload and try again.');
        }

        $revisions = [];
        foreach ([$lender, $borrower] as $object) {
            $key = $object['objectType'] . ':' . $object['id'];
            $revisions[$key] = store_bump_budget_augmentation_object_revision($db, $user, $object);
        }
        $augmentation['status'] = $decision;
        $augmentation['decidedAt'] = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
        $augmentation['decidedBy'] = (string)($user['name'] ?? '');
        $augmentation['lenderType'] = $lenderType;
        $augmentation['lenderId'] = $lenderId;
        $augmentation['lenderOffice'] = (string)$lender['office'];
        $augmentation['lenderDescription'] = (string)$lender['description'];
        $augmentation['lenderAccountCode'] = (string)$lender['accountCode'];
        $augmentation['borrowerType'] = $borrowerType;
        $augmentation['borrowerId'] = $borrowerId;
        $augmentation['borrowerOffice'] = (string)$borrower['office'];
        $augmentation['borrowerDescription'] = (string)$borrower['description'];
        $augmentation['borrowerAccountCode'] = (string)$borrower['accountCode'];
        add_audit(
            $db,
            $user,
            $decision === 'APPROVED' ? 'APPROVE_BUDGET_AUGMENTATION' : 'REJECT_BUDGET_AUGMENTATION',
            $augmentation['id'],
            ($decision === 'APPROVED' ? 'Approved and applied' : 'Rejected')
                . ' budget augmentation of ' . number_format($augmentation['amount'], 2, '.', ',')
                . ' from "' . (string)$lender['description'] . '" to "' . (string)$borrower['description']
                . '" (' . $category . ', FY ' . $augmentation['fiscalYear'] . ').'
        );
        foreach ([$lender, $borrower] as $object) {
            $entityId = $object['objectType'] === 'OFFICE'
                ? 'office-object-' . $object['id']
                : $object['id'];
            $revisionKey = $object['objectType'] . ':' . $object['id'];
            record_ledger_event($db, 'budget', $entityId, $revisions[$revisionKey], (int)$user['id'], (string)$user['name'], [
                'budgetAugmentation' => $augmentation,
                'revision' => $revisions[$revisionKey],
            ]);
        }
        $db->commit();
        return [
            'augmentation' => $augmentation,
            'lenderRevision' => $revisions[$lenderType . ':' . $lenderId],
            'borrowerRevision' => $revisions[$borrowerType . ':' . $borrowerId],
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_edit_augmentation(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.augmentation.decide', 'Only Budget Admins can edit applied budget augmentations.');
    $augmentationId = trim((string)($payload['id'] ?? ''));
    if (preg_match('/^object:([1-9][0-9]*)$/', $augmentationId, $match)) {
        return store_budget_object_augmentation_edit($db, $user, $payload, $match[1]);
    }
    $amountValue = $payload['amount'] ?? null;
    $remarks = trim((string)($payload['remarks'] ?? ''));
    $lenderRevision = isset($payload['lenderRevision']) ? (int)$payload['lenderRevision'] : null;
    $borrowerRevision = isset($payload['borrowerRevision']) ? (int)$payload['borrowerRevision'] : null;
    if (!ctype_digit($augmentationId)
        || !is_numeric($amountValue)
        || !is_finite((float)$amountValue)
        || (float)$amountValue <= 0
        || (float)$amountValue > 9999999999999.99
        || abs((float)$amountValue - round((float)$amountValue, 2)) > 0.000001
        || $remarks === '' || strlen($remarks) > 1000
        || $lenderRevision === null || $borrowerRevision === null) {
        throw new ValidationException('Enter a valid budget augmentation amount and remarks, then reload the linked budget objects.');
    }
    $amount = (float)number_format((float)$amountValue, 2, '.', '');

    $db->beginTransaction();
    try {
        $augmentationLock = $db->prepare(
            'SELECT augmentation_identifier AS id, fiscal_year AS fiscalYear,
                    lender_budget_entry_identifier AS lenderId,
                    borrower_budget_entry_identifier AS borrowerId,
                    expenditure_category AS category, amount, remarks, status
             FROM executive_budget_augmentations
             WHERE augmentation_identifier = ?
             FOR UPDATE'
        );
        $augmentationLock->execute([$augmentationId]);
        $augmentation = $augmentationLock->fetch();
        if (!$augmentation) {
            throw new ValidationException('The budget augmentation was not found. Reload and try again.', 404);
        }
        if ((string)$augmentation['status'] !== 'APPROVED') {
            throw new ConflictException('Only approved and applied budget augmentations may be edited.');
        }
        $augmentation['id'] = (string)$augmentation['id'];
        $augmentation['fiscalYear'] = (int)$augmentation['fiscalYear'];
        $augmentation['amount'] = (float)$augmentation['amount'];
        $lenderId = (string)$augmentation['lenderId'];
        $borrowerId = (string)$augmentation['borrowerId'];
        $category = (string)$augmentation['category'];
        if (!in_array($category, ['mooeAmount', 'feAmount', 'coAmount'], true)) {
            throw new RuntimeException('The saved budget augmentation has an invalid expenditure category.');
        }

        $lock = $db->prepare(
            'SELECT budget_entry_identifier AS id, fiscal_year AS fiscalYear,
                    implementing_office AS office, budget_description AS description,
                    account_code AS accountCode, funding_source AS fundingSource,
                    personal_services AS psAmount, maintenance_operating AS mooeAmount,
                    financial_expenses AS feAmount, capital_outlay AS coAmount,
                    expenditure_indexes AS expenditureIndexesJson,
                    adopted_at AS adoptedAt, revision
             FROM executive_budget_entries
             WHERE budget_entry_identifier IN (?, ?)
             ORDER BY budget_entry_identifier
             FOR UPDATE'
        );
        $lock->execute([$lenderId, $borrowerId]);
        $entries = [];
        foreach ($lock->fetchAll() as $row) {
            $indexes = $row['expenditureIndexesJson'] === null || $row['expenditureIndexesJson'] === ''
                ? []
                : json_decode((string)$row['expenditureIndexesJson'], true);
            if (!is_array($indexes)) {
                throw new RuntimeException('An Object of Expenditure has invalid saved index data.');
            }
            $row['id'] = (string)$row['id'];
            $row['fiscalYear'] = (int)$row['fiscalYear'];
            $row['revision'] = (int)$row['revision'];
            $row['expenditureIndexes'] = $indexes;
            unset($row['expenditureIndexesJson']);
            $entries[$row['id']] = $row;
        }
        if (!isset($entries[$lenderId], $entries[$borrowerId])) {
            throw new ConflictException('A linked Object of Expenditure is no longer available.');
        }
        $lender = $entries[$lenderId];
        $borrower = $entries[$borrowerId];
        if ($lender['revision'] !== $lenderRevision || $borrower['revision'] !== $borrowerRevision) {
            throw new ConflictException('One of these budget objects changed. Reload the dashboard and try again.');
        }
        if ($lender['fiscalYear'] !== $augmentation['fiscalYear']
            || $borrower['fiscalYear'] !== $augmentation['fiscalYear']) {
            throw new ConflictException('The linked budget objects no longer match the augmentation fiscal year.');
        }
        assert_fiscal_year_open($db, $augmentation['fiscalYear']);
        if ($lender['adoptedAt'] === null || $borrower['adoptedAt'] === null) {
            throw new ConflictException('Both Objects of Expenditure must remain approved and adopted to edit this transfer.');
        }

        $lenderBalance = store_budget_augmentation_balance($db, $lender, $category);
        $borrowerBalance = store_budget_augmentation_balance($db, $borrower, $category);
        $amountChange = $amount - $augmentation['amount'];
        if ($lenderBalance['available'] - $amountChange < -0.005) {
            throw new ValidationException(
                'The edited amount exceeds the lending object\'s available balance of '
                . number_format($lenderBalance['available'] + $augmentation['amount'], 2, '.', ',') . '.'
            );
        }
        if ($borrowerBalance['available'] + $amountChange < -0.005) {
            throw new ValidationException('The edited amount would reduce the borrowing object below its obligated or reserved balance.');
        }

        if (abs($amountChange) < 0.005 && $remarks === (string)$augmentation['remarks']) {
            $db->commit();
            return [
                'augmentation' => $augmentation,
                'lenderRevision' => $lender['revision'],
                'borrowerRevision' => $borrower['revision'],
            ];
        }

        $saveAugmentation = $db->prepare(
            'UPDATE executive_budget_augmentations
             SET amount = ?, remarks = ?
             WHERE augmentation_identifier = ?'
        );
        $saveAugmentation->execute([number_format($amount, 2, '.', ''), $remarks, $augmentationId]);
        if ($saveAugmentation->rowCount() !== 1) {
            throw new ConflictException('The budget augmentation changed while it was being edited. Reload and try again.');
        }
        $revisions = [];
        foreach ([$lenderId, $borrowerId] as $entryId) {
            $saveRevision = $db->prepare(
                'UPDATE executive_budget_entries
                 SET revision = revision + 1, updated_by = ?
                 WHERE budget_entry_identifier = ? AND revision = ?'
            );
            $saveRevision->execute([(int)$user['id'], $entryId, $entries[$entryId]['revision']]);
            if ($saveRevision->rowCount() !== 1) {
                throw new ConflictException('A budget object changed while the transfer was being edited. Reload and try again.');
            }
            $revisions[$entryId] = $entries[$entryId]['revision'] + 1;
        }

        $previousAmount = $augmentation['amount'];
        $augmentation['amount'] = $amount;
        $augmentation['remarks'] = $remarks;
        add_audit(
            $db,
            $user,
            'EDIT_BUDGET_AUGMENTATION',
            $augmentationId,
            'Edited a budget augmentation between "' . (string)$lender['description']
                . '" and "' . (string)$borrower['description'] . '" (' . $category . ', FY '
                . $augmentation['fiscalYear'] . '): amount changed from '
                . number_format($previousAmount, 2, '.', ',')
                . ' to ' . number_format($amount, 2, '.', ',') . '.'
        );
        foreach ([$lenderId, $borrowerId] as $entryId) {
            record_ledger_event($db, 'budget', $entryId, $revisions[$entryId], (int)$user['id'], (string)$user['name'], [
                'id' => $entryId,
                'budgetAugmentation' => $augmentation,
                'revision' => $revisions[$entryId],
            ]);
        }
        $db->commit();
        return [
            'augmentation' => $augmentation,
            'lenderRevision' => $revisions[$lenderId],
            'borrowerRevision' => $revisions[$borrowerId],
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_object_augmentation_edit(
    PDO $db,
    array $user,
    array $payload,
    string $augmentationId
): array {
    aip_require($user, 'budget.augmentation.decide', 'Only Budget Admins can edit applied budget augmentations.');
    $amountValue = $payload['amount'] ?? null;
    $remarks = trim((string)($payload['remarks'] ?? ''));
    $lenderRevision = isset($payload['lenderRevision']) ? (int)$payload['lenderRevision'] : null;
    $borrowerRevision = isset($payload['borrowerRevision']) ? (int)$payload['borrowerRevision'] : null;
    if (!is_numeric($amountValue)
        || !is_finite((float)$amountValue)
        || (float)$amountValue <= 0
        || (float)$amountValue > 9999999999999.99
        || abs((float)$amountValue - round((float)$amountValue, 2)) > 0.000001
        || $remarks === '' || strlen($remarks) > 1000
        || $lenderRevision === null || $borrowerRevision === null) {
        throw new ValidationException('Enter a valid budget augmentation amount and remarks, then reload the linked budget objects.');
    }
    $amount = (float)number_format((float)$amountValue, 2, '.', '');

    $db->beginTransaction();
    try {
        $augmentationLock = $db->prepare(
            'SELECT augmentation_identifier AS id, fiscal_year AS fiscalYear,
                    lender_type AS lenderType,
                    COALESCE(lender_budget_entry_identifier, CAST(lender_office_expenditure_object_identifier AS CHAR)) AS lenderId,
                    borrower_type AS borrowerType,
                    COALESCE(borrower_budget_entry_identifier, CAST(borrower_office_expenditure_object_identifier AS CHAR)) AS borrowerId,
                    expenditure_category AS category, amount, remarks, status
             FROM budget_object_augmentations
             WHERE augmentation_identifier = ?
             FOR UPDATE'
        );
        $augmentationLock->execute([$augmentationId]);
        $augmentation = $augmentationLock->fetch();
        if (!$augmentation) {
            throw new ValidationException('The budget augmentation was not found. Reload and try again.', 404);
        }
        if ((string)$augmentation['status'] !== 'APPROVED') {
            throw new ConflictException('Only approved and applied budget augmentations may be edited.');
        }
        $augmentation['id'] = 'object:' . (string)$augmentation['id'];
        $augmentation['fiscalYear'] = (int)$augmentation['fiscalYear'];
        $augmentation['amount'] = (float)$augmentation['amount'];
        $lenderType = (string)$augmentation['lenderType'];
        $borrowerType = (string)$augmentation['borrowerType'];
        $lenderId = (string)$augmentation['lenderId'];
        $borrowerId = (string)$augmentation['borrowerId'];
        $category = (string)$augmentation['category'];
        if (!in_array($category, ['mooeAmount', 'feAmount', 'coAmount'], true)) {
            throw new RuntimeException('The saved budget augmentation has an invalid expenditure category.');
        }
        $references = [
            ['type' => $lenderType, 'id' => $lenderId],
            ['type' => $borrowerType, 'id' => $borrowerId],
        ];
        usort($references, static fn(array $left, array $right): int =>
            strcmp($left['type'] . ':' . $left['id'], $right['type'] . ':' . $right['id']));
        $objects = [];
        foreach ($references as $reference) {
            $key = $reference['type'] . ':' . $reference['id'];
            $objects[$key] = store_lock_budget_augmentation_object($db, $reference['type'], $reference['id']);
        }
        $lender = $objects[$lenderType . ':' . $lenderId];
        $borrower = $objects[$borrowerType . ':' . $borrowerId];
        if ($lender['revision'] !== $lenderRevision || $borrower['revision'] !== $borrowerRevision) {
            throw new ConflictException('One of these budget objects changed. Reload the dashboard and try again.');
        }
        if ($lender['fiscalYear'] !== $augmentation['fiscalYear']
            || $borrower['fiscalYear'] !== $augmentation['fiscalYear']) {
            throw new ConflictException('The linked budget objects no longer match the augmentation fiscal year.');
        }
        assert_fiscal_year_open($db, $augmentation['fiscalYear']);
        if ($lender['adoptedAt'] === null || $borrower['adoptedAt'] === null) {
            throw new ConflictException('Both Objects of Expenditure must remain approved and adopted to edit this transfer.');
        }
        if ($lender['officeCode'] === '' || $lender['officeCode'] !== $borrower['officeCode']
            || (string)$lender['fundingSource'] !== (string)$borrower['fundingSource']
            || (float)$lender[$category] <= 0 || (float)$borrower[$category] <= 0) {
            throw new ConflictException('The linked Objects of Expenditure no longer meet the augmentation requirements.');
        }
        $lenderBalance = store_budget_augmentation_object_balance($db, $lender, $category);
        $borrowerBalance = store_budget_augmentation_object_balance($db, $borrower, $category);
        $amountChange = $amount - $augmentation['amount'];
        if ($lenderBalance['available'] - $amountChange < -0.005) {
            throw new ValidationException(
                'The edited amount exceeds the lending object\'s available balance of '
                . number_format($lenderBalance['available'] + $augmentation['amount'], 2, '.', ',') . '.'
            );
        }
        if ($borrowerBalance['available'] + $amountChange < -0.005) {
            throw new ValidationException('The edited amount would reduce the borrowing object below its obligated or reserved balance.');
        }
        if (abs($amountChange) < 0.005 && $remarks === (string)$augmentation['remarks']) {
            $db->commit();
            return [
                'augmentation' => $augmentation,
                'lenderRevision' => $lender['revision'],
                'borrowerRevision' => $borrower['revision'],
            ];
        }

        $saveAugmentation = $db->prepare(
            'UPDATE budget_object_augmentations
             SET amount = ?, remarks = ?
             WHERE augmentation_identifier = ?'
        );
        $saveAugmentation->execute([number_format($amount, 2, '.', ''), $remarks, $augmentationId]);
        if ($saveAugmentation->rowCount() !== 1) {
            throw new ConflictException('The budget augmentation changed while it was being edited. Reload and try again.');
        }
        $revisions = [];
        foreach ([$lender, $borrower] as $object) {
            $key = $object['objectType'] . ':' . $object['id'];
            $revisions[$key] = store_bump_budget_augmentation_object_revision($db, $user, $object);
        }
        $augmentation['amount'] = $amount;
        $augmentation['remarks'] = $remarks;
        add_audit(
            $db,
            $user,
            'EDIT_BUDGET_AUGMENTATION',
            $augmentation['id'],
            'Edited approved budget augmentation between "' . (string)$lender['description'] . '" and "'
                . (string)$borrower['description'] . '" to ' . number_format($amount, 2, '.', ',')
                . ' (' . $category . ', FY ' . $augmentation['fiscalYear'] . ').'
        );
        foreach ([$lender, $borrower] as $object) {
            $entityId = $object['objectType'] === 'OFFICE'
                ? 'office-object-' . $object['id']
                : $object['id'];
            $revisionKey = $object['objectType'] . ':' . $object['id'];
            record_ledger_event($db, 'budget', $entityId, $revisions[$revisionKey], (int)$user['id'], (string)$user['name'], [
                'budgetAugmentation' => $augmentation,
                'revision' => $revisions[$revisionKey],
            ]);
        }
        $db->commit();
        return [
            'augmentation' => $augmentation,
            'lenderRevision' => $revisions[$lenderType . ':' . $lenderId],
            'borrowerRevision' => $revisions[$borrowerType . ':' . $borrowerId],
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_budget_delete(PDO $db, array $user, string $id, ?int $baseRevision): void
{
    aip_require($user, 'budget.write', 'Your role cannot delete Executive Budget entries.');
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $lock = $db->prepare('SELECT implementing_office, budget_description, revision, fiscal_year, adopted_at FROM executive_budget_entries WHERE budget_entry_identifier = ? FOR UPDATE');
        $lock->execute([$id]);
        $entry = $lock->fetch();
        if (!$entry) {
            throw new ValidationException('Budget entry was not found. It may already have been deleted.', 404);
        }
        assert_fiscal_year_open($db, (int)$entry['fiscal_year']);
        if ($baseRevision !== null && $baseRevision !== (int)$entry['revision']) {
            throw new ConflictException('This budget entry was changed by someone else. Reload the dashboard to see the current version.');
        }
        $augmentationCount = $db->prepare(
            'SELECT COUNT(*) FROM executive_budget_augmentations
             WHERE lender_budget_entry_identifier = ? OR borrower_budget_entry_identifier = ?'
        );
        $augmentationCount->execute([$id, $id]);
        if ((int)$augmentationCount->fetchColumn() > 0) {
            throw new ConflictException('This Object of Expenditure has budget augmenting history. Resolve its transfers before deleting the entry.');
        }
        $delete = $db->prepare('DELETE FROM executive_budget_entries WHERE budget_entry_identifier = ?');
        $delete->execute([$id]);
        add_audit($db, $user, 'DELETE_EXEC_BUDGET', $id, 'Deleted ' . ($entry['adopted_at'] !== null ? 'approved and adopted ' : '') . 'executive budget entry: ' . $entry['budget_description'] . ' (' . $entry['implementing_office'] . ').');
        record_ledger_event($db, 'budget', $id, (int)$entry['revision'], $user['id'], $user['name'], [
            'id' => $id,
            'deleted' => true,
            'adopted' => $entry['adopted_at'] !== null,
            'revision' => (int)$entry['revision'],
        ]);
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

// ---------------------------------------------------------------------------------------------
// CPDO obligation register
// ---------------------------------------------------------------------------------------------

function store_cpdo_register_ids(PDO $db, ?int $fiscalYear = null, ?string $officeCode = null): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $sql = 'SELECT DISTINCT b.aip_entry_identifier FROM executive_budget_entries b INNER JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier WHERE b.aip_entry_identifier IS NOT NULL AND b.fiscal_year = ?';
    $params = [$year];
    if ($officeCode !== null) {
        $sql .= ' AND l.office_code = ?';
        $params[] = $officeCode;
    }
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return array_values(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
}

function store_cpdo_save(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'obligation.write', 'Your role cannot update the CPDO obligation register.');
    $aipEntryId = $payload['aipEntryId'] ?? null;
    $register = $payload['register'] ?? null;
    $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
    if (!is_string($aipEntryId) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $aipEntryId)) {
        throw new ValidationException('Select a valid AIP before saving the obligation register.');
    }
    // Joins the caller's transaction when there is one: the approval dry run wraps this call so
    // the queue can validate a payload with the real write and then roll it back.
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $find = $db->prepare('SELECT ledger_entry_data, revision, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
        $find->execute([$aipEntryId]);
        $row = $find->fetch();
        $entry = $row ? json_decode((string)$row['ledger_entry_data'], true) : null;
        if (!is_array($entry) || ($entry['status'] ?? '') !== 'POSTED') {
            throw new ValidationException('The obligation register is available only for an approved, posted AIP.');
        }
        $previousRegister = is_array($entry['cpdoRegister'] ?? null) ? $entry['cpdoRegister'] : [];
        assert_fiscal_year_open($db, (int)$row['fiscal_year']);
        $quarterlyPlans = static function (array $candidate): array {
            $plans = [];
            foreach (($candidate['indexes'] ?? []) as $index) {
                if (!is_array($index)) {
                    continue;
                }
                $key = (string)($index['accountCode'] ?? '') . "\0" . (string)($index['expense'] ?? '');
                $plans[$key][] = json_encode($index['quarterlyPlan'] ?? null, JSON_THROW_ON_ERROR);
            }
            foreach ($plans as &$accountPlans) {
                sort($accountPlans);
            }
            unset($accountPlans);
            ksort($plans);
            return $plans;
        };
        if ($quarterlyPlans($previousRegister) !== $quarterlyPlans($register)) {
            aip_require($user, 'budget.write', 'Only budget administrators can change quarterly account-code plans.');
        }
        if (!valid_cpdo_register($register, $entry)) {
            throw new ValidationException('The CPDO register has invalid account details, dates, amounts, or obligations beyond the adjusted appropriation or approved AIP category budget.');
        }
        assert_revision_matches($baseRevision, (int)$row['revision'], with_revision(entry_payload($entry), (int)$row['revision']));
        $entry['cpdoRegister'] = $register;
        $entry = stamp_entry($entry, $user);
        $revision = (int)$row['revision'] + 1;
        $save = $db->prepare('UPDATE ledger_entries SET ledger_entry_data = ?, revision = ?, updated_by = ? WHERE ledger_entry_identifier = ?');
        $save->execute([json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $revision, $user['id'], $aipEntryId]);
        add_audit(
            $db,
            $user,
            'UPDATE_CPDO_REGISTER',
            (string)($entry['aipRefCode'] ?? $aipEntryId),
            'Updated CPDO account appropriations and obligation transactions from the Budget Dashboard.' . audit_change_summary($previousRegister, $register)
        );
        record_ledger_event($db, 'register', $aipEntryId, $revision, $user['id'], $user['name'], $entry);
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return ['entry' => with_revision(entry_with_fiscal_year(entry_payload($entry), (int)$row['fiscal_year']), $revision), 'revision' => $revision];
}

// ---------------------------------------------------------------------------------------------
// Standalone AIP-linked Obligation Requests
// ---------------------------------------------------------------------------------------------

function obligation_request_register_index(array $register, string $accountCode, string $accountExpense, string $category): int
{
    $matches = [];
    foreach (($register['indexes'] ?? []) as $position => $index) {
        if (($index['accountCode'] ?? '') === $accountCode && ($index['expense'] ?? '') === $accountExpense && ($index['category'] ?? '') === $category) {
            $matches[] = $position;
        }
    }
    if (count($matches) !== 1) {
        throw new ValidationException('The selected object of expenditure is missing or ambiguous. Refresh the AIP register and choose an available object.');
    }
    return (int)$matches[0];
}

function obligation_request_index_budget(array $aip, string $expenseLine, string $accountCode, string $accountExpense): float
{
    $category = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][$expenseLine] ?? '';
    if (obligation_request_is_aip_category($accountCode, $accountExpense)) {
        return max(0.0, (float)($aip[$category] ?? 0));
    }
    foreach (($aip['cpdoRegister']['indexes'] ?? []) as $index) {
        if (($index['accountCode'] ?? '') === $accountCode
            && ($index['expense'] ?? '') === $accountExpense
            && ($index['category'] ?? '') === $category) {
            return obligation_request_index_balance($index)['adjusted'];
        }
    }
    return 0.0;
}

function obligation_request_is_aip_category(string $accountCode, string $accountExpense): bool
{
    return $accountCode === '__AIP_CATEGORY__' && $accountExpense === 'AIP Category';
}

function obligation_request_aip_category_allocation(
    array $aip,
    string $expenseLine,
    ?PDO $db = null,
    string $aipEntryId = '',
    ?int $fiscalYear = null
): float
{
    $budgetColumns = [
        'PS' => ['psAmount', 'personal_services'],
        'MOOE' => ['mooeAmount', 'maintenance_operating'],
        'FE' => ['feAmount', 'financial_expenses'],
        'CO' => ['coAmount', 'capital_outlay'],
    ];
    $budgetColumn = $budgetColumns[$expenseLine] ?? null;
    if ($budgetColumn === null) {
        throw new ValidationException('Choose a valid AIP fund category.');
    }
    if ($db !== null && $aipEntryId !== '') {
        $year = $fiscalYear ?? (int)($aip['fiscalYear'] ?? 0);
        if ($year <= 0) {
            $aipYear = $db->prepare('SELECT fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ?');
            $aipYear->execute([$aipEntryId]);
            $year = (int)$aipYear->fetchColumn();
        }
        $annualBudget = $db->prepare(
            'SELECT ' . $budgetColumn[1] . ' FROM aip_annual_budgets WHERE aip_entry_identifier = ? AND fiscal_year = ?'
        );
        $annualBudget->execute([
            $aipEntryId,
            $year,
        ]);
        $assignedAmount = $annualBudget->fetchColumn();
        if ($assignedAmount !== false) {
            return max(0.0, (float)$assignedAmount);
        }
    }
    return max(0.0, (float)($aip[$budgetColumn[0]] ?? 0));
}

function obligation_request_should_auto_approve(array $user): bool
{
    return aip_role_allows($user, 'obligation.request.create');
}

/**
 * AIP-register requests share the category allocation with registered obligations. Requests backed
 * by Executive Budget objects use those independent object allocations instead.
 */
function obligation_request_aip_category_balance(
    PDO $db,
    array $aip,
    string $aipEntryId,
    string $expenseLine,
    ?string $excludePendingRequestId = null
): array {
    $field = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][$expenseLine] ?? '';
    if ($field === '') {
        throw new ValidationException('Choose a valid AIP fund category.');
    }
    $allocation = obligation_request_aip_category_allocation(
        $aip,
        $expenseLine,
        $db,
        $aipEntryId,
        ((int)($aip['fiscalYear'] ?? 0)) ?: null
    );
    $obligated = 0.0;
    foreach (($aip['cpdoRegister']['indexes'] ?? []) as $index) {
        if (($index['category'] ?? '') === $field) {
            $obligated += obligation_request_index_balance($index)['obligated'];
        }
    }
    $pendingSql = "SELECT COALESCE(SUM(amount), 0) FROM obligation_requests WHERE aip_entry_identifier = ? AND expense_line = ? AND budget_basis = 'AIP_REGISTER' AND status = 'PENDING'";
    $pendingParams = [$aipEntryId, $expenseLine];
    if ($excludePendingRequestId !== null) {
        $pendingSql .= ' AND request_identifier <> ?';
        $pendingParams[] = $excludePendingRequestId;
    }
    $pendingStatement = $db->prepare($pendingSql);
    $pendingStatement->execute($pendingParams);
    $pending = (float)$pendingStatement->fetchColumn();

    $approvedCategoryRequests = $db->prepare(
        "SELECT COALESCE(SUM(amount), 0)
         FROM obligation_requests
         WHERE aip_entry_identifier = ? AND expense_line = ? AND budget_basis = 'AIP_REGISTER'
           AND status IN ('APPROVED','DISBURSED')"
    );
    $approvedCategoryRequests->execute([$aipEntryId, $expenseLine]);
    $approved = (float)$approvedCategoryRequests->fetchColumn();

    return [
        'allocation' => $allocation,
        'obligated' => $obligated,
        'pending' => $pending,
        'approved' => $approved,
        'remaining' => max(0.0, $allocation - $obligated - $pending - $approved),
    ];
}

function obligation_request_aip_register_object_balance(
    PDO $db,
    array $aip,
    string $aipEntryId,
    string $expenseLine,
    string $accountCode,
    string $accountExpense,
    ?string $excludePendingRequestId = null
): array {
    $field = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][$expenseLine] ?? '';
    if ($field === '') {
        throw new ValidationException('Choose a valid expense line for the expenditure object.');
    }
    $budgetObject = obligation_request_aip_object_budget(
        $db,
        $aipEntryId,
        (int)($aip['fiscalYear'] ?? 0),
        (string)($aip['officeCode'] ?? ''),
        $expenseLine,
        $accountCode,
        $accountExpense
    );
    if ($budgetObject['annualBudget'] > 0) {
        return [
            'allocation' => $budgetObject['annualBudget'],
            'obligated' => $budgetObject['obligated'],
            'pending' => $budgetObject['reserved'],
            'remaining' => $budgetObject['remaining'],
            'budgetBased' => true,
        ];
    }
    $register = is_array($aip['cpdoRegister'] ?? null) ? $aip['cpdoRegister'] : ['indexes' => []];
    if (!valid_cpdo_register($register, $aip)) {
        throw new ValidationException('The approved AIP does not have a valid CPDO expenditure register.');
    }
    $indexPosition = obligation_request_register_index($register, $accountCode, $accountExpense, $field);
    $index = $register['indexes'][$indexPosition];
    $indexBalance = obligation_request_index_balance($index);

    $pendingSql = "SELECT COALESCE(SUM(amount), 0)
                   FROM obligation_requests
                   WHERE aip_entry_identifier = ? AND expense_line = ? AND account_code = ?
                     AND account_expense = ? AND status = 'PENDING'";
    $pendingParams = [$aipEntryId, $expenseLine, $accountCode, $accountExpense];
    if ($excludePendingRequestId !== null) {
        $pendingSql .= ' AND request_identifier <> ?';
        $pendingParams[] = $excludePendingRequestId;
    }
    $pendingStatement = $db->prepare($pendingSql);
    $pendingStatement->execute($pendingParams);
    $pending = max(0.0, (float)$pendingStatement->fetchColumn());
    $categoryBalance = obligation_request_aip_category_balance(
        $db,
        $aip,
        $aipEntryId,
        $expenseLine,
        $excludePendingRequestId
    );
    $objectRemaining = max(0.0, (float)$indexBalance['adjusted'] - (float)$indexBalance['obligated'] - $pending);

    return [
        'allocation' => (float)$indexBalance['adjusted'],
        'obligated' => (float)$indexBalance['obligated'],
        'pending' => $pending,
        'remaining' => min($objectRemaining, (float)$categoryBalance['remaining']),
        'budgetBased' => false,
    ];
}

function obligation_request_index_balance(array $index): array
{
    $adjusted = (float)($index['appropriation'] ?? 0);
    foreach (($index['adjustments'] ?? []) as $adjustment) {
        $amount = (float)($adjustment['amount'] ?? 0);
        $adjusted += ($adjustment['direction'] ?? '') === 'LESS' ? -$amount : $amount;
    }
    $obligated = array_sum(array_map(static fn(array $item): float => (float)($item['amount'] ?? 0), $index['obligations'] ?? []));
    return ['adjusted' => max(0, $adjusted), 'obligated' => $obligated, 'remaining' => max(0, $adjusted - $obligated)];
}

/**
 * Sums office budget categories from Executive Budget entries and standalone OoEs, plus their requests.
 *
 * Budget entries store office names; resolving them here keeps encoder scoping based on the
 * stable office code rather than on a typed display name.
 */
function obligation_request_office_budget_totals(array $budgetRows, array $requests, array $augmentationNets = []): array
{
    $fields = [
        'PS' => 'psAmount',
        'MOOE' => 'mooeAmount',
        'FE' => 'feAmount',
        'CO' => 'coAmount',
    ];
    $totals = [];
    foreach ($budgetRows as $row) {
        $officeCode = trim((string)($row['officeCode'] ?? ''));
        if ($officeCode === '') {
            $officeCode = office_code_for_department(trim((string)($row['office'] ?? ''))) ?? '';
        }
        if ($officeCode === '') {
            continue;
        }
        if (!isset($totals[$officeCode])) {
            $totals[$officeCode] = [
                'officeCode' => $officeCode,
                'officeName' => aip_office_name($officeCode),
                'objects' => [],
                'lines' => array_fill_keys(array_keys($fields), [
                    'annualBudget' => 0.0,
                    'obligated' => 0.0,
                    'reserved' => 0.0,
                    'remaining' => 0.0,
                ]),
            ];
        }
        foreach ($fields as $line => $field) {
            $amount = max(0.0, (float)($row[$field] ?? 0));
            $totals[$officeCode]['lines'][$line]['annualBudget'] += $amount;
            $accountCode = trim((string)($row['accountCode'] ?? ''));
            $expense = trim((string)($row['expense'] ?? ''));
            if ($amount <= 0 || $accountCode === '' || $expense === '') {
                continue;
            }
            $objectId = hash('sha256', $line . "\0" . $accountCode . "\0" . $expense);
            if (!isset($totals[$officeCode]['objects'][$objectId])) {
                $totals[$officeCode]['objects'][$objectId] = [
                    'id' => $objectId,
                    'category' => $line,
                    'accountCode' => $accountCode,
                    'expense' => $expense,
                    'budgetEntryIds' => [],
                    'aipEntryIds' => [],
                    'hasUnlinkedBudget' => false,
                    'annualBudget' => 0.0,
                    'obligated' => 0.0,
                    'reserved' => 0.0,
                    'remaining' => 0.0,
                ];
            }
            $totals[$officeCode]['objects'][$objectId]['annualBudget'] += $amount;
            $budgetEntryId = trim((string)($row['budgetEntryId'] ?? ''));
            if ($budgetEntryId !== '') {
                $totals[$officeCode]['objects'][$objectId]['budgetEntryIds'][$budgetEntryId] = true;
            }
            $aipEntryId = trim((string)($row['aipEntryId'] ?? ''));
            if ($aipEntryId === '') {
                $totals[$officeCode]['objects'][$objectId]['hasUnlinkedBudget'] = true;
            } else {
                $totals[$officeCode]['objects'][$objectId]['aipEntryIds'][$aipEntryId] = true;
            }
        }
    }

    foreach ($requests as $request) {
        $officeCode = trim((string)($request['officeCode'] ?? ''));
        $line = strtoupper(trim((string)($request['expenseLine'] ?? '')));
        $status = strtoupper(trim((string)($request['status'] ?? '')));
        if (!isset($totals[$officeCode]['lines'][$line])) {
            continue;
        }
        if ($status === 'PENDING') {
            $totals[$officeCode]['lines'][$line]['reserved'] += max(0.0, (float)($request['amount'] ?? 0));
        } elseif (in_array($status, ['APPROVED', 'DISBURSED'], true)) {
            $totals[$officeCode]['lines'][$line]['obligated'] += max(0.0, (float)($request['amount'] ?? 0));
        }
        $accountCode = trim((string)($request['accountCode'] ?? ''));
        $expense = trim((string)($request['accountExpense'] ?? ''));
        if ($accountCode !== '' && $expense !== '') {
            $objectId = hash('sha256', $line . "\0" . $accountCode . "\0" . $expense);
            if (isset($totals[$officeCode]['objects'][$objectId])) {
                if ($status === 'PENDING') {
                    $totals[$officeCode]['objects'][$objectId]['reserved'] += max(0.0, (float)($request['amount'] ?? 0));
                } elseif (in_array($status, ['APPROVED', 'DISBURSED'], true)) {
                    $totals[$officeCode]['objects'][$objectId]['obligated'] += max(0.0, (float)($request['amount'] ?? 0));
                }
            }
        }
    }

    foreach ($totals as &$office) {
        foreach ($office['lines'] as &$line) {
            $line['remaining'] = max(0.0, $line['annualBudget'] - $line['obligated'] - $line['reserved']);
        }
        unset($line);
        foreach ($office['objects'] as &$object) {
            $categoryField = [
                'PS' => 'psAmount',
                'MOOE' => 'mooeAmount',
                'FE' => 'feAmount',
                'CO' => 'coAmount',
            ][$object['category']] ?? '';
            foreach (array_keys($object['budgetEntryIds']) as $budgetEntryId) {
                $object['annualBudget'] += (float)($augmentationNets[$budgetEntryId][$categoryField] ?? 0);
            }
            $object['remaining'] = max(0.0, $object['annualBudget'] - $object['obligated'] - $object['reserved']);
            $aipEntryIds = array_keys($object['aipEntryIds']);
            $object['aipEntryId'] = !$object['hasUnlinkedBudget'] && count($aipEntryIds) === 1
                ? $aipEntryIds[0]
                : null;
            unset($object['budgetEntryIds'], $object['aipEntryIds'], $object['hasUnlinkedBudget']);
        }
        unset($object);
        $office['objects'] = array_values($office['objects']);
    }
    unset($office);
    usort($totals, static fn(array $left, array $right): int => strnatcasecmp($left['officeName'], $right['officeName']));
    return array_values($totals);
}

function obligation_request_office_object_budget(
    array $officeBudget,
    string $expenseLine,
    string $accountCode,
    string $accountExpense
): ?array {
    foreach (($officeBudget['objects'] ?? []) as $object) {
        if (($object['category'] ?? '') === $expenseLine
            && ($object['accountCode'] ?? '') === $accountCode
            && ($object['expense'] ?? '') === $accountExpense) {
            return $object;
        }
    }
    return null;
}

function obligation_request_aip_object_budget(
    PDO $db,
    string $aipEntryId,
    int $fiscalYear,
    string $officeCode,
    string $expenseLine,
    string $accountCode,
    string $accountExpense
): array {
    $categoryColumn = [
        'PS' => 'personal_services',
        'MOOE' => 'maintenance_operating',
        'FE' => 'financial_expenses',
        'CO' => 'capital_outlay',
    ][$expenseLine] ?? null;
    if ($categoryColumn === null) {
        throw new ValidationException('Choose a valid expense line.');
    }

    if ($fiscalYear <= 0 || $officeCode === '') {
        $context = $db->prepare('SELECT fiscal_year, office_code FROM ledger_entries WHERE ledger_entry_identifier = ?');
        $context->execute([$aipEntryId]);
        $aipContext = $context->fetch();
        if ($aipContext) {
            $fiscalYear = (int)$aipContext['fiscal_year'];
            $officeCode = (string)$aipContext['office_code'];
        }
    }

    $budget = $db->prepare(
        'SELECT b.budget_entry_identifier AS budgetEntryId, b.' . $categoryColumn . ' AS annualBudget,
                b.expenditure_indexes AS expenditureIndexesJson
         FROM executive_budget_entries b
         INNER JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
         WHERE b.aip_entry_identifier = ? AND b.fiscal_year = ? AND l.office_code = ?
           AND b.account_code = ? AND b.budget_description = ?'
    );
    $budget->execute([$aipEntryId, $fiscalYear, $officeCode, $accountCode, $accountExpense]);
    $budgetRows = $budget->fetchAll();
    $annualBudget = 0.0;
    $indexedRecords = [];
    foreach ($budgetRows as $budgetRow) {
        $annualBudget += max(
            0.0,
            (float)$budgetRow['annualBudget'] + store_budget_augmentation_net(
                $db,
                (string)$budgetRow['budgetEntryId'],
                [
                    'PS' => 'psAmount',
                    'MOOE' => 'mooeAmount',
                    'FE' => 'feAmount',
                    'CO' => 'coAmount',
                ][$expenseLine],
                $fiscalYear
            )
        );
        $rawIndexes = $budgetRow['expenditureIndexesJson'];
        if ($rawIndexes === null || $rawIndexes === '') continue;
        $indexes = json_decode((string)$rawIndexes, true);
        if (!is_array($indexes)) {
            throw new RuntimeException('A linked Object of Expenditure has invalid saved index data.');
        }
        foreach ($indexes as $index) {
            if (($index['category'] ?? '') !== [
                'PS' => 'psAmount',
                'MOOE' => 'mooeAmount',
                'FE' => 'feAmount',
                'CO' => 'coAmount',
            ][$expenseLine]) {
                continue;
            }
            foreach (($index['transactions'] ?? []) as $transaction) {
                $indexedRecords[] = [
                    'date' => (string)($transaction['date'] ?? ''),
                    'obreNumber' => (string)($transaction['obreNumber'] ?? ''),
                    'description' => (string)($transaction['description'] ?? ''),
                    'amount' => max(0.0, (float)($transaction['amount'] ?? 0)),
                ];
            }
        }
    }

    $requests = $db->prepare(
        "SELECT request_date AS requestDate, obr_number AS obrNo, particulars, amount, status
         FROM obligation_requests
         WHERE aip_entry_identifier = ? AND fiscal_year = ? AND office_code = ?
           AND expense_line = ? AND account_code = ? AND account_expense = ?"
    );
    $requests->execute([$aipEntryId, $fiscalYear, $officeCode, $expenseLine, $accountCode, $accountExpense]);
    $recordKey = static function (string $date, string $obreNumber, float $amount, string $description): string {
        $identity = trim($obreNumber) !== '' ? strtolower(trim($obreNumber)) : strtolower(trim($description));
        return $date . '|' . $identity . '|' . number_format($amount, 2, '.', '');
    };
    $indexedKeys = [];
    $obligated = 0.0;
    foreach ($indexedRecords as $record) {
        $key = $recordKey($record['date'], $record['obreNumber'], $record['amount'], $record['description']);
        if (isset($indexedKeys[$key])) continue;
        $indexedKeys[$key] = true;
        $obligated += $record['amount'];
    }
    $reserved = 0.0;
    foreach ($requests->fetchAll() as $request) {
        $amount = max(0.0, (float)$request['amount']);
        $key = $recordKey(
            (string)$request['requestDate'],
            (string)$request['obrNo'],
            $amount,
            (string)$request['particulars']
        );
        if (isset($indexedKeys[$key])) continue;
        $indexedKeys[$key] = true;
        if (strtoupper((string)$request['status']) === 'PENDING') {
            $reserved += $amount;
        } elseif (in_array(strtoupper((string)$request['status']), ['APPROVED', 'DISBURSED'], true)) {
            $obligated += $amount;
        }
    }
    return [
        'annualBudget' => $annualBudget,
        'obligated' => $obligated,
        'reserved' => $reserved,
        'remaining' => max(0.0, $annualBudget - $obligated - $reserved),
    ];
}

function store_obligation_office_budgets(PDO $db, int $fiscalYear, ?string $officeScope = null, bool $forUpdate = false): array
{
    $budgetSql = 'SELECT budget_entry_identifier AS budgetEntryId, implementing_office AS office, budget_description AS expense, account_code AS accountCode, aip_entry_identifier AS aipEntryId, personal_services AS psAmount, maintenance_operating AS mooeAmount, financial_expenses AS feAmount, capital_outlay AS coAmount FROM executive_budget_entries WHERE fiscal_year = ? ORDER BY implementing_office, budget_entry_identifier';
    if ($forUpdate) {
        $budgetSql .= ' FOR UPDATE';
    }
    $budgets = $db->prepare($budgetSql);
    $budgets->execute([$fiscalYear]);
    $budgetRows = $budgets->fetchAll();

    $officeObjectSql = 'SELECT office_code AS officeCode, expense_line AS expenseLine,
                               account_code AS accountCode, account_expense AS expense,
                               annual_budget AS annualBudget
                        FROM office_expenditure_objects
                        WHERE fiscal_year = ?
                        ORDER BY office_code, expense_line, account_code, account_expense';
    if ($forUpdate) {
        $officeObjectSql .= ' FOR UPDATE';
    }
    $officeObjects = $db->prepare($officeObjectSql);
    $officeObjects->execute([$fiscalYear]);
    $officeObjectBudgetFields = [
        'PS' => 'psAmount',
        'MOOE' => 'mooeAmount',
        'FE' => 'feAmount',
        'CO' => 'coAmount',
    ];
    foreach ($officeObjects->fetchAll() as $object) {
        $field = $officeObjectBudgetFields[strtoupper((string)$object['expenseLine'])] ?? null;
        if ($field === null) {
            continue;
        }
        $budgetRows[] = [
            'officeCode' => (string)$object['officeCode'],
            'office' => aip_office_name((string)$object['officeCode']),
            'expense' => (string)$object['expense'],
            'accountCode' => (string)$object['accountCode'],
            'aipEntryId' => null,
            $field => (float)$object['annualBudget'],
        ];
    }
    $requestStatement = $db->prepare("SELECT office_code AS officeCode, expense_line AS expenseLine, account_code AS accountCode, account_expense AS accountExpense, amount, status FROM obligation_requests WHERE fiscal_year = ? AND status IN ('PENDING','APPROVED','DISBURSED')");
    $requestStatement->execute([$fiscalYear]);
    $totals = obligation_request_office_budget_totals(
        $budgetRows,
        $requestStatement->fetchAll(),
        store_budget_augmentation_nets($db, $fiscalYear)
    );
    if ($officeScope !== null) {
        $totals = array_values(array_filter($totals, static fn(array $office): bool => $office['officeCode'] === $officeScope));
    }
    return $totals;
}

function office_expenditure_object_type_details(string $expenseLine): array
{
    return [
        'PS' => ['label' => 'PS — Personal Services', 'indexCategory' => 'psAmount', 'spaSource' => null],
        'MOOE' => ['label' => 'MOOE — Maintenance and Other Operating Expenses', 'indexCategory' => 'mooeAmount', 'spaSource' => null],
        'FE' => ['label' => 'FE — Financial Expenses', 'indexCategory' => 'feAmount', 'spaSource' => null],
        'CO' => ['label' => 'CO — Capital Outlay', 'indexCategory' => 'coAmount', 'spaSource' => null],
        'DEVF' => ['label' => '20% Development Fund', 'indexCategory' => 'specialPurposeAmount', 'spaSource' => '20% Development Fund'],
        'LDRR' => ['label' => 'LDRRMF (5% Calamity)', 'indexCategory' => 'specialPurposeAmount', 'spaSource' => 'LDRRMF (5% Calamity)'],
        'GAD' => ['label' => 'GAD Fund', 'indexCategory' => 'specialPurposeAmount', 'spaSource' => 'GAD Fund'],
        'OTHR' => ['label' => 'Other Special Purpose Appropriation', 'indexCategory' => 'specialPurposeAmount', 'spaSource' => 'Other Special Purpose Appropriation'],
    ][strtoupper(trim($expenseLine))] ?? [];
}

function office_expenditure_object_spa_line_for_funding_source(string $fundingSource): ?string
{
    return [
        '20% Development Fund' => 'DEVF',
        'LDRRMF (5% Calamity)' => 'LDRR',
        'GAD Fund' => 'GAD',
        'Other Special Purpose Appropriation' => 'OTHR',
    ][trim($fundingSource)] ?? null;
}

function office_expenditure_object_resolve_line_and_source(string $expenseLine, string $fundingSource): ?array
{
    $normalizedLine = strtoupper(trim($expenseLine));
    $normalizedSource = trim($fundingSource);
    if ($normalizedLine === 'SPA') {
        $resolvedLine = office_expenditure_object_spa_line_for_funding_source($normalizedSource);
        if ($resolvedLine === null) {
            return null;
        }
        return ['expenseLine' => $resolvedLine, 'fundingSource' => $normalizedSource];
    }
    if (in_array($normalizedLine, ['DEVF', 'LDRR', 'GAD', 'OTHR'], true)) {
        $details = office_expenditure_object_type_details($normalizedLine);
        $expectedSource = (string)($details['spaSource'] ?? '');
        if ($expectedSource === '' || ($normalizedSource !== '' && $normalizedSource !== $expectedSource)) {
            return null;
        }
        return ['expenseLine' => $normalizedLine, 'fundingSource' => $expectedSource];
    }
    if (in_array($normalizedLine, ['PS', 'MOOE', 'FE', 'CO'], true)) {
        if (!aip_valid_funding_source($normalizedSource)
            || office_expenditure_object_spa_line_for_funding_source($normalizedSource) !== null) {
            return null;
        }
        return ['expenseLine' => $normalizedLine, 'fundingSource' => $normalizedSource];
    }
    return null;
}

function store_office_expenditure_objects(
    PDO $db,
    int $fiscalYear,
    ?string $officeScope = null,
    bool $includeAugmentations = true
): array
{
    $sql = 'SELECT o.office_expenditure_object_identifier AS id, o.fiscal_year AS fiscalYear,
                   o.office_code AS officeCode, d.office_name AS officeName,
                   o.expense_line AS category, o.funding_source AS fundingSource,
                   o.account_code AS accountCode,
                   o.account_expense AS accountExpense, o.aip_ref_office AS aipRefOffice,
                   o.annual_budget AS annualBudget,
                   o.expenditure_indexes AS expenditureIndexesJson,
                   o.revision, o.adopted_at AS adoptedAt, o.adopted_by AS adoptedBy,
                   o.created_at AS createdAt
            FROM office_expenditure_objects o
            INNER JOIN offices d ON d.office_code = o.office_code
            WHERE o.fiscal_year = ?';
    $params = [$fiscalYear];
    if ($officeScope !== null) {
        $sql .= ' AND o.office_code = ?';
        $params[] = $officeScope;
    }
    $sql .= ' ORDER BY d.office_name, o.expense_line, o.account_code, o.account_expense';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $objects = $statement->fetchAll();
    foreach ($objects as &$object) {
        $typeDetails = office_expenditure_object_type_details((string)$object['category']);
        if ($typeDetails === []) {
            throw new RuntimeException('An office Object of Expenditure has an invalid expenditure type.');
        }
        $rawIndexes = $object['expenditureIndexesJson'];
        $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
        if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)) {
            throw new RuntimeException('An office Object of Expenditure has invalid saved Index of Expenditure data.');
        }
        $object['expenditureIndexes'] = $indexes;
        $object['typeLabel'] = $typeDetails['label'];
        $object['spaSource'] = $typeDetails['spaSource'];
        $object['fundingSource'] = trim((string)$object['fundingSource'])
            ?: ($typeDetails['spaSource'] ?? 'General Fund');
        $object['id'] = (int)$object['id'];
        $object['fiscalYear'] = (int)$object['fiscalYear'];
        $object['revision'] = (int)$object['revision'];
        $object['adoptedBy'] = $object['adoptedBy'] === null ? null : (int)$object['adoptedBy'];
        $object['isAdopted'] = $object['adoptedAt'] !== null;
        unset($object['expenditureIndexesJson']);
    }
    unset($object);
    $augmentationRecords = [];
    if ($includeAugmentations) {
        foreach (store_budget_object_augmentations($db, $fiscalYear) as $augmentation) {
            if ($augmentation['lenderType'] === 'OFFICE') {
                $augmentationRecords[(string)$augmentation['lenderId']][] = $augmentation;
            }
            if ($augmentation['borrowerType'] === 'OFFICE') {
                $augmentationRecords[(string)$augmentation['borrowerId']][] = $augmentation;
            }
        }
    }
    foreach ($objects as &$object) {
        $object['budgetAugmentations'] = $augmentationRecords[(string)$object['id']] ?? [];
    }
    unset($object);
    return $objects;
}

function store_report_office_requests(PDO $db, int $fiscalYear, ?string $officeCode = null): array
{
    $sql = "SELECT office_code AS officeCode, expense_line AS expenseLine,
                   account_code AS accountCode, account_expense AS accountExpense,
                   request_date AS date, obr_number AS obreNumber, particulars, payee, amount
            FROM obligation_requests
            WHERE fiscal_year = ? AND status IN ('APPROVED','DISBURSED')
              AND (budget_basis = 'OFFICE_BUDGET' OR aip_entry_identifier IS NULL)";
    $params = [$fiscalYear];
    if ($officeCode !== null) {
        $sql .= ' AND office_code = ?';
        $params[] = $officeCode;
    }
    $sql .= ' ORDER BY office_code, expense_line, account_code, account_expense, request_date, obr_number';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function store_office_expenditure_object_update(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'obligation.request.create', 'Your role cannot edit an office Object of Expenditure.');
    $idValue = $payload['id'] ?? null;
    $id = is_int($idValue) ? (string)$idValue : (is_string($idValue) ? trim($idValue) : '');
    $baseRevision = $payload['baseRevision'] ?? null;
    $officeCode = is_string($payload['officeCode'] ?? null) ? trim($payload['officeCode']) : '';
    $expenseLine = is_string($payload['expenseLine'] ?? null) ? strtoupper(trim($payload['expenseLine'])) : '';
    $fundingSource = is_string($payload['fundingSource'] ?? null) ? trim($payload['fundingSource']) : '';
    $accountCode = is_string($payload['accountCode'] ?? null) ? trim($payload['accountCode']) : '';
    $aipRefOfficeValue = $payload['aipRefOffice'] ?? '';
    if (!is_string($aipRefOfficeValue)) {
        throw new ValidationException('AIP Ref / Office must be text.');
    }
    $aipRefOffice = trim($aipRefOfficeValue);
    $accountExpense = is_string($payload['accountExpense'] ?? null) ? trim($payload['accountExpense']) : '';
    $annualBudgetValue = $payload['annualBudget'] ?? null;
    $resolvedType = office_expenditure_object_resolve_line_and_source($expenseLine, $fundingSource);
    $expenseLine = $resolvedType['expenseLine'] ?? '';
    $fundingSource = $resolvedType['fundingSource'] ?? '';
    $typeDetails = office_expenditure_object_type_details($expenseLine);
    if (!preg_match('/^[1-9][0-9]{0,19}$/', $id)
        || !is_int($baseRevision) || $baseRevision < 1
        || $officeCode === '' || !aip_valid_office_code($officeCode)
        || $resolvedType === null
        || $typeDetails === []
        || !aip_valid_funding_source($fundingSource)
        || $accountCode === '' || strlen($accountCode) > 80
        || $accountExpense === '' || strlen($accountExpense) > 240
        || !aip_amount_is_valid($annualBudgetValue)
        || (float)$annualBudgetValue <= 0
        || abs((float)$annualBudgetValue - round((float)$annualBudgetValue, 2)) > 0.000001) {
        throw new ValidationException('Enter valid office Object of Expenditure details and annual budget.');
    }
    if (strlen($aipRefOffice) > 160) {
        throw new ValidationException('AIP Ref / Office must not exceed 160 characters.');
    }
    $annualBudget = number_format((float)$annualBudgetValue, 2, '.', '');
    $expectedCategory = $typeDetails['indexCategory'];

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, office_code, expense_line, funding_source, account_code, account_expense,
                    annual_budget, expenditure_indexes, revision, adopted_at
             FROM office_expenditure_objects
             WHERE office_expenditure_object_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $object = $lock->fetch();
        if (!$object) {
            throw new ValidationException('Office Object of Expenditure was not found. Reload and try again.', 404);
        }
        if ($object['adopted_at'] !== null) {
            throw new ValidationException('This approved and adopted office object is locked and cannot be edited.', 403);
        }
        if ((int)$object['revision'] !== $baseRevision) {
            throw new ConflictException('This office object changed before it was saved. Reload and try again.');
        }
        assert_fiscal_year_open($db, (int)$object['fiscal_year']);
        if ((string)($user['role'] ?? '') === 'ENCODER'
            && (!aip_office_matches($user, (string)$object['office_code'])
                || !aip_office_matches($user, $officeCode))) {
            throw new ValidationException('You can edit objects only for your assigned office.', 403);
        }

        $rawIndexes = $object['expenditure_indexes'];
        $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
        if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)) {
            throw new RuntimeException('The saved office Object of Expenditure index is invalid.');
        }
        foreach ($indexes as &$index) {
            $index['accountCode'] = $accountCode;
            $index['expense'] = $accountExpense;
            $index['category'] = $expectedCategory;
        }
        unset($index);
        $indexesJson = json_encode($indexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($indexesJson)) {
            throw new RuntimeException('The office Object of Expenditure index could not be encoded.');
        }

        $revision = $baseRevision + 1;
        $save = $db->prepare(
            'UPDATE office_expenditure_objects
             SET office_code = ?, expense_line = ?, funding_source = ?, account_code = ?, aip_ref_office = ?, account_expense = ?,
                 annual_budget = ?, expenditure_indexes = ?, revision = ?
             WHERE office_expenditure_object_identifier = ? AND revision = ?'
        );
        $save->execute([
            $officeCode,
            $expenseLine,
            $fundingSource,
            $accountCode,
            $aipRefOffice !== '' ? $aipRefOffice : null,
            $accountExpense,
            $annualBudget,
            $indexesJson,
            $revision,
            $id,
            $baseRevision,
        ]);
        if ($save->rowCount() !== 1) {
            throw new ConflictException('This office object changed while it was being saved. Reload and try again.');
        }

        $officeName = aip_office_name($officeCode);
        add_audit(
            $db,
            $user,
            'UPDATE_OFFICE_EXPENDITURE_OBJECT',
            $id,
            'Updated ' . $typeDetails['label'] . ' office Object of Expenditure "' . $accountExpense . '" (' . $accountCode . ') for '
                . $officeName . ' in FY ' . (int)$object['fiscal_year']
                . ' with annual budget ' . $annualBudget . '.'
                . ' Funding source: ' . $fundingSource . '.'
                . ($aipRefOffice !== '' ? ' AIP Ref / Office: ' . $aipRefOffice . '.' : '')
        );
        record_ledger_event($db, 'budget', 'office-object-' . $id, $revision, (int)$user['id'], (string)$user['name'], [
            'officeObjectId' => (int)$id,
            'officeCode' => $officeCode,
            'expenseLine' => $expenseLine,
            'fundingSource' => $fundingSource,
            'spaSource' => $typeDetails['spaSource'],
            'accountCode' => $accountCode,
            'aipRefOffice' => $aipRefOffice,
            'accountExpense' => $accountExpense,
            'annualBudget' => $annualBudget,
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ]);
        $db->commit();
        return [
            'id' => (int)$id,
            'fiscalYear' => (int)$object['fiscal_year'],
            'officeCode' => $officeCode,
            'officeName' => $officeName,
            'category' => $expenseLine,
            'typeLabel' => $typeDetails['label'],
            'spaSource' => $typeDetails['spaSource'],
            'fundingSource' => $fundingSource,
            'accountCode' => $accountCode,
            'aipRefOffice' => $aipRefOffice,
            'accountExpense' => $accountExpense,
            'annualBudget' => $annualBudget,
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($exception instanceof PDOException && (int)($exception->errorInfo[1] ?? 0) === 1062) {
            throw new ValidationException('An object with these details already exists for this office and fiscal year.', 409);
        }
        throw $exception;
    }
}

function store_office_expenditure_object_adopt(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'budget.adopt', 'Your role cannot approve or adopt office Objects of Expenditure.');
    $idValue = $payload['id'] ?? null;
    $id = is_int($idValue) ? (string)$idValue : (is_string($idValue) ? trim($idValue) : '');
    $baseRevision = $payload['baseRevision'] ?? null;
    if (!preg_match('/^[1-9][0-9]{0,19}$/', $id)
        || !is_int($baseRevision) || $baseRevision < 1) {
        throw new ValidationException('Choose a valid office Object of Expenditure to adopt.');
    }

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, office_code, expense_line, funding_source, account_code, account_expense,
                    annual_budget, expenditure_indexes, revision, adopted_at
             FROM office_expenditure_objects
             WHERE office_expenditure_object_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $object = $lock->fetch();
        if (!$object) {
            throw new ValidationException('Office Object of Expenditure was not found. Reload the dashboard and try again.', 404);
        }
        $year = (int)$object['fiscal_year'];
        if ($year !== store_active_fiscal_year($db)) {
            throw new ValidationException('Only office objects in the active Proposed Budget Year can be approved and adopted.', 403);
        }
        assert_fiscal_year_open($db, $year);
        if ((int)$object['revision'] !== $baseRevision) {
            throw new ConflictException('This office object changed before adoption. Reload the dashboard and try again.');
        }
        if ($object['adopted_at'] !== null) {
            throw new ConflictException('This office object has already been adopted.');
        }
        $rawIndexes = $object['expenditure_indexes'];
        $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
        if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)) {
            throw new RuntimeException('The saved office Object of Expenditure index is invalid.');
        }

        $revision = $baseRevision + 1;
        $adopt = $db->prepare(
            'UPDATE office_expenditure_objects
             SET adopted_at = CURRENT_TIMESTAMP, adopted_by = ?, revision = ?
             WHERE office_expenditure_object_identifier = ? AND revision = ? AND adopted_at IS NULL'
        );
        $adopt->execute([(int)$user['id'], $revision, $id, $baseRevision]);
        if ($adopt->rowCount() !== 1) {
            throw new ConflictException('This office object changed while being adopted. Reload the dashboard and try again.');
        }

        $officeName = aip_office_name((string)$object['office_code']);
        $typeDetails = office_expenditure_object_type_details((string)$object['expense_line']);
        add_audit(
            $db,
            $user,
            'ADOPT_OFFICE_EXPENDITURE_OBJECT',
            $id,
            'Approved and adopted ' . ($typeDetails['label'] ?? (string)$object['expense_line'])
                . ' office Object of Expenditure "' . (string)$object['account_expense'] . '" ('
                . (string)$object['account_code'] . ') for ' . $officeName . ' in FY ' . $year
                . '. Funding source: ' . (string)$object['funding_source']
                . '. Budget details and existing index allocations are locked.'
        );
        record_ledger_event($db, 'budget', 'office-object-' . $id, $revision, (int)$user['id'], (string)$user['name'], [
            'officeObjectId' => (int)$id,
            'adopted' => true,
            'officeCode' => (string)$object['office_code'],
            'expenseLine' => (string)$object['expense_line'],
            'fundingSource' => (string)$object['funding_source'],
            'accountCode' => (string)$object['account_code'],
            'accountExpense' => (string)$object['account_expense'],
            'annualBudget' => (string)$object['annual_budget'],
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ]);
        $db->commit();
        return ['id' => (int)$id, 'revision' => $revision, 'adopted' => true];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_office_expenditure_object_delete(PDO $db, array $user, array $payload): void
{
    aip_require($user, 'obligation.request.create', 'Your role cannot delete an office Object of Expenditure.');
    $idValue = $payload['id'] ?? null;
    $id = is_int($idValue) ? (string)$idValue : (is_string($idValue) ? trim($idValue) : '');
    $baseRevision = $payload['baseRevision'] ?? null;
    if (!preg_match('/^[1-9][0-9]{0,19}$/', $id)
        || !is_int($baseRevision) || $baseRevision < 1) {
        throw new ValidationException('Choose a valid office Object of Expenditure to delete.');
    }

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, office_code, expense_line, funding_source, account_code, account_expense,
                    annual_budget, expenditure_indexes, revision, adopted_at
             FROM office_expenditure_objects
             WHERE office_expenditure_object_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $object = $lock->fetch();
        if (!$object) {
            throw new ValidationException('Office Object of Expenditure was not found. Reload and try again.', 404);
        }
        if ($object['adopted_at'] !== null) {
            aip_require($user, 'budget.write', 'Only budget administrators can delete approved and adopted office objects.');
        }
        if ((int)$object['revision'] !== $baseRevision) {
            throw new ConflictException('This office object changed before it was deleted. Reload and try again.');
        }
        assert_fiscal_year_open($db, (int)$object['fiscal_year']);
        if ((string)($user['role'] ?? '') === 'ENCODER'
            && !aip_office_matches($user, (string)$object['office_code'])) {
            throw new ValidationException('You can delete objects only for your assigned office.', 403);
        }
        $augmentationCount = $db->prepare(
            'SELECT COUNT(*) FROM budget_object_augmentations
             WHERE (lender_type = \'OFFICE\' AND lender_office_expenditure_object_identifier = ?)
                OR (borrower_type = \'OFFICE\' AND borrower_office_expenditure_object_identifier = ?)'
        );
        $augmentationCount->execute([$id, $id]);
        if ((int)$augmentationCount->fetchColumn() > 0) {
            throw new ConflictException('This office object has budget augmenting history. Resolve its transfers before deleting the object.');
        }
        $rawIndexes = $object['expenditure_indexes'];
        $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
        if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)) {
            throw new RuntimeException('The saved office Object of Expenditure index is invalid.');
        }

        $revision = (int)$object['revision'] + 1;
        add_audit(
            $db,
            $user,
            'DELETE_OFFICE_EXPENDITURE_OBJECT',
            $id,
            'Deleted ' . ($object['adopted_at'] !== null ? 'approved and adopted ' : '')
                . 'office Object of Expenditure "' . (string)$object['account_expense'] . '" ('
                . (string)$object['account_code'] . ') for ' . aip_office_name((string)$object['office_code'])
                . ' in FY ' . (int)$object['fiscal_year'] . ', including its annual budget and '
                . count($indexes) . ' index record(s).'
        );
        record_ledger_event($db, 'budget', 'office-object-' . $id, $revision, (int)$user['id'], (string)$user['name'], [
            'officeObjectId' => (int)$id,
            'officeCode' => (string)$object['office_code'],
            'expenseLine' => (string)$object['expense_line'],
            'fundingSource' => (string)$object['funding_source'],
            'spaSource' => office_expenditure_object_type_details((string)$object['expense_line'])['spaSource'] ?? null,
            'accountCode' => (string)$object['account_code'],
            'accountExpense' => (string)$object['account_expense'],
            'annualBudget' => (string)$object['annual_budget'],
            'expenditureIndexes' => $indexes,
            'deleted' => true,
            'revision' => $revision,
        ]);
        $delete = $db->prepare(
            'DELETE FROM office_expenditure_objects
             WHERE office_expenditure_object_identifier = ? AND revision = ?'
        );
        $delete->execute([$id, $baseRevision]);
        if ($delete->rowCount() !== 1) {
            throw new ConflictException('This office object changed while it was being deleted. Reload and try again.');
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_office_expenditure_object_index_save(PDO $db, array $user, array $payload): array
{
    aip_require($user, 'obligation.request.create', 'Your role cannot update an office Object of Expenditure index.');
    $idValue = $payload['id'] ?? null;
    $id = is_int($idValue) ? (string)$idValue : (is_string($idValue) ? trim($idValue) : '');
    $baseRevision = $payload['baseRevision'] ?? null;
    $annualBudgetValue = $payload['annualBudget'] ?? null;
    $indexes = $payload['indexes'] ?? null;
    if (!preg_match('/^[1-9][0-9]{0,19}$/', $id)
        || !is_int($baseRevision) || $baseRevision < 1
        || !aip_amount_is_valid($annualBudgetValue)
        || (float)$annualBudgetValue <= 0
        || abs((float)$annualBudgetValue - round((float)$annualBudgetValue, 2)) > 0.000001
        || !valid_expenditure_indexes($indexes, null, true, true)) {
        throw new ValidationException('Check the annual budget and Index of Expenditure entries.');
    }
    $annualBudget = number_format((float)$annualBudgetValue, 2, '.', '');

    $sources = [];
    $transactions = [];
    $transactionCount = 0;
    foreach ($indexes as $index) {
        if (abs((float)$index['appropriation'] - round((float)$index['appropriation'], 2)) > 0.000001) {
            throw new ValidationException('Index appropriations must use no more than two decimal places.');
        }
        if (isset($sources[$index['source']])) {
            throw new ValidationException('Each Index of Expenditure must have a unique record identifier.');
        }
        $sources[$index['source']] = true;
        $transactionCount += count($index['transactions']);
        foreach ($index['transactions'] as $transaction) {
            if (trim((string)$transaction['obreNumber']) === '') {
                throw new ValidationException('Enter an ObRe number for each indexed obligation.');
            }
            $key = hash(
                'sha256',
                (string)$transaction['date'] . '|'
                    . strtolower(trim((string)$transaction['obreNumber'])) . '|'
                    . strtolower(trim((string)$transaction['description'])) . '|'
                    . number_format((float)$transaction['amount'], 2, '.', '')
            );
            if (isset($transactions[$key])) {
                throw new ValidationException('An identical obligation transaction is already recorded for this office object.');
            }
            $transactions[$key] = true;
        }
    }
    if ($transactionCount > 2000) {
        throw new ValidationException('An office object cannot have more than 2,000 indexed obligation transactions.');
    }

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, office_code, expense_line, account_code, account_expense,
                    annual_budget, adopted_at,
                    expenditure_indexes, revision
             FROM office_expenditure_objects
             WHERE office_expenditure_object_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $object = $lock->fetch();
        if (!$object) {
            throw new ValidationException('Office Object of Expenditure was not found. Reload and try again.', 404);
        }
        if ((int)$object['revision'] !== $baseRevision) {
            throw new ConflictException('This office object changed before its index was saved. Reload and try again.');
        }
        assert_fiscal_year_open($db, (int)$object['fiscal_year']);
        if ((string)($user['role'] ?? '') === 'ENCODER'
            && !aip_office_matches($user, (string)$object['office_code'])) {
            throw new ValidationException('You can update indexes only for your assigned office.', 403);
        }

        $typeDetails = office_expenditure_object_type_details((string)$object['expense_line']);
        $expectedCategory = $typeDetails['indexCategory'] ?? '';
        foreach ($indexes as $index) {
            if ($index['accountCode'] !== (string)$object['account_code']
                || $index['expense'] !== (string)$object['account_expense']
                || $index['category'] !== $expectedCategory) {
                throw new ValidationException('Index records must match this office object\'s account code, description, and expenditure type.');
            }
        }
        $existingIndexes = $object['expenditure_indexes'] === null || $object['expenditure_indexes'] === ''
            ? []
            : json_decode((string)$object['expenditure_indexes'], true);
        if (!is_array($existingIndexes) || !valid_expenditure_indexes($existingIndexes, null, true, true)) {
            throw new RuntimeException('The saved office Object of Expenditure index is invalid.');
        }
        if ($object['adopted_at'] !== null) {
            if ((int)round($annualBudget * 100) !== (int)round((float)$object['annual_budget'] * 100)) {
                throw new ValidationException('The annual budget of an adopted office object cannot be changed.');
            }
            $submittedBySource = [];
            foreach ($indexes as $index) {
                $submittedBySource[$index['source']] = $index;
            }
            $existingBySource = [];
            $mergedIndexes = array_values($existingIndexes);
            $addedTransactions = 0;
            $transactionKey = static fn(array $transaction): string => hash(
                'sha256',
                (string)$transaction['date'] . '|'
                    . strtolower(trim((string)$transaction['obreNumber'])) . '|'
                    . strtolower(trim((string)$transaction['description'])) . '|'
                    . number_format((float)$transaction['amount'], 2, '.', '')
            );
            foreach ($existingIndexes as $position => $savedIndex) {
                $source = (string)$savedIndex['source'];
                $existingBySource[$source] = true;
                $submittedIndex = $submittedBySource[$source] ?? null;
                $sameAllocation = is_array($submittedIndex)
                    && (string)$savedIndex['accountCode'] === (string)$submittedIndex['accountCode']
                    && (string)$savedIndex['expense'] === (string)$submittedIndex['expense']
                    && (string)$savedIndex['category'] === (string)$submittedIndex['category']
                    && (int)round((float)$savedIndex['appropriation'] * 100)
                        === (int)round((float)$submittedIndex['appropriation'] * 100)
                    && (string)($savedIndex['cpdoExcelReference'] ?? '')
                        === (string)($submittedIndex['cpdoExcelReference'] ?? '');
                if (!$sameAllocation) {
                    throw new ValidationException('An adopted Index of Expenditure allocation cannot be changed or removed.');
                }

                $savedTransactions = [];
                foreach ($savedIndex['transactions'] as $transaction) {
                    $savedTransactions[$transactionKey($transaction)] = true;
                }
                $submittedTransactions = [];
                foreach ($submittedIndex['transactions'] as $transaction) {
                    $key = $transactionKey($transaction);
                    $submittedTransactions[$key] = true;
                    if (!isset($savedTransactions[$key])) {
                        $mergedIndexes[$position]['transactions'][] = $transaction;
                        $addedTransactions++;
                    }
                }
                foreach ($savedTransactions as $key => $_) {
                    if (!isset($submittedTransactions[$key])) {
                        throw new ValidationException('Saved adopted obligation transactions cannot be changed or removed.');
                    }
                }
            }

            $newIndexAppropriation = 0;
            foreach ($indexes as $index) {
                if (isset($existingBySource[$index['source']])) {
                    continue;
                }
                if ($index['transactions'] === []) {
                    throw new ValidationException('Each new adopted index must include an obligation transaction.');
                }
                $newIndexAppropriation += (int)round((float)$index['appropriation'] * 100);
                $mergedIndexes[] = $index;
                $addedTransactions += count($index['transactions']);
            }
            if ($addedTransactions <= 0) {
                throw new ValidationException('Add a new index or obligation transaction to the adopted office object.');
            }
            if ($newIndexAppropriation > 0) {
                $effectiveBudget = (int)round((float)$object['annual_budget'] * 100);
                if (in_array($expectedCategory, ['mooeAmount', 'feAmount', 'coAmount'], true)) {
                    $effectiveBudget += (int)round(store_office_object_augmentation_net(
                        $db,
                        $id,
                        $expectedCategory,
                        (int)$object['fiscal_year']
                    ) * 100);
                }
                $existingAppropriation = 0;
                foreach ($existingIndexes as $savedIndex) {
                    $existingAppropriation += (int)round((float)$savedIndex['appropriation'] * 100);
                }
                if ($existingAppropriation + $newIndexAppropriation > $effectiveBudget) {
                    throw new ValidationException('The new adopted index exceeds the remaining budget allocation.');
                }
            }
            $indexes = $mergedIndexes;
        }

        $indexesJson = json_encode($indexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($indexesJson)) {
            throw new RuntimeException('The office Object of Expenditure index could not be encoded.');
        }
        $revision = $baseRevision + 1;
        $save = $db->prepare(
            'UPDATE office_expenditure_objects
             SET annual_budget = ?, expenditure_indexes = ?, revision = ?
             WHERE office_expenditure_object_identifier = ? AND revision = ?'
        );
        $save->execute([$annualBudget, $indexesJson, $revision, $id, $baseRevision]);
        if ($save->rowCount() !== 1) {
            throw new ConflictException('This office object changed while its index was being saved. Reload and try again.');
        }

        $officeName = aip_office_name((string)$object['office_code']);
        add_audit(
            $db,
            $user,
            'UPDATE_OFFICE_EXPENDITURE_OBJECT_INDEX',
            $id,
            'Updated Index of Expenditure records for "' . (string)$object['account_expense']
                . '" (' . (string)$object['account_code'] . ') at ' . $officeName
                . ' in FY ' . (int)$object['fiscal_year'] . '; annual budget ' . $annualBudget . '.'
        );
        record_ledger_event($db, 'budget', 'office-object-' . $id, $revision, (int)$user['id'], (string)$user['name'], [
            'officeObjectId' => (int)$id,
            'annualBudget' => $annualBudget,
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ]);
        $db->commit();
        return ['id' => (int)$id, 'revision' => $revision, 'annualBudget' => $annualBudget, 'expenditureIndexes' => $indexes];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_office_expenditure_object_index_transaction_edit(PDO $db, array $user, array $payload): array
{
    $idValue = $payload['id'] ?? null;
    $id = is_int($idValue) ? (string)$idValue : (is_string($idValue) ? trim($idValue) : '');
    $indexPosition = $payload['indexPosition'] ?? null;
    $transactionPosition = $payload['transactionPosition'] ?? null;
    $indexSource = $payload['indexSource'] ?? null;
    $baseRevision = $payload['baseRevision'] ?? null;
    $transaction = $payload['transaction'] ?? null;
    if (!preg_match('/^[1-9][0-9]{0,19}$/', $id)
        || !is_int($indexPosition) || $indexPosition < 0
        || !is_int($transactionPosition) || $transactionPosition < 0
        || !is_string($indexSource) || trim($indexSource) === '' || strlen($indexSource) > 160
        || !is_int($baseRevision) || $baseRevision < 1
        || !is_array($transaction)) {
        throw new ValidationException('Choose a valid office Object of Expenditure transaction to edit.');
    }

    $date = $transaction['date'] ?? null;
    $obreNumber = $transaction['obreNumber'] ?? null;
    $description = $transaction['description'] ?? null;
    $amountValue = $transaction['amount'] ?? null;
    if (!is_string($date) || ($date !== '' && !valid_iso_date($date))
        || !is_string($obreNumber) || trim($obreNumber) === '' || strlen($obreNumber) > 80
        || !is_string($description) || trim($description) === '' || strlen($description) > 1000
        || !is_numeric($amountValue) || !is_finite((float)$amountValue)
        || (float)$amountValue <= 0 || (float)$amountValue > 9999999999999.99
        || abs((float)$amountValue - round((float)$amountValue, 2)) > 0.000001) {
        throw new ValidationException('Enter a valid ObRe number, description, and positive obligation amount. The date is optional.');
    }
    $replacement = [
        'date' => $date,
        'obreNumber' => trim($obreNumber),
        'description' => trim($description),
        'amount' => number_format((float)$amountValue, 2, '.', ''),
    ];

    $db->beginTransaction();
    try {
        $lock = $db->prepare(
            'SELECT fiscal_year, office_code, expense_line, account_code, account_expense,
                    annual_budget, expenditure_indexes, revision, adopted_at
             FROM office_expenditure_objects
             WHERE office_expenditure_object_identifier = ?
             FOR UPDATE'
        );
        $lock->execute([$id]);
        $object = $lock->fetch();
        if (!$object) {
            throw new ValidationException('Office Object of Expenditure was not found. Reload and try again.', 404);
        }
        if ($object['adopted_at'] !== null) {
            aip_require($user, 'budget.write', 'Only budget administrators can edit adopted office Object of Expenditure records.');
        } else {
            aip_require($user, 'obligation.request.create', 'Your role cannot edit office Object of Expenditure records.');
        }
        if ((int)$object['revision'] !== $baseRevision) {
            throw new ConflictException('This office object changed before the transaction could be edited. Reload and try again.');
        }
        assert_fiscal_year_open($db, (int)$object['fiscal_year']);
        if ((string)($user['role'] ?? '') === 'ENCODER'
            && !aip_office_matches($user, (string)$object['office_code'])) {
            throw new ValidationException('You can edit transactions only for your assigned office.', 403);
        }

        $rawIndexes = $object['expenditure_indexes'];
        $indexes = $rawIndexes === null || $rawIndexes === '' ? [] : json_decode((string)$rawIndexes, true);
        if (!is_array($indexes) || !valid_expenditure_indexes($indexes, null, true, true)
            || !isset($indexes[$indexPosition])
            || (string)($indexes[$indexPosition]['source'] ?? '') !== $indexSource
            || !isset($indexes[$indexPosition]['transactions'][$transactionPosition])) {
            throw new ConflictException('The saved office Object of Expenditure transaction could not be found. Reload and try again.');
        }

        $previous = $indexes[$indexPosition]['transactions'][$transactionPosition];
        $indexes[$indexPosition]['transactions'][$transactionPosition] = $replacement;
        foreach ($indexes as $candidateIndexPosition => $candidateIndex) {
            foreach (($candidateIndex['transactions'] ?? []) as $candidateTransactionPosition => $candidateTransaction) {
                if ($candidateIndexPosition === $indexPosition
                    && $candidateTransactionPosition === $transactionPosition) {
                    continue;
                }
                if ((string)($candidateTransaction['date'] ?? '') === $replacement['date']
                    && strcasecmp(trim((string)($candidateTransaction['obreNumber'] ?? '')), $replacement['obreNumber']) === 0
                    && strcasecmp(trim((string)($candidateTransaction['description'] ?? '')), $replacement['description']) === 0
                    && (int)round((float)($candidateTransaction['amount'] ?? 0) * 100)
                        === (int)round((float)$replacement['amount'] * 100)) {
                    throw new ValidationException('An identical obligation transaction is already recorded for this office object.');
                }
            }
        }
        if (!valid_expenditure_indexes($indexes, null, true, true)) {
            throw new ValidationException('The edited office Object of Expenditure transaction is invalid.');
        }
        $indexesJson = json_encode($indexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($indexesJson)) {
            throw new RuntimeException('The edited office Object of Expenditure transaction could not be encoded.');
        }

        $revision = $baseRevision + 1;
        $save = $db->prepare(
            'UPDATE office_expenditure_objects
             SET expenditure_indexes = ?, revision = ?
             WHERE office_expenditure_object_identifier = ? AND revision = ?'
        );
        $save->execute([$indexesJson, $revision, $id, $baseRevision]);
        if ($save->rowCount() !== 1) {
            throw new ConflictException('This office object changed while the transaction was being edited. Reload and try again.');
        }
        add_audit(
            $db,
            $user,
            'EDIT_OFFICE_OBJECT_INDEX_TRANSACTION',
            $id,
            'Edited an Index of Expenditure obligation record for "' . (string)$object['account_expense']
                . '" (' . (string)$object['account_code'] . ') at ' . aip_office_name((string)$object['office_code'])
                . ', FY ' . (int)$object['fiscal_year'] . '. Previous ObRe '
                . (string)($previous['obreNumber'] ?? '') . ' dated ' . (string)($previous['date'] ?? '')
                . '; updated ObRe ' . $replacement['obreNumber'] . ' dated ' . $replacement['date'] . '.'
        );
        record_ledger_event($db, 'budget', 'office-object-' . $id, $revision, (int)$user['id'], (string)$user['name'], [
            'officeObjectId' => (int)$id,
            'expenditureIndexes' => $indexes,
            'revision' => $revision,
        ]);
        $db->commit();
        return ['id' => (int)$id, 'revision' => $revision, 'expenditureIndexes' => $indexes];
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_office_expenditure_object_create(PDO $db, array $user, array $payload, int $fiscalYear): array
{
    aip_require($user, 'obligation.request.create', 'Your role cannot create an office expenditure object.');

    $officeCode = is_string($payload['officeCode'] ?? null) ? trim($payload['officeCode']) : '';
    $expenseLine = is_string($payload['expenseLine'] ?? null) ? strtoupper(trim($payload['expenseLine'])) : '';
    $fundingSource = is_string($payload['fundingSource'] ?? null) ? trim($payload['fundingSource']) : '';
    $accountCode = is_string($payload['accountCode'] ?? null) ? trim($payload['accountCode']) : '';
    $aipRefOfficeValue = $payload['aipRefOffice'] ?? '';
    if (!is_string($aipRefOfficeValue)) {
        throw new ValidationException('AIP Ref / Office must be text.');
    }
    $aipRefOffice = trim($aipRefOfficeValue);
    $accountExpense = is_string($payload['accountExpense'] ?? null) ? trim($payload['accountExpense']) : '';
    $annualBudgetValue = $payload['annualBudget'] ?? null;
    $resolvedType = office_expenditure_object_resolve_line_and_source($expenseLine, $fundingSource);
    $expenseLine = $resolvedType['expenseLine'] ?? '';
    $fundingSource = $resolvedType['fundingSource'] ?? '';
    $typeDetails = office_expenditure_object_type_details($expenseLine);
    if ($officeCode === '' || !aip_valid_office_code($officeCode)) {
        throw new ValidationException('Choose an office from the official office list.');
    }
    if ($resolvedType === null || $typeDetails === []) {
        throw new ValidationException('Choose a valid type of expenditure and matching funding source.');
    }
    if (!aip_valid_funding_source($fundingSource)) {
        throw new ValidationException('Choose a valid funding source.');
    }
    if ($accountCode === '' || strlen($accountCode) > 80
        || $accountExpense === '' || strlen($accountExpense) > 240) {
        throw new ValidationException('Enter an account code (up to 80 characters) and object description (up to 240 characters).');
    }
    if (strlen($aipRefOffice) > 160) {
        throw new ValidationException('AIP Ref / Office must not exceed 160 characters.');
    }
    if (!aip_amount_is_valid($annualBudgetValue)
        || (float)$annualBudgetValue <= 0
        || abs((float)$annualBudgetValue - round((float)$annualBudgetValue, 2)) > 0.000001) {
        throw new ValidationException('Enter a valid positive annual budget with no more than two decimal places.');
    }
    $annualBudget = number_format((float)$annualBudgetValue, 2, '.', '');
    if ((string)($user['role'] ?? '') === 'ENCODER' && !aip_office_matches($user, $officeCode)) {
        throw new ValidationException('You can create objects only for your assigned office.', 403);
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        assert_fiscal_year_open($db, $fiscalYear);
        $insert = $db->prepare(
            'INSERT INTO office_expenditure_objects
                (fiscal_year, office_code, expense_line, funding_source, account_code, aip_ref_office, account_expense, annual_budget, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $fiscalYear,
            $officeCode,
            $expenseLine,
            $fundingSource,
            $accountCode,
            $aipRefOffice !== '' ? $aipRefOffice : null,
            $accountExpense,
            $annualBudget,
            (int)($user['id'] ?? 0),
        ]);

        $object = $db->prepare(
            'SELECT office_expenditure_object_identifier AS id, fiscal_year AS fiscalYear,
                    office_code AS officeCode, expense_line AS category, funding_source AS fundingSource,
                    account_code AS accountCode,
                    aip_ref_office AS aipRefOffice, account_expense AS accountExpense,
                    annual_budget AS annualBudget
             FROM office_expenditure_objects WHERE office_expenditure_object_identifier = ?'
        );
        $object->execute([(int)$db->lastInsertId()]);
        $created = $object->fetch();
        if (!is_array($created)) {
            throw new RuntimeException('The office expenditure object was saved but could not be loaded.');
        }
        $created['officeName'] = aip_office_name($officeCode);
        $created['typeLabel'] = $typeDetails['label'];
        $created['spaSource'] = $typeDetails['spaSource'];
        $created['fundingSource'] = $fundingSource;
        $created['id'] = (int)$created['id'];
        $created['fiscalYear'] = (int)$created['fiscalYear'];
        add_audit(
            $db,
            $user,
            'CREATE_OFFICE_EXPENDITURE_OBJECT',
            (string)$created['id'],
            'Created ' . $typeDetails['label'] . ' object "' . $accountExpense . '" (' . $accountCode . ') for '
                . $created['officeName'] . ' in ' . $fiscalYear . ' with annual budget ' . $annualBudget . '.'
                . ' Funding source: ' . $fundingSource . '.'
                . ($aipRefOffice !== '' ? ' AIP Ref / Office: ' . $aipRefOffice . '.' : '')
        );
        if ($ownsTransaction) {
            $db->commit();
        }
        return $created;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        if ($exception instanceof PDOException && (int)($exception->errorInfo[1] ?? 0) === 1062) {
            throw new ValidationException('An object with these details already exists for this office and fiscal year.', 409);
        }
        throw $exception;
    }
}

/**
 * Removes an encoder's office-budget requests when their expenditure object is no longer funded.
 * AIP-register requests are preserved because their obligations are recorded in the AIP itself.
 */
function store_obligation_requests_remove_unfunded_encoder_objects(PDO $db, array $user, int $fiscalYear): int
{
    if ((string)($user['role'] ?? '') !== 'ENCODER') {
        return 0;
    }
    $officeCode = trim((string)($user['officeCode'] ?? $user['office_code'] ?? ''));
    if (!aip_valid_office_code($officeCode)) {
        return 0;
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $officeBudgets = store_obligation_office_budgets($db, $fiscalYear, $officeCode, true);
        $fundedObjects = [];
        foreach (($officeBudgets[0]['objects'] ?? []) as $object) {
            if ((float)($object['annualBudget'] ?? 0) > 0) {
                $fundedObjects[(string)$object['id']] = true;
            }
        }

        $find = $db->prepare(
            "SELECT request_identifier, obr_number, status, expense_line, account_code, account_expense
             FROM obligation_requests
             WHERE fiscal_year = ? AND office_code = ? AND requested_by = ?
               AND (budget_basis = 'OFFICE_BUDGET' OR aip_entry_identifier IS NULL)
             FOR UPDATE"
        );
        $find->execute([$fiscalYear, $officeCode, (int)($user['id'] ?? 0)]);
        $requests = $find->fetchAll();
        $delete = $db->prepare(
            'DELETE FROM obligation_requests WHERE request_identifier = ? AND requested_by = ?'
        );
        $deleted = 0;
        foreach ($requests as $request) {
            $objectId = hash(
                'sha256',
                (string)$request['expense_line'] . "\0"
                    . (string)$request['account_code'] . "\0"
                    . (string)$request['account_expense']
            );
            if (isset($fundedObjects[$objectId])) {
                continue;
            }
            $delete->execute([(string)$request['request_identifier'], (int)($user['id'] ?? 0)]);
            if ($delete->rowCount() !== 1) {
                continue;
            }
            add_audit(
                $db,
                $user,
                'REMOVE_UNFUNDED_OBR_REQUEST',
                (string)$request['obr_number'],
                'Removed ' . strtolower((string)$request['status'])
                    . ' request because its office budget expenditure object no longer has an allocation.'
            );
            $deleted++;
        }
        if ($ownsTransaction) {
            $db->commit();
        }
        return $deleted;
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_obligation_requests(PDO $db, array $user, int $fiscalYear, ?array $officeBudgets = null): array
{
    $sql = 'SELECT r.request_identifier AS id, r.obr_number AS obrNo, r.fiscal_year AS fiscalYear, r.aip_entry_identifier AS aipEntryId, r.budget_basis AS budgetBasis, r.office_code AS officeCode, r.request_date AS requestDate, r.payee, r.particulars, r.expense_line AS expenseLine, r.account_code AS accountCode, r.account_expense AS accountExpense, r.amount, r.status, r.revision, r.requested_by AS requestedById, requester.display_name AS requestedBy, r.reviewed_by AS reviewedById, reviewer.display_name AS reviewedBy, r.reviewed_at AS reviewedAt, r.review_remarks AS reviewRemarks, l.ledger_entry_data AS aipData FROM obligation_requests r LEFT JOIN ledger_entries l ON l.ledger_entry_identifier = r.aip_entry_identifier LEFT JOIN users requester ON requester.user_identifier = r.requested_by LEFT JOIN users reviewer ON reviewer.user_identifier = r.reviewed_by WHERE r.fiscal_year = ?';
    $params = [$fiscalYear];
    if ((string)($user['role'] ?? '') === 'ENCODER') {
        $officeCode = trim((string)($user['officeCode'] ?? $user['office_code'] ?? ''));
        if (!aip_valid_office_code($officeCode)) {
            return [];
        }
        $sql .= ' AND r.office_code = ? AND (r.aip_entry_identifier IS NULL OR l.office_code = ?) AND r.requested_by = ?';
        $params[] = $officeCode;
        $params[] = $officeCode;
        $params[] = (int)($user['id'] ?? 0);
    }
    $sql .= ' ORDER BY r.created_at DESC, r.request_identifier DESC';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $rows = $statement->fetchAll();
    $officeBudgets ??= store_obligation_office_budgets(
        $db,
        $fiscalYear,
        (string)($user['role'] ?? '') === 'ENCODER'
            ? trim((string)($user['officeCode'] ?? $user['office_code'] ?? ''))
            : null
    );
    $budgetsByOffice = [];
    foreach ($officeBudgets as $office) {
        $budgetsByOffice[$office['officeCode']] = $office;
    }
    foreach ($rows as &$row) {
        $aip = is_string($row['aipData']) ? json_decode($row['aipData'], true) : null;
        $row['aipRefCode'] = is_array($aip) ? (string)($aip['aipRefCode'] ?? '') : '';
        $row['aipProject'] = is_array($aip) ? (string)($aip['ppaDescription'] ?? '') : '';
        $officeBudgetBasis = $row['budgetBasis'] === 'OFFICE_BUDGET' || $row['aipEntryId'] === null;
        $row['budgetReference'] = $officeBudgetBasis
            ? 'Office budget' . ($row['aipRefCode'] !== '' ? ' · AIP ' . $row['aipRefCode'] : '')
            : ($row['aipRefCode'] !== '' ? 'AIP ' . $row['aipRefCode'] : 'AIP link unavailable');
        $officeBudget = $budgetsByOffice[$row['officeCode']] ?? null;
        $objectBudget = is_array($officeBudget)
            ? obligation_request_office_object_budget($officeBudget, (string)$row['expenseLine'], (string)$row['accountCode'], (string)$row['accountExpense'])
            : null;
        $row['annualBudget'] = $officeBudgetBasis
            ? (float)($objectBudget['annualBudget'] ?? $officeBudget['lines'][$row['expenseLine']]['annualBudget'] ?? 0)
            : (is_array($aip)
                ? (obligation_request_is_aip_category((string)$row['accountCode'], (string)$row['accountExpense'])
                    ? obligation_request_aip_category_allocation(
                        $aip,
                        (string)$row['expenseLine'],
                        $db,
                        (string)$row['aipEntryId'],
                        (int)$row['fiscalYear']
                    )
                    : obligation_request_index_budget($aip, (string)$row['expenseLine'], (string)$row['accountCode'], (string)$row['accountExpense']))
                : 0.0);
        if ($officeBudgetBasis) {
            $row['remainingBudget'] = (float)($objectBudget['remaining'] ?? $officeBudget['lines'][$row['expenseLine']]['remaining'] ?? 0);
        }
        if (is_array($aip) && $row['accountCode'] !== '' && $row['accountExpense'] !== '') {
            $linkedObjectBudget = obligation_request_aip_object_budget(
                $db,
                (string)$row['aipEntryId'],
                (int)$row['fiscalYear'],
                (string)$row['officeCode'],
                (string)$row['expenseLine'],
                (string)$row['accountCode'],
                (string)$row['accountExpense']
            );
            if ($linkedObjectBudget['annualBudget'] > 0) {
                $row['annualBudget'] = (float)$linkedObjectBudget['annualBudget'];
                $row['remainingBudget'] = (float)$linkedObjectBudget['remaining'];
            }
        }
        $row['officeName'] = aip_office_name((string)$row['officeCode']);
        $row['amount'] = (float)$row['amount'];
        $row['revision'] = (int)$row['revision'];
        unset($row['aipData']);
    }
    unset($row);
    return $rows;
}

function store_obligation_request_create(PDO $db, array $user, array $payload, int $fiscalYear): array
{
    aip_require($user, 'obligation.request.create', 'Your role cannot create an ObR request.');
    $aipEntryId = trim((string)($payload['aipEntryId'] ?? ''));
    $requestedBasis = strtoupper(trim((string)($payload['budgetBasis'] ?? '')));
    if (!in_array($requestedBasis, ['AIP_REGISTER', 'OFFICE_BUDGET'], true)) {
        throw new ValidationException('Choose an office and a valid object of expenditure.');
    }
    $officeCode = trim((string)($payload['officeCode'] ?? ''));
    $officeBudgetBasis = $requestedBasis === 'OFFICE_BUDGET';
    $expenseLine = strtoupper(trim((string)($payload['expenseLine'] ?? '')));
    $accountCode = trim((string)($payload['accountCode'] ?? ''));
    $accountExpense = trim((string)($payload['accountExpense'] ?? ''));
    $aipCategoryBasis = obligation_request_is_aip_category($accountCode, $accountExpense);
    $autoApprove = obligation_request_should_auto_approve($user);
    $payee = trim((string)($payload['payee'] ?? ''));
    $particulars = trim((string)($payload['particulars'] ?? ''));
    $amountValue = $payload['amount'] ?? null;
    if ($aipCategoryBasis || $accountCode === '' || $accountExpense === ''
        || strlen($accountCode) > 80 || strlen($accountExpense) > 240) {
        throw new ValidationException('Choose a valid office object of expenditure.');
    }
    if ($officeBudgetBasis && (!aip_valid_office_code($officeCode) || $aipEntryId !== '')) {
        throw new ValidationException('Choose an office from the official office list.');
    }
    if (!$officeBudgetBasis && ($aipEntryId === '' || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $aipEntryId))) {
        throw new ValidationException('Choose a valid posted AIP project.');
    }
    if (!in_array($expenseLine, ['PS', 'MOOE', 'FE', 'CO'], true)) {
        throw new ValidationException('Choose a valid expense line.');
    }
    if (!is_string($amountValue) && !is_int($amountValue) && !is_float($amountValue)) {
        throw new ValidationException('Enter a positive amount with no more than two decimal places.');
    }
    $amountText = trim((string)$amountValue);
    if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amountText) || !is_finite((float)$amountText) || (float)$amountText <= 0) {
        throw new ValidationException('Enter a positive amount with no more than two decimal places.');
    }
    $amount = (float)$amountText;
    if ($payee === '' || strlen($payee) > 180 || $particulars === '' || strlen($particulars) > 1000) {
        throw new ValidationException('Enter a payee (up to 180 characters) and purpose (up to 1,000 characters).');
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        assert_fiscal_year_open($db, $fiscalYear);
        $aip = null;
        $linkedAipId = null;
        if ($officeBudgetBasis) {
            if (!aip_office_matches($user, $officeCode)) {
                throw new ValidationException('You cannot create a request for this office.', 403);
            }
            $lockOffice = $db->prepare('SELECT office_code FROM offices WHERE office_code = ? FOR UPDATE');
            $lockOffice->execute([$officeCode]);
            if ($lockOffice->fetchColumn() === false) {
                throw new ValidationException('Choose an office from the official office list.');
            }
            $officeBudgets = store_obligation_office_budgets($db, $fiscalYear, $officeCode, true);
            $officeBudget = $officeBudgets[0] ?? null;
            if (!is_array($officeBudget)) {
                throw new ValidationException('The selected office has no expenditure objects for this fiscal year.');
            }
            $lineBudget = $officeBudget['lines'][$expenseLine] ?? null;
            $objectBudget = obligation_request_office_object_budget(
                $officeBudget,
                $expenseLine,
                $accountCode,
                $accountExpense
            );
            if (!is_array($lineBudget) || !is_array($objectBudget) || (float)$objectBudget['annualBudget'] <= 0) {
                throw new ValidationException('Choose an available object of expenditure for this office.');
            }
            $remaining = min((float)$lineBudget['remaining'], (float)$objectBudget['remaining']);
            if ($amount > $remaining + 0.00001) {
                throw new ValidationException('The requested amount exceeds the remaining amount for this office object (' . number_format($remaining, 2, '.', ',') . ').');
            }
            $budgetBasis = 'OFFICE_BUDGET';
            $budgetLabel = aip_office_name($officeCode);
        } else {
            $find = $db->prepare('SELECT ledger_entry_data, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
            $find->execute([$aipEntryId]);
            $aipRow = $find->fetch();
            $aip = $aipRow ? json_decode((string)$aipRow['ledger_entry_data'], true) : null;
            if (!is_array($aip) || strtoupper((string)($aip['status'] ?? '')) !== 'POSTED') {
                throw new ValidationException('ObR requests can be linked only to a posted AIP project.');
            }
            if ((int)$aipRow['fiscal_year'] !== $fiscalYear) {
                throw new ValidationException('Choose an AIP from the selected fiscal year.');
            }
            $officeCode = (string)($aipRow['office_code'] ?? '');
            if (!aip_valid_office_code($officeCode) || !aip_office_matches($user, $officeCode)) {
                throw new ValidationException('You cannot create a request for this office.', 403);
            }
            $objectBalance = obligation_request_aip_register_object_balance(
                $db,
                $aip,
                $aipEntryId,
                $expenseLine,
                $accountCode,
                $accountExpense
            );
            if (!$objectBalance['budgetBased']
                && obligation_request_aip_category_allocation(
                    $aip,
                    $expenseLine,
                    $db,
                    $aipEntryId,
                    $fiscalYear
                ) <= 0) {
                throw new ValidationException('The selected AIP has no amount recorded for that expense category.');
            }
            if ($objectBalance['allocation'] <= 0) {
                throw new ValidationException('The selected object of expenditure has no Annual Budget allocation.');
            }
            $remaining = $objectBalance['remaining'];
            if ($amount > $remaining + 0.00001) {
                throw new ValidationException('The requested amount exceeds the remaining allocation for this object of expenditure (' . number_format($remaining, 2, '.', ',') . ').');
            }
            $budgetBasis = $objectBalance['budgetBased'] ? 'OFFICE_BUDGET' : 'AIP_REGISTER';
            $linkedAipId = $aipEntryId;
            $budgetLabel = 'AIP ' . (string)($aip['aipRefCode'] ?? $aipEntryId);
        }

        $identifier = 'obr-' . bin2hex(random_bytes(16));
        $obrNumber = 'OBR-' . $fiscalYear . '-' . strtoupper(bin2hex(random_bytes(4)));
        $requestDate = (string)$db->query('SELECT CURDATE()')->fetchColumn();
        if ($requestDate === '') {
            throw new RuntimeException('Unable to determine the request date.');
        }
        $reviewRemarks = $autoApprove ? 'Automatically approved after budget validation.' : '';
        $insert = $db->prepare("INSERT INTO obligation_requests (request_identifier, obr_number, fiscal_year, aip_entry_identifier, budget_basis, office_code, request_date, payee, particulars, expense_line, account_code, account_expense, amount, status, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)");
        $insert->execute([$identifier, $obrNumber, $fiscalYear, $linkedAipId, $budgetBasis, $officeCode, $requestDate, $payee, $particulars, $expenseLine, $accountCode, $accountExpense, number_format($amount, 2, '.', ''), (int)$user['id']]);
        add_audit($db, $user, 'CREATE_OBR_REQUEST', $obrNumber, 'Submitted an ObR request for ' . $budgetLabel . ', ' . $accountCode . ' — ' . $accountExpense . ', ' . number_format($amount, 2, '.', '') . ($autoApprove ? '; automatically approved after budget validation.' : '.'));
        if ($autoApprove) {
            store_obligation_request_decide($db, $user, $identifier, 'APPROVED', $reviewRemarks, true);
            add_audit($db, $user, 'OBR_AUTO_APPROVED', $obrNumber, 'Automatically approved after budget validation.');
        }
        $status = $autoApprove ? 'APPROVED' : 'PENDING';
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return [
        'id' => $identifier,
        'obrNo' => $obrNumber,
        'aipEntryId' => $linkedAipId,
        'budgetBasis' => $budgetBasis,
        'officeCode' => $officeCode,
        'fiscalYear' => $fiscalYear,
        'requestDate' => $requestDate,
        'payee' => $payee,
        'particulars' => $particulars,
        'expenseLine' => $expenseLine,
        'accountCode' => $accountCode,
        'accountExpense' => $accountExpense,
        'amount' => $amount,
        'status' => $status,
        'revision' => $autoApprove ? 2 : 1,
    ];
}

function store_obligation_request_decide(PDO $db, array $user, string $identifier, string $decision, string $remarks, bool $automatic = false): array
{
    if ($automatic) {
        if (!obligation_request_should_auto_approve($user)) {
            throw new ValidationException('Your role cannot automatically approve an ObR request.', 403);
        }
    } else {
        aip_require($user, 'obligation.request.decide', 'Manual ObR decisions are no longer available.');
    }
    $decision = strtoupper(trim($decision));
    if (!in_array($decision, ['APPROVED', 'REJECTED', 'DISBURSED'], true)) {
        throw new ValidationException('Choose approve, reject, or mark as disbursed.');
    }
    $remarks = trim($remarks);
    if (strlen($remarks) > 1000) {
        throw new ValidationException('Review remarks must be 1,000 characters or fewer.');
    }
    if ($decision === 'REJECTED' && $remarks === '') {
        throw new ValidationException('A reason is required when rejecting an ObR request.');
    }

    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $find = $db->prepare('SELECT * FROM obligation_requests WHERE request_identifier = ? FOR UPDATE');
        $find->execute([$identifier]);
        $request = $find->fetch();
        if (!$request) {
            throw new ValidationException('That ObR request no longer exists.', 404);
        }
        if (!$automatic && $request['requested_by'] !== null && (int)$request['requested_by'] === (int)$user['id'] && $decision !== 'DISBURSED') {
            throw new ValidationException('A request must be reviewed by someone other than its requester.', 403);
        }
        $expectedStatus = $decision === 'DISBURSED' ? 'APPROVED' : 'PENDING';
        if ($request['status'] !== $expectedStatus) {
            throw new ConflictException('Only ' . strtolower($expectedStatus) . ' ObR requests can be ' . strtolower($decision) . '.');
        }
        assert_fiscal_year_open($db, (int)$request['fiscal_year']);
        if ($decision === 'APPROVED') {
            $officeBudgetBasis = $request['budget_basis'] === 'OFFICE_BUDGET' || $request['aip_entry_identifier'] === null;
            if ($officeBudgetBasis) {
                $officeCode = (string)$request['office_code'];
                if ($request['aip_entry_identifier'] !== null) {
                    $linkedAip = $db->prepare('SELECT ledger_entry_data, office_code, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ?');
                    $linkedAip->execute([$request['aip_entry_identifier']]);
                    $linkedAipRow = $linkedAip->fetch();
                    $linkedAipData = $linkedAipRow ? json_decode((string)$linkedAipRow['ledger_entry_data'], true) : null;
                    if (!is_array($linkedAipData)
                        || strtoupper((string)($linkedAipData['status'] ?? '')) !== 'POSTED'
                        || (int)$linkedAipRow['fiscal_year'] !== (int)$request['fiscal_year']
                        || (string)$linkedAipRow['office_code'] !== $officeCode) {
                        throw new ConflictException('The linked AIP is no longer posted for this office and fiscal year.');
                    }
                }
                $lockOffice = $db->prepare('SELECT office_code FROM offices WHERE office_code = ? FOR UPDATE');
                $lockOffice->execute([$officeCode]);
                if ($lockOffice->fetchColumn() === false) {
                    throw new ConflictException('The office for this request is no longer available.');
                }
                $officeBudgets = store_obligation_office_budgets($db, (int)$request['fiscal_year'], $officeCode, true);
                $lineBudget = $officeBudgets[0]['lines'][(string)$request['expense_line']] ?? null;
                if (!is_array($lineBudget)
                    || (float)$lineBudget['annualBudget'] <= 0
                    || (float)$lineBudget['obligated'] + (float)$lineBudget['reserved'] > (float)$lineBudget['annualBudget'] + 0.00001) {
                    throw new ConflictException('The office no longer has enough budget to approve this request.');
                }
                if ((string)$request['account_code'] !== '' && (string)$request['account_expense'] !== '') {
                    $objectBudget = obligation_request_office_object_budget(
                        $officeBudgets[0],
                        (string)$request['expense_line'],
                        (string)$request['account_code'],
                        (string)$request['account_expense']
                    );
                    if (!is_array($objectBudget)
                        || (float)$objectBudget['annualBudget'] <= 0
                        || (float)$objectBudget['obligated'] + (float)$objectBudget['reserved'] > (float)$objectBudget['annualBudget'] + 0.00001) {
                        throw new ConflictException('The selected object of expenditure no longer has enough budget to approve this request.');
                    }
                    if ($request['aip_entry_identifier'] !== null) {
                        $aipObjectBudget = obligation_request_aip_object_budget(
                            $db,
                            (string)$request['aip_entry_identifier'],
                            (int)$request['fiscal_year'],
                            $officeCode,
                            (string)$request['expense_line'],
                            (string)$request['account_code'],
                            (string)$request['account_expense']
                        );
                        if ($aipObjectBudget['annualBudget'] <= 0
                            || $aipObjectBudget['obligated'] + $aipObjectBudget['reserved'] > $aipObjectBudget['annualBudget'] + 0.00001) {
                            throw new ConflictException('The selected AIP no longer has enough allocation for this object of expenditure.');
                        }
                    }
                }
            } else {
                $aipFind = $db->prepare('SELECT ledger_entry_data, revision, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
                $aipFind->execute([$request['aip_entry_identifier']]);
                $aipRow = $aipFind->fetch();
                $aip = $aipRow ? json_decode((string)$aipRow['ledger_entry_data'], true) : null;
                if (!is_array($aip) || strtoupper((string)($aip['status'] ?? '')) !== 'POSTED' || (int)$aipRow['fiscal_year'] !== (int)$request['fiscal_year']) {
                    throw new ConflictException('The linked AIP is no longer posted in this fiscal year.');
                }
                if (obligation_request_is_aip_category((string)$request['account_code'], (string)$request['account_expense'])) {
                    $balance = obligation_request_aip_category_balance(
                        $db,
                        $aip,
                        (string)$request['aip_entry_identifier'],
                        (string)$request['expense_line'],
                        $identifier
                    );
                    if ((float)$request['amount'] > $balance['remaining'] + 0.00001) {
                        throw new ConflictException('The AIP fund category no longer has enough balance to approve this request.');
                    }
                } else {
                    $field = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][(string)$request['expense_line']];
                    $register = is_array($aip['cpdoRegister'] ?? null) ? $aip['cpdoRegister'] : ['indexes' => []];
                    if (!valid_cpdo_register($register, $aip)) {
                        throw new ConflictException('The linked AIP obligation register is missing or invalid.');
                    }
                    $objectBalance = obligation_request_aip_register_object_balance(
                        $db,
                        $aip,
                        (string)$request['aip_entry_identifier'],
                        (string)$request['expense_line'],
                        (string)$request['account_code'],
                        (string)$request['account_expense'],
                        $identifier
                    );
                    if ((float)$request['amount'] > $objectBalance['remaining'] + 0.00001) {
                        throw new ConflictException('The object of expenditure no longer has enough Annual Budget balance to approve this request.');
                    }
                    $indexPosition = obligation_request_register_index($register, (string)$request['account_code'], (string)$request['account_expense'], $field);
                    $index = &$register['indexes'][$indexPosition];
                    $indexBalance = obligation_request_index_balance($index);
                    $reserved = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM obligation_requests WHERE aip_entry_identifier = ? AND expense_line = ? AND account_code = ? AND account_expense = ? AND status = 'PENDING' AND request_identifier <> ?");
                    $reserved->execute([$request['aip_entry_identifier'], $request['expense_line'], $request['account_code'], $request['account_expense'], $identifier]);
                    if ((float)$indexBalance['obligated'] + (float)$request['amount'] + (float)$reserved->fetchColumn() > (float)$indexBalance['adjusted'] + 0.00001 || count($index['obligations']) >= 1000) {
                        throw new ConflictException('The object of expenditure no longer has enough balance to approve this request.');
                    }
                    $index['obligations'][] = [
                        'date' => (string)$request['request_date'],
                        'obreNumber' => (string)$request['obr_number'],
                        'description' => substr((string)$request['payee'] . ' - ' . (string)$request['particulars'], 0, 1000),
                        'amount' => (float)$request['amount'],
                    ];
                    unset($index);
                    if (!valid_cpdo_register($register, $aip)) {
                        throw new ConflictException('This request would exceed the linked object of expenditure allocation.');
                    }
                    $aip['cpdoRegister'] = $register;
                    $aip = stamp_entry($aip, $user);
                    $aipRevision = (int)$aipRow['revision'] + 1;
                    $saveAip = $db->prepare('UPDATE ledger_entries SET ledger_entry_data = ?, revision = ?, updated_by = ? WHERE ledger_entry_identifier = ? AND revision = ?');
                    $saveAip->execute([json_encode($aip, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $aipRevision, (int)$user['id'], (string)$request['aip_entry_identifier'], (int)$aipRow['revision']]);
                    if ($saveAip->rowCount() !== 1) {
                        throw new ConflictException('The AIP register changed while this request was being approved. Reload and try again.');
                    }
                    add_audit($db, $user, 'POST_OBR_TO_REGISTER', (string)($aip['aipRefCode'] ?? $request['aip_entry_identifier']), 'Posted ObR ' . (string)$request['obr_number'] . ' to account ' . (string)$request['account_code'] . ' (' . (string)$request['account_expense'] . ').');
                    record_ledger_event($db, 'register', (string)$request['aip_entry_identifier'], $aipRevision, (int)$user['id'], (string)$user['name'], $aip);
                }
            }
        }
        $update = $db->prepare('UPDATE obligation_requests SET status = ?, revision = revision + 1, reviewed_by = ?, reviewed_at = NOW(), review_remarks = ? WHERE request_identifier = ? AND status = ?');
        $update->execute([$decision, (int)$user['id'], $remarks, $identifier, $expectedStatus]);
        if ($update->rowCount() !== 1) {
            throw new ConflictException('This ObR request changed while you were reviewing it. Reload the request list.');
        }
        add_audit($db, $user, 'OBR_' . $decision, (string)$request['obr_number'], ($decision === 'DISBURSED' ? 'Marked as disbursed' : ucfirst(strtolower($decision))) . ($remarks === '' ? '.' : ': ' . $remarks));
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
    return ['id' => $identifier, 'status' => $decision, 'reviewRemarks' => $remarks];
}

function store_obligation_request_delete(PDO $db, array $user, string $identifier): void
{
    aip_require($user, 'obligation.request.delete', 'Your role cannot withdraw ObR requests.');
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $find = $db->prepare('SELECT obr_number, status, requested_by, fiscal_year FROM obligation_requests WHERE request_identifier = ? FOR UPDATE');
        $find->execute([$identifier]);
        $request = $find->fetch();
        if (!$request) {
            throw new ValidationException('That ObR request no longer exists.', 404);
        }
        if ($request['status'] !== 'PENDING') {
            throw new ConflictException('Only pending ObR requests can be withdrawn.');
        }
        if ((int)$request['requested_by'] !== (int)$user['id']) {
            throw new ValidationException('You can withdraw only your own pending requests.', 403);
        }
        assert_fiscal_year_open($db, (int)$request['fiscal_year']);
        $delete = $db->prepare('DELETE FROM obligation_requests WHERE request_identifier = ?');
        $delete->execute([$identifier]);
        add_audit($db, $user, 'WITHDRAW_OBR_REQUEST', (string)$request['obr_number'], 'Withdrew a pending ObR request.');
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $exception) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

// ---------------------------------------------------------------------------------------------
// System reset and analytics
// ---------------------------------------------------------------------------------------------

function store_reset(PDO $db, array $user, ?int $fiscalYear = null): void
{
    // The reset is scoped to one fiscal year, so clearing the active program cannot silently
    // delete a historical year as a side effect. The caller names the year (defaulting to active).
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    assert_fiscal_year_open($db, $year);
    $linked = $db->prepare('SELECT COUNT(*) FROM executive_budget_entries WHERE aip_entry_identifier IS NOT NULL AND fiscal_year = ?');
    $linked->execute([$year]);
    if ((int)$linked->fetchColumn() > 0) {
        throw new ConflictException('System reset is blocked while budget entries are linked to AIPs. Reassign or delete the budget entries first.');
    }
    $db->beginTransaction();
    $deleteRequests = $db->prepare('DELETE FROM obligation_requests WHERE fiscal_year = ?');
    $deleteRequests->execute([$year]);
    $delete = $db->prepare('DELETE FROM ledger_entries WHERE fiscal_year = ?');
    $delete->execute([$year]);
    add_audit($db, $user, 'SYSTEM_RESET', (string)$year, 'Cleared all ledger entries for ' . aip_fiscal_year_label($year) . '.');
    record_ledger_event($db, 'reset', null, 0, $user['id'], $user['name'], ['reset' => true, 'fiscalYear' => $year]);
    $db->commit();
}

/**
 * The analytics report, limited to one office when the caller is confined to one.
 *
 * An empty-string office is not a filter, it is the absence of one: the account is confined to a
 * department it has not been assigned, so there is nothing to report on. The empty report is
 * built from an empty entry list rather than by loosening the filter, which keeps the shape of
 * the answer -- KPIs, thresholds, exception labels -- identical for every caller.
 */
function store_analytics(PDO $db, ?string $officeCode = null, ?int $fiscalYear = null): array
{
    $confined = $officeCode === '';
    if ($confined) {
        return analytics_report([], null);
    }

    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $objects = store_office_expenditure_objects($db, $year, $officeCode, false);
    $requestsStatement = $db->prepare(
        "SELECT office_code AS officeCode, expense_line AS expenseLine,
                account_code AS accountCode, account_expense AS accountExpense,
                aip_entry_identifier AS aipEntryId, request_date AS date,
                obr_number AS obreNumber, particulars, payee, amount, status
         FROM obligation_requests
         WHERE fiscal_year = ? AND status IN ('APPROVED','DISBURSED')"
         . ($officeCode === null ? '' : ' AND office_code = ?')
    );
    $requestsStatement->execute($officeCode === null ? [$year] : [$year, $officeCode]);
    $requestsByObject = [];
    foreach ($requestsStatement->fetchAll() as $request) {
        $key = implode("\0", [
            strtoupper(trim((string)$request['officeCode'])),
            strtoupper(trim((string)$request['expenseLine'])),
            trim((string)$request['accountCode']),
            trim((string)$request['accountExpense']),
        ]);
        $requestsByObject[$key][] = $request;
    }

    $recordsByReference = [];
    $matchedReferences = [];
    $appropriationSourcesByReference = [];
    $addRecords = static function (
        string $referenceKey,
        string $indexCategory,
        array $indexes,
        array $requests,
        string $aipEntryId = ''
    ) use (&$recordsByReference): void {
        $records = [];
        foreach ($indexes as $index) {
            if (!is_array($index)
                || strtolower((string)($index['category'] ?? '')) !== strtolower($indexCategory)
                || !is_array($index['transactions'] ?? null)) {
                continue;
            }
            foreach ($index['transactions'] as $transaction) {
                if (!is_array($transaction)) {
                    continue;
                }
                $records[] = [
                    'date' => (string)($transaction['date'] ?? ''),
                    'obreNumber' => (string)($transaction['obreNumber'] ?? ''),
                    'description' => (string)($transaction['description'] ?? ''),
                    'amount' => max(0.0, (float)($transaction['amount'] ?? 0)),
                    'category' => $indexCategory,
                ];
            }
        }
        foreach ($requests as $request) {
            if ($aipEntryId !== '' && (string)($request['aipEntryId'] ?? '') !== $aipEntryId) {
                continue;
            }
            $requestCategory = office_expenditure_object_type_details((string)$request['expenseLine'])['indexCategory'] ?? '';
            if ($requestCategory !== $indexCategory) {
                continue;
            }
            $records[] = [
                'date' => (string)($request['date'] ?? ''),
                'obreNumber' => (string)($request['obreNumber'] ?? ''),
                'description' => (string)($request['particulars'] ?: $request['payee'] ?: ''),
                'amount' => max(0.0, (float)($request['amount'] ?? 0)),
                'category' => $requestCategory,
            ];
        }

        foreach ($records as $record) {
            $obreNumber = strtolower(trim($record['obreNumber']));
            $recordKey = implode('|', [
                $record['date'],
                $obreNumber,
                number_format($record['amount'], 2, '.', ''),
                $record['category'],
                $obreNumber === '' ? strtolower(trim($record['description'])) : '',
            ]);
            $recordsByReference[$referenceKey][$recordKey] = $record;
        }
    };

    foreach ($objects as $object) {
        $referenceKey = analytics_aip_reference_key(
            (string)$object['officeCode'],
            (string)($object['aipRefOffice'] ?? '')
        );
        if ($referenceKey === '') {
            continue;
        }
        $appropriationSourcesByReference[$referenceKey]['officeObjects'] =
            ($appropriationSourcesByReference[$referenceKey]['officeObjects'] ?? 0.0)
            + max(0.0, (float)($object['annualBudget'] ?? 0));
        $categoryCode = strtoupper(trim((string)$object['category']));
        $indexCategory = office_expenditure_object_type_details($categoryCode)['indexCategory'] ?? '';
        if ($indexCategory === '') {
            continue;
        }
        $objectKey = implode("\0", [
            strtoupper(trim((string)$object['officeCode'])),
            $categoryCode,
            trim((string)$object['accountCode']),
            trim((string)$object['accountExpense']),
        ]);
        $matchedReferences[$referenceKey] = true;
        $addRecords($referenceKey, $indexCategory, $object['expenditureIndexes'], $requestsByObject[$objectKey] ?? []);
    }

    $entryLines = [
        'PS' => 'psAmount',
        'MOOE' => 'mooeAmount',
        'FE' => 'feAmount',
        'CO' => 'coAmount',
    ];
    $budgetEntries = store_budgets($db, $year, $officeCode, false);
    $specialPurposeSources = [
        '20% Development Fund',
        'LDRRMF (5% Calamity)',
        'GAD Fund',
        'Other Special Purpose Appropriation',
    ];
    foreach ($budgetEntries as $entry) {
        $reference = trim((string)($entry['aipRefCode'] ?? ''))
            ?: trim((string)($entry['aipRefOffice'] ?? ''));
        $referenceKey = analytics_aip_reference_key((string)$entry['officeCode'], $reference);
        if ($referenceKey === '') {
            continue;
        }
        $budgetAmount = in_array((string)($entry['fundingSource'] ?? ''), $specialPurposeSources, true)
            ? max(0.0, (float)($entry['specialPurposeAmount'] ?? 0))
            : max(0.0, (float)($entry['psAmount'] ?? 0))
                + max(0.0, (float)($entry['mooeAmount'] ?? 0))
                + max(0.0, (float)($entry['feAmount'] ?? 0))
                + max(0.0, (float)($entry['coAmount'] ?? 0));
        $appropriationSourcesByReference[$referenceKey]['executiveBudget'] =
            ($appropriationSourcesByReference[$referenceKey]['executiveBudget'] ?? 0.0) + $budgetAmount;
        foreach ($entryLines as $line => $field) {
            if ((float)($entry[$field] ?? 0) <= 0.0) {
                continue;
            }
            $matchedReferences[$referenceKey] = true;
            $objectKey = implode("\0", [
                strtoupper(trim((string)$entry['officeCode'])),
                $line,
                trim((string)$entry['accountCode']),
                trim((string)$entry['description']),
            ]);
            $addRecords(
                $referenceKey,
                $field,
                $entry['expenditureIndexes'],
                $requestsByObject[$objectKey] ?? [],
                (string)($entry['aipEntryId'] ?? '')
            );
        }
    }

    $obligationsByReference = [];
    foreach (array_keys($matchedReferences) as $referenceKey) {
        $obligationsByReference[$referenceKey] = array_sum(array_column(
            $recordsByReference[$referenceKey] ?? [],
            'amount'
        ));
    }
    $appropriationsByReference = [];
    foreach ($appropriationSourcesByReference as $referenceKey => $sources) {
        $appropriationsByReference[$referenceKey] = (float)($sources['executiveBudget'] ?? 0.0) > 0.0
            ? (float)$sources['executiveBudget']
            : (float)($sources['officeObjects'] ?? 0.0);
    }

    return analytics_report(
        store_ledger_entries($db, $year),
        $officeCode,
        $obligationsByReference,
        $appropriationsByReference
    );
}

// ---------------------------------------------------------------------------------------------
// Accounts, passwords and login throttling
// ---------------------------------------------------------------------------------------------

function validate_password_policy(string $password, string $username): void
{
    if (strlen($password) < 12) {
        throw new ValidationException('Choose a password of at least 12 characters.');
    }
    if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/\d/', $password) || !preg_match('/[^A-Za-z0-9]/', $password)) {
        throw new ValidationException('Use upper case, lower case, a number and a symbol in the new password.');
    }
    if (strcasecmp($password, $username) === 0) {
        throw new ValidationException('The password cannot be the same as the username.');
    }
}

function store_users(PDO $db): array
{
    $rows = $db->query('SELECT user_identifier AS id, username, display_name AS name, role, office_code AS officeCode, is_active AS isActive, last_login_at AS lastLoginAt FROM users ORDER BY display_name')->fetchAll();
    $labels = aip_role_labels();
    foreach ($rows as &$row) {
        $code = $row['officeCode'] === null ? '' : (string)$row['officeCode'];
        $row['officeCode'] = $code;
        $row['officeName'] = $code === '' ? '' : aip_office_name($code);
        $row['roleLabel'] = $labels[$row['role']] ?? (string)$row['role'];
    }
    unset($row);
    return $rows;
}

/** Validates the office chosen by an administrator for an account. */
function normalize_role_office(string $role, ?string $officeCode): ?string
{
    $officeCode = $officeCode === null ? '' : trim($officeCode);
    if (!aip_valid_office_code($officeCode)) {
        throw new ValidationException('Choose an office from the official list.');
    }
    if ($role === 'ENCODER' && $officeCode === '') {
        throw new ValidationException('Choose an office or department for this Encoder account.');
    }
    return $officeCode === '' ? null : $officeCode;
}

function store_user_create(PDO $db, array $actingUser, array $payload): void
{
    $username = trim((string)($payload['username'] ?? ''));
    $name = trim((string)($payload['name'] ?? ''));
    $password = (string)($payload['password'] ?? '');
    $role = (string)($payload['role'] ?? '');
    if (!preg_match('/^[a-zA-Z0-9._-]{3,80}$/', $username) || $name === '' || strlen($name) > 120 || strlen($password) < 8 || !in_array($role, aip_user_roles(), true)) {
        throw new ValidationException('Enter a valid name, username, role, and password of at least 8 characters.');
    }
    $officeCode = normalize_role_office($role, isset($payload['officeCode']) ? (string)$payload['officeCode'] : null);
    try {
        $insert = $db->prepare('INSERT INTO users (username, display_name, role, office_code, password_hash, is_active, must_change_password) VALUES (?, ?, ?, ?, ?, 1, 1)');
        $insert->execute([$username, $name, $role, $officeCode, password_hash($password, PASSWORD_DEFAULT)]);
    } catch (PDOException $exception) {
        if ($exception->getCode() === '23000') {
            throw new ConflictException('That username is already in use.');
        }
        throw $exception;
    }
    add_audit($db, $actingUser, 'CREATE_USER', $username, 'Created ' . $role . ' account for ' . $name . ($officeCode === null ? '.' : ' (' . aip_office_name($officeCode) . ').'));
}

function store_user_update(PDO $db, array $actingUser, array $payload): void
{
    $id = (int)($payload['id'] ?? 0);
    $statement = $db->prepare('SELECT user_identifier AS id, username, display_name, role, office_code, is_active FROM users WHERE user_identifier = ?');
    $statement->execute([$id]);
    $account = $statement->fetch();
    if (!$account) {
        throw new ValidationException('That account does not exist.', 404);
    }

    $sets = [];
    $params = [];
    $descriptions = [];

    if (array_key_exists('role', $payload)) {
        $role = (string)$payload['role'];
        if (!in_array($role, aip_user_roles(), true)) {
            throw new ValidationException('Choose a valid role.');
        }
        if ($role !== $account['role']) {
            if ($account['role'] === 'IT_ADMIN' && (int)$account['is_active'] === 1 && $role !== 'IT_ADMIN' && store_active_admin_count($db, $id) === 0) {
                throw new ConflictException('At least one active administrator must remain.');
            }
            $sets[] = 'role = ?';
            $params[] = $role;
            $descriptions[] = 'role ' . $account['role'] . ' -> ' . $role;
        }
    }

    if (array_key_exists('isActive', $payload)) {
        $isActive = !empty($payload['isActive']) ? 1 : 0;
        if ($isActive === 0 && $id === (int)$actingUser['id']) {
            throw new ValidationException('You cannot deactivate your own account.');
        }
        if ($isActive === 0 && (int)$account['is_active'] === 1 && $account['role'] === 'IT_ADMIN' && store_active_admin_count($db, $id) === 0) {
            throw new ConflictException('At least one active administrator must remain.');
        }
        if ($isActive !== (int)$account['is_active']) {
            $sets[] = 'is_active = ?';
            $params[] = $isActive;
            $descriptions[] = $isActive ? 'activated' : 'deactivated';
        }
    }

    // Office assignment is independent of role and scopes Encoder accounts to their department.
    $resultingRole = array_key_exists('role', $payload) ? (string)$payload['role'] : (string)$account['role'];
    if (array_key_exists('officeCode', $payload) || array_key_exists('role', $payload)) {
        $currentOffice = $account['office_code'] === null ? '' : (string)$account['office_code'];
        $requestedOffice = array_key_exists('officeCode', $payload) ? (string)$payload['officeCode'] : $currentOffice;
        $officeCode = normalize_role_office($resultingRole, $requestedOffice);
        if (($officeCode ?? '') !== $currentOffice) {
            $sets[] = 'office_code = ?';
            $params[] = $officeCode;
            $descriptions[] = 'office ' . ($currentOffice === '' ? '(none)' : aip_office_name($currentOffice)) . ' -> ' . ($officeCode === null ? '(none)' : aip_office_name($officeCode));
        }
    }

    $temporaryPassword = (string)($payload['newPassword'] ?? '');
    if ($temporaryPassword !== '') {
        validate_password_policy($temporaryPassword, (string)$account['username']);
        $sets[] = 'password_hash = ?';
        $params[] = password_hash($temporaryPassword, PASSWORD_DEFAULT);
        $sets[] = 'must_change_password = 1';
        $sets[] = 'temp_password_expires_at = ?';
        $params[] = gmdate('Y-m-d H:i:s', time() + AIP_TEMP_PASSWORD_SECONDS);
        $descriptions[] = 'temporary password issued';
    }

    if ($sets === []) {
        return;
    }
    $params[] = $id;
    $update = $db->prepare('UPDATE users SET ' . implode(', ', $sets) . ' WHERE user_identifier = ?');
    $update->execute($params);
    add_audit($db, $actingUser, 'UPDATE_USER', (string)$account['username'], 'Updated ' . $account['display_name'] . ': ' . implode('; ', $descriptions) . '.');
}

function store_user_delete(PDO $db, array $actingUser, int $id): void
{
    if ($id < 1) {
        throw new ValidationException('Choose a valid account to delete.');
    }
    if ($id === (int)$actingUser['id']) {
        throw new ValidationException('You cannot delete your own account.');
    }

    $db->beginTransaction();
    try {
        $statement = $db->prepare('SELECT username, display_name, role, is_active FROM users WHERE user_identifier = ? FOR UPDATE');
        $statement->execute([$id]);
        $account = $statement->fetch();
        if (!$account) {
            throw new ValidationException('That account no longer exists.', 404);
        }
        if ((string)$account['role'] === 'IT_ADMIN' && (int)$account['is_active'] === 1 && store_active_admin_count($db, $id) === 0) {
            throw new ConflictException('At least one active administrator must remain.');
        }

        add_audit(
            $db,
            $actingUser,
            'DELETE_USER',
            (string)$account['username'],
            'Permanently deleted ' . $account['role'] . ' account for ' . $account['display_name'] . '.'
        );
        $delete = $db->prepare('DELETE FROM users WHERE user_identifier = ?');
        $delete->execute([$id]);
        if ($delete->rowCount() !== 1) {
            throw new ConflictException('The account could not be deleted because it changed. Refresh the account list and try again.');
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

function store_active_admin_count(PDO $db, int $exceptId): int
{
    $statement = $db->prepare('SELECT COUNT(*) FROM users WHERE role = ? AND is_active = 1 AND user_identifier <> ?');
    $statement->execute(['IT_ADMIN', $exceptId]);
    return (int)$statement->fetchColumn();
}

function store_change_password(PDO $db, array $sessionUser, string $currentPassword, string $newPassword): void
{
    $statement = $db->prepare('SELECT password_hash FROM users WHERE user_identifier = ?');
    $statement->execute([$sessionUser['id']]);
    $hash = $statement->fetchColumn();
    if ($hash === false || !password_verify($currentPassword, (string)$hash)) {
        throw new ValidationException('Your current password is incorrect.', 401);
    }
    validate_password_policy($newPassword, (string)$sessionUser['username']);
    if (password_verify($newPassword, (string)$hash)) {
        throw new ValidationException('Choose a password different from your current one.');
    }
    $update = $db->prepare('UPDATE users SET password_hash = ?, must_change_password = 0, temp_password_expires_at = NULL WHERE user_identifier = ?');
    $update->execute([password_hash($newPassword, PASSWORD_DEFAULT), $sessionUser['id']]);
}

function store_login_is_throttled(PDO $db, string $username, string $ip): bool
{
    $statement = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip_address = ? AND succeeded = 0 AND attempted_at > (NOW() - INTERVAL ' . AIP_LOGIN_WINDOW_SECONDS . ' SECOND)');
    $statement->execute([substr($username, 0, 80), substr($ip, 0, 45)]);
    return (int)$statement->fetchColumn() >= AIP_LOGIN_MAX_ATTEMPTS;
}

function store_record_login_attempt(PDO $db, string $username, string $ip, bool $succeeded): void
{
    $username = substr($username, 0, 80);
    $ip = substr($ip, 0, 45);
    $insert = $db->prepare('INSERT INTO login_attempts (username, ip_address, succeeded) VALUES (?, ?, ?)');
    $insert->execute([$username, $ip, $succeeded ? 1 : 0]);
    if ($succeeded) {
        $clear = $db->prepare('DELETE FROM login_attempts WHERE username = ? AND ip_address = ? AND succeeded = 0');
        $clear->execute([$username, $ip]);
    }
}

// ---------------------------------------------------------------------------------------------
// Bulk import
// ---------------------------------------------------------------------------------------------

function store_import_context(PDO $db, ?int $fiscalYear = null, bool $includeBudgetEntries = false): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $existingRefCodes = [];
    $postedAipRefs = [];
    $postedAipEntries = [];
    $statement = $db->prepare(
        'SELECT l.ledger_entry_identifier, l.ledger_entry_data, l.revision, l.office_code,
            EXISTS(SELECT 1 FROM executive_budget_entries b WHERE b.aip_entry_identifier = l.ledger_entry_identifier) AS has_linked_budget
         FROM ledger_entries l WHERE l.fiscal_year = ?'
    );
    $statement->execute([$year]);
    foreach ($statement->fetchAll() as $row) {
        $data = json_decode((string)$row['ledger_entry_data'], true);
        if (!is_array($data)) {
            continue;
        }
        $ref = (string)($data['aipRefCode'] ?? '');
        if ($ref !== '') {
            $existingRefCodes[strtoupper(trim($ref))] = $row['ledger_entry_identifier'];
            if (($data['status'] ?? '') === 'POSTED') {
                $postedAipRefs[strtoupper(trim($ref))] = $row['ledger_entry_identifier'];
                $postedAipEntries[(string)$row['ledger_entry_identifier']] = [
                    'id' => (string)$row['ledger_entry_identifier'],
                    'aipRefCode' => $ref,
                    'ppaDescription' => (string)($data['ppaDescription'] ?? ''),
                    'officeDepartment' => (string)($data['officeDepartment'] ?? ''),
                    'status' => (string)($data['status'] ?? ''),
                    'officeCode' => (string)($row['office_code'] ?? ''),
                    'revision' => (int)$row['revision'],
                    'hasLinkedBudget' => (bool)$row['has_linked_budget'],
                    'cpdoRegister' => is_array($data['cpdoRegister'] ?? null) ? $data['cpdoRegister'] : ['indexes' => []],
                    'psAmount' => $data['psAmount'] ?? 0,
                    'mooeAmount' => $data['mooeAmount'] ?? 0,
                    'feAmount' => $data['feAmount'] ?? 0,
                    'coAmount' => $data['coAmount'] ?? 0,
                ];
            }
        }
    }
    return [
        $existingRefCodes,
        $postedAipRefs,
        $postedAipEntries,
        $includeBudgetEntries ? store_budgets($db, $year) : [],
        $includeBudgetEntries ? store_office_expenditure_objects($db, $year) : [],
    ];
}

/**
 * Re-parses and commits a bulk import inside a single transaction. Refuses when the file hash
 * no longer matches the preview, so the rows a user approved are the rows that get written.
 */
function store_import_commit(PDO $db, array $user, string $kind, string $csv, string $hash, ?int $fiscalYear = null, bool $alreadyApproved = false): array
{
    if ($alreadyApproved) {
        if ($kind !== 'aip') {
            throw new ValidationException('Only AIP entries can be marked as already approved.');
        }
        aip_require($user, 'aip.review', 'Only an authorized AIP reviewer can import entries as already approved.');
    }
    if ($kind !== 'monitoring') {
        $csv = import_normalize_source($kind, $csv);
    }
    if ($kind !== 'monitoring' && !hash_equals(hash('sha256', $csv), $hash)) {
        throw new ConflictException('The file changed since the preview. Preview it again before committing.');
    }
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    assert_fiscal_year_open($db, $year);
    if ($kind === 'monitoring') {
        aip_require($user, 'import.monitoring', 'Your role cannot import PPA monitoring data.');
        $entries = store_ledger_entries($db, $year);
        $preview = import_validate($kind, $csv, [], [], false, false, $entries);
        if (!hash_equals($preview['hash'], $hash)) {
            throw new ConflictException('The file or a PPA changed since the preview. Preview it again before committing.');
        }
        if ($preview['summary']['error'] > 0) {
            throw new ValidationException('The file still has ' . $preview['summary']['error'] . ' row(s) with errors. Fix them and preview again.');
        }
        $db->beginTransaction();
        $updated = 0;
        try {
            $find = $db->prepare('SELECT ledger_entry_data, revision, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
            $save = $db->prepare('UPDATE ledger_entries SET ledger_entry_data = ?, revision = ?, updated_by = ? WHERE ledger_entry_identifier = ? AND revision = ?');
            foreach ($preview['updates'] as $entryId => $change) {
                $find->execute([$entryId]);
                $row = $find->fetch();
                if (!$row || (int)$row['fiscal_year'] !== $year || (int)$row['revision'] !== (int)$change['revision']) {
                    throw new ConflictException('A PPA changed after preview. Preview the file again before committing.');
                }
                $current = json_decode((string)$row['ledger_entry_data'], true);
                if (!is_array($current) || ($current['status'] ?? '') !== 'POSTED') {
                    throw new ConflictException('A PPA is no longer posted. Preview the file again before committing.');
                }
                $entry = validate_entry_payload(stamp_entry($change['entry'], $user), true);
                $revision = (int)$row['revision'] + 1;
                $save->execute([
                    json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                    $revision,
                    $user['id'],
                    $entryId,
                    (int)$row['revision'],
                ]);
                if ($save->rowCount() !== 1) {
                    throw new ConflictException('A PPA changed while the import was being committed. Preview the file again.');
                }
                record_ledger_event($db, 'updated', $entryId, $revision, (int)$user['id'], (string)$user['username'], $entry);
                add_audit($db, $user, 'IMPORT_MONITORING', (string)($entry['aipRefCode'] ?? ''), 'Imported PPA quarterly monitoring and/or linked account-code data.');
                $updated++;
            }
            $db->commit();
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
        return ['created' => 0, 'updated' => $updated, 'skipped' => (int)$preview['summary']['skip'], 'registerEntries' => 0, 'officeBudgetEntries' => 0];
    }
    [$existingRefCodes, $postedAipRefs, $postedAipEntries, $budgetEntries, $officeObjects] = store_import_context($db, $year, $kind === 'budget');
    $preview = import_validate($kind, $csv, array_keys($existingRefCodes), array_keys($postedAipRefs), $kind === 'aip' && (string)($user['role'] ?? '') === 'CPDC_ADMIN', $alreadyApproved, $postedAipEntries, $year, $budgetEntries, $officeObjects);
    if ($preview['summary']['error'] > 0) {
        throw new ValidationException('The file still has ' . $preview['summary']['error'] . ' row(s) with errors. Fix them and preview again.');
    }

    $db->beginTransaction();
    $created = 0;
    $updated = 0;
    $registerEntries = 0;
    $indexEntries = 0;
    $officeBudgetEntries = 0;
    $pendingOffices = [];
    $registerRows = [];
    $indexRows = [];
    foreach ($preview['rows'] as $row) {
        if ($row['action'] !== 'skip' && !empty($row['newOfficeCode']) && !empty($row['newOfficeName'])) {
            $pendingOffices[(string)$row['newOfficeCode']] = (string)$row['newOfficeName'];
        }
        if ($row['action'] === 'register' && $row['status'] !== 'error' && !empty($row['aipEntryId'])) {
            $registerRows[$row['aipEntryId']][] = $row;
        }
        if ($row['action'] === 'index' && $row['status'] !== 'error' && !empty($row['budgetObjectId'])) {
            $objectType = (string)($row['budgetObjectType'] ?? 'EXECUTIVE');
            $indexRows[$objectType . ':' . $row['budgetObjectId']][] = $row;
        }
    }
    try {
        $findOffice = $db->prepare('SELECT office_name FROM offices WHERE office_code = ? FOR UPDATE');
        $insertOffice = $db->prepare('INSERT INTO offices (office_code, office_name, sector) VALUES (?, ?, ?)');
        foreach ($pendingOffices as $officeCode => $officeName) {
            $findOffice->execute([$officeCode]);
            $existingOfficeName = $findOffice->fetchColumn();
            if ($existingOfficeName === false) {
                $insertOffice->execute([$officeCode, $officeName, '']);
            } elseif (aip_normalize_office((string)$existingOfficeName) !== aip_normalize_office($officeName)) {
                throw new ConflictException('An office code generated for this import is already assigned. Preview the file again.');
            }
            aip_add_runtime_office(['code' => $officeCode, 'name' => $officeName, 'sector' => '']);
        }
        foreach ($preview['rows'] as $row) {
            if ($row['status'] === 'error' || $row['action'] === 'skip' || $row['action'] === 'register' || $row['action'] === 'index') {
                continue;
            }
            $cells = import_csv_rows($csv)[$row['line'] - 1];
            $map = $preview['headerMap'];
            $value = static fn(string $field, string $default = ''): string => isset($map[$field]) ? trim((string)($cells[$map[$field]] ?? '')) : $default;

            if ($kind === 'aip') {
                $refCode = strtoupper((string)($row['aipRefCode'] ?? $value('aipRefCode')));
                if (!empty($row['generatedRefCode'])) {
                    $officeCode = office_code_for_department($value('officeDepartment'));
                    if ($officeCode === null) {
                        throw new ConflictException('A row without a recognised implementing office cannot be numbered. Preview the file again.');
                    }
                    $refCode = allocate_aip_ref_code($db, $officeCode, $year);
                }
                $existingId = $existingRefCodes[$refCode] ?? null;
                $fields = [
                    'aipRefCode' => $refCode,
                    'ppaDescription' => $value('ppaDescription'),
                    'officeDepartment' => $value('officeDepartment'),
                    'startDate' => $value('startDate'),
                    'completionDate' => $value('completionDate'),
                    'expectedOutputs' => $value('expectedOutputs'),
                    'majorFinalOutput' => $value('majorFinalOutput'),
                    'performanceIndicators' => $value('performanceIndicators'),
                    'outputUnit' => $value('outputUnit'),
                    'fundingSource' => $value('fundingSource'),
                    'psAmount' => import_amount($value('psAmount', '0')),
                    'mooeAmount' => import_amount($value('mooeAmount', '0')),
                    'feAmount' => import_amount($value('feAmount', '0')),
                    'coAmount' => import_amount($value('coAmount', '0')),
                    'ccAdaptation' => import_amount($value('ccAdaptation', '0')),
                    'ccMitigation' => import_amount($value('ccMitigation', '0')),
                    'ccTypologyCode' => $value('ccTypologyCode') === '' ? 'N/A' : $value('ccTypologyCode'),
                ];
                if ($existingId !== null) {
                    $repairFields = $row['repairOnlyFields'] ?? [];
                    if ($repairFields !== []) {
                        if (!is_array($repairFields) || array_diff($repairFields, ['ppaDescription', 'officeDepartment']) !== []) {
                            throw new ConflictException('The requested blank-field repair changed. Preview the file again.');
                        }
                        $current = store_get_entry($db, $existingId);
                        if ($current === null
                            || ($current['entry']['status'] ?? '') !== 'POSTED'
                            || strtoupper(trim((string)($current['entry']['aipRefCode'] ?? ''))) !== $refCode) {
                            throw new ConflictException('The existing AIP changed after preview. Preview the file again.');
                        }
                        $repairedEntry = $current['entry'];
                        foreach ($repairFields as $field) {
                            $incoming = $value($field);
                            if (trim((string)($repairedEntry[$field] ?? '')) !== '' || $incoming === '') {
                                throw new ConflictException('The existing AIP fields changed after preview. Preview the file again.');
                            }
                            $repairedEntry[$field] = $incoming;
                        }
                        store_save_entry($db, $user, $repairedEntry, $current['revision'], $year, true, false, true);
                        $updated++;
                        continue;
                    }
                    $current = store_get_entry($db, $existingId);
                    if ($current !== null) {
                        // Import never changes an entry's review state or its audit identity.
                        if ($fields['officeDepartment'] === '') {
                            $fields['officeDepartment'] = (string)($current['entry']['officeDepartment'] ?? '');
                        }
                        $merged = array_merge($current['entry'], $fields);
                        store_save_entry($db, $user, $merged, $current['revision'], $year, true);
                        $updated++;
                        continue;
                    }
                }
                $status = $alreadyApproved ? 'POSTED' : strtoupper($value('status', 'DRAFT'));
                if (!in_array($status, aip_entry_statuses(), true)) {
                    $status = 'DRAFT';
                }
                $newEntry = [
                    'id' => 'aip-' . bin2hex(random_bytes(12)),
                    'status' => $status,
                    ...$fields,
                ];
                store_save_entry($db, $user, $newEntry, null, $year, true, $alreadyApproved);
                $created++;
                continue;
            }

            // budget rows
            if ($row['action'] === 'office') {
                $officeName = import_budget_office_name($value('office'));
                if ($officeName === null) {
                    throw new ConflictException('An office in the workbook could not be resolved after preview. Preview the workbook again.');
                }
                $sourceSheet = $value('importSourceSheet');
                $sourceRow = $value('importSourceRow');
                $sourceKey = hash('sha256', $year . '|' . $sourceSheet . '|' . $sourceRow);
                $budgetId = 'budget-import-office-' . substr($sourceKey, 0, 24);
                $expense = $value('expenseName') !== '' ? $value('expenseName') : $value('description');
                $category = $value('registerCategory');
                $amount = import_amount($value('appropriation'));
                $fundingSource = $value('fundingSource');
                $independentSpaSources = [
                    '20% Development Fund',
                    'LDRRMF (5% Calamity)',
                    'GAD Fund',
                    'Other Special Purpose Appropriation',
                ];
                $isIndependentSpa = in_array($fundingSource, $independentSpaSources, true);
                $specialPurposeAmount = 0.0;
                if ($isIndependentSpa) {
                    $specialPurposeAmount = $value('specialPurposeAmount') !== ''
                        ? import_amount($value('specialPurposeAmount'))
                        : $amount;
                }
                $categoryAmounts = [
                    'psAmount' => 0.0,
                    'mooeAmount' => 0.0,
                    'feAmount' => 0.0,
                    'coAmount' => 0.0,
                ];
                if (!$isIndependentSpa && !array_key_exists($category, $categoryAmounts)) {
                    throw new ConflictException('An office appropriation category changed after preview. Preview the workbook again.');
                }
                if (!$isIndependentSpa) {
                    $categoryAmounts[$category] = $amount;
                }
                $accountCode = $value('accountCode');
                $sourceOffice = $value('office');
                $remarks = 'Office-level appropriation'
                    . ($accountCode !== '' ? '; account code ' . $accountCode : '')
                    . ($officeName === 'Unassigned office' ? '; unrecognized source office "' . substr($sourceOffice, 0, 120) . '" imported under Unassigned office' : '')
                    . '; source ' . $sourceSheet . ', row ' . $sourceRow
                    . '. Not linked to an AIP and not an obligation.'
                    . (trim($value('remarks')) !== '' ? ' ' . trim($value('remarks')) : '');
                $existingOfficeEntry = $db->prepare(
                    'SELECT adopted_at FROM executive_budget_entries WHERE budget_entry_identifier = ? FOR UPDATE'
                );
                $existingOfficeEntry->execute([$budgetId]);
                $existingOffice = $existingOfficeEntry->fetch();
                $wasExisting = is_array($existingOffice);
                if ($wasExisting && $existingOffice['adopted_at'] !== null) {
                    throw new ConflictException('This approved and adopted Executive Budget entry is fully locked; import cannot update it.');
                }
                $saveOfficeEntry = $db->prepare(
                    'INSERT INTO executive_budget_entries
                        (budget_entry_identifier, aip_entry_identifier, fiscal_year, implementing_office, budget_description, account_code, funding_source,
                         personal_services, maintenance_operating, financial_expenses, capital_outlay, special_purpose_amount, revision, remarks, created_by, updated_by)
                     VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        implementing_office = VALUES(implementing_office),
                        budget_description = VALUES(budget_description),
                        account_code = VALUES(account_code),
                        funding_source = VALUES(funding_source),
                        personal_services = VALUES(personal_services),
                        maintenance_operating = VALUES(maintenance_operating),
                        financial_expenses = VALUES(financial_expenses),
                        capital_outlay = VALUES(capital_outlay),
                        special_purpose_amount = VALUES(special_purpose_amount),
                        revision = revision + 1,
                        remarks = VALUES(remarks),
                        updated_by = VALUES(updated_by)'
                );
                $saveOfficeEntry->execute([
                    $budgetId,
                    $year,
                    $officeName,
                    $expense,
                    $accountCode,
                    $fundingSource,
                    number_format($categoryAmounts['psAmount'], 2, '.', ''),
                    number_format($categoryAmounts['mooeAmount'], 2, '.', ''),
                    number_format($categoryAmounts['feAmount'], 2, '.', ''),
                    number_format($categoryAmounts['coAmount'], 2, '.', ''),
                    number_format($specialPurposeAmount, 2, '.', ''),
                    $remarks,
                    $user['id'],
                    $user['id'],
                ]);
                if ($wasExisting) {
                    $updated++;
                } else {
                    $created++;
                }
                $officeBudgetEntries++;
                continue;
            }
            $refCode = strtoupper($value('aipRefCode'));
            $aipId = $postedAipRefs[$refCode] ?? null;
            if ($aipId === null) {
                continue; // validation already flagged it; guarded for safety
            }
            $description = $value('description');
            $budgetId = 'budget-import-' . substr(hash('sha256', $aipId . '|' . $description), 0, 24);
            $existing = $db->prepare('SELECT revision FROM executive_budget_entries WHERE budget_entry_identifier = ?');
            $existing->execute([$budgetId]);
            $currentRevision = $existing->fetchColumn();
            $result = store_budget_save($db, $user, [
                'entry' => [
                    'id' => $currentRevision === false ? '' : $budgetId,
                    'aipEntryId' => $aipId,
                    'description' => $description,
                    'psAmount' => import_amount($value('psAmount', '0')),
                    'mooeAmount' => import_amount($value('mooeAmount', '0')),
                    'feAmount' => import_amount($value('feAmount', '0')),
                    'coAmount' => import_amount($value('coAmount', '0')),
                    'remarks' => $value('remarks'),
                ],
                'baseRevision' => $currentRevision === false ? null : (int)$currentRevision,
            ], true);
            if ($currentRevision === false) {
                // store_budget_save generated a random id; move it to the deterministic one so a
                // re-commit updates the same row instead of duplicating it.
                if ($result['id'] !== $budgetId) {
                    $rename = $db->prepare('UPDATE executive_budget_entries SET budget_entry_identifier = ? WHERE budget_entry_identifier = ?');
                    $rename->execute([$budgetId, $result['id']]);
                }
                $created++;
            } else {
                $updated++;
            }
        }
        foreach ($registerRows as $aipEntryId => $rows) {
            $current = store_get_entry($db, (string)$aipEntryId);
            if ($current === null) {
                throw new ConflictException('A matched AIP was removed after preview. Preview the workbook again.');
            }
            $register = is_array($current['entry']['cpdoRegister'] ?? null)
                ? $current['entry']['cpdoRegister']
                : ['indexes' => []];
            foreach ($rows as $row) {
                $cells = import_csv_rows($csv)[$row['line'] - 1];
                $map = $preview['headerMap'];
                $value = static fn(string $field): string => isset($map[$field]) ? trim((string)($cells[$map[$field]] ?? '')) : '';
                $sourceKey = 'executive-budget:' . hash('sha256', $value('importSourceSheet') . '|' . $value('importSourceRow'));
                $existingIndex = null;
                foreach ($register['indexes'] as $index => $candidate) {
                    if (($candidate['source'] ?? '') === $sourceKey) {
                        $existingIndex = $index;
                        break;
                    }
                }
                $indexData = [
                    'accountCode' => $value('accountCode'),
                    'expense' => $value('expenseName') !== '' ? $value('expenseName') : $value('description'),
                    'category' => $value('registerCategory'),
                    'appropriation' => import_amount($value('appropriation')),
                    'adjustments' => $existingIndex === null ? [] : ($register['indexes'][$existingIndex]['adjustments'] ?? []),
                    'obligations' => $existingIndex === null ? [] : ($register['indexes'][$existingIndex]['obligations'] ?? []),
                    'source' => $sourceKey,
                ];
                if ($existingIndex === null) {
                    $register['indexes'][] = $indexData;
                } else {
                    $register['indexes'][$existingIndex] = $indexData;
                }
            }
            store_cpdo_save($db, $user, [
                'aipEntryId' => (string)$aipEntryId,
                'register' => $register,
                'baseRevision' => $current['revision'],
            ]);
            $registerEntries += count($rows);
        }
        foreach ($indexRows as $objectKey => $rows) {
            $firstRow = $rows[0];
            $objectType = (string)($firstRow['budgetObjectType'] ?? 'EXECUTIVE');
            $objectId = (string)($firstRow['budgetObjectId'] ?? '');
            $expectedRevision = (int)($firstRow['budgetObjectRevision'] ?? 0);
            if ($objectId === '' || $expectedRevision <= 0
                || !in_array($objectType, ['EXECUTIVE', 'OFFICE'], true)) {
                throw new ConflictException('A matched Object of Expenditure changed after preview. Preview the workbook again.');
            }
            foreach ($rows as $row) {
                if ((string)($row['budgetObjectType'] ?? '') !== $objectType
                    || (string)($row['budgetObjectId'] ?? '') !== $objectId
                    || (int)($row['budgetObjectRevision'] ?? 0) !== $expectedRevision) {
                    throw new ConflictException('A matched Object of Expenditure changed after preview. Preview the workbook again.');
                }
            }

            if ($objectType === 'OFFICE') {
                if (!preg_match('/^[1-9][0-9]{0,19}$/', $objectId)) {
                    throw new ConflictException('A matched office Object of Expenditure is invalid. Preview the workbook again.');
                }
                $lockObject = $db->prepare(
                    'SELECT o.fiscal_year, o.expenditure_indexes, o.adopted_at, o.revision,
                            o.office_code, o.expense_line, o.annual_budget, o.account_code,
                            o.account_expense, d.office_name AS implementing_office
                     FROM office_expenditure_objects o
                     INNER JOIN offices d ON d.office_code = o.office_code
                     WHERE o.office_expenditure_object_identifier = ?
                     FOR UPDATE'
                );
                $lockObject->execute([$objectId]);
                $object = $lockObject->fetch();
                if (!$object || (int)$object['fiscal_year'] !== $year) {
                    throw new ConflictException('A matched office Object of Expenditure was removed or moved to another fiscal year. Preview the workbook again.');
                }
                $typeDetails = office_expenditure_object_type_details((string)$object['expense_line']);
                $objectCategory = (string)($typeDetails['indexCategory'] ?? '');
                if ($objectCategory === '') {
                    throw new RuntimeException('The matched office Object of Expenditure has an invalid expenditure type.');
                }
                $object['budget_description'] = (string)$object['account_expense'];
                $effectiveBudget = [
                    'psAmount' => 0.0,
                    'mooeAmount' => 0.0,
                    'feAmount' => 0.0,
                    'coAmount' => 0.0,
                    'specialPurposeAmount' => 0.0,
                ];
                $effectiveBudget[$objectCategory] = (float)$object['annual_budget'];
                if (in_array($objectCategory, ['mooeAmount', 'feAmount', 'coAmount'], true)) {
                    $effectiveBudget[$objectCategory] += store_office_object_augmentation_net(
                        $db,
                        $objectId,
                        $objectCategory,
                        (int)$object['fiscal_year']
                    );
                }
                $eventId = 'office-object-' . $objectId;
                $auditReference = $eventId;
            } else {
                $lockObject = $db->prepare(
                    'SELECT fiscal_year, expenditure_indexes, adopted_at, revision,
                            implementing_office, budget_description, personal_services AS psAmount,
                            maintenance_operating AS mooeAmount, financial_expenses AS feAmount,
                            capital_outlay AS coAmount
                     FROM executive_budget_entries
                     WHERE budget_entry_identifier = ?
                     FOR UPDATE'
                );
                $lockObject->execute([$objectId]);
                $object = $lockObject->fetch();
                if (!$object || (int)$object['fiscal_year'] !== $year) {
                    throw new ConflictException('A matched Object of Expenditure was removed or moved to another fiscal year. Preview the workbook again.');
                }
                $effectiveBudget = $object;
                foreach (['mooeAmount', 'feAmount', 'coAmount'] as $category) {
                    $effectiveBudget[$category] += store_budget_augmentation_net(
                        $db,
                        $objectId,
                        $category,
                        (int)$object['fiscal_year']
                    );
                }
                $eventId = $objectId;
                $auditReference = $objectId;
            }
            if ((int)$object['revision'] !== $expectedRevision) {
                throw new ConflictException('A matched Object of Expenditure changed after preview. Preview the workbook again.');
            }

            $indexes = $object['expenditure_indexes'] === null || $object['expenditure_indexes'] === ''
                ? []
                : json_decode((string)$object['expenditure_indexes'], true);
            if (!is_array($indexes) || !valid_expenditure_indexes($indexes, $effectiveBudget)) {
                throw new RuntimeException('The matched Object of Expenditure has invalid saved index data.');
            }
            foreach ($rows as $row) {
                $cells = import_csv_rows($csv)[$row['line'] - 1];
                $map = $preview['headerMap'];
                $value = static fn(string $field): string => isset($map[$field]) ? trim((string)($cells[$map[$field]] ?? '')) : '';
                $sourceKey = 'cpdo:' . hash('sha256', $year . '|' . $value('importSourceSheet') . '|' . $value('importSourceRow'));
                $transactions = json_decode($value('indexTransactions'), true);
                if (!is_array($transactions)) {
                    throw new ConflictException('The CPDO transaction data changed after preview. Preview the workbook again.');
                }
                $existingIndex = null;
                foreach ($indexes as $index => $candidate) {
                    if (($candidate['source'] ?? '') === $sourceKey) {
                        $existingIndex = $index;
                        break;
                    }
                }
                $mergedTransactions = [];
                if ($existingIndex !== null) {
                    foreach ($indexes[$existingIndex]['transactions'] as $transaction) {
                        $key = hash('sha256', $transaction['date'] . '|' . $transaction['obreNumber'] . '|' . import_normalize_description($transaction['description']));
                        $mergedTransactions[$key] = $transaction;
                    }
                }
                foreach ($transactions as $transaction) {
                    if (!is_array($transaction)) {
                        throw new ConflictException('The CPDO transaction data changed after preview. Preview the workbook again.');
                    }
                    $key = hash('sha256', (string)($transaction['date'] ?? '') . '|' . (string)($transaction['obreNumber'] ?? '') . '|' . import_normalize_description((string)($transaction['description'] ?? '')));
                    $mergedTransactions[$key] = $transaction;
                }
                $indexData = [
                    'source' => $sourceKey,
                    'accountCode' => $value('accountCode'),
                    'expense' => $value('expenseName') !== '' ? $value('expenseName') : $value('description'),
                    'category' => $value('registerCategory'),
                    'appropriation' => import_amount($value('appropriation')),
                    'transactions' => array_values($mergedTransactions),
                    'cpdoExcelReference' => $value('importSourceSheet') . ' · Row ' . $value('importSourceRow'),
                ];
                usort($indexData['transactions'], static fn(array $left, array $right): int =>
                    strcmp($left['date'], $right['date']) ?: strcmp($left['obreNumber'], $right['obreNumber']));
                if ($object['adopted_at'] !== null
                    && $existingIndex !== null
                    && $indexes[$existingIndex] != $indexData) {
                    throw new ConflictException('This approved and adopted Object of Expenditure allows new indexes only; existing CPDO index records cannot be changed.');
                }
                if ($existingIndex === null) {
                    $indexes[] = $indexData;
                } else {
                    $indexes[$existingIndex] = $indexData;
                }
                $indexEntries++;
            }
            if (!valid_expenditure_indexes($indexes, $effectiveBudget)) {
                throw new ValidationException('The imported index appropriations and transactions exceed the matched Object of Expenditure budget.');
            }
            $indexesJson = json_encode($indexes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($indexesJson)) {
                throw new RuntimeException('The imported Index of Expenditure data could not be encoded.');
            }
            $revision = $expectedRevision + 1;
            if ($objectType === 'OFFICE') {
                $saveIndexes = $db->prepare(
                    'UPDATE office_expenditure_objects
                     SET expenditure_indexes = ?, revision = ?
                     WHERE office_expenditure_object_identifier = ? AND revision = ?'
                );
                $saveIndexes->execute([$indexesJson, $revision, $objectId, $expectedRevision]);
            } else {
                $saveIndexes = $db->prepare(
                    'UPDATE executive_budget_entries
                     SET expenditure_indexes = ?, revision = ?, updated_by = ?
                     WHERE budget_entry_identifier = ? AND revision = ?'
                );
                $saveIndexes->execute([$indexesJson, $revision, $user['id'], $objectId, $expectedRevision]);
            }
            if ($saveIndexes->rowCount() !== 1) {
                throw new ConflictException('A matched Object of Expenditure changed while its index was being imported. Preview the workbook again.');
            }
            add_audit(
                $db,
                $user,
                'IMPORT_CPDO_INDEX',
                $auditReference,
                'Imported ' . count($rows) . ' Index of Expenditure worksheet(s) under '
                    . (string)$object['budget_description'] . ' for ' . (string)$object['implementing_office'] . '.'
            );
            record_ledger_event($db, 'budget', $eventId, $revision, (int)$user['id'], (string)$user['name'], [
                'id' => $objectId,
                'officeObjectId' => $objectType === 'OFFICE' ? (int)$objectId : null,
                'expenditureIndexes' => $indexes,
                'revision' => $revision,
            ]);
            $updated++;
        }
        if ($officeBudgetEntries > 0) {
            record_ledger_event($db, 'budget', null, 0, (int)$user['id'], (string)$user['name'], [
                'fiscalYear' => $year,
                'officeBudgetEntries' => $officeBudgetEntries,
            ]);
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }

    $skipped = (int)($preview['summary']['skip'] ?? 0);
    add_audit($db, $user, 'IMPORT_' . strtoupper($kind), (string)$year, 'Imported ' . $created . ' new, ' . $updated . ' updated, ' . $officeBudgetEntries . ' office-level appropriation line(s), ' . $registerEntries . ' CPDO register line(s), and ' . $indexEntries . ' Index of Expenditure worksheet(s); skipped ' . $skipped . ' row(s) from the import into ' . aip_fiscal_year_label($year) . '.');
    return [
        'created' => $created,
        'updated' => $updated,
        'registerEntries' => $registerEntries,
        'indexEntries' => $indexEntries,
        'officeBudgetEntries' => $officeBudgetEntries,
        'skipped' => $skipped,
        'offices' => aip_offices(),
    ];
}
