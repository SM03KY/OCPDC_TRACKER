<?php

declare(strict_types=1);

/**
 * Field-level validation shared by every ledger write path.
 *
 * These functions are pure: they throw ValidationException instead of replying, so the
 * router owns the HTTP answer and the test runner can call them directly. The original
 * messages and status codes (422 for field errors) are preserved.
 */

require_once __DIR__ . '/exceptions.php';
require_once __DIR__ . '/offices.php';

/**
 * Is this an acceptable office assignment?
 *
 * An empty value is allowed: a pure oversight account (auditor, monitor, approver) has no
 * office, and an administrator may be created before its department is decided. Anything
 * non-empty must be one of the canonical codes -- a free-text office would detach the account
 * from the office scoping the capabilities rely on.
 */
function aip_valid_office_code(mixed $value): bool
{
    if ($value === null || $value === '') {
        return true;
    }
    return is_string($value) && aip_office_exists($value);
}

/**
 * Strips the transport-only fields so they can never be persisted into ledger_entry_data.
 *
 * `officeCode` is derived server-side from the implementing office and sent back with every row
 * so the browser can decide which entries an account may edit; it must not round-trip into
 * storage, where it would be a second, writable copy of the office that scopes permissions.
 * `fiscalYear` is the same: the year lives in its own column, and copying it into the JSON would
 * create a second, client-writable answer to "which year is this row in?".
 */
function entry_payload(array $entry): array
{
    unset($entry['revision'], $entry['officeCode'], $entry['fiscalYear']);
    return $entry;
}

function aip_funding_sources(): array
{
    return [
        'General Fund',
        '20% Development Fund',
        'LDRRMF (5% Calamity)',
        'GAD Fund',
        'Budget Augmentation',
        'SEF (Special Education Fund)',
        'Other Special Purpose Appropriation',
        'National Subsidy / Grant',
        'External Borrowings',
    ];
}

function aip_valid_funding_source(mixed $value): bool
{
    if (!is_string($value)) {
        return false;
    }
    if (in_array($value, aip_funding_sources(), true)) {
        return true;
    }
    return str_starts_with($value, 'AIP: ')
        && trim(substr($value, 5)) !== ''
        && strlen($value) <= 240
        && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
}

function aip_entry_statuses(): array
{
    return ['DRAFT', 'PENDING', 'POSTED', 'CHANGES_REQUESTED', 'REJECTED'];
}

/**
 * The migration baseline fiscal year.
 *
 * Every ledger and budget record written before the fiscal-year pass belongs to this year, so it
 * is the year a backfill adopts and the initial active year a fresh database opens on. It is a
 * named constant rather than a literal spread through the codebase, and configurable through
 * AIP_BASELINE_FISCAL_YEAR for a deployment whose first year is different.
 */
function aip_baseline_fiscal_year(): int
{
    $configured = getenv('AIP_BASELINE_FISCAL_YEAR');
    if (is_string($configured) && ctype_digit($configured) && (int)$configured >= 1900 && (int)$configured <= 2999) {
        return (int)$configured;
    }
    return 2026;
}

/** A four-digit calendar year within the range the app accepts. */
function aip_valid_fiscal_year(mixed $value): bool
{
    if (is_int($value)) {
        return $value >= 1900 && $value <= 2999;
    }
    return is_string($value) && preg_match('/^\d{4}$/', $value) === 1 && (int)$value >= 1900 && (int)$value <= 2999;
}

/** The human label of a fiscal year, e.g. "FY 2026". */
function aip_fiscal_year_label(int $year): string
{
    return 'FY ' . $year;
}

/**
 * The four roles, in the order the account UI lists them.
 *
 * The order of the ENUM below must match schema.php and aip_ledger.sql exactly: the earlier
 * build let the two drift, and picking a role the database did not know about silently stored
 * an empty string instead of raising an error (MySQL is not in strict mode here).
 */
function aip_user_roles(): array
{
    return ['ENCODER', 'CPDC_ADMIN', 'BUDGET_ADMIN', 'IT_ADMIN'];
}

/** Human labels for the account UI and audit details. */
function aip_role_labels(): array
{
    return [
        'ENCODER' => 'Encoder',
        'CPDC_ADMIN' => 'CPDC Administrator',
        'BUDGET_ADMIN' => 'Budget Administrator',
        'IT_ADMIN' => 'IT / System Administrator',
    ];
}

function valid_iso_date(mixed $value): bool
{
    return is_string($value)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
        && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4));
}

function aip_amount_is_valid(mixed $value): bool
{
    return is_numeric($value)
        && is_finite((float)$value)
        && (float)$value >= 0
        && (float)$value <= 9999999999999.99;
}

function valid_budget_performance(mixed $performance): bool
{
    $fields = ['released', 'obligated', 'disbursed', 'accomplishment', 'remarks', 'proofOfPayment'];
    if (!is_array($performance) || array_diff(['Q1', 'Q2', 'Q3', 'Q4'], array_keys($performance)) || array_diff(array_keys($performance), ['Q1', 'Q2', 'Q3', 'Q4'])) {
        return false;
    }

    foreach ($performance as $quarter) {
        if (!is_array($quarter) || array_diff($fields, array_keys($quarter)) || array_diff(array_keys($quarter), [...$fields, 'checkNumber'])) {
            return false;
        }
        foreach (['released', 'obligated', 'disbursed', 'accomplishment'] as $amount) {
            if (!is_numeric($quarter[$amount]) || !is_finite((float)$quarter[$amount]) || (float)$quarter[$amount] < 0) {
                return false;
            }
        }
        if ((float)$quarter['accomplishment'] > 100 || !is_string($quarter['remarks']) || strlen($quarter['remarks']) > 1000 || !is_bool($quarter['proofOfPayment']) || (array_key_exists('checkNumber', $quarter) && (!is_string($quarter['checkNumber']) || strlen($quarter['checkNumber']) > 80))) {
            return false;
        }
    }
    return true;
}

function valid_physical_performance(mixed $performance): bool
{
    $quarters = ['Q1', 'Q2', 'Q3', 'Q4'];
    $allowedFields = [...$quarters, 'varianceAsOf', 'remarks', 'indicators'];
    $validOutputValue = static function (mixed $value): bool {
        return is_string($value)
            ? strlen($value) <= 100
            : is_numeric($value) && is_finite((float)$value) && (float)$value >= 0;
    };
    if (!is_array($performance) || array_diff([...$quarters, 'remarks'], array_keys($performance)) || array_diff(array_keys($performance), $allowedFields)) {
        return false;
    }
    if ((array_key_exists('varianceAsOf', $performance)
            && (!is_string($performance['varianceAsOf'])
                || ($performance['varianceAsOf'] !== '' && !valid_iso_date($performance['varianceAsOf']))))
        || !is_string($performance['remarks']) || strlen($performance['remarks']) > 1000) {
        return false;
    }
    foreach ($quarters as $quarterKey) {
        $quarter = $performance[$quarterKey];
        if (!is_array($quarter) || array_diff(['target', 'actual'], array_keys($quarter)) || array_diff(array_keys($quarter), ['target', 'actual'])) {
            return false;
        }
        foreach (['target', 'actual'] as $field) {
            if (!$validOutputValue($quarter[$field])) {
                return false;
            }
        }
    }
    if (array_key_exists('indicators', $performance)) {
        if (!is_array($performance['indicators']) || count($performance['indicators']) > 30) {
            return false;
        }
        foreach ($performance['indicators'] as $indicator) {
            if (!is_array($indicator)
                || array_diff(['label', ...$quarters], array_keys($indicator))
                || array_diff(array_keys($indicator), ['label', ...$quarters])
                || !is_string($indicator['label'])
                || trim($indicator['label']) === ''
                || strlen($indicator['label']) > 500) {
                return false;
            }
            foreach ($quarters as $quarterKey) {
                $quarter = $indicator[$quarterKey];
                if (!is_array($quarter)
                    || array_diff(['target', 'actual'], array_keys($quarter))
                    || array_diff(array_keys($quarter), ['target', 'actual'])) {
                    return false;
                }
                foreach (['target', 'actual'] as $field) {
                    if (!$validOutputValue($quarter[$field])) {
                        return false;
                    }
                }
            }
        }
    }
    return true;
}

function valid_budget_plan(mixed $plan, array $entry): bool
{
    $quarters = ['Q1', 'Q2', 'Q3', 'Q4'];
    $categories = ['psAmount', 'mooeAmount', 'feAmount', 'coAmount'];
    if (!is_array($plan) || array_diff($quarters, array_keys($plan)) || array_diff(array_keys($plan), $quarters)) {
        return false;
    }

    foreach ($plan as $quarter) {
        if (!is_array($quarter) || array_diff($categories, array_keys($quarter)) || array_diff(array_keys($quarter), $categories)) {
            return false;
        }
        foreach ($categories as $category) {
            if (!is_numeric($quarter[$category]) || !is_finite((float)$quarter[$category]) || (float)$quarter[$category] < 0) {
                return false;
            }
        }
    }

    foreach ($categories as $category) {
        $annualAmount = (float)($entry[$category] ?? 0);
        if (!is_finite($annualAmount) || $annualAmount < 0) {
            return false;
        }
        $annualCents = (int)round($annualAmount * 100);
        $plannedCents = array_sum(array_map(static fn(array $quarter): int => (int)round((float)$quarter[$category] * 100), $plan));
        if ($plannedCents !== $annualCents) {
            return false;
        }
    }
    return true;
}

function valid_cpdo_register(mixed $register, array $entry): bool
{
    $categories = ['psAmount', 'mooeAmount', 'feAmount', 'coAmount'];
    if (!is_array($register) || array_diff(['indexes'], array_keys($register)) || array_diff(array_keys($register), ['indexes']) || !is_array($register['indexes']) || count($register['indexes']) > 100) {
        return false;
    }
    $appropriations = array_fill_keys($categories, 0);
    foreach ($register['indexes'] as $index) {
        if (!is_array($index) || array_diff(['accountCode', 'expense', 'category', 'appropriation', 'adjustments', 'obligations'], array_keys($index)) || array_diff(array_keys($index), ['accountCode', 'expense', 'category', 'appropriation', 'adjustments', 'obligations', 'source', 'quarterlyPlan', 'cpdoExcelReference'])) {
            return false;
        }
        if (!is_string($index['accountCode']) || trim($index['accountCode']) === '' || strlen($index['accountCode']) > 80 ||
            !is_string($index['expense']) || trim($index['expense']) === '' || strlen($index['expense']) > 240 ||
            !in_array($index['category'], $categories, true) ||
            !is_numeric($index['appropriation']) || !is_finite((float)$index['appropriation']) || (float)$index['appropriation'] < 0 || (float)$index['appropriation'] > 9999999999999.99 ||
            !is_array($index['adjustments']) || count($index['adjustments']) > 200 ||
            !is_array($index['obligations']) || count($index['obligations']) > 1000) {
            return false;
        }
        if (isset($index['source']) && (!is_string($index['source']) || strlen($index['source']) > 160)) {
            return false;
        }
        if (isset($index['cpdoExcelReference']) && (!is_string($index['cpdoExcelReference']) || strlen($index['cpdoExcelReference']) > 160)) {
            return false;
        }
        $category = $index['category'];
        $baseCents = (int)round((float)$index['appropriation'] * 100);
        $adjustedCents = $baseCents;
        foreach ($index['adjustments'] as $adjustment) {
            if (!is_array($adjustment) || array_diff(['date', 'direction', 'description', 'amount'], array_keys($adjustment)) || array_diff(array_keys($adjustment), ['date', 'direction', 'description', 'amount'])) {
                return false;
            }
            if (!valid_iso_date($adjustment['date']) ||
                !in_array($adjustment['direction'], ['ADD', 'LESS'], true) ||
                !is_string($adjustment['description']) || trim($adjustment['description']) === '' || strlen($adjustment['description']) > 240 ||
                !is_numeric($adjustment['amount']) || !is_finite((float)$adjustment['amount']) || (float)$adjustment['amount'] <= 0 || (float)$adjustment['amount'] > 9999999999999.99) {
                return false;
            }
            $amountCents = (int)round((float)$adjustment['amount'] * 100);
            $adjustedCents += $adjustment['direction'] === 'ADD' ? $amountCents : -$amountCents;
        }
        if ($adjustedCents < 0) {
            return false;
        }
        if (array_key_exists('quarterlyPlan', $index)) {
            $quarters = ['Q1', 'Q2', 'Q3', 'Q4'];
            $plan = $index['quarterlyPlan'];
            if (!is_array($plan) || array_diff($quarters, array_keys($plan)) || array_diff(array_keys($plan), $quarters)) {
                return false;
            }
            $plannedCents = 0;
            foreach ($quarters as $quarter) {
                if (!is_numeric($plan[$quarter]) || !is_finite((float)$plan[$quarter]) || (float)$plan[$quarter] < 0) {
                    return false;
                }
                $plannedCents += (int)round((float)$plan[$quarter] * 100);
            }
            if ($plannedCents > $adjustedCents) {
                return false;
            }
        }
        $obligatedCents = 0;
        foreach ($index['obligations'] as $obligation) {
            if (!is_array($obligation) || array_diff(['date', 'obreNumber', 'description', 'amount'], array_keys($obligation)) || array_diff(array_keys($obligation), ['date', 'obreNumber', 'description', 'amount'])) {
                return false;
            }
            if (!valid_iso_date($obligation['date']) ||
                !is_string($obligation['obreNumber']) || strlen($obligation['obreNumber']) > 80 ||
                !is_string($obligation['description']) || trim($obligation['description']) === '' || strlen($obligation['description']) > 1000 ||
                !is_numeric($obligation['amount']) || !is_finite((float)$obligation['amount']) || (float)$obligation['amount'] <= 0 || (float)$obligation['amount'] > 9999999999999.99) {
                return false;
            }
            $obligatedCents += (int)round((float)$obligation['amount'] * 100);
        }
        if ($obligatedCents > $adjustedCents) {
            return false;
        }
        $appropriations[$category] += $baseCents;
        if ($appropriations[$category] > (int)round((float)($entry[$category] ?? 0) * 100)) {
            return false;
        }
    }
    return true;
}

/** The optional flags support standalone office-object indexes without changing AIP index rules. */
function valid_expenditure_indexes(
    mixed $indexes,
    ?array $budgetAmounts = null,
    bool $allowUndatedTransactions = false,
    bool $allowObligationOverrun = false
): bool
{
    $categories = ['psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'specialPurposeAmount'];
    if (!is_array($indexes) || count($indexes) > 100) {
        return false;
    }
    $appropriations = array_fill_keys($categories, 0);
    foreach ($indexes as $index) {
        if (!is_array($index)
            || array_diff(['source', 'accountCode', 'expense', 'category', 'appropriation', 'transactions'], array_keys($index))
            || array_diff(array_keys($index), ['source', 'accountCode', 'expense', 'category', 'appropriation', 'transactions', 'cpdoExcelReference'])
            || !is_string($index['source']) || trim($index['source']) === '' || strlen($index['source']) > 160
            || !is_string($index['accountCode']) || strlen($index['accountCode']) > 80
            || !is_string($index['expense']) || trim($index['expense']) === '' || strlen($index['expense']) > 240
            || !in_array($index['category'], $categories, true)
            || !is_numeric($index['appropriation']) || !is_finite((float)$index['appropriation']) || (float)$index['appropriation'] < 0 || (float)$index['appropriation'] > 9999999999999.99
            || !is_array($index['transactions']) || count($index['transactions']) > 2000) {
            return false;
        }
        if (isset($index['cpdoExcelReference'])
            && (!is_string($index['cpdoExcelReference']) || strlen($index['cpdoExcelReference']) > 160)) {
            return false;
        }
        $obligatedCents = 0;
        foreach ($index['transactions'] as $transaction) {
            if (!is_array($transaction)
                || array_diff(['date', 'obreNumber', 'description', 'amount'], array_keys($transaction))
                || array_diff(array_keys($transaction), ['date', 'obreNumber', 'description', 'amount'])
                || (!valid_iso_date($transaction['date'])
                    && !($allowUndatedTransactions
                        && is_string($transaction['date'])
                        && trim($transaction['date']) === ''))
                || !is_string($transaction['obreNumber']) || strlen($transaction['obreNumber']) > 80
                || !is_string($transaction['description']) || trim($transaction['description']) === '' || strlen($transaction['description']) > 1000
                || !is_numeric($transaction['amount']) || !is_finite((float)$transaction['amount']) || (float)$transaction['amount'] <= 0 || (float)$transaction['amount'] > 9999999999999.99) {
                return false;
            }
            $obligatedCents += (int)round((float)$transaction['amount'] * 100);
        }
        if (!$allowObligationOverrun && $obligatedCents > (int)round((float)$index['appropriation'] * 100)) {
            return false;
        }
        $appropriations[$index['category']] += (int)round((float)$index['appropriation'] * 100);
    }
    if ($budgetAmounts !== null) {
        foreach ($categories as $category) {
            if ($appropriations[$category] > (int)round((float)($budgetAmounts[$category] ?? 0) * 100)) {
                return false;
            }
        }
    }
    return true;
}

function expenditure_indexes_only_appended(mixed $before, mixed $after): bool
{
    if (!is_array($before) || !is_array($after) || count($before) > count($after)) {
        return false;
    }
    $before = array_values($before);
    $after = array_values($after);
    foreach ($before as $position => $index) {
        if (!array_key_exists($position, $after) || $index != $after[$position]) {
            return false;
        }
    }
    return true;
}

/**
 * Validates a whole AIP ledger entry. Throws ValidationException (422) on the first failure.
 *
 * The core AIP fields are required for normal saves, not merely type-checked. Imports may opt in
 * to incomplete records, and the reference code is always optional because the store generates it.
 */
function validate_entry_payload(mixed $entry, bool $allowIncomplete = false): array
{
    if (!is_array($entry) || !is_string($entry['id'] ?? null) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $entry['id'])) {
        throw new ValidationException('A ledger entry must have a valid identifier.');
    }
    $entry = entry_payload($entry);
    if (!array_key_exists('aipRefCode', $entry)) {
        $entry['aipRefCode'] = '';
    }

    // The AIP form displays reference and typology codes upper case (a CSS transform), so the
    // server stores them the same way. Doing it here covers direct API writers too, and keeps the
    // stored value identical to what the ledger, the exports and the audit trail show.
    foreach (['aipRefCode', 'ccTypologyCode'] as $upperField) {
        if (array_key_exists($upperField, $entry) && is_string($entry[$upperField])) {
            $entry[$upperField] = strtoupper($entry[$upperField]);
        }
    }

    // --- required AIP fields -----------------------------------------------------------------
    foreach (['aipRefCode' => 80, 'ppaDescription' => 500, 'officeDepartment' => 160, 'expectedOutputs' => 1000] as $field => $maxLength) {
        $value = $entry[$field] ?? null;
        if (!is_string($value) || strlen($value) > $maxLength || (!$allowIncomplete && $field !== 'aipRefCode' && trim($value) === '')) {
            throw new ValidationException('Required AIP fields (title, office, expected outputs) must be filled in within their maximum lengths.');
        }
    }
    $fundingSource = $entry['fundingSource'] ?? null;
    if (($fundingSource === '' && !$allowIncomplete) || ($fundingSource !== '' && !aip_valid_funding_source($fundingSource))) {
        throw new ValidationException('Choose a valid funding source for this AIP.');
    }
    foreach (['startDate', 'completionDate'] as $dateField) {
        $date = $entry[$dateField] ?? null;
        if (!is_string($date) || ($date !== '' && !valid_iso_date($date)) || ($date === '' && !$allowIncomplete)) {
            throw new ValidationException('Schedule start and completion dates must be valid calendar dates.');
        }
    }
    if ($entry['startDate'] !== '' && $entry['completionDate'] !== '' && strcmp((string)$entry['startDate'], (string)$entry['completionDate']) > 0) {
        throw new ValidationException('The schedule start date cannot be after the completion date.');
    }
    if (array_key_exists('status', $entry) && !in_array($entry['status'], aip_entry_statuses(), true)) {
        throw new ValidationException('Invalid AIP entry status.');
    }
    foreach (['psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'ccAdaptation', 'ccMitigation'] as $amountField) {
        if (!aip_amount_is_valid($entry[$amountField] ?? null)) {
            throw new ValidationException('Financial amounts must be non-negative numbers within range.');
        }
    }
    $total = (float)$entry['psAmount'] + (float)$entry['mooeAmount'] + (float)$entry['feAmount'] + (float)$entry['coAmount'];
    if ((float)$entry['ccAdaptation'] + (float)$entry['ccMitigation'] > $total + 0.005) {
        throw new ValidationException('Climate adaptation and mitigation amounts cannot exceed the total investment.');
    }
    if (array_key_exists('createdBy', $entry) && !is_string($entry['createdBy'])) {
        throw new ValidationException('The creator name must be text.');
    }
    if (array_key_exists('approvedBy', $entry) && $entry['approvedBy'] !== null && !is_string($entry['approvedBy'])) {
        throw new ValidationException('The approver name must be text.');
    }
    if (array_key_exists('ccTypologyCode', $entry) && (!is_string($entry['ccTypologyCode']) || strlen($entry['ccTypologyCode']) > 80)) {
        throw new ValidationException('The climate typology code must be text of 80 characters or fewer.');
    }

    // --- optional review / monitoring sections ----------------------------------------------
    if (array_key_exists('budgetPerformance', $entry) && !valid_budget_performance($entry['budgetPerformance'])) {
        throw new ValidationException('Quarterly budget performance data is invalid.');
    }
    if (array_key_exists('physicalPerformance', $entry) && !valid_physical_performance($entry['physicalPerformance'])) {
        throw new ValidationException('Quarterly physical performance data is invalid.');
    }
    foreach (['majorFinalOutput' => 500, 'performanceIndicators' => 1000, 'outputUnit' => 40] as $field => $maxLength) {
        if (array_key_exists($field, $entry) && (!is_string($entry[$field]) || strlen($entry[$field]) > $maxLength)) {
            throw new ValidationException('PPA monitoring fields must be text within their maximum lengths.');
        }
    }
    if (array_key_exists('budgetPlan', $entry) && !valid_budget_plan($entry['budgetPlan'], $entry)) {
        throw new ValidationException('Each quarterly budget plan must add up to its annual fund category amount.');
    }
    if (array_key_exists('adminRemarks', $entry) && (!is_string($entry['adminRemarks']) || strlen($entry['adminRemarks']) > 2000)) {
        throw new ValidationException('Administrator remarks must be text of 2,000 characters or fewer.');
    }
    return $entry;
}
