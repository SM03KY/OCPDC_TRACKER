<?php

declare(strict_types=1);

/**
 * The reports hub.
 *
 * Requirement: a Reports hub backed by saved office objects and posted AIP data in the selected
 * fiscal year and the reader's permitted office scope, offering a printable HTML report and a matching CSV export
 * for each report: the AIP register, project monitoring, the Executive Budget recap, the CPDO
 * obligation register, analytics/exceptions, and the fiscal-year comparison. Linked financial
 * source rows accompany each report without replacing its existing report-specific table.
 *
 * Everything here is pure: it takes the entries and budget rows the caller has already scoped to
 * a year and returns a report structure -- title, columns, rows, totals, no-data state. api.php
 * serves it as JSON and CSV, report.php renders it as printable HTML, and both read the same
 * structure so the screen and the file can never disagree.
 */

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/offices.php';

/** Column alignments and formats the renderers understand. */
function report_column(string $key, string $label, string $format = 'text', string $align = 'left'): array
{
    return ['key' => $key, 'label' => $label, 'format' => $format, 'align' => $align];
}

/** type => label, description. The hub lists exactly these. */
function report_catalog(): array
{
    return [
        'aip_register' => [
            'label' => 'Annual Investment Program',
            'description' => 'Posted Programs, Projects and Activities with their office, schedule, funding source and amounts.',
        ],
        'project_monitoring' => [
            'label' => 'Project Monitoring',
            'description' => 'Posted projects with their annual appropriation, released allotment, obligations and physical progress.',
        ],
        'exec_budget_recap' => [
            'label' => 'Executive Budget Recap',
            'description' => 'Executive Budget entries and office Objects of Expenditure grouped by implementing office and funding source.',
        ],
        'cpdo_obligation_register' => [
            'label' => 'Obligation Request',
            'description' => 'Adjusted appropriation and obligations from posted project registers and office Objects of Expenditure.',
        ],
        'analytics_exceptions' => [
            'label' => 'Analytics & Exceptions',
            'description' => 'All posted projects, including those without flags for over-obligation, idle funds, a financial/physical gap or spending without progress.',
        ],
        'fiscal_comparison' => [
            'label' => 'Fiscal Year Comparison',
            'description' => 'Posted totals per implementing office or per funding source, one fiscal year against another: appropriations, releases, obligations, utilization and their movement.',
        ],
    ];
}

/**
 * The groupings the comparison report offers.
 *
 * One report, two readings: planners ask "which offices grew?" and "which funds moved?" about the
 * same pair of years. Two report types would have duplicated the arithmetic, and one table with
 * both groupings mixed in would have produced a grand total that double-counts the program -- so
 * the grouping is an option of the report rather than a second report.
 */
function report_groups(): array
{
    return [
        'office' => 'Implementing Office',
        'funding_source' => 'Funding Source',
    ];
}

function report_group_exists(string $group): bool
{
    return array_key_exists($group, report_groups());
}

/** Resolves the grouping a comparison asked for; office is the default. */
function report_resolve_group(mixed $value): string
{
    $group = is_string($value) ? strtolower(trim($value)) : '';
    if ($group === '') {
        return 'office';
    }
    if (!report_group_exists($group)) {
        throw new ValidationException('Group the comparison by implementing office or by funding source.');
    }
    return $group;
}

/** Does this report compare two fiscal years? */
function report_needs_comparison(string $type): bool
{
    return $type === 'fiscal_comparison';
}

function report_type_exists(string $type): bool
{
    return array_key_exists($type, report_catalog());
}

/** The four fund categories, and their short labels. */
function report_categories(): array
{
    return [
        'psAmount' => 'Personal Services',
        'mooeAmount' => 'MOOE',
        'feAmount' => 'Financial Expenses',
        'coAmount' => 'Capital Outlay',
    ];
}

function report_quarter_keys(): array
{
    return ['Q1', 'Q2', 'Q3', 'Q4'];
}

function report_entry_total(array $entry): float
{
    $total = 0.0;
    foreach (array_keys(report_categories()) as $category) {
        $total += (float)($entry[$category] ?? 0);
    }
    return $total;
}

/** Scope: only posted rows, only the chosen fiscal year, only the permitted office. */
function report_scope_entries(array $entries, int $year, ?string $officeCode): array
{
    if ($officeCode === '') {
        return [];
    }
    $scoped = [];
    foreach ($entries as $entry) {
        if ((int)($entry['fiscalYear'] ?? 0) !== $year) {
            continue;
        }
        if (($entry['status'] ?? '') !== 'POSTED') {
            continue;
        }
        if ($officeCode !== null && !analytics_entry_is_in_office($entry, $officeCode)) {
            continue;
        }
        $scoped[] = $entry;
    }
    usort($scoped, static fn(array $a, array $b): int => strcmp((string)($a['aipRefCode'] ?? ''), (string)($b['aipRefCode'] ?? '')));
    return $scoped;
}

/** Budget rows are already in the fiscal year they were written for; scope them to the permitted office. */
function report_scope_budgets(array $budgets, ?string $officeCode = null): array
{
    if ($officeCode === '') {
        return [];
    }
    $scoped = array_values(array_filter($budgets, static function (array $row) use ($officeCode): bool {
        return ($row['deleted'] ?? false) !== true
            && ($officeCode === null || (string)($row['officeCode'] ?? '') === $officeCode);
    }));
    usort($scoped, static fn(array $a, array $b): int => strcmp(
        (string)($a['office'] ?? '') . '|' . (string)($a['fundingSource'] ?? '') . '|' . (string)($a['description'] ?? ''),
        (string)($b['office'] ?? '') . '|' . (string)($b['fundingSource'] ?? '') . '|' . (string)($b['description'] ?? '')
    ));
    return $scoped;
}

/** Normalize standalone office Objects of Expenditure to the Executive Budget recap row shape. */
function report_office_object_budget_rows(array $officeObjects): array
{
    $rows = [];
    $specialPurposeSources = [
        '20% Development Fund',
        'LDRRMF (5% Calamity)',
        'GAD Fund',
        'Other Special Purpose Appropriation',
    ];
    foreach ($officeObjects as $object) {
        if (!is_array($object)) {
            continue;
        }
        $source = trim((string)($object['fundingSource'] ?? ''));
        if ($source === '') {
            $source = trim((string)($object['spaSource'] ?? '')) ?: 'General Fund';
        }
        $amount = (float)($object['annualBudget'] ?? 0);
        $specialPurpose = in_array($source, $specialPurposeSources, true);
        $line = strtoupper(trim((string)($object['category'] ?? '')));
        $description = trim((string)($object['accountExpense'] ?? ''));
        $rows[] = [
            'aipRefCode' => (string)($object['aipRefOffice'] ?? ''),
            'office' => (string)($object['officeName'] ?? ''),
            'officeCode' => (string)($object['officeCode'] ?? ''),
            'fundingSource' => $source,
            'description' => $description,
            'accountCode' => (string)($object['accountCode'] ?? ''),
            'psAmount' => !$specialPurpose && $line === 'PS' ? $amount : 0.0,
            'mooeAmount' => !$specialPurpose && $line === 'MOOE' ? $amount : 0.0,
            'feAmount' => !$specialPurpose && $line === 'FE' ? $amount : 0.0,
            'coAmount' => !$specialPurpose && $line === 'CO' ? $amount : 0.0,
            'specialPurposeAmount' => $specialPurpose ? $amount : 0.0,
        ];
    }
    return $rows;
}

function report_scope_office_objects(array $officeObjects, ?string $officeCode): array
{
    if ($officeCode === '') {
        return [];
    }
    return array_values(array_filter($officeObjects, static function (array $object) use ($officeCode): bool {
        return $officeCode === null
            || strcasecmp((string)($object['officeCode'] ?? ''), $officeCode) === 0;
    }));
}

function report_office_object_register_totals(array $object, array $requests): array
{
    $lineCategories = [
        'PS' => 'psAmount',
        'MOOE' => 'mooeAmount',
        'FE' => 'feAmount',
        'CO' => 'coAmount',
        'DEVF' => 'specialPurposeAmount',
        'LDRR' => 'specialPurposeAmount',
        'GAD' => 'specialPurposeAmount',
        'OTHR' => 'specialPurposeAmount',
    ];
    $line = strtoupper(trim((string)($object['category'] ?? '')));
    $indexCategory = $lineCategories[$line] ?? '';
    $indexes = is_array($object['expenditureIndexes'] ?? null) ? $object['expenditureIndexes'] : [];
    $records = [];
    $appropriation = 0.0;
    foreach ($indexes as $index) {
        if (!is_array($index) || ($index['category'] ?? '') !== $indexCategory) {
            continue;
        }
        $appropriation += max(0.0, (float)($index['appropriation'] ?? 0));
        foreach (($index['transactions'] ?? []) as $transaction) {
            if (!is_array($transaction)) {
                continue;
            }
            $records[] = [
                'date' => (string)($transaction['date'] ?? ''),
                'obreNumber' => (string)($transaction['obreNumber'] ?? ''),
                'description' => (string)($transaction['description'] ?? ''),
                'amount' => max(0.0, (float)($transaction['amount'] ?? 0)),
            ];
        }
    }
    foreach ($requests as $request) {
        if (!is_array($request)
            || strcasecmp((string)($request['officeCode'] ?? ''), (string)($object['officeCode'] ?? '')) !== 0
            || strtoupper(trim((string)($request['expenseLine'] ?? ''))) !== $line
            || trim((string)($request['accountCode'] ?? '')) !== trim((string)($object['accountCode'] ?? ''))
            || trim((string)($request['accountExpense'] ?? '')) !== trim((string)($object['accountExpense'] ?? ''))) {
            continue;
        }
        $records[] = [
            'date' => (string)($request['date'] ?? ''),
            'obreNumber' => (string)($request['obreNumber'] ?? ''),
            'description' => (string)($request['particulars'] ?: $request['payee'] ?: ''),
            'amount' => max(0.0, (float)($request['amount'] ?? 0)),
        ];
    }
    $uniqueRecords = [];
    foreach ($records as $record) {
        $obreNumber = strtolower(trim($record['obreNumber']));
        $key = implode('|', [
            $record['date'],
            $obreNumber,
            number_format($record['amount'], 2, '.', ''),
            $obreNumber === '' ? strtolower(trim($record['description'])) : '',
        ]);
        $uniqueRecords[$key] = $record;
    }
    return [
        'accounts' => count($indexes),
        'appropriation' => $appropriation > 0.0 ? $appropriation : max(0.0, (float)($object['annualBudget'] ?? 0)),
        'obligated' => array_sum(array_column($uniqueRecords, 'amount')),
    ];
}

function report_executive_budget_register_totals(array $budget, int $year): array
{
    $indexes = is_array($budget['expenditureIndexes'] ?? null) ? $budget['expenditureIndexes'] : [];
    $indexedAppropriation = 0.0;
    $obligated = 0.0;
    foreach ($indexes as $index) {
        if (!is_array($index)) {
            continue;
        }
        $indexedAppropriation += max(0.0, (float)($index['appropriation'] ?? 0));
        $obligated += report_monitoring_transaction_total((array)($index['transactions'] ?? []), $year);
    }
    $annualAmount = report_executive_budget_annual_amount($budget);
    return [
        'accounts' => count($indexes),
        'appropriation' => $annualAmount > 0.0 ? $annualAmount : $indexedAppropriation,
        'obligated' => $obligated,
    ];
}

function report_monitoring_transaction_total(array $transactions, int $year): float
{
    $total = 0.0;
    foreach ($transactions as $transaction) {
        if (!is_array($transaction)
            || (int)substr((string)($transaction['date'] ?? ''), 0, 4) !== $year) {
            continue;
        }
        $total += max(0.0, (float)($transaction['amount'] ?? 0));
    }
    return $total;
}

function report_executive_budget_annual_amount(array $budget): float
{
    $specialPurposeSources = [
        '20% Development Fund',
        'LDRRMF (5% Calamity)',
        'GAD Fund',
        'Other Special Purpose Appropriation',
    ];
    if (in_array((string)($budget['fundingSource'] ?? ''), $specialPurposeSources, true)) {
        return max(0.0, (float)($budget['specialPurposeAmount'] ?? 0));
    }
    return max(0.0, (float)($budget['psAmount'] ?? 0))
        + max(0.0, (float)($budget['mooeAmount'] ?? 0))
        + max(0.0, (float)($budget['feAmount'] ?? 0))
        + max(0.0, (float)($budget['coAmount'] ?? 0));
}

function report_financial_source_rows(
    array $entries,
    array $budgets,
    array $officeObjects,
    array $officeRequests,
    int $year,
    ?string $officeCode = null
): array {
    $rows = [];
    $budgetIndexKeys = [];
    $addRow = static function (
        string $source,
        string $office,
        string $sourceOfficeCode,
        string $reference,
        string $fundingSource,
        string $description,
        string $accountCode,
        float $appropriation,
        float $obligated
    ) use (&$rows, $year): void {
        $rows[] = [
            'source' => $source,
            'fiscalYear' => $year,
            'office' => $office,
            'officeCode' => $sourceOfficeCode,
            'aipRefCode' => $reference,
            'fundingSource' => $fundingSource,
            'description' => $description,
            'accountCode' => $accountCode,
            'appropriation' => $appropriation,
            'obligated' => $obligated,
            'available' => $appropriation - $obligated,
        ];
    };

    foreach (report_scope_budgets($budgets, $officeCode) as $budget) {
        $indexes = is_array($budget['expenditureIndexes'] ?? null) ? $budget['expenditureIndexes'] : [];
        $sourceOfficeCode = (string)($budget['officeCode'] ?? '');
        $office = (string)($budget['office'] ?? '');
        $reference = (string)($budget['aipRefCode'] ?? $budget['aipRefOffice'] ?? '');
        $fundingSource = (string)($budget['fundingSource'] ?? '');
        if ($indexes === []) {
            $addRow(
                'Executive Budget',
                $office,
                $sourceOfficeCode,
                $reference,
                $fundingSource,
                (string)($budget['description'] ?? ''),
                (string)($budget['accountCode'] ?? ''),
                report_executive_budget_annual_amount($budget),
                0.0
            );
            continue;
        }
        $indexedAppropriation = 0.0;
        foreach ($indexes as $index) {
            if (!is_array($index)) {
                continue;
            }
            $accountCode = trim((string)($index['accountCode'] ?? $budget['accountCode'] ?? ''));
            $description = trim((string)($index['expense'] ?? $budget['description'] ?? ''));
            $appropriation = max(0.0, (float)($index['appropriation'] ?? 0));
            $indexedAppropriation += $appropriation;
            $budgetIndexKeys[] = implode("\0", [
                (string)($budget['aipEntryId'] ?? ''),
                strtoupper($accountCode),
                strtolower(preg_replace('/\s+/', ' ', $description) ?? $description),
            ]);
            $addRow(
                'Executive Budget',
                $office,
                $sourceOfficeCode,
                $reference,
                $fundingSource,
                $description,
                $accountCode,
                $appropriation,
                report_monitoring_transaction_total((array)($index['transactions'] ?? []), $year)
            );
        }
        $budgetAmount = report_executive_budget_annual_amount($budget);
        $unallocated = max(0.0, $budgetAmount - $indexedAppropriation);
        if ($unallocated > 0.005) {
            $addRow(
                'Executive Budget',
                $office,
                $sourceOfficeCode,
                $reference,
                $fundingSource,
                'Unallocated budget balance',
                '',
                $unallocated,
                0.0
            );
        }
    }

    foreach (report_scope_office_objects($officeObjects, $officeCode) as $object) {
        $totals = report_office_object_register_totals($object, $officeRequests);
        $appropriation = (float)($object['annualBudget'] ?? 0);
        if ($appropriation <= 0.0) {
            $appropriation = $totals['appropriation'];
        }
        $addRow(
            'Office OoE',
            (string)($object['officeName'] ?? ''),
            (string)($object['officeCode'] ?? ''),
            (string)($object['aipRefOffice'] ?? ''),
            (string)($object['fundingSource'] ?? ''),
            (string)($object['accountExpense'] ?? ''),
            (string)($object['accountCode'] ?? ''),
            max(0.0, $appropriation),
            $totals['obligated']
        );
    }

    foreach (report_scope_entries($entries, $year, $officeCode) as $entry) {
        $addRow(
            'AIP',
            (string)($entry['officeDepartment'] ?? ''),
            (string)($entry['officeCode'] ?? ''),
            (string)($entry['aipRefCode'] ?? ''),
            (string)($entry['fundingSource'] ?? ''),
            (string)($entry['ppaDescription'] ?? ''),
            '',
            report_entry_total($entry),
            analytics_performance_totals($entry, 'obligated')
        );
        $entryId = (string)($entry['id'] ?? '');
        foreach (($entry['cpdoRegister']['indexes'] ?? []) as $index) {
            if (!is_array($index)) {
                continue;
            }
            $accountCode = trim((string)($index['accountCode'] ?? ''));
            $description = trim((string)($index['expense'] ?? ''));
            $indexKey = implode("\0", [
                $entryId,
                strtoupper($accountCode),
                strtolower(preg_replace('/\s+/', ' ', $description) ?? $description),
            ]);
            if (in_array($indexKey, $budgetIndexKeys, true)) {
                continue;
            }
            $register = analytics_register_totals(['cpdoRegister' => ['indexes' => [$index]]]);
            $addRow(
                'PPA Monitoring',
                (string)($entry['officeDepartment'] ?? ''),
                (string)($entry['officeCode'] ?? ''),
                (string)($entry['aipRefCode'] ?? ''),
                (string)($entry['fundingSource'] ?? ''),
                $description,
                $accountCode,
                $register['appropriation'],
                $register['obligated']
            );
        }
    }

    usort($rows, static fn(array $left, array $right): int => strnatcasecmp(
        $left['office'] . '|' . $left['source'] . '|' . $left['aipRefCode'] . '|' . $left['accountCode'] . '|' . $left['description'],
        $right['office'] . '|' . $right['source'] . '|' . $right['aipRefCode'] . '|' . $right['accountCode'] . '|' . $right['description']
    ));
    return $rows;
}

/** The row label a comparison groups under: the office, or the funding source. */
function report_comparison_label(array $entry, string $group): string
{
    if ($group === 'funding_source') {
        $source = trim((string)($entry['fundingSource'] ?? ''));
        return $source === '' ? 'Unspecified funding source' : $source;
    }
    $office = trim((string)($entry['officeDepartment'] ?? ''));
    return $office === '' ? 'Unspecified office' : $office;
}

/**
 * One year's posted reading, keyed by the row label the comparison groups under.
 *
 * Three figures per entity, all from the same scoped rows: the appropriation, the allotment
 * released and what has been obligated against it. They are read together because a comparison
 * of money movement needs the pair -- the annual program alone says nothing about whether it was
 * released, and a release alone says nothing about whether it was used.
 */
function report_entity_readings(array $entries, string $group, array $officeObligationsByReference = []): array
{
    $readings = [];
    foreach ($entries as $entry) {
        $label = report_comparison_label($entry, $group);
        $reading = $readings[$label] ?? ['total' => 0.0, 'released' => 0.0, 'obligated' => 0.0];
        $reading['total'] += report_entry_total($entry);
        $reading['released'] += analytics_performance_totals($entry, 'released');
        $referenceKey = analytics_aip_reference_key(
            (string)($entry['officeCode'] ?? ''),
            (string)($entry['aipRefCode'] ?? '')
        );
        $reading['obligated'] += array_key_exists($referenceKey, $officeObligationsByReference)
            ? $officeObligationsByReference[$referenceKey]
            : analytics_performance_totals($entry, 'obligated');
        $readings[$label] = $reading;
    }
    return $readings;
}

/** The linked OoE obligation reading, keyed the same way the analytics dashboard matches AIP refs. */
function report_analytics_obligations_by_reference(array $analyticsRows): array
{
    $obligations = [];
    foreach ($analyticsRows as $row) {
        if (!is_array($row) || ($row['ooeLinked'] ?? false) !== true) {
            continue;
        }
        $key = analytics_aip_reference_key(
            (string)($row['officeCode'] ?? ''),
            (string)($row['aipRefCode'] ?? '')
        );
        if ($key !== '') {
            $obligations[$key] = max(0.0, (float)($row['ooeObligated'] ?? $row['obligated'] ?? 0));
        }
    }
    return $obligations;
}

/** The reading of an entity that is absent from one of the two years: nothing recorded there. */
function report_empty_reading(): array
{
    return ['total' => 0.0, 'released' => 0.0, 'obligated' => 0.0];
}

/**
 * Utilization: what share of the released allotment has been obligated.
 *
 * The same definition the project monitoring report and the analytics dashboard use, so the same
 * figure cannot mean two different things in two reports. A year that released nothing has no
 * rate to state -- zero releases and zero obligations is not "0%", it is an unanswered question
 * -- so it is null and renders as a dash.
 */
function report_utilization(float $released, float $obligated): ?float
{
    return $released > 0.0 ? $obligated / $released * 100.0 : null;
}

/**
 * The movement of a rate between two years, in percentage points.
 *
 * Null when either side has no rate: a movement can only be measured from a rate that exists, and
 * inventing one (from a year with nothing released, or toward one) would report growth that never
 * happened.
 */
function report_rate_change(?float $earlier, ?float $later): ?float
{
    return ($earlier === null || $later === null) ? null : $later - $earlier;
}

/** The comparison's money columns: the three readings plus their movement, and the two totals. */
function report_comparison_money_keys(): array
{
    return [
        'baseTotal', 'compareTotal', 'change',
        'baseReleased', 'compareReleased', 'releasedChange',
        'baseObligated', 'compareObligated', 'obligatedChange',
    ];
}

/**
 * The two-year comparison rows.
 *
 * The later of the two years is always the "later" side, whichever order the caller named them
 * in, so the change reads as movement since the earlier year and the same pair of years builds
 * the same report either way round.
 *
 * An entity that posted in only one of the years still gets a row: a program that appeared or
 * disappeared is the largest change there is, and dropping it would hide exactly what the report
 * exists to show. Where the earlier year is zero the percentage has no meaning, so it is null --
 * rendered as a dash -- rather than an infinite growth rate.
 */
function report_comparison_rows(
    array $baseEntries,
    array $laterEntries,
    string $group,
    array $baseAnalyticsRows = [],
    array $laterAnalyticsRows = []
): array
{
    $base = report_entity_readings(
        $baseEntries,
        $group,
        report_analytics_obligations_by_reference($baseAnalyticsRows)
    );
    $later = report_entity_readings(
        $laterEntries,
        $group,
        report_analytics_obligations_by_reference($laterAnalyticsRows)
    );
    $labels = array_keys($base + $later);
    sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
    $rows = [];
    foreach ($labels as $label) {
        $baseReading = $base[$label] ?? report_empty_reading();
        $laterReading = $later[$label] ?? report_empty_reading();
        $change = $laterReading['total'] - $baseReading['total'];
        $baseUtilization = report_utilization($baseReading['released'], $baseReading['obligated']);
        $laterUtilization = report_utilization($laterReading['released'], $laterReading['obligated']);
        $rows[] = [
            'entity' => (string)$label,
            'baseTotal' => $baseReading['total'],
            'compareTotal' => $laterReading['total'],
            'change' => $change,
            'changePercent' => $baseReading['total'] > 0.0 ? $change / $baseReading['total'] * 100.0 : null,
            'baseReleased' => $baseReading['released'],
            'compareReleased' => $laterReading['released'],
            'releasedChange' => $laterReading['released'] - $baseReading['released'],
            'baseObligated' => $baseReading['obligated'],
            'compareObligated' => $laterReading['obligated'],
            'obligatedChange' => $laterReading['obligated'] - $baseReading['obligated'],
            'baseUtilization' => $baseUtilization,
            'compareUtilization' => $laterUtilization,
            'utilizationChange' => report_rate_change($baseUtilization, $laterUtilization),
        ];
    }
    return $rows;
}

function report_row_with_totals(array $rows, array $moneyKeys): array
{
    $totals = [];
    foreach ($moneyKeys as $key) {
        $totals[$key] = 0.0;
    }
    foreach ($rows as $row) {
        foreach ($moneyKeys as $key) {
            $totals[$key] += (float)($row[$key] ?? 0);
        }
    }
    return $totals;
}

/** A fully-built report: title, scope, columns, rows, totals and the no-data flag. */
function build_report(string $type, array $options): array
{
    if (!report_type_exists($type)) {
        throw new ValidationException('Choose one of the available reports.');
    }
    $year = (int)($options['year'] ?? aip_baseline_fiscal_year());
    $officeCode = array_key_exists('officeCode', $options) && $options['officeCode'] !== null
        ? (string)$options['officeCode']
        : null;
    $officeLabel = (string)($options['officeLabel'] ?? ($officeCode === null
        ? 'All offices'
        : ($officeCode === '' ? 'No office assigned' : aip_office_name($officeCode))));
    $entries = report_scope_entries($options['entries'] ?? [], $year, $officeCode);
    $officeObjects = report_scope_office_objects((array)($options['officeObjects'] ?? []), $officeCode);
    $officeRequests = (array)($options['officeRequests'] ?? []);
    $financialSources = report_financial_source_rows(
        $entries,
        (array)($options['budgets'] ?? []),
        $officeObjects,
        $officeRequests,
        $year,
        $officeCode
    );
    $compareYearForSources = (int)($options['compareYear'] ?? 0);
    if ($type === 'fiscal_comparison' && $compareYearForSources > 0) {
        $financialSources = array_merge(
            $financialSources,
            report_financial_source_rows(
                (array)($options['compareEntries'] ?? []),
                (array)($options['compareBudgets'] ?? []),
                (array)($options['compareOfficeObjects'] ?? []),
                (array)($options['compareOfficeRequests'] ?? []),
                $compareYearForSources,
                $officeCode
            )
        );
    }
    $officeObligationsByReference = report_analytics_obligations_by_reference(
        (array)($options['analyticsRows'] ?? [])
    );
    $budgets = report_scope_budgets(array_merge(
        $options['budgets'] ?? [],
        report_office_object_budget_rows($officeObjects)
    ), $officeCode);

    $catalog = report_catalog();
    $report = [
        'type' => $type,
        'title' => $catalog[$type]['label'],
        'description' => $catalog[$type]['description'],
        'fiscalYear' => $year,
        'fiscalYearLabel' => aip_fiscal_year_label($year),
        'officeScope' => ['code' => $officeCode ?? '', 'label' => $officeLabel, 'cityWide' => $officeCode === null],
        'generatedAt' => gmdate('c'),
        'columns' => [],
        'rows' => [],
        'totals' => [],
        'moneyKeys' => [],
        'financialSources' => $financialSources,
        'notes' => [],
        'empty' => false,
    ];

    switch ($type) {
        case 'aip_register':
            $report['columns'] = [
                report_column('aipRefCode', 'AIP Ref Code'),
                report_column('ppaDescription', 'Program / Project / Activity'),
                report_column('officeDepartment', 'Implementing Office'),
                report_column('fundingSource', 'Funding Source'),
                report_column('startDate', 'Start Date', 'date', 'center'),
                report_column('completionDate', 'Completion', 'date', 'center'),
                report_column('psAmount', 'PS', 'currency', 'right'),
                report_column('mooeAmount', 'MOOE', 'currency', 'right'),
                report_column('feAmount', 'FE', 'currency', 'right'),
                report_column('coAmount', 'CO', 'currency', 'right'),
                report_column('total', 'Total', 'currency', 'right'),
                report_column('climate', 'Climate Tagged', 'currency', 'right'),
            ];
            foreach ($entries as $entry) {
                $report['rows'][] = [
                    'aipRefCode' => (string)($entry['aipRefCode'] ?? ''),
                    'ppaDescription' => (string)($entry['ppaDescription'] ?? ''),
                    'officeDepartment' => (string)($entry['officeDepartment'] ?? ''),
                    'fundingSource' => (string)($entry['fundingSource'] ?? ''),
                    'startDate' => (string)($entry['startDate'] ?? ''),
                    'completionDate' => (string)($entry['completionDate'] ?? ''),
                    'psAmount' => (float)($entry['psAmount'] ?? 0),
                    'mooeAmount' => (float)($entry['mooeAmount'] ?? 0),
                    'feAmount' => (float)($entry['feAmount'] ?? 0),
                    'coAmount' => (float)($entry['coAmount'] ?? 0),
                    'total' => report_entry_total($entry),
                    'climate' => (float)($entry['ccAdaptation'] ?? 0) + (float)($entry['ccMitigation'] ?? 0),
                ];
            }
            $report['moneyKeys'] = ['psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'total', 'climate'];
            break;

        case 'project_monitoring':
            $report['columns'] = [
                report_column('aipRefCode', 'AIP Ref Code'),
                report_column('ppaDescription', 'Project / Activity'),
                report_column('officeDepartment', 'Implementing Office'),
                report_column('appropriation', 'Annual AIP', 'currency', 'right'),
                report_column('released', 'Released', 'currency', 'right'),
                report_column('obligated', 'Obligated', 'currency', 'right'),
                report_column('utilization', 'Utilization', 'percent', 'right'),
                report_column('target', 'Physical Target', 'number', 'right'),
                report_column('actual', 'Physical Actual', 'number', 'right'),
                report_column('progress', 'Progress', 'percent', 'right'),
            ];
            foreach ($entries as $entry) {
                $released = analytics_performance_totals($entry, 'released');
                $referenceKey = analytics_aip_reference_key(
                    (string)($entry['officeCode'] ?? ''),
                    (string)($entry['aipRefCode'] ?? '')
                );
                $obligated = array_key_exists($referenceKey, $officeObligationsByReference)
                    ? $officeObligationsByReference[$referenceKey]
                    : analytics_performance_totals($entry, 'obligated');
                $target = analytics_physical_totals($entry, 'target');
                $actual = analytics_physical_totals($entry, 'actual');
                $report['rows'][] = [
                    'aipRefCode' => (string)($entry['aipRefCode'] ?? ''),
                    'ppaDescription' => (string)($entry['ppaDescription'] ?? ''),
                    'officeDepartment' => (string)($entry['officeDepartment'] ?? ''),
                    'appropriation' => report_entry_total($entry),
                    'released' => $released,
                    'obligated' => $obligated,
                    'utilization' => $released > 0.0 ? $obligated / $released * 100.0 : null,
                    'target' => $target,
                    'actual' => $actual,
                    'progress' => $target > 0.0 ? $actual / $target * 100.0 : null,
                ];
            }
            $report['moneyKeys'] = ['appropriation', 'released', 'obligated', 'target', 'actual'];
            break;

        case 'exec_budget_recap':
            $report['columns'] = [
                report_column('aipRefCode', 'AIP Ref / Office'),
                report_column('office', 'Implementing Office'),
                report_column('fundingSource', 'Funding Source'),
                report_column('description', 'Budget Description'),
                report_column('accountCode', 'Account Code'),
                report_column('psAmount', 'Personal Services', 'currency', 'right'),
                report_column('mooeAmount', 'MOOE', 'currency', 'right'),
                report_column('feAmount', 'Financial Expenses', 'currency', 'right'),
                report_column('coAmount', 'Capital Outlay', 'currency', 'right'),
                report_column('specialPurposeAmount', 'Special Purpose Appropriation', 'currency', 'right'),
                report_column('total', 'Total', 'currency', 'right'),
            ];
            foreach ($budgets as $budget) {
                $ps = (float)($budget['psAmount'] ?? 0);
                $mooe = (float)($budget['mooeAmount'] ?? 0);
                $fe = (float)($budget['feAmount'] ?? 0);
                $co = (float)($budget['coAmount'] ?? 0);
                $specialPurpose = (float)($budget['specialPurposeAmount'] ?? 0);
                $report['rows'][] = [
                    'aipRefCode' => (string)($budget['aipRefCode'] ?? ''),
                    'office' => (string)($budget['office'] ?? ''),
                    'fundingSource' => (string)($budget['fundingSource'] ?? ''),
                    'description' => (string)($budget['description'] ?? ''),
                    'accountCode' => (string)($budget['accountCode'] ?? ''),
                    'psAmount' => $ps,
                    'mooeAmount' => $mooe,
                    'feAmount' => $fe,
                    'coAmount' => $co,
                    'specialPurposeAmount' => $specialPurpose,
                    'total' => $ps + $mooe + $fe + $co + $specialPurpose,
                ];
            }
            $report['moneyKeys'] = ['psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'specialPurposeAmount', 'total'];
            break;

        case 'cpdo_obligation_register':
            $report['columns'] = [
                report_column('aipRefCode', 'AIP Ref Code'),
                report_column('ppaDescription', 'Project / Activity'),
                report_column('officeDepartment', 'Implementing Office'),
                report_column('accounts', 'Account Indexes', 'number', 'right'),
                report_column('appropriation', 'Adjusted Appropriation', 'currency', 'right'),
                report_column('obligated', 'Obligations', 'currency', 'right'),
                report_column('balance', 'Balance', 'currency', 'right'),
            ];
            foreach ($entries as $entry) {
                $indexes = $entry['cpdoRegister']['indexes'] ?? [];
                if (!is_array($indexes) || $indexes === []) {
                    continue;
                }
                $totals = analytics_register_totals($entry);
                $report['rows'][] = [
                    'aipRefCode' => (string)($entry['aipRefCode'] ?? ''),
                    'ppaDescription' => (string)($entry['ppaDescription'] ?? ''),
                    'officeDepartment' => (string)($entry['officeDepartment'] ?? ''),
                    'accounts' => count($indexes),
                    'appropriation' => $totals['appropriation'],
                    'obligated' => $totals['obligated'],
                    'balance' => $totals['appropriation'] - $totals['obligated'],
                ];
            }
            $executiveBudgets = report_scope_budgets((array)($options['budgets'] ?? []), $officeCode);
            foreach ($executiveBudgets as $budget) {
                $totals = report_executive_budget_register_totals($budget, $year);
                $reference = trim((string)($budget['aipRefCode'] ?? ''))
                    ?: trim((string)($budget['aipRefOffice'] ?? ''));
                $description = trim((string)($budget['description'] ?? ''))
                    ?: trim((string)($budget['accountCode'] ?? ''));
                $report['rows'][] = [
                    'aipRefCode' => $reference,
                    'ppaDescription' => $description,
                    'officeDepartment' => (string)($budget['office'] ?? ''),
                    'accounts' => $totals['accounts'],
                    'appropriation' => $totals['appropriation'],
                    'obligated' => $totals['obligated'],
                    'balance' => $totals['appropriation'] - $totals['obligated'],
                ];
            }
            foreach ($officeObjects as $object) {
                $totals = report_office_object_register_totals($object, $officeRequests);
                $report['rows'][] = [
                    'aipRefCode' => (string)($object['aipRefOffice'] ?? ''),
                    'ppaDescription' => 'Office Object: ' . (string)($object['accountExpense'] ?? ''),
                    'officeDepartment' => (string)($object['officeName'] ?? ''),
                    'accounts' => $totals['accounts'],
                    'appropriation' => $totals['appropriation'],
                    'obligated' => $totals['obligated'],
                    'balance' => $totals['appropriation'] - $totals['obligated'],
                ];
            }
            $report['moneyKeys'] = ['appropriation', 'obligated', 'balance'];
            break;

        case 'analytics_exceptions':
            $report['columns'] = [
                report_column('aipRefCode', 'AIP Ref Code'),
                report_column('name', 'Project'),
                report_column('office', 'Implementing Office'),
                report_column('appropriation', 'Appropriation', 'currency', 'right'),
                report_column('released', 'Released', 'currency', 'right'),
                report_column('obligated', 'Obligated', 'currency', 'right'),
                report_column('utilization', 'Utilization', 'percent', 'right'),
                report_column('progress', 'Progress', 'percent', 'right'),
                report_column('exceptions', 'Exceptions'),
            ];
            // The exception engine is already office-aware; pass the scoped entries so the
            // report's rows and its KPIs describe the same set.
            $analysisRows = (array)($options['analyticsRows'] ?? []);
            $analysis = $analysisRows !== []
                ? ['rows' => $analysisRows]
                : analytics_report($entries, null);
            $kindLabels = analytics_kinds();
            foreach ($analysis['rows'] as $row) {
                $report['rows'][] = [
                    'aipRefCode' => (string)$row['aipRefCode'],
                    'name' => (string)$row['name'],
                    'office' => (string)$row['office'],
                    'appropriation' => (float)$row['appropriation'],
                    'released' => (float)$row['released'],
                    'obligated' => (float)$row['obligated'],
                    'utilization' => $row['utilization'],
                    'progress' => $row['progress'],
                    'exceptions' => implode('; ', array_map(static fn(string $kind): string => $kindLabels[$kind]['label'] ?? $kind, $row['kinds'])) ?: 'Not flagged',
                ];
            }
            $report['moneyKeys'] = ['appropriation', 'released', 'obligated'];
            break;

        case 'fiscal_comparison':
            $group = report_resolve_group($options['group'] ?? null);
            $otherYear = (int)($options['compareYear'] ?? 0);
            if ($otherYear <= 0 || $otherYear === $year) {
                throw new ValidationException('Choose a different fiscal year to compare with.');
            }
            // Earlier first: the difference always means "since the earlier year", so the report
            // does not change meaning depending on which of the two years the picker was on.
            $baseYear = min($year, $otherYear);
            $laterYear = max($year, $otherYear);
            $entriesFor = static fn(int $wanted): array => $wanted === $year
                ? (array)($options['entries'] ?? [])
                : (array)($options['compareEntries'] ?? []);
            $baseEntries = report_scope_entries($entriesFor($baseYear), $baseYear, $officeCode);
            $laterEntries = report_scope_entries($entriesFor($laterYear), $laterYear, $officeCode);
            $analyticsRowsFor = static fn(int $wanted): array => $wanted === $year
                ? (array)($options['analyticsRows'] ?? [])
                : (array)($options['compareAnalyticsRows'] ?? []);

            $report['fiscalYear'] = $baseYear;
            $report['fiscalYearLabel'] = aip_fiscal_year_label($baseYear);
            $report['compareFiscalYear'] = $laterYear;
            $report['compareFiscalYearLabel'] = aip_fiscal_year_label($laterYear);
            $report['group'] = $group;
            $report['groupLabel'] = report_groups()[$group];
            $report['comparisonLabel'] = $report['fiscalYearLabel'] . ' → ' . $report['compareFiscalYearLabel'];
            // The appropriation reading keeps the pair's own labels so the sheet opens the way it
            // always has; every figure added beside it names its metric, because a bare year
            // column repeated four times would not say which number it is.
            $report['columns'] = [
                report_column('entity', $report['groupLabel']),
                report_column('baseTotal', $report['fiscalYearLabel'], 'currency', 'right'),
                report_column('compareTotal', $report['compareFiscalYearLabel'], 'currency', 'right'),
                report_column('change', 'Change', 'currency', 'right'),
                report_column('changePercent', 'Change %', 'percent', 'right'),
                report_column('baseReleased', $report['fiscalYearLabel'] . ' Released', 'currency', 'right'),
                report_column('compareReleased', $report['compareFiscalYearLabel'] . ' Released', 'currency', 'right'),
                report_column('releasedChange', 'Released Change', 'currency', 'right'),
                report_column('baseObligated', $report['fiscalYearLabel'] . ' Obligated', 'currency', 'right'),
                report_column('compareObligated', $report['compareFiscalYearLabel'] . ' Obligated', 'currency', 'right'),
                report_column('obligatedChange', 'Obligated Change', 'currency', 'right'),
                report_column('baseUtilization', $report['fiscalYearLabel'] . ' Utilization', 'percent', 'right'),
                report_column('compareUtilization', $report['compareFiscalYearLabel'] . ' Utilization', 'percent', 'right'),
                report_column('utilizationChange', 'Utilization Change (pp)', 'percent', 'right'),
            ];
            $report['rows'] = report_comparison_rows(
                $baseEntries,
                $laterEntries,
                $group,
                $analyticsRowsFor($baseYear),
                $analyticsRowsFor($laterYear)
            );
            $report['moneyKeys'] = report_comparison_money_keys();
            break;
    }

    $report['totals'] = report_row_with_totals($report['rows'], $report['moneyKeys']);
    // The change across the whole table is meaningful even though a sum of the per-row
    // percentages would not be, so it is computed from the totals rather than added up. The
    // utilization rates follow the same rule: they are ratios of the summed columns, never an
    // average of per-entity rates, which a single large project would otherwise outweigh.
    if (($report['compareFiscalYear'] ?? null) !== null) {
        $baseTotal = (float)($report['totals']['baseTotal'] ?? 0.0);
        $report['totals']['changePercent'] = $baseTotal > 0.0
            ? ((float)($report['totals']['compareTotal'] ?? 0.0) - $baseTotal) / $baseTotal * 100.0
            : null;
        $report['totals']['baseUtilization'] = report_utilization(
            (float)($report['totals']['baseReleased'] ?? 0.0),
            (float)($report['totals']['baseObligated'] ?? 0.0)
        );
        $report['totals']['compareUtilization'] = report_utilization(
            (float)($report['totals']['compareReleased'] ?? 0.0),
            (float)($report['totals']['compareObligated'] ?? 0.0)
        );
        $report['totals']['utilizationChange'] = report_rate_change(
            $report['totals']['baseUtilization'],
            $report['totals']['compareUtilization']
        );
    }
    $report['empty'] = count($report['rows']) === 0;
    if ($report['empty']) {
        $report['notes'][] = 'No posted records match ' . ($report['comparisonLabel'] ?? $report['fiscalYearLabel']) . ' for ' . $officeLabel . '. Nothing has been recorded yet, or the records are still in draft or pending.';
    }
    if (($report['compareFiscalYear'] ?? null) !== null) {
        $report['notes'][] = 'Every ' . strtolower($report['groupLabel']) . ' that posted in either year is listed. A dash in the change column means the earlier year held nothing to measure against.';
        $report['notes'][] = 'Released and obligated are the posted quarterly performance figures each year actually recorded; utilization is obligated over released. A dash in a utilization column means that year released nothing to measure against, and a dash in the utilization change means one of the two years did.';
    }
    $report['notes'][] = 'Report-specific AIP rows include posted records only. Linked financial source rows reflect the saved Executive Budget and OoE data for this fiscal year.';
    return $report;
}

/** A human label for a value the way the printable report shows it. */
function report_format_value(mixed $value, string $format): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    switch ($format) {
        case 'currency':
            return '₱' . number_format((float)$value, 2);
        case 'number':
            return number_format((float)$value, 2);
        case 'percent':
            return number_format((float)$value, 2) . '%';
        default:
            return (string)$value;
    }
}

/** The CSV export of a built report: a metadata block, the header, the rows, and the totals. */
function report_csv(array $report): string
{
    $lines = [];
    $lines[] = csv_row([(string)$report['title']]);
    $lines[] = csv_row(['Fiscal year', (string)$report['fiscalYearLabel']]);
    if (($report['compareFiscalYear'] ?? null) !== null) {
        $lines[] = csv_row(['Compared with', (string)$report['compareFiscalYearLabel']]);
        $lines[] = csv_row(['Grouped by', (string)($report['groupLabel'] ?? report_groups()['office'])]);
    }
    $lines[] = csv_row(['Office scope', (string)$report['officeScope']['label']]);
    $lines[] = csv_row(['Generated', gmdate('Y-m-d H:i:s', strtotime((string)$report['generatedAt']) ?: time()) . ' UTC']);
    $lines[] = '';

    $columns = $report['columns'];
    $lines[] = csv_row(array_map(static fn(array $column): string => $column['label'], $columns));
    foreach ($report['rows'] as $row) {
        $lines[] = csv_row(array_map(static function (array $column) use ($row): string {
            $value = $row[$column['key']] ?? '';
            if ($column['format'] === 'currency' || $column['format'] === 'number' || $column['format'] === 'percent') {
                return $value === null ? '' : number_format((float)$value, 2, '.', '');
            }
            return (string)$value;
        }, $columns));
    }
    if ($report['rows'] !== [] && ($report['totals'] ?? []) !== []) {
        $lines[] = csv_row(array_map(static function (array $column) use ($report): string {
            if (!array_key_exists($column['key'], $report['totals'])) {
                return $column['key'] === ($report['columns'][0]['key'] ?? '') ? 'TOTAL' : '';
            }
            return number_format((float)$report['totals'][$column['key']], 2, '.', '');
        }, $columns));
    }
    foreach ($report['notes'] as $note) {
        $lines[] = csv_row(['Note: ' . $note]);
    }
    if (($report['financialSources'] ?? []) !== []) {
        $lines[] = '';
        $lines[] = csv_row(['Linked AIP, Executive Budget, OoE and PPA Monitoring data']);
        $sourceColumns = [
            'source' => 'Source',
            'fiscalYear' => 'Fiscal Year',
            'office' => 'Office',
            'aipRefCode' => 'AIP Reference',
            'fundingSource' => 'Funding Source',
            'description' => 'Object / PPA',
            'accountCode' => 'Account Code',
            'appropriation' => 'Annual Budget',
            'obligated' => 'Obligated',
            'available' => 'Available',
        ];
        $lines[] = csv_row(array_values($sourceColumns));
        foreach ($report['financialSources'] as $sourceRow) {
            $lines[] = csv_row(array_map(static function (string $key) use ($sourceRow): string {
                $value = $sourceRow[$key] ?? '';
                return in_array($key, ['appropriation', 'obligated', 'available'], true)
                    ? number_format((float)$value, 2, '.', '')
                    : (string)$value;
            }, array_keys($sourceColumns)));
        }
    }
    return implode("\r\n", $lines) . "\r\n";
}

/** Quotes a CSV cell the way the browser helpers do: always quoted, embedded quotes doubled. */
function csv_row(array $cells): string
{
    return implode(',', array_map(static fn(mixed $cell): string => '"' . str_replace('"', '""', (string)$cell) . '"', $cells));
}

/** A filesystem-safe report file name. */
function report_file_name(array $report): string
{
    $scope = $report['officeScope']['code'] !== '' ? '_' . $report['officeScope']['code'] : '';
    $years = ($report['compareFiscalYear'] ?? null) !== null
        ? 'FY' . (int)$report['fiscalYear'] . '_vs_FY' . (int)$report['compareFiscalYear']
        : 'FY' . (int)$report['fiscalYear'];
    return 'OCPDC_PPA_' . $report['type'] . '_' . $years . $scope . '_' . gmdate('Y-m-d') . '.csv';
}

/**
 * The query every renderer shares for one built report.
 *
 * The printable page's download link, the CSV link the hub opens and the JSON the hub renders all
 * have to describe the same report -- its type, its year, its office scope and, for the
 * comparison, the other year and the grouping. Building that query in one place is what keeps a
 * printed sheet and the CSV of the same report from drifting apart.
 */
function report_query_params(array $report): array
{
    $query = ['type' => (string)$report['type'], 'year' => (string)(int)$report['fiscalYear']];
    $office = (string)($report['officeScope']['code'] ?? '');
    if ($office !== '') {
        $query['office'] = $office;
    }
    if (($report['compareFiscalYear'] ?? null) !== null) {
        $query['compare'] = (string)(int)$report['compareFiscalYear'];
    }
    if (($report['group'] ?? '') !== '') {
        $query['group'] = (string)$report['group'];
    }
    return $query;
}

/** The period a report covers, for a log line or a heading: one year, or a pair of them. */
function report_period_label(array $report): string
{
    return (string)($report['comparisonLabel'] ?? $report['fiscalYearLabel'] ?? '');
}
