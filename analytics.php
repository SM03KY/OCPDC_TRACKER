<?php

declare(strict_types=1);

/**
 * Exception analysis for the analytics dashboard.
 *
 * Pure on purpose: it takes the AIP entries and returns the KPI block plus one exception row
 * per posted PPA. No database, no session, so the rules can be unit-tested directly. The
 * four rules are the ones the old prototype's reporting layer used, computed from the data
 * this build already stores (budget plan, quarterly performance, physical output, register).
 */

require_once __DIR__ . '/validation.php';

function analytics_categories(): array
{
    return ['psAmount', 'mooeAmount', 'feAmount', 'coAmount'];
}

function analytics_quarters(): array
{
    return ['Q1', 'Q2', 'Q3', 'Q4'];
}

function analytics_thresholds(): array
{
    return [
        // A released allotment with at most this much obligated counts as idle.
        'idle_allotment' => 0.0,
        // A utilization/progress gap at or above this many points is flagged.
        'disconnected_progress_ratio' => 25.0,
    ];
}

function analytics_kinds(): array
{
    return [
        'over_obligation' => [
            'label' => 'Over-obligation',
            'severity' => 'danger',
            'description' => 'Obligations or obligation-register totals exceed the available appropriation.',
        ],
        'idle_funds' => [
            'label' => 'Idle funds',
            'severity' => 'warning',
            'description' => 'Allotment was released but nothing has been obligated yet.',
        ],
        'unspent_progress' => [
            'label' => 'Financial / physical gap',
            'severity' => 'warning',
            'description' => 'Financial utilization and physical progress are more than the threshold apart.',
        ],
        'spending_without_progress' => [
            'label' => 'Spending without progress',
            'severity' => 'warning',
            'description' => 'Funds are obligated while no physical output is reported.',
        ],
    ];
}

/** Annual appropriation per category, read from the entry's own AIP amounts. */
function analytics_appropriation(array $entry): float
{
    $total = 0.0;
    foreach (analytics_categories() as $category) {
        $total += (float)($entry[$category] ?? 0);
    }
    return $total;
}

/** Sums a quarterly performance block, tolerating a missing one. */
function analytics_performance_totals(array $entry, string $field): float
{
    $total = 0.0;
    $performance = $entry['budgetPerformance'] ?? [];
    foreach (analytics_quarters() as $quarter) {
        $total += (float)($performance[$quarter][$field] ?? 0);
    }
    return $total;
}

function analytics_physical_totals(array $entry, string $field): float
{
    $total = 0.0;
    $physical = $entry['physicalPerformance'] ?? [];
    foreach (analytics_quarters() as $quarter) {
        $total += (float)($physical[$quarter][$field] ?? 0);
    }
    return $total;
}

/** Adjusted appropriation and obligated total across the obligation register. */
function analytics_register_totals(array $entry): array
{
    $appropriation = 0.0;
    $obligated = 0.0;
    foreach (($entry['cpdoRegister']['indexes'] ?? []) as $index) {
        $adjustments = 0.0;
        foreach (($index['adjustments'] ?? []) as $adjustment) {
            $adjustments += ($adjustment['direction'] ?? 'ADD') === 'ADD'
                ? (float)($adjustment['amount'] ?? 0)
                : -(float)($adjustment['amount'] ?? 0);
        }
        $appropriation += (float)($index['appropriation'] ?? 0) + $adjustments;
        foreach (($index['obligations'] ?? []) as $obligation) {
            $obligated += (float)($obligation['amount'] ?? 0);
        }
    }
    return ['appropriation' => $appropriation, 'obligated' => $obligated];
}

/**
 * Is this entry's implementing office the one the report is limited to?
 *
 * The comparison is on the row's derived `officeCode`, not on the free-text implementing office,
 * so a report filtered to a department can never be widened by a title that merely resembles
 * another department's. A row whose office cannot be resolved belongs to no department and is
 * therefore absent from every office-filtered report while still counting city-wide.
 */
function analytics_entry_is_in_office(array $entry, string $officeCode): bool
{
    $entryOffice = $entry['officeCode'] ?? null;
    return is_string($entryOffice) && $entryOffice !== '' && strcasecmp($entryOffice, $officeCode) === 0;
}

/**
 * Builds the analytics report from a list of AIP entries. Only POSTED entries count; a draft
 * or pending project has no official figures to compare.
 *
 * `$officeCode` limits the report to one implementing office; null reports on the whole city.
 * The scope is a ceiling applied here rather than in the caller, so every figure in the answer --
 * the KPIs as much as the flagged rows -- describes only the rows that were actually visible.
 */
function analytics_report(array $entries, ?string $officeCode = null): array
{
    $thresholds = analytics_thresholds();
    $kpis = [
        'projects' => 0,
        'appropriation' => 0.0,
        'planned' => 0.0,
        'released' => 0.0,
        'obligated' => 0.0,
        'disbursed' => 0.0,
        'unobligated' => 0.0,
        'target' => 0.0,
        'actual' => 0.0,
        'climate' => 0.0,
        'flagged' => 0,
    ];
    $rows = [];

    foreach ($entries as $entry) {
        if (($entry['status'] ?? '') !== 'POSTED') {
            continue;
        }
        if ($officeCode !== null && !analytics_entry_is_in_office($entry, $officeCode)) {
            continue;
        }

        $appropriation = analytics_appropriation($entry);
        $released = analytics_performance_totals($entry, 'released');
        $obligated = analytics_performance_totals($entry, 'obligated');
        $disbursed = analytics_performance_totals($entry, 'disbursed');
        $target = analytics_physical_totals($entry, 'target');
        $actual = analytics_physical_totals($entry, 'actual');
        $planned = 0.0;
        foreach ($entry['budgetPlan'] ?? [] as $quarter) {
            foreach (analytics_categories() as $category) {
                $planned += (float)($quarter[$category] ?? 0);
            }
        }
        $register = analytics_register_totals($entry);
        $climate = (float)($entry['ccAdaptation'] ?? 0) + (float)($entry['ccMitigation'] ?? 0);

        $utilization = $released > 0.0 ? $obligated / $released * 100.0 : null;
        $progress = $target > 0.0 ? $actual / $target * 100.0 : null;
        $unobligated = $appropriation - $obligated;

        $kinds = [];
        if ($obligated > $appropriation + 0.005
            || ($released > 0.0 && $obligated > $released + 0.005)
            || $register['obligated'] > $register['appropriation'] + 0.005) {
            $kinds[] = 'over_obligation';
        }
        if ($released > 0.0 && $obligated <= $thresholds['idle_allotment'] + 0.005) {
            $kinds[] = 'idle_funds';
        }
        if ($obligated > 0.005 && $target > 0.0 && $actual <= 0.0) {
            $kinds[] = 'spending_without_progress';
        }
        if ($utilization !== null && $progress !== null
            && ($utilization - $progress) >= $thresholds['disconnected_progress_ratio']) {
            $kinds[] = 'unspent_progress';
        }

        $kpis['projects']++;
        $kpis['appropriation'] += $appropriation;
        $kpis['planned'] += $planned;
        $kpis['released'] += $released;
        $kpis['obligated'] += $obligated;
        $kpis['disbursed'] += $disbursed;
        $kpis['unobligated'] += $unobligated;
        $kpis['target'] += $target;
        $kpis['actual'] += $actual;
        $kpis['climate'] += $climate;

        if ($kinds === [] && $register['obligated'] <= 0.005 && $released <= 0.005) {
            // Nothing recorded yet: not an exception, just no data. Still counted in the KPIs.
            continue;
        }
        if ($kinds !== []) {
            $kpis['flagged']++;
        }

        $rows[] = [
            'id' => (string)($entry['id'] ?? ''),
            'aipRefCode' => (string)($entry['aipRefCode'] ?? ''),
            'name' => (string)($entry['ppaDescription'] ?? ''),
            'office' => (string)($entry['officeDepartment'] ?? ''),
            'officeCode' => (string)($entry['officeCode'] ?? ''),
            'fundingSource' => (string)($entry['fundingSource'] ?? ''),
            'appropriation' => $appropriation,
            'planned' => $planned,
            'released' => $released,
            'obligated' => $obligated,
            'disbursed' => $disbursed,
            'unobligated' => $unobligated,
            'utilization' => $utilization,
            'target' => $target,
            'actual' => $actual,
            'progress' => $progress,
            'registerAppropriation' => $register['appropriation'],
            'registerObligated' => $register['obligated'],
            'climate' => $climate,
            'kinds' => $kinds,
            'severity' => in_array('over_obligation', $kinds, true) ? 'danger' : 'warning',
        ];
    }

    usort($rows, static function (array $left, array $right): int {
        $severity = ($right['severity'] === 'danger' ? 1 : 0) <=> ($left['severity'] === 'danger' ? 1 : 0);
        if ($severity !== 0) {
            return $severity;
        }
        return strcmp((string)$left['aipRefCode'], (string)$right['aipRefCode']);
    });

    $kpis['utilization'] = $kpis['released'] > 0.0 ? $kpis['obligated'] / $kpis['released'] * 100.0 : null;
    $kpis['progress'] = $kpis['target'] > 0.0 ? $kpis['actual'] / $kpis['target'] * 100.0 : null;

    return [
        'generatedAt' => gmdate('c'),
        'thresholds' => $thresholds,
        'kinds' => analytics_kinds(),
        'kpis' => $kpis,
        'rows' => $rows,
    ];
}
