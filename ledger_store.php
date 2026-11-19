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
        'aipRefCode', 'ppaDescription', 'officeDepartment', 'startDate', 'completionDate',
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
    $content['createdBy'] = 'aip.edit';
    return $content + [
        'budgetPlan' => 'aip.plan',
        'budgetPerformance' => 'aip.performance',
        'physicalPerformance' => 'aip.performance',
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
function assert_entry_change_allowed(array $user, array $old, array $new, ?string $storedOfficeCode, ?string $newOfficeCode, bool $allowIncomplete = false): void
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
    if ($storedOfficeCode !== null && $newOfficeCode !== null && strcasecmp($storedOfficeCode, $newOfficeCode) !== 0) {
        throw new ValidationException('The implementing office of an existing AIP cannot be reassigned. Ask ' . aip_office_name($newOfficeCode) . ' to encode its own project.', 403);
    }
    // A stored row whose implementing office is not in the canonical list has no department
    // encoder to own it, so the system administrator may still repair it. That is the only way
    // `aip.edit` is granted outside an office match.
    $context = ['officeCode' => $newOfficeCode, 'legacy' => $storedOfficeCode === null];
    $changed = entry_changed_fields($old, $new);
    $oldStatus = (string)($old['status'] ?? '');
    $newStatus = (string)($new['status'] ?? '');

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
        if ($newStatus === 'POSTED' && !valid_budget_plan($new['budgetPlan'] ?? null, $new)) {
            throw new ValidationException('Complete the quarterly budget plan so each fund category matches its annual AIP amount before posting this AIP.', 403);
        }
    }

    // An encoder works on the rows still in the office's hands -- a draft, one under review, or
    // one the reviewer returned with changes requested or a rejection. The system administrator
    // keeps the ability to correct a row at any stage, which is the escape hatch for a posted typo.
    if (array_intersect($changed, entry_content_fields()) !== [] && !in_array($oldStatus, ['DRAFT', 'PENDING', 'CHANGES_REQUESTED', 'REJECTED'], true)) {
        throw new ValidationException('Draft, pending or returned entries only: this AIP has already been posted.', 403);
    }

    if ((string)$user['role'] === 'MONITORING') {
        // Requirement: monitoring encodes physical and financial performance, and nothing else.
        if (array_diff($changed, ['budgetPerformance', 'physicalPerformance']) !== [] || $oldStatus !== 'POSTED') {
            throw new ValidationException('Monitoring records quarterly physical and financial performance only, and only on a posted AIP.', 403);
        }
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

/**
 * Saves one ledger entry (create or update) inside the surrounding transaction, if any.
 *
 * `$fiscalYear` is the year the caller intends. A create adopts it (or the active year when the
 * caller names none); an update may only ever stay in the year the row already belongs to, so an
 * AIP cannot be moved between fiscal years by editing it.
 */
function store_save_entry(PDO $db, array $user, array $entry, ?int $baseRevision, ?int $fiscalYear = null, bool $allowIncomplete = false, bool $alreadyApprovedImport = false): array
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
                assert_entry_change_allowed($user, $old, $entry, $storedOfficeCode, $newOfficeCode, $allowIncomplete);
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
        if ($status === 'POSTED' && !valid_budget_plan($new['budgetPlan'] ?? null, $new)) {
            throw new ValidationException('Complete the quarterly budget plan so each fund category matches its annual AIP amount before posting this AIP.', 403);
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

        $approvalRequests = $db->prepare(
            "DELETE ar FROM approval_requests ar
             WHERE (ar.request_type = 'obligation_register' AND ar.target_identifier IN (
                 SELECT l.ledger_entry_identifier FROM ledger_entries l WHERE l.fiscal_year = ?
             ))
             OR (ar.request_type = 'budget_entry' AND ar.target_identifier IN (
                 SELECT b.budget_entry_identifier
                 FROM executive_budget_entries b
                 JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
                 WHERE l.fiscal_year = ?
             ))"
        );
        $approvalRequests->execute([$year, $year]);
        $approvalRequestCount = $approvalRequests->rowCount();

        $budgets = $db->prepare(
            'DELETE b FROM executive_budget_entries b
             JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier
             WHERE l.fiscal_year = ?'
        );
        $budgets->execute([$year]);
        $budgetCount = $budgets->rowCount();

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
                . ', ' . $obligationCount . ' obligation request(s), '
                . $approvalRequestCount . ' related approval request(s), and '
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
        'deletedObligationRequests' => $obligationCount,
        'deletedApprovalRequests' => $approvalRequestCount,
        'deletedReviewEvents' => $reviewCount,
    ];
}

/**
 * Removes the active year's budget entries and their attached queue/feed records.
 * The confirmed year is checked again server-side to prevent clearing a newly active year.
 */
function store_clear_active_budgets(PDO $db, array $user, int $expectedYear): array
{
    aip_require($user, 'budget.delete.bulk', 'Only Budget administrators can clear all Executive Budget entries.');
    $year = store_active_fiscal_year($db);
    if ($expectedYear !== $year) {
        throw new ConflictException('The active fiscal year changed. Refresh the page and confirm the current year before clearing budget entries.');
    }
    assert_fiscal_year_open($db, $year);

    $db->beginTransaction();
    try {
        $count = $db->prepare('SELECT COUNT(*) FROM executive_budget_entries WHERE fiscal_year = ?');
        $count->execute([$year]);
        $budgetCount = (int)$count->fetchColumn();

        $approvalRequests = $db->prepare(
            "DELETE ar FROM approval_requests ar
             JOIN executive_budget_entries b ON b.budget_entry_identifier = ar.target_identifier
             WHERE ar.request_type = 'budget_entry' AND b.fiscal_year = ?"
        );
        $approvalRequests->execute([$year]);
        $approvalRequestCount = $approvalRequests->rowCount();

        $events = $db->prepare(
            "DELETE e FROM ledger_events e
             JOIN executive_budget_entries b ON b.budget_entry_identifier = e.entry_identifier
             WHERE b.fiscal_year = ? AND e.event_type = 'budget'"
        );
        $events->execute([$year]);

        $entries = $db->prepare('DELETE FROM executive_budget_entries WHERE fiscal_year = ?');
        $entries->execute([$year]);
        $deletedBudgets = $entries->rowCount();
        if ($deletedBudgets !== $budgetCount) {
            throw new RuntimeException('The active-year budget count changed while clearing entries; the operation was rolled back.');
        }

        add_audit(
            $db,
            $user,
            'CLEAR_ACTIVE_BUDGETS',
            (string)$year,
            'Cleared ' . $deletedBudgets . ' Executive Budget entr' . ($deletedBudgets === 1 ? 'y' : 'ies')
                . ' and ' . $approvalRequestCount . ' related approval request(s) from FY ' . $year . '.'
        );
        record_ledger_event($db, 'reset', null, 0, (int)$user['id'], (string)$user['name'], [
            'fiscalYear' => $year,
            'budgets' => $deletedBudgets,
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
        'deletedApprovalRequests' => $approvalRequestCount,
    ];
}

function store_delete_entry(PDO $db, array $user, string $id, ?int $baseRevision): void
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
        $budgetReference = $db->prepare('SELECT COUNT(*) FROM executive_budget_entries WHERE aip_entry_identifier = ?');
        $budgetReference->execute([$id]);
        if ((int)$budgetReference->fetchColumn() > 0) {
            throw new ValidationException('This AIP has budget entries assigned to it. Reassign or delete those budget entries before deleting the AIP.', 403);
        }
        $obligationReference = $db->prepare('SELECT COUNT(*) FROM obligation_requests WHERE aip_entry_identifier = ?');
        $obligationReference->execute([$id]);
        if ((int)$obligationReference->fetchColumn() > 0) {
            throw new ValidationException('This AIP has linked ObR request history and cannot be deleted.', 403);
        }
        $delete = $db->prepare('DELETE FROM ledger_entries WHERE ledger_entry_identifier = ?');
        $delete->execute([$id]);
        store_review_history_delete($db, $id);
        add_audit(
            $db,
            $user,
            'DELETE_ENTRY',
            (string)($old['aipRefCode'] ?? $id),
            'Deleted AIP "' . (string)($old['ppaDescription'] ?? '') . '" for ' . (string)($old['officeDepartment'] ?? 'unspecified office') . ' (' . (string)($old['status'] ?? 'unknown status') . ', FY ' . (int)$row['fiscal_year'] . ').'
        );
        record_ledger_event($db, 'deleted', $id, (int)$row['revision'], $user['id'], $user['name'], null);
        $db->commit();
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

/**
 * Refuses a direct write from a role whose writes must go through the approval queue.
 *
 * The API routes an office encoder to the queue, but the rule belongs here too: this is what
 * makes requirement 2 hold even if a future endpoint forgets the routing. The approval apply
 * path passes the deciding budget officer, who does not hold `approval.submit`, so it is
 * unaffected.
 */
function assert_direct_write_allowed(array $user): void
{
    if (aip_role_allows($user, 'approval.submit')) {
        throw new ValidationException('Your changes are applied by the budget administrator: submit them for approval instead of saving directly.', 403);
    }
}

function store_budgets(PDO $db, ?int $fiscalYear = null): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $statement = $db->prepare('SELECT budget_entry_identifier AS id, aip_entry_identifier AS aipEntryId, fiscal_year AS fiscalYear, implementing_office AS office, budget_description AS description, funding_source AS fundingSource, personal_services AS psAmount, maintenance_operating AS mooeAmount, financial_expenses AS feAmount, capital_outlay AS coAmount, remarks, revision, updated_at AS updatedAt FROM executive_budget_entries WHERE fiscal_year = ? ORDER BY implementing_office, funding_source, budget_description, budget_entry_identifier');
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
        $row['aipRefCode'] = $row['aipEntryId'] !== null ? ($aipReferences[$row['aipEntryId']] ?? '') : '';
    }
    unset($row);
    return $rows;
}

/**
 * Returns only the summed annual budget categories linked to posted AIPs.
 *
 * Monitoring users need the workbook's Annual Budget Amount without access to individual
 * Executive Budget records, descriptions, remarks, or revisions.
 */
function store_ppa_budget_totals(PDO $db, ?int $fiscalYear = null): array
{
    $year = $fiscalYear ?? store_active_fiscal_year($db);
    $postedAipIds = [];
    foreach (store_ledger_entries($db, $year) as $entry) {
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
        $amounts = [
            'psAmount' => (float)$row['psAmount'],
            'mooeAmount' => (float)$row['mooeAmount'],
            'feAmount' => (float)$row['feAmount'],
            'coAmount' => (float)$row['coAmount'],
        ];
        $amounts['totalAmount'] = array_sum($amounts);
        $totals[$aipEntryId] = $amounts;
    }
    return $totals;
}

function store_budget_save(PDO $db, array $user, array $payload, bool $allowIncomplete = false): array
{
    aip_require($user, 'budget.write', 'Your role cannot add or edit Executive Budget entries.');
    assert_direct_write_allowed($user);
    $entry = $payload['entry'] ?? null;
    $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
    if (!is_array($entry)) {
        throw new ValidationException('Enter a valid budget entry.');
    }
    if (isset($entry['description']) && !is_string($entry['description'])) {
        throw new ValidationException('Enter a valid budget description.');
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
    $id = trim((string)($entry['id'] ?? ''));
    $aipEntryId = trim((string)($entry['aipEntryId'] ?? ''));
    $office = trim((string)($entry['office'] ?? ''));
    $fundingSource = trim((string)($entry['fundingSource'] ?? ''));
    $description = trim((string)($entry['description'] ?? ''));
    $remarks = trim((string)($entry['remarks'] ?? ''));
    if (($id !== '' && !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) || (!$allowIncomplete && $description === '') || strlen($description) > 240 || strlen($remarks) > 1000) {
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
    $save = $db->prepare('INSERT INTO executive_budget_entries (budget_entry_identifier, aip_entry_identifier, fiscal_year, implementing_office, budget_description, funding_source, personal_services, maintenance_operating, financial_expenses, capital_outlay, revision, remarks, created_by, updated_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE aip_entry_identifier = VALUES(aip_entry_identifier), fiscal_year = VALUES(fiscal_year), implementing_office = VALUES(implementing_office), budget_description = VALUES(budget_description), funding_source = VALUES(funding_source), personal_services = VALUES(personal_services), maintenance_operating = VALUES(maintenance_operating), financial_expenses = VALUES(financial_expenses), capital_outlay = VALUES(capital_outlay), revision = VALUES(revision), remarks = VALUES(remarks), updated_by = VALUES(updated_by)');
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $previous = null;
        if ($isNew) {
            $revision = 1;
        } else {
            $lock = $db->prepare('SELECT aip_entry_identifier, budget_description, funding_source, personal_services, maintenance_operating, financial_expenses, capital_outlay, remarks, revision, fiscal_year FROM executive_budget_entries WHERE budget_entry_identifier = ? FOR UPDATE');
            $lock->execute([$id]);
            $locked = $lock->fetch();
            if (!$locked) {
                throw new ValidationException('Budget entry was not found. Reload the dashboard and try again.', 404);
            }
            if ($baseRevision === null || (int)$locked['revision'] !== $baseRevision) {
                throw new ConflictException('This budget entry was changed by someone else. Reload the dashboard to see the current version.');
            }
            $fiscalYear = (int)$locked['fiscal_year'];
            $revision = (int)$locked['revision'] + 1;
            $previous = [
                'aipEntryId' => (string)$locked['aip_entry_identifier'],
                'description' => (string)$locked['budget_description'],
                'fundingSource' => (string)$locked['funding_source'],
                'psAmount' => (string)$locked['personal_services'],
                'mooeAmount' => (string)$locked['maintenance_operating'],
                'feAmount' => (string)$locked['financial_expenses'],
                'coAmount' => (string)$locked['capital_outlay'],
                'remarks' => (string)$locked['remarks'],
            ];
        }
        $linkedAipId = $aipEntryId === '' ? null : $aipEntryId;
        $save->execute([$id, $linkedAipId, $fiscalYear, $office, $description, $fundingSource, $amounts['psAmount'], $amounts['mooeAmount'], $amounts['feAmount'], $amounts['coAmount'], $revision, $remarks, $isNew ? $user['id'] : null, $user['id']]);
        $budgetValues = [
            'aipEntryId' => $aipEntryId,
            'description' => $description,
            'fundingSource' => $fundingSource,
            'psAmount' => $amounts['psAmount'],
            'mooeAmount' => $amounts['mooeAmount'],
            'feAmount' => $amounts['feAmount'],
            'coAmount' => $amounts['coAmount'],
            'remarks' => $remarks,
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
            'fundingSource' => $fundingSource,
            'psAmount' => $amounts['psAmount'],
            'mooeAmount' => $amounts['mooeAmount'],
            'feAmount' => $amounts['feAmount'],
            'coAmount' => $amounts['coAmount'],
            'remarks' => $remarks,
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

function store_budget_delete(PDO $db, array $user, string $id, ?int $baseRevision): void
{
    aip_require($user, 'budget.write', 'Your role cannot delete Executive Budget entries.');
    assert_direct_write_allowed($user);
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $lock = $db->prepare('SELECT implementing_office, budget_description, revision, fiscal_year FROM executive_budget_entries WHERE budget_entry_identifier = ? FOR UPDATE');
        $lock->execute([$id]);
        $entry = $lock->fetch();
        if (!$entry) {
            throw new ValidationException('Budget entry was not found. It may already have been deleted.', 404);
        }
        assert_fiscal_year_open($db, (int)$entry['fiscal_year']);
        if ($baseRevision !== null && $baseRevision !== (int)$entry['revision']) {
            throw new ConflictException('This budget entry was changed by someone else. Reload the dashboard to see the current version.');
        }
        $delete = $db->prepare('DELETE FROM executive_budget_entries WHERE budget_entry_identifier = ?');
        $delete->execute([$id]);
        add_audit($db, $user, 'DELETE_EXEC_BUDGET', $id, 'Deleted executive budget entry: ' . $entry['budget_description'] . ' (' . $entry['implementing_office'] . ').');
        record_ledger_event($db, 'budget', $id, (int)$entry['revision'], $user['id'], $user['name'], ['id' => $id, 'deleted' => true, 'revision' => (int)$entry['revision']]);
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
    assert_direct_write_allowed($user);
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
        $linkedBudget = $db->prepare('SELECT budget_entry_identifier FROM executive_budget_entries WHERE aip_entry_identifier = ? LIMIT 1 FOR UPDATE');
        $linkedBudget->execute([$aipEntryId]);
        if ($linkedBudget->fetchColumn() === false) {
            throw new ValidationException('This AIP has no linked Executive Budget entry. Add a budget entry for this AIP first.');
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
        throw new ValidationException('The selected appropriation index is missing or ambiguous. Refresh the AIP register and choose an available index.');
    }
    return (int)$matches[0];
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

function store_obligation_requests(PDO $db, array $user, int $fiscalYear): array
{
    $sql = 'SELECT r.request_identifier AS id, r.obr_number AS obrNo, r.fiscal_year AS fiscalYear, r.aip_entry_identifier AS aipEntryId, r.office_code AS officeCode, r.request_date AS requestDate, r.payee, r.particulars, r.expense_line AS expenseLine, r.account_code AS accountCode, r.account_expense AS accountExpense, r.amount, r.status, r.revision, r.requested_by AS requestedById, requester.display_name AS requestedBy, r.reviewed_by AS reviewedById, reviewer.display_name AS reviewedBy, r.reviewed_at AS reviewedAt, r.review_remarks AS reviewRemarks, l.ledger_entry_data AS aipData FROM obligation_requests r JOIN ledger_entries l ON l.ledger_entry_identifier = r.aip_entry_identifier LEFT JOIN users requester ON requester.user_identifier = r.requested_by LEFT JOIN users reviewer ON reviewer.user_identifier = r.reviewed_by WHERE r.fiscal_year = ?';
    $params = [$fiscalYear];
    if ((string)($user['role'] ?? '') === 'ENCODER') {
        $officeCode = trim((string)($user['officeCode'] ?? $user['office_code'] ?? ''));
        if (!aip_valid_office_code($officeCode)) {
            return [];
        }
        $sql .= ' AND r.office_code = ? AND l.office_code = ?';
        $params[] = $officeCode;
        $params[] = $officeCode;
    }
    $sql .= ' ORDER BY r.created_at DESC, r.request_identifier DESC';
    $statement = $db->prepare($sql);
    $statement->execute($params);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $aip = json_decode((string)$row['aipData'], true);
        $row['aipRefCode'] = is_array($aip) ? (string)($aip['aipRefCode'] ?? '') : '';
        $row['aipProject'] = is_array($aip) ? (string)($aip['ppaDescription'] ?? '') : '';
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
    $expenseLine = strtoupper(trim((string)($payload['expenseLine'] ?? '')));
    $accountCode = trim((string)($payload['accountCode'] ?? ''));
    $accountExpense = trim((string)($payload['accountExpense'] ?? ''));
    $payee = trim((string)($payload['payee'] ?? ''));
    $particulars = trim((string)($payload['particulars'] ?? ''));
    $amountValue = $payload['amount'] ?? null;
    if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $aipEntryId)) {
        throw new ValidationException('Choose a valid posted AIP project.');
    }
    if (!in_array($expenseLine, ['PS', 'MOOE', 'FE', 'CO'], true)) {
        throw new ValidationException('Choose a valid expense line.');
    }
    if ($accountCode === '' || strlen($accountCode) > 80 || $accountExpense === '' || strlen($accountExpense) > 240) {
        throw new ValidationException('Choose an appropriation index from the selected AIP.');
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
        assert_fiscal_year_open($db, $fiscalYear);

        $field = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][$expenseLine];
        $allocation = max(0.0, (float)($aip[$field] ?? 0));
        if ($allocation <= 0) {
            throw new ValidationException('The selected AIP has no allocation for that expense line.');
        }
        $register = is_array($aip['cpdoRegister'] ?? null) ? $aip['cpdoRegister'] : ['indexes' => []];
        if (!valid_cpdo_register($register, $aip)) {
            throw new ConflictException('Set up or correct this AIP\'s obligation register before submitting a request.');
        }
        $indexPosition = obligation_request_register_index($register, $accountCode, $accountExpense, $field);
        $index = $register['indexes'][$indexPosition];
        $indexBalance = obligation_request_index_balance($index);
        $reserved = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM obligation_requests WHERE aip_entry_identifier = ? AND expense_line = ? AND account_code = ? AND account_expense = ? AND status = 'PENDING'");
        $reserved->execute([$aipEntryId, $expenseLine, $accountCode, $accountExpense]);
        $remaining = max(0.0, $indexBalance['remaining'] - (float)$reserved->fetchColumn());
        if ($amount > $remaining + 0.00001) {
            throw new ValidationException('The requested amount exceeds the remaining allocation of ' . number_format($remaining, 2, '.', ',') . '.');
        }

        $identifier = 'obr-' . bin2hex(random_bytes(16));
        $obrNumber = 'OBR-' . $fiscalYear . '-' . strtoupper(bin2hex(random_bytes(4)));
        $insert = $db->prepare("INSERT INTO obligation_requests (request_identifier, obr_number, fiscal_year, aip_entry_identifier, office_code, request_date, payee, particulars, expense_line, account_code, account_expense, amount, status, requested_by) VALUES (?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?, 'PENDING', ?)");
        $insert->execute([$identifier, $obrNumber, $fiscalYear, $aipEntryId, $officeCode, $payee, $particulars, $expenseLine, $accountCode, $accountExpense, number_format($amount, 2, '.', ''), (int)$user['id']]);
        add_audit($db, $user, 'CREATE_OBR_REQUEST', $obrNumber, 'Submitted an ObR request for AIP ' . (string)($aip['aipRefCode'] ?? $aipEntryId) . ', ' . $expenseLine . ', ' . number_format($amount, 2, '.', '') . '.');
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
        'fiscalYear' => $fiscalYear,
        'aipEntryId' => $aipEntryId,
        'officeCode' => $officeCode,
        'requestDate' => date('Y-m-d'),
        'payee' => $payee,
        'particulars' => $particulars,
        'expenseLine' => $expenseLine,
        'accountCode' => $accountCode,
        'accountExpense' => $accountExpense,
        'amount' => $amount,
        'status' => 'PENDING',
        'revision' => 1,
    ];
}

function store_obligation_request_decide(PDO $db, array $user, string $identifier, string $decision, string $remarks): array
{
    aip_require($user, 'obligation.request.decide', 'Your role cannot review ObR requests.');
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
        if ($request['requested_by'] !== null && (int)$request['requested_by'] === (int)$user['id'] && $decision !== 'DISBURSED') {
            throw new ValidationException('A request must be reviewed by someone other than its requester.', 403);
        }
        $expectedStatus = $decision === 'DISBURSED' ? 'APPROVED' : 'PENDING';
        if ($request['status'] !== $expectedStatus) {
            throw new ConflictException('Only ' . strtolower($expectedStatus) . ' ObR requests can be ' . strtolower($decision) . '.');
        }
        assert_fiscal_year_open($db, (int)$request['fiscal_year']);
        if ($decision === 'APPROVED') {
            $aipFind = $db->prepare('SELECT ledger_entry_data, revision, fiscal_year FROM ledger_entries WHERE ledger_entry_identifier = ? FOR UPDATE');
            $aipFind->execute([$request['aip_entry_identifier']]);
            $aipRow = $aipFind->fetch();
            $aip = $aipRow ? json_decode((string)$aipRow['ledger_entry_data'], true) : null;
            if (!is_array($aip) || strtoupper((string)($aip['status'] ?? '')) !== 'POSTED' || (int)$aipRow['fiscal_year'] !== (int)$request['fiscal_year']) {
                throw new ConflictException('The linked AIP is no longer posted in this fiscal year.');
            }
            $field = ['PS' => 'psAmount', 'MOOE' => 'mooeAmount', 'FE' => 'feAmount', 'CO' => 'coAmount'][(string)$request['expense_line']];
            $allocation = max(0.0, (float)($aip[$field] ?? 0));
            $register = is_array($aip['cpdoRegister'] ?? null) ? $aip['cpdoRegister'] : ['indexes' => []];
            if (!valid_cpdo_register($register, $aip)) {
                throw new ConflictException('The linked AIP obligation register is missing or invalid.');
            }
            $indexPosition = obligation_request_register_index($register, (string)$request['account_code'], (string)$request['account_expense'], $field);
            $index = &$register['indexes'][$indexPosition];
            $indexBalance = obligation_request_index_balance($index);
            $reserved = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM obligation_requests WHERE aip_entry_identifier = ? AND expense_line = ? AND account_code = ? AND account_expense = ? AND status = 'PENDING' AND request_identifier <> ?");
            $reserved->execute([$request['aip_entry_identifier'], $request['expense_line'], $request['account_code'], $request['account_expense'], $identifier]);
            if ((float)$indexBalance['obligated'] + (float)$request['amount'] + (float)$reserved->fetchColumn() > (float)$indexBalance['adjusted'] + 0.00001 || count($index['obligations']) >= 1000) {
                throw new ConflictException('The appropriation index no longer has enough balance to approve this request.');
            }
            $index['obligations'][] = [
                'date' => (string)$request['request_date'],
                'obreNumber' => (string)$request['obr_number'],
                'description' => substr((string)$request['payee'] . ' - ' . (string)$request['particulars'], 0, 1000),
                'amount' => (float)$request['amount'],
            ];
            unset($index);
            if (!valid_cpdo_register($register, $aip)) {
                throw new ConflictException('This request would exceed the linked appropriation index.');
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
    return analytics_report($confined ? [] : store_ledger_entries($db, $fiscalYear), $confined ? null : $officeCode);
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

function store_import_context(PDO $db, ?int $fiscalYear = null): array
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
    return [$existingRefCodes, $postedAipRefs, $postedAipEntries];
}

/**
 * Re-parses and commits a bulk import inside a single transaction. Refuses when the file hash
 * no longer matches the preview, so the rows a user approved are the rows that get written.
 */
function store_import_commit(PDO $db, array $user, string $kind, string $csv, string $hash, ?int $fiscalYear = null, bool $alreadyApproved = false, string $duplicateMode = 'skip'): array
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
    if ($kind !== 'monitoring' && $duplicateMode !== 'skip') {
        throw new ValidationException('That duplicate mode is not available. Duplicate rows are skipped.', 422);
    }
    // The mode is part of what was previewed: changing it after the fact invalidates the preview,
    // so a commit can never write rows under a policy the user did not see.
    if ($kind !== 'monitoring' && !hash_equals(hash('sha256', $csv . "\0duplicateMode:" . $duplicateMode), $hash)) {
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
    [$existingRefCodes, $postedAipRefs, $postedAipEntries] = store_import_context($db, $year);
    $preview = import_validate($kind, $csv, array_keys($existingRefCodes), array_keys($postedAipRefs), $kind === 'aip' && (string)($user['role'] ?? '') === 'CPDC_ADMIN', $alreadyApproved, $postedAipEntries, $duplicateMode);
    if ($preview['summary']['error'] > 0) {
        throw new ValidationException('The file still has ' . $preview['summary']['error'] . ' row(s) with errors. Fix them and preview again.');
    }

    $db->beginTransaction();
    $created = 0;
    $updated = 0;
    $registerEntries = 0;
    $officeBudgetEntries = 0;
    $duplicates = [];
    $registerRows = [];
    foreach ($preview['rows'] as $row) {
        if ($row['action'] === 'register' && $row['status'] !== 'error' && !empty($row['aipEntryId'])) {
            $registerRows[$row['aipEntryId']][] = $row;
        }
    }
    try {
        foreach ($preview['rows'] as $row) {
            if (!empty($row['duplicate'])) {
                $duplicates[] = ['code' => (string)($row['aipRefCode'] ?? ''), 'reason' => (string)$row['duplicate']];
            }
            if ($row['status'] === 'error' || $row['action'] === 'skip' || $row['action'] === 'register') {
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
                $categoryAmounts = [
                    'psAmount' => 0.0,
                    'mooeAmount' => 0.0,
                    'feAmount' => 0.0,
                    'coAmount' => 0.0,
                ];
                if (!array_key_exists($category, $categoryAmounts)) {
                    throw new ConflictException('An office appropriation category changed after preview. Preview the workbook again.');
                }
                $categoryAmounts[$category] = $amount;
                $accountCode = $value('accountCode');
                $sourceOffice = $value('office');
                $remarks = 'Office-level appropriation'
                    . ($accountCode !== '' ? '; account code ' . $accountCode : '')
                    . ($officeName === 'Unassigned office' ? '; unrecognized source office "' . substr($sourceOffice, 0, 120) . '" imported under Unassigned office' : '')
                    . '; source ' . $sourceSheet . ', row ' . $sourceRow
                    . '. Not linked to an AIP and not an obligation.';
                $existingOfficeEntry = $db->prepare('SELECT COUNT(*) FROM executive_budget_entries WHERE budget_entry_identifier = ?');
                $existingOfficeEntry->execute([$budgetId]);
                $wasExisting = (int)$existingOfficeEntry->fetchColumn() > 0;
                $saveOfficeEntry = $db->prepare(
                    'INSERT INTO executive_budget_entries
                        (budget_entry_identifier, aip_entry_identifier, fiscal_year, implementing_office, budget_description, funding_source,
                         personal_services, maintenance_operating, financial_expenses, capital_outlay, revision, remarks, created_by, updated_by)
                     VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        implementing_office = VALUES(implementing_office),
                        budget_description = VALUES(budget_description),
                        funding_source = VALUES(funding_source),
                        personal_services = VALUES(personal_services),
                        maintenance_operating = VALUES(maintenance_operating),
                        financial_expenses = VALUES(financial_expenses),
                        capital_outlay = VALUES(capital_outlay),
                        revision = revision + 1,
                        remarks = VALUES(remarks),
                        updated_by = VALUES(updated_by)'
                );
                $saveOfficeEntry->execute([
                    $budgetId,
                    $year,
                    $officeName,
                    $expense,
                    $value('fundingSource'),
                    number_format($categoryAmounts['psAmount'], 2, '.', ''),
                    number_format($categoryAmounts['mooeAmount'], 2, '.', ''),
                    number_format($categoryAmounts['feAmount'], 2, '.', ''),
                    number_format($categoryAmounts['coAmount'], 2, '.', ''),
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
    add_audit($db, $user, 'IMPORT_' . strtoupper($kind), (string)$year, 'Imported ' . $created . ' new, ' . $updated . ' updated, ' . $officeBudgetEntries . ' office-level appropriation line(s), and ' . $registerEntries . ' CPDO register line(s); skipped ' . $skipped . ' row(s) including ' . count($duplicates) . ' duplicate reference code(s) from the import into ' . aip_fiscal_year_label($year) . '. Duplicate handling: ' . $duplicateMode . '.');
    return [
        'created' => $created,
        'updated' => $updated,
        'registerEntries' => $registerEntries,
        'officeBudgetEntries' => $officeBudgetEntries,
        'skipped' => $skipped,
        'duplicates' => $duplicates,
        'duplicateMode' => $duplicateMode,
    ];
}
