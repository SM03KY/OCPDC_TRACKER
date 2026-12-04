<?php

declare(strict_types=1);

/**
 * Printable report page.
 *
 * Requirement: "Printable PDF" means the browser's own print / save-to-PDF from a
 * server-rendered page, not a new PDF dependency. This page renders one report from the same
 * structure api.php serves as JSON and CSV -- title, fiscal year, office scope, generation
 * timestamp, table and totals -- behind a print-only stylesheet, so Ctrl+P (or the Print button)
 * produces a clean document. Nothing here writes; a signed-out visitor is sent to the login page.
 *
 * The office scope is the reader's own: a departmental account can only open its own office's
 * report, and naming another office is refused rather than silently ignored.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ledger_store.php';
require_once __DIR__ . '/reports.php';

aip_start_session();
$user = aip_load_session_user();
if ($user === null) {
    header('Location: login.php');
    exit;
}

function report_h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

$error = '';
$report = null;
try {
    $db = ledger_database_connection();
    aip_require($user, 'view.reports', 'Your role cannot read the reports.');
    $type = (string)($_GET['type'] ?? '');
    if (!report_type_exists($type)) {
        throw new ValidationException('Choose one of the available reports.');
    }
    $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
    // Both of the comparison's fields are read only by the comparison, so a one-year report is
    // never failed for a query string it does not use.
    $group = null;
    $compareYear = null;
    if (report_needs_comparison($type)) {
        $group = report_resolve_group($_GET['group'] ?? null);
        $requestedCompare = trim((string)($_GET['compare'] ?? ''));
        if ($requestedCompare === '') {
            throw new ValidationException('Choose the fiscal year to compare with.');
        }
        $compareYear = store_resolve_fiscal_year($db, $requestedCompare);
        if ($compareYear === $year) {
            throw new ValidationException('Choose two different fiscal years to compare.');
        }
    }
    $scope = aip_analytics_office_scope($user);
    $requested = trim((string)($_GET['office'] ?? ''));
    $wantsEveryOffice = $requested === '' || strcasecmp($requested, 'ALL') === 0;
    $office = $wantsEveryOffice ? null : aip_find_office($requested);
    $requestedCode = $office['code'] ?? null;
    if ($scope !== null && !$wantsEveryOffice && strcasecmp((string)$requestedCode, $scope) !== 0) {
        throw new ValidationException('Reports are limited to the office this account is assigned to.', 403);
    }
    $filter = $scope !== null ? $scope : $requestedCode;
    $reportsUsingOfficeObligations = ['project_monitoring', 'analytics_exceptions', 'fiscal_comparison'];
    $analyticsRows = in_array($type, $reportsUsingOfficeObligations, true)
        ? store_analytics($db, $filter, $year)['rows']
        : [];
    $compareAnalyticsRows = $type === 'fiscal_comparison' && $compareYear !== null
        ? store_analytics($db, $filter, $compareYear)['rows']
        : [];
    $report = build_report($type, [
        'year' => $year,
        'group' => $group,
        'compareYear' => $compareYear,
        'officeCode' => $filter === null ? null : (string)$filter,
        'officeLabel' => $filter === null ? 'All offices' : (aip_office_name((string)$filter) ?: 'No office assigned'),
        'entries' => store_ledger_entries($db, $year, $filter),
        'compareEntries' => $compareYear === null ? [] : store_ledger_entries($db, $compareYear, $filter),
        'analyticsRows' => $analyticsRows,
        'compareAnalyticsRows' => $compareAnalyticsRows,
        'budgets' => aip_role_allows($user, 'view.budget')
            ? store_budgets($db, $year, null, aip_role_allows($user, 'budget.write'))
            : [],
        'compareBudgets' => $compareYear !== null && aip_role_allows($user, 'view.budget')
            ? store_budgets($db, $compareYear, null, aip_role_allows($user, 'budget.write'))
            : [],
        'officeObjects' => aip_role_allows($user, 'view.budget')
            ? store_office_expenditure_objects($db, $year, null, aip_role_allows($user, 'budget.write'))
            : [],
        'compareOfficeObjects' => $compareYear !== null && aip_role_allows($user, 'view.budget')
            ? store_office_expenditure_objects($db, $compareYear, null, aip_role_allows($user, 'budget.write'))
            : [],
        'officeRequests' => aip_role_allows($user, 'view.budget') || $type === 'cpdo_obligation_register'
            ? store_report_office_requests($db, $year, $filter)
            : [],
        'compareOfficeRequests' => $compareYear !== null && aip_role_allows($user, 'view.budget')
            ? store_report_office_requests($db, $compareYear, $filter)
            : [],
    ]);
} catch (ValidationException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    error_log('Report render error: ' . $exception->getMessage());
    $error = 'The report could not be built. Check that the database is running and the schema is up to date.';
}

aip_send_security_headers(true);
header('Content-Type: text/html; charset=utf-8');
$csvQuery = $report === null ? '' : '?' . http_build_query(['action' => 'report-csv'] + report_query_params($report));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $report ? report_h($report['title']) . ' — ' . report_h($report['fiscalYearLabel']) : 'Report' ?> · OCPDC PPA Tracker</title>
    <link rel="icon" href="images/favicon.ico" sizes="any">
    <link rel="stylesheet" href="assets/css/report.css">
</head>
<body>
<div class="report-toolbar no-print">
    <a class="back" href="app.php">&larr; Back to OCPDC PPA Tracker</a>
    <?php if ($report !== null): ?>
        <span class="toolbar-spacer"></span>
        <a class="button secondary" href="api.php<?= report_h($csvQuery) ?>">Download CSV</a>
        <button type="button" id="reportPrint" class="button">Print / Save as PDF</button>
    <?php endif; ?>
</div>

<?php if ($error !== ''): ?>
    <main class="report">
        <p class="report-error"><?= report_h($error) ?></p>
        <p class="no-print"><a href="app.php">Return to the application</a></p>
    </main>
<?php else: ?>
    <main class="report">
        <header class="report-header">
            <div class="report-brand">
                <img src="images/logo.png" alt="Official Seal of the City Government of Laoag">
                <div>
                    <p class="report-agency">City Government of Laoag</p>
                    <p class="report-agency-sub">Province of Ilocos Norte</p>
                </div>
            </div>
            <h1><?= report_h($report['title']) ?></h1>
            <p class="report-subtitle"><?= report_h($report['description']) ?></p>
            <dl class="report-meta">
                <div><dt>Fiscal year</dt><dd><?= report_h($report['fiscalYearLabel']) ?></dd></div>
                <?php if (($report['compareFiscalYear'] ?? null) !== null): ?>
                    <div><dt>Compared with</dt><dd><?= report_h($report['compareFiscalYearLabel']) ?></dd></div>
                    <div><dt>Grouped by</dt><dd><?= report_h($report['groupLabel'] ?? '') ?></dd></div>
                <?php endif; ?>
                <div><dt>Office scope</dt><dd><?= report_h($report['officeScope']['label']) ?></dd></div>
                <div><dt>Generated</dt><dd><?= report_h(gmdate('Y-m-d H:i', strtotime((string)$report['generatedAt']) ?: time())) ?> UTC</dd></div>
            </dl>
        </header>

        <?php if ($report['empty']): ?>
            <section class="report-empty">
                <h2>No data</h2>
                <p><?= report_h($report['notes'][0] ?? 'No posted records match this fiscal year and office scope.') ?></p>
            </section>
        <?php else: ?>
            <div class="report-table-wrap">
                <table class="report-table">
                    <thead>
                    <tr>
                        <?php foreach ($report['columns'] as $column): ?>
                            <th class="align-<?= report_h($column['align']) ?>"><?= report_h($column['label']) ?></th>
                        <?php endforeach; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($report['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($report['columns'] as $column): ?>
                                <td class="align-<?= report_h($column['align']) ?>"><?= report_h(report_format_value($row[$column['key']] ?? '', (string)$column['format'])) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <?php if (($report['totals'] ?? []) !== []): ?>
                        <tfoot>
                        <tr>
                            <?php foreach ($report['columns'] as $index => $column): ?>
                                <td class="align-<?= report_h($column['align']) ?>">
                                    <?php
                                    if ($index === 0) {
                                        echo 'TOTAL';
                                    } elseif (array_key_exists($column['key'], $report['totals'])) {
                                        echo report_h(report_format_value($report['totals'][$column['key']], (string)$column['format']));
                                    }
                                    ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                        </tfoot>
                    <?php endif; ?>
                </table>
            </div>
        <?php endif; ?>

        <?php if (($report['financialSources'] ?? []) !== []): ?>
            <section class="report-financial-sources">
                <h2>Linked AIP, Executive Budget, OoE &amp; PPA Monitoring Data</h2>
                <p>Additional source records for the selected year and office; the report above remains unchanged.</p>
                <div class="report-table-wrap">
                    <table class="report-table">
                        <thead>
                        <tr>
                            <th>Source</th>
                            <th>Fiscal Year</th>
                            <th>Office</th>
                            <th>AIP Ref</th>
                            <th>Funding Source</th>
                            <th>Object / PPA</th>
                            <th>Account Code</th>
                            <th class="align-right">Annual Budget</th>
                            <th class="align-right">Obligated</th>
                            <th class="align-right">Available</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($report['financialSources'] as $sourceRow): ?>
                            <tr>
                                <td><?= report_h($sourceRow['source'] ?? '') ?></td>
                                <td><?= report_h($sourceRow['fiscalYear'] ?? '') ?></td>
                                <td><?= report_h($sourceRow['office'] ?? '') ?></td>
                                <td><?= report_h($sourceRow['aipRefCode'] ?? '') ?></td>
                                <td><?= report_h($sourceRow['fundingSource'] ?? '') ?></td>
                                <td><?= report_h($sourceRow['description'] ?? '') ?></td>
                                <td><?= report_h($sourceRow['accountCode'] ?? '') ?></td>
                                <td class="align-right"><?= report_h(report_format_value($sourceRow['appropriation'] ?? 0, 'currency')) ?></td>
                                <td class="align-right"><?= report_h(report_format_value($sourceRow['obligated'] ?? 0, 'currency')) ?></td>
                                <td class="align-right"><?= report_h(report_format_value($sourceRow['available'] ?? 0, 'currency')) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <footer class="report-footer">
            <?php foreach ($report['notes'] as $note): ?>
                <p><?= report_h($note) ?></p>
            <?php endforeach; ?>
        </footer>
    </main>
<?php endif; ?>
<script src="assets/js/report.js"></script>
</body>
</html>
