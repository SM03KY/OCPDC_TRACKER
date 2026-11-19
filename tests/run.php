<?php

declare(strict_types=1);

/**
 * Dependency-free PHP test runner for the pure domain modules.
 *
 * These modules never open a database connection or a session, so the whole suite runs with a
 * bare `php tests/run.php` -- no PHPUnit, no fixtures, no running MySQL. Run it after any edit
 * to validation.php, import.php, analytics.php or ledger_store.php.
 *
 * Exit status is 0 only when every assertion passes.
 */

require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../import.php';
require_once __DIR__ . '/../analytics.php';
require_once __DIR__ . '/../ledger_store.php';
require_once __DIR__ . '/../carry_forward.php';
require_once __DIR__ . '/../approvals.php';
require_once __DIR__ . '/../reports.php';

final class TestFailure extends RuntimeException
{
}

$GLOBALS['assertions'] = 0;

function check(bool $condition, string $message): void
{
    $GLOBALS['assertions']++;
    if (!$condition) {
        throw new TestFailure($message);
    }
}

function check_same(mixed $expected, mixed $actual, string $message): void
{
    $GLOBALS['assertions']++;
    if ($expected !== $actual) {
        throw new TestFailure($message . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}

/** Asserts that $callback throws a ValidationException whose message contains $needle. */
function check_validation_error(callable $callback, string $needle, string $message): void
{
    $GLOBALS['assertions']++;
    try {
        $callback();
    } catch (ValidationException $exception) {
        if ($needle !== '' && !str_contains($exception->getMessage(), $needle)) {
            throw new TestFailure($message . ' (threw "' . $exception->getMessage() . '", expected to contain "' . $needle . '")');
        }
        return;
    }
    throw new TestFailure($message . ' (no ValidationException was thrown)');
}

/** Asserts a call is refused for authorization reasons: a 403, as opposed to bad input (422). */
function check_forbidden(callable $callback, string $needle, string $message): void
{
    $GLOBALS['assertions']++;
    try {
        $callback();
    } catch (ValidationException $exception) {
        if ($exception->status() !== 403) {
            throw new TestFailure($message . ' (expected a 403, got ' . $exception->status() . ' -- "' . $exception->getMessage() . '")');
        }
        if ($needle !== '' && !str_contains($exception->getMessage(), $needle)) {
            throw new TestFailure($message . ' (threw "' . $exception->getMessage() . '", expected to contain "' . $needle . '")');
        }
        return;
    }
    throw new TestFailure($message . ' (no ValidationException was thrown)');
}

/** An account as the permission layer reads it: a role and, for department work, an office. */
function office_user(string $role, ?string $officeCode = null): array
{
    return ['id' => 7, 'name' => 'Test ' . $role, 'username' => strtolower($role), 'role' => $role, 'officeCode' => $officeCode];
}

/** A complete, valid AIP entry that individual tests mutate. */
function valid_entry(array $overrides = []): array
{
    $entry = [
        'id' => 'aip-test-0001',
        'aipRefCode' => '1000-001-1-1-01',
        'ppaDescription' => 'Construction of a city health station',
        'officeDepartment' => 'Office of the City Health Officer',
        'startDate' => '2026-01-01',
        'completionDate' => '2026-12-31',
        'expectedOutputs' => 'One health station completed',
        'fundingSource' => 'General Fund',
        'psAmount' => 100.0,
        'mooeAmount' => 200.0,
        'feAmount' => 0.0,
        'coAmount' => 300.0,
        'ccAdaptation' => 100.0,
        'ccMitigation' => 0.0,
        'ccTypologyCode' => 'N/A',
        'status' => 'DRAFT',
    ];
    return array_merge($entry, $overrides);
}

function entry_with_status(string $status, array $overrides = []): array
{
    return valid_entry(array_merge(['status' => $status], $overrides));
}

$tests = [];

// ---------------------------------------------------------------------------------------------
// validation.php
// ---------------------------------------------------------------------------------------------
$tests['validation accepts a complete entry'] = function (): void {
    $result = validate_entry_payload(valid_entry());
    check_same('1000-001-1-1-01', $result['aipRefCode'], 'reference code is preserved');
};

$tests['validation upper-cases reference and typology codes'] = function (): void {
    $result = validate_entry_payload(valid_entry(['aipRefCode' => 'abc-1', 'ccTypologyCode' => 'cc-2']));
    check_same('ABC-1', $result['aipRefCode'], 'reference code is upper-cased');
    check_same('CC-2', $result['ccTypologyCode'], 'typology code is upper-cased');
};

$tests['AIP reference code is optional'] = function (): void {
    $result = validate_entry_payload(valid_entry(['aipRefCode' => '']));
    check_same('', $result['aipRefCode'], 'a blank reference code is accepted for server generation');
    check_validation_error(fn() => validate_entry_payload(valid_entry(['ppaDescription' => ''])), 'Required AIP fields', 'the project title remains required outside imports');
};

$tests['incomplete AIP imports keep blank cells'] = function (): void {
    $entry = valid_entry([
        'aipRefCode' => '',
        'ppaDescription' => '',
        'officeDepartment' => '',
        'startDate' => '',
        'completionDate' => '',
        'expectedOutputs' => '',
        'fundingSource' => '',
    ]);
    $result = validate_entry_payload($entry, true);
    check_same('', $result['ppaDescription'], 'a blank project title is preserved');
    check_same('', $result['officeDepartment'], 'a blank implementing office is preserved');
    check_same('', $result['startDate'], 'a blank schedule is preserved');
    check_same('', $result['fundingSource'], 'a blank funding source is preserved');
};

$tests['validation strips the transport-only revision field'] = function (): void {
    $result = validate_entry_payload(valid_entry(['revision' => 7]));
    check(!array_key_exists('revision', $result), 'revision is never persisted');
};

$tests['validation rejects a missing identifier'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['id' => 'has space'])), 'valid identifier', 'a bad id is refused');
};

$tests['validation requires the core AIP fields'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['ppaDescription' => '   '])), 'Required AIP fields', 'a blank title is refused');
    check_validation_error(fn() => validate_entry_payload(valid_entry(['expectedOutputs' => ''])), 'Required AIP fields', 'blank expected outputs are refused');
};

$tests['validation rejects an unknown funding source'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['fundingSource' => 'Slush Fund'])), 'valid funding source', 'an unknown funding source is refused');
};

$tests['AIP workbook funding sources are preserved and validated'] = function (): void {
    $source = import_aip_funding_source('GF / 20% DF / other sources');
    check_same('AIP: GF / 20% DF / other sources', $source, 'a combined workbook source is preserved');
    check(aip_valid_funding_source($source), 'a preserved workbook source is valid');
    check(!aip_valid_funding_source('Slush Fund'), 'an arbitrary source is still refused');
    check_validation_error(fn() => validate_entry_payload(valid_entry(['fundingSource' => 'AIP: ' . str_repeat('x', 240)])), 'valid funding source', 'an overlong source is refused');
};

$tests['AIP workbook schedules convert to ISO dates'] = function (): void {
    check_same('2026-01-01', import_aip_schedule_date('Jan. 2026'), 'a month schedule starts on the first day');
    check_same('2026-12-31', import_aip_schedule_date('Dec. 2026', true), 'a month completion ends on the last day');
    check_same('2026-02-01', import_aip_schedule_date('46054'), 'an Excel date serial is converted');
    check_same('2026-12-01', import_aip_schedule_date('Dec.2026'), 'a month schedule without a space is converted');
    check_same('not a date', import_aip_schedule_date('not a date'), 'unrecognized schedules remain visible for validation');
};

$tests['validation rejects an impossible or reversed schedule'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['startDate' => '2026-02-30'])), 'valid calendar dates', 'February 30 is refused');
    check_validation_error(fn() => validate_entry_payload(valid_entry(['startDate' => '2026-12-31', 'completionDate' => '2026-01-01'])), 'cannot be after', 'a reversed schedule is refused');
};

$tests['validation rejects an unknown status'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['status' => 'ARCHIVED'])), 'Invalid AIP entry status', 'an unknown status is refused');
};

$tests['validation rejects a negative amount'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['coAmount' => -1])), 'non-negative', 'a negative amount is refused');
};

$tests['validation caps climate tagging at the total investment'] = function (): void {
    check_validation_error(fn() => validate_entry_payload(valid_entry(['ccAdaptation' => 5000.0])), 'cannot exceed', 'climate above the total is refused');
    $result = validate_entry_payload(valid_entry(['ccAdaptation' => 600.0, 'ccMitigation' => 0.0]));
    check_same(600.0, (float)$result['ccAdaptation'], 'climate equal to the total is allowed');
};

$tests['budget plan must add up to the annual category amounts'] = function (): void {
    $good = ['Q1' => ['psAmount' => 100, 'mooeAmount' => 0, 'feAmount' => 0, 'coAmount' => 0], 'Q2' => ['psAmount' => 0, 'mooeAmount' => 200, 'feAmount' => 0, 'coAmount' => 0], 'Q3' => ['psAmount' => 0, 'mooeAmount' => 0, 'feAmount' => 0, 'coAmount' => 300], 'Q4' => ['psAmount' => 0, 'mooeAmount' => 0, 'feAmount' => 0, 'coAmount' => 0]];
    check(valid_budget_plan($good, valid_entry()), 'a balanced plan is accepted');
    $bad = $good;
    $bad['Q4']['coAmount'] = 100;
    check(!valid_budget_plan($bad, valid_entry()), 'an over-planned quarter is refused');
};

$tests['validator accepts a well-formed CPDO register'] = function (): void {
    $register = ['indexes' => [[
        'accountCode' => '5-02-01-010',
        'expense' => 'Office supplies',
        'category' => 'mooeAmount',
        'appropriation' => 100.0,
        'adjustments' => [['date' => '2026-03-01', 'direction' => 'LESS', 'description' => 'Reverted', 'amount' => 20.0]],
        'obligations' => [['date' => '2026-04-01', 'obreNumber' => 'OBRE-1', 'description' => 'Purchase', 'amount' => 50.0]],
    ]]];
    check(valid_cpdo_register($register, valid_entry()), 'a valid register is accepted');
    $overObligated = $register;
    $overObligated['indexes'][0]['obligations'][0]['amount'] = 200.0;
    check(!valid_cpdo_register($overObligated, valid_entry()), 'obligations beyond the adjusted appropriation are refused');
};

// ---------------------------------------------------------------------------------------------
// import.php
// ---------------------------------------------------------------------------------------------
$tests['CSV reader handles quotes, embedded commas, newlines and a BOM'] = function (): void {
    $rows = import_csv_rows("\xEF\xBB\xBFa,b\n\"x,1\",\"he said \"\"hi\"\"\"\n\"multi\nline\",z\n");
    check_same('a', $rows[0][0], 'BOM is stripped from the first cell');
    check_same('x,1', $rows[1][0], 'a quoted comma stays inside the field');
    check_same('he said "hi"', $rows[1][1], 'escaped quotes are unescaped');
    check_same("multi\nline", $rows[2][0], 'a quoted newline stays inside the field');
};

$tests['header mapping ignores case, punctuation and legend numbers'] = function (): void {
    $map = import_map_headers('aip', ['AIP Ref. Code', 'Programs/Projects and Activities', 'Implementing Office/Department', 'PS (1)', 'MOOE']);
    check_same(0, $map['aipRefCode'], 'reference code column is found');
    check_same(1, $map['ppaDescription'], 'description column is found');
    check_same(2, $map['officeDepartment'], 'office column is found');
    check_same(3, $map['psAmount'], 'PS column is found with a legend number');
    check_same(4, $map['mooeAmount'], 'MOOE column is found');
};

$tests['PPA monitoring imports merge posted performance and linked account data safely'] = function (): void {
    $quarters = ['Q1', 'Q2', 'Q3', 'Q4'];
    $performance = [];
    $physical = ['varianceAsOf' => '2026-03-31', 'remarks' => 'Existing note'];
    foreach ($quarters as $quarter) {
        $performance[$quarter] = [
            'released' => 100.0,
            'obligated' => 10.0,
            'disbursed' => 5.0,
            'accomplishment' => 20.0,
            'remarks' => '',
            'checkNumber' => '',
            'proofOfPayment' => false,
        ];
        $physical[$quarter] = ['target' => 10.0, 'actual' => 2.0];
    }
    $entry = entry_with_status('POSTED', [
        'revision' => 4,
        'budgetPerformance' => $performance,
        'physicalPerformance' => $physical,
        'cpdoRegister' => ['indexes' => [[
            'accountCode' => '5-04-04-010',
            'expense' => 'Equipment',
            'category' => 'coAmount',
            'appropriation' => 100.0,
            'adjustments' => [],
            'obligations' => [['date' => '2026-01-15', 'obreNumber' => 'OBR-1', 'description' => 'Initial', 'amount' => 10.0]],
            'quarterlyPlan' => ['Q1' => 15.0, 'Q2' => 25.0, 'Q3' => 25.0, 'Q4' => 25.0],
        ]]],
    ]);
    $header = "AIP Ref Code,Implementing Office/Department,Q1 Physical Target,Q1 Accomplishment (%),Variance As Of,Physical Remarks,Account Code,Object of Expenditure,Q1 Account Plan,Obligation Date,ObR Number,Obligation Description,Obligation Amount,Q1 Disbursed,Q1 Proof of Payment\n";
    $row = "1000-001-1-1-01,Office of the City Health Officer,12,30,2026-06-30,Updated note,5-04-04-010,Equipment,20,2026-04-10,OBR-2,New purchase,20,7,Yes\n";
    $preview = import_validate('monitoring', $header . $row, [], [], false, false, [$entry]);
    check_same(0, $preview['summary']['error'], 'valid monitoring row passes preview');
    $revisionFingerprint = hash('sha256', json_encode([$entry['id'] => 4]));
    check_same(hash('sha256', $header . $row . "\0" . $revisionFingerprint), $preview['hash'], 'preview token covers the CSV and target revision');
    $updated = $preview['updates'][$entry['id']]['entry'];
    check_same(12.0, $updated['physicalPerformance']['Q1']['target'], 'physical actuals merge into the saved quarter');
    check_same(30.0, $updated['budgetPerformance']['Q1']['accomplishment'], 'quarterly accomplishment imports');
    check_same(true, $updated['budgetPerformance']['Q1']['proofOfPayment'], 'proof-of-payment imports as a boolean');
    check_same(20.0, $updated['cpdoRegister']['indexes'][0]['quarterlyPlan']['Q1'], 'account-code quarterly plan imports');
    check_same(2, count($updated['cpdoRegister']['indexes'][0]['obligations']), 'new dated obligations append without deleting history');
    check_same(4, $preview['updates'][$entry['id']]['revision'], 'preview captures the current revision for commit-time conflict checks');
    $changedRevision = import_validate('monitoring', $header . $row, [], [], false, false, [[...$entry, 'revision' => 5]]);
    check($preview['hash'] !== $changedRevision['hash'], 'changes after preview invalidate its commit token');

    $unknown = import_validate('monitoring', "AIP Ref Code,Implementing Office,Q1 Target\nunknown,Office of the City Health Officer,1\n", [], [], false, false, [$entry]);
    check_same(1, $unknown['summary']['error'], 'unknown AIP references are rejected');
    check_same(0, $unknown['summary']['skip'], 'error rows are not double-counted as skipped');
    $wrongOffice = import_validate('monitoring', "AIP Ref Code,Implementing Office,Q1 Target\n1000-001-1-1-01,Office of the City Engineer,1\n", [], [], false, false, [$entry]);
    check_same(1, $wrongOffice['summary']['error'], 'monitoring rows from a different office are rejected');
    $unrecognizedOffice = import_validate('monitoring', "AIP Ref Code,Implementing Office,Q1 Target\n1000-001-1-1-01,Unknown Department,1\n", [], [], false, false, [$entry]);
    check_same(1, $unrecognizedOffice['summary']['error'], 'unrecognized spreadsheet offices are rejected');
    $wrongAccount = import_validate('monitoring', "AIP Ref Code,Implementing Office,Account Code,Object of Expenditure,Q1 Account Plan\n1000-001-1-1-01,Office of the City Health Officer,1-1,Wrong,5\n", [], [], false, false, [$entry]);
    check_same(1, $wrongAccount['summary']['error'], 'unmatched account and expense pairs are rejected');
    $accountConflict = import_validate('monitoring', "AIP Ref Code,Implementing Office,Account Code,Object of Expenditure,Q1 Account Plan\n1000-001-1-1-01,Office of the City Health Officer,5-04-04-010,Equipment,20\n1000-001-1-1-01,Office of the City Health Officer,5-04-04-010,Equipment,21\n", [], [], false, false, [$entry]);
    check_same(2, $accountConflict['summary']['error'], 'conflicting repeated account-plan values are rejected');
    $conflict = import_validate('monitoring', $header . $row . str_replace(',12,30,2026-06-30', ',12,31,2026-06-30', $row), [], [], false, false, [$entry]);
    check_same(2, $conflict['summary']['error'], 'conflicting repeated project data is rejected for every affected row');
    $draft = import_validate('monitoring', "AIP Ref Code,Implementing Office,Q1 Target\n1000-001-1-1-01,Office of the City Health Officer,1\n", [], [], false, false, [entry_with_status('DRAFT')]);
    check_same(1, $draft['summary']['error'], 'non-posted PPAs cannot receive monitoring imports');
    check_validation_error(
        fn() => import_validate('monitoring', "AIP Ref Code,Q1 Target\n1000-001-1-1-01,1\n", [], [], false, false, [$entry]),
        'Implementing Office/Department',
        'monitoring imports require an office column to scope spreadsheet rows'
    );
    check_validation_error(
        fn() => import_validate('monitoring', 'xlsx-base64:%%%not-base64%%%', [], [], false, false, [$entry]),
        'could not be decoded',
        'an invalid Excel upload is rejected'
    );
};

$tests['PPA monitoring imports accept Excel XLSX workbooks'] = function (): void {
    if (!class_exists(PharData::class)) {
        return;
    }
    $temporaryBase = tempnam(sys_get_temp_dir(), 'monitoring-xlsx-test-');
    if ($temporaryBase === false) {
        throw new TestFailure('could not prepare an XLSX test fixture');
    }
    if (!unlink($temporaryBase)) {
        throw new TestFailure('could not prepare an XLSX archive path');
    }
    $archivePath = $temporaryBase . '.zip';
    try {
        $archive = new PharData($archivePath);
        $archive->addFromString(
            'xl/workbook.xml',
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Monitoring" sheetId="1" r:id="rId1"/></sheets></workbook>'
        );
        $archive->addFromString(
            'xl/_rels/workbook.xml.rels',
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>'
        );
        $archive->addFromString(
            'xl/worksheets/sheet1.xml',
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                .                                 '<row r="1"><c r="A1" t="inlineStr"><is><t>AIP Ref Code</t></is></c><c r="B1" t="inlineStr"><is><t>Implementing Office</t></is></c><c r="C1" t="inlineStr"><is><t>Q1 Target</t></is></c><c r="D1" t="inlineStr"><is><t>Account Code</t></is></c><c r="E1" t="inlineStr"><is><t>Object of Expenditure</t></is></c><c r="F1" t="inlineStr"><is><t>Obligation Date</t></is></c><c r="G1" t="inlineStr"><is><t>ObR Number</t></is></c><c r="H1" t="inlineStr"><is><t>Obligation Description</t></is></c><c r="I1" t="inlineStr"><is><t>Obligation Amount</t></is></c></row>'
                    . '<row r="2"><c r="A2" t="inlineStr"><is><t>1000-001-1-1-01</t></is></c><c r="B2" t="inlineStr"><is><t>Office of the City Health Officer</t></is></c><c r="C2"><v>15</v></c><c r="D2" t="inlineStr"><is><t>5-04-04-010</t></is></c><c r="E2" t="inlineStr"><is><t>Equipment</t></is></c><c r="F2"><v>46122</v></c><c r="G2" t="inlineStr"><is><t>OBR-1</t></is></c><c r="H2" t="inlineStr"><is><t>Purchase</t></is></c><c r="I2"><v>20</v></c></row>'
                . '</sheetData></worksheet>'
        );
        unset($archive);
        $bytes = file_get_contents($archivePath);
        if ($bytes === false) {
            throw new TestFailure('could not read the XLSX test fixture');
        }
        $entry = entry_with_status('POSTED', [
            'revision' => 1,
            'cpdoRegister' => ['indexes' => [[
                'accountCode' => '5-04-04-010',
                'expense' => 'Equipment',
                'category' => 'coAmount',
                'appropriation' => 100.0,
                'adjustments' => [],
                'obligations' => [],
            ]]],
        ]);
        $preview = import_validate('monitoring', 'xlsx-base64:' . base64_encode($bytes), [], [], false, false, [$entry]);
        check($preview['summary']['error'] === 0, 'XLSX rows are converted and validated: ' . json_encode($preview['rows'][0]['errors'] ?? []));
        check_same(15.0, $preview['updates'][$entry['id']]['entry']['physicalPerformance']['Q1']['target'], 'the numeric quarterly target is imported from XLSX');
        $normalizedRows = import_csv_rows($preview['normalizedCsv']);
        $dateColumn = array_search('obligationDate', $normalizedRows[0], true);
        check_same('2026-04-10', $normalizedRows[1][$dateColumn], 'Excel date serials are converted to ISO dates');
        check_same(1, count($preview['updates'][$entry['id']]['entry']['cpdoRegister']['indexes'][0]['obligations']), 'the imported XLSX obligation is linked to its account code');
    } finally {
        if (is_file($archivePath) && !unlink($archivePath)) {
            throw new TestFailure('could not remove the XLSX test fixture');
        }
    }
};

$tests['PPA monitoring workbook uses department tabs and summary rows'] = function (): void {
    if (!class_exists(PharData::class)) {
        return;
    }
    $temporaryBase = tempnam(sys_get_temp_dir(), 'ppa-template-test-');
    if ($temporaryBase === false) {
        throw new TestFailure('could not prepare a department-tab XLSX fixture');
    }
    if (!unlink($temporaryBase)) {
        throw new TestFailure('could not prepare a department-tab archive path');
    }
    $archivePath = $temporaryBase . '.zip';
    try {
        $archive = new PharData($archivePath);
        $archive->addFromString(
            'xl/workbook.xml',
            '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="CMO" sheetId="1" r:id="rId1"/><sheet name="OCHO" sheetId="2" r:id="rId2"/></sheets></workbook>'
        );
        $archive->addFromString(
            'xl/_rels/workbook.xml.rels',
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>'
        );
        $worksheet =
            '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                . '<row r="1"><c r="A1" t="inlineStr"><is><t>FY 2026 QUARTERLY PHYSICAL REPORT OPERATIONS</t></is></c></row>'
                . '<row r="2"><c r="A2" t="inlineStr"><is><t>OFFICE OF THE CITY MAYOR</t></is></c></row>'
                . '<row r="4"><c r="A4" t="inlineStr"><is><t>AIP Ref. Code</t></is></c><c r="B4" t="inlineStr"><is><t>PROGRAMS / PROJECTS AND ACTIVITIES FUNDED</t></is></c><c r="G4" t="inlineStr"><is><t>Annual Budget Amount FY 2026</t></is></c><c r="M4" t="inlineStr"><is><t>PHYSICAL PERFORMANCE</t></is></c></row>'
                . '<row r="10"><c r="A10" t="inlineStr"><is><t>2026-CMO-01</t></is></c><c r="B10" t="inlineStr"><is><t>Mayor Office Project</t></is></c><c r="G10"><v>1000</v></c><c r="M10"><v>10</v></c><c r="R10"><v>3</v></c><c r="O10" t="inlineStr"><is><t>1 LDIP; 1 AIP</t></is></c><c r="AA10"><v>250</v></c><c r="AB10"><v>125</v></c><c r="AE10" t="inlineStr"><is><t>Quarter note</t></is></c></row>'
                . '<row r="11"><c r="A11" t="inlineStr"><is><t>2026-CMO-01</t></is></c><c r="B11" t="inlineStr"><is><t>MOOE</t></is></c><c r="H11"><v>800</v></c><c r="AA11"><v>200</v></c><c r="AB11"><v>100</v></c></row>'
                . '</sheetData></worksheet>';
        $archive->addFromString('xl/worksheets/sheet1.xml', $worksheet);
        $archive->addFromString('xl/worksheets/sheet2.xml', $worksheet);
        unset($archive);
        $bytes = file_get_contents($archivePath);
        if ($bytes === false) {
            throw new TestFailure('could not read the department-tab XLSX fixture');
        }
        $entry = entry_with_status('POSTED', [
            'aipRefCode' => '2026-CMO-01',
            'officeCode' => 'CMO',
            'revision' => 3,
        ]);
        $preview = import_validate('monitoring', 'xlsx-base64:' . base64_encode($bytes), [], [], false, false, [$entry]);
        check_same(0, $preview['summary']['error'], 'the worksheet department is used for office validation');
        check_same(1, $preview['summary']['rows'], 'detail rows are not imported as duplicate monitoring rows');
        $updated = $preview['updates'][$entry['id']]['entry'];
        check_same(10.0, $updated['physicalPerformance']['Q1']['target'], 'the official workbook target column is mapped');
        check_same(3.0, $updated['physicalPerformance']['Q1']['actual'], 'the official workbook actual column is mapped');
        check_same(250.0, $updated['budgetPerformance']['Q1']['released'], 'the official workbook quarterly release is mapped');
        check_same(125.0, $updated['budgetPerformance']['Q1']['obligated'], 'the official workbook quarterly obligations are mapped');
        check_same('Quarter note', $updated['budgetPerformance']['Q1']['remarks'], 'the official workbook quarterly remarks are mapped');
        check_same('Q3 target: 1 LDIP; 1 AIP', $updated['physicalPerformance']['remarks'], 'text output targets are kept as physical remarks rather than rejected');
    } finally {
        if (is_file($archivePath) && !unlink($archivePath)) {
            throw new TestFailure('could not remove the department-tab XLSX fixture');
        }
    }
};

$tests['executive workbook project rows map the full budget to MOOE'] = function (): void {
    $csv = import_budget_plan_rows_to_csv([
        ['_sourceRow' => '6', 'C' => 'Creek rehabilitation', 'F' => '2000000', 'G' => '3000-2-03-OCDRRMO-2-8'],
        ['_sourceRow' => '7', 'C' => 'No code project', 'F' => '300000', 'G' => ''],
        ['_sourceRow' => '8', 'C' => 'Combined code', 'F' => '600000', 'G' => 'SAIP 3000-2-03-OCDRRMO-2-13 & 13.1'],
        ['_sourceRow' => '9', 'C' => 'No amount', 'F' => '', 'G' => '3000-2-03-OCDRRMO-2-9'],
    ]);
    $rows = import_csv_rows($csv);
    check_same(2, count($rows), 'only the exact-coded project with a positive budget amount is converted');
    check_same('3000-2-03-OCDRRMO-2-8', $rows[1][0], 'the exact posted-AIP reference is retained');
    check_same('Creek rehabilitation', $rows[1][1], 'the project description is retained');
    check_same('', $rows[1][2], 'funding source is inherited from the linked AIP');
    check_same('0', $rows[1][3], 'PS is not inferred');
    check_same('2000000', $rows[1][4], 'the full workbook budget is mapped to MOOE');
    check_same('0', $rows[1][5], 'FE is not inferred');
    check_same('0', $rows[1][6], 'CO is not inferred');
    check_same('6', $rows[1][9], 'the Excel source row is retained');

    $preview = import_validate('budget', $csv, [], ['3000-2-03-OCDRRMO-2-8']);
    check_same(0, $preview['summary']['error'], 'a posted AIP reference is accepted');
    check_same(2000000.0, $preview['totals']['mooe'], 'the preview reports the mapped MOOE total');
};

$tests['office expenditure workbook rows require an FY 2026 schedule and infer category from account code'] = function (): void {
    check_same('OCHRMO', import_budget_office_code('Office of the City Human Resource Management Officer'), 'a known workbook office label maps to its canonical code');
    check_same('OCICTO', import_budget_office_code('Office of the Information and Communication Technology Officer'), 'the technology office variant maps to its canonical code');
    check_same('OCVM.SP', import_budget_office_code('Sanggunian Panlungsod Office'), 'the legislative office label maps to its canonical code');
    check_same('OCVET', import_budget_office_code('VET'), 'the veterinarian workbook abbreviation maps to its canonical code');
    check_same('LCPMCC', import_budget_office_code('MARKET'), 'the market workbook abbreviation maps to its canonical code');
    check_same('OCHRMO', import_budget_office_code('CHRMO'), 'the HR office workbook abbreviation maps to its canonical code');
    check_same(null, import_budget_office_code('Cemetery'), 'an unlisted office is not guessed');
    $sheet = import_budget_office_sheet_rows('Engineer', [
        ['_sourceRow' => '7', 'A' => 'Office/Department: Office of the City Engineer'],
        ['_sourceRow' => '9', 'A' => 'Object of Expenditure', 'B' => 'Account Code', 'G' => '2026'],
        ['_sourceRow' => '12', 'A' => 'Personal Services'],
        ['_sourceRow' => '13', 'A' => 'Bridge rehabilitation', 'B' => '5-04-04-010', 'G' => '125000.50'],
    ]);
    check_same('Office of the City Engineer', $sheet['office'], 'the office label is extracted from the schedule');
    check_same(1, count($sheet['items']), 'the positive FY 2026 object row is selected');
    check_same('coAmount', $sheet['items'][0]['category'], 'the account code takes precedence over the section label');
    check_same(125000.5, $sheet['items'][0]['amount'], 'the proposed amount is parsed as currency');
    check_same(null, import_budget_office_sheet_rows('Old schedule', [
        ['_sourceRow' => '7', 'A' => 'Office/Department: Office of the City Engineer'],
        ['_sourceRow' => '9', 'A' => 'Object of Expenditure', 'B' => 'Account Code', 'G' => '2025'],
    ]), 'a prior-year schedule is excluded');
    check(import_budget_sheet_is_recap_or_history('FY 2025 Recap'), 'prior-year recap tabs are excluded');
    check(import_budget_sheet_is_recap_or_history('Historical Graphs'), 'history and graph tabs are excluded');
    check(!import_budget_sheet_is_recap_or_history('2026 proposed LDRRM Plan'), 'the active-year project plan remains eligible');
};

$tests['office appropriation imports are independent of AIP links'] = function (): void {
    $header = "AIP Ref Code,Description,Funding Source,PS,MOOE,FE,CO,Remarks,Import Warnings,Import Source Row,Import Action,Office,Expense Name,Account Code,Register Category,Appropriation,Import Source Sheet\n";
    $row = ",Salaries,,0,0,0,0,,,13,office,Office of the City Engineer,Salaries,5-01-01-010,psAmount,500,Engineer FY2026\n";
    $preview = import_validate('budget', $header . $row);
    check_same('office', $preview['rows'][0]['action'], 'the office action does not require posted-AIP context');
    check_same(1, $preview['summary']['office'], 'the preview counts standalone office appropriations');
    check_same(0, $preview['summary']['error'], 'a valid office line is ready to import');
    check_same(500.0, $preview['totals']['ps'], 'the amount is included in its inferred category');

    $cemeteryOffice = str_replace('Office of the City Engineer', 'Cemetery', $header . $row);
    $unassigned = import_validate('budget', $cemeteryOffice);
    check_same('office', $unassigned['rows'][0]['action'], 'an unresolved office remains an office-level appropriation');
    check_same(0, $unassigned['summary']['skip'], 'the unresolved office is not skipped');
    check_same(1, $unassigned['summary']['office'], 'the unresolved office is counted as ready to import');
    check_same(500.0, $unassigned['totals']['ps'], 'the unresolved office amount remains in the preview totals');
    check(str_contains(implode(' ', $unassigned['rows'][0]['warnings']), 'Unassigned office'), 'the preview explains that the line will be imported under Unassigned office');
    check_same('Unassigned office', import_budget_office_name('Cemetery'), 'the unknown source office is mapped to the unassigned budget office');
};

$tests['FY2026 GAD and development schedules use only proposal rows and totals'] = function (): void {
    check_same('OCTO', import_budget_office_code('TOURISM'), 'the tourism schedule abbreviation maps to the official office');
    check_same('OCICTO', import_budget_office_code('ICTO'), 'the ICTO schedule abbreviation maps to the official office');
    check_same('CAdmin', import_budget_office_code('CAD'), 'the CAD schedule abbreviation maps to the official office');
    $development = import_budget_total_only_sheet_rows('FY 2026 20% DF', [
        ['_sourceRow' => '3', 'B' => 'PPAs', 'C' => 'BUDGET'],
        ['_sourceRow' => '4', 'A' => 'TOURISM', 'B' => 'Preservation of Historical Sites', 'C' => '1000000'],
        ['_sourceRow' => '5', 'C' => '1000000'],
        ['_sourceRow' => '6', 'A' => 'CMO', 'B' => 'Grand Total', 'C' => '2000000'],
        ['_sourceRow' => '7', 'B' => 'TOTAL APPROPRIATIONS', 'C' => '3000000'],
    ]);
    check_same(1, count($development['items']), 'subtotal and grand-total rows are not imported');
    check_same('20% Development Fund', $development['items'][0]['fundingSource'], 'fund source is taken from the schedule identity');
    check_same('mooeAmount', $development['items'][0]['category'], 'the confirmed total-only mapping targets MOOE');
    $header = "AIP Ref Code,Description,Funding Source,PS,MOOE,FE,CO,Remarks,Import Warnings,Import Source Row,Import Action,Office,Expense Name,Account Code,Register Category,Appropriation,Import Source Sheet\n";
    $developmentRow = ",Preservation of Historical Sites,20% Development Fund,0,1000000,0,0,,,4,office,TOURISM,Preservation of Historical Sites,,mooeAmount,1000000,FY 2026 20% DF\n";
    $developmentPreview = import_validate('budget', $header . $developmentRow);
    check_same(0, $developmentPreview['summary']['error'], 'a total-only line can be imported without an account code');
    check_same('office', $developmentPreview['rows'][0]['action'], 'the development allocation remains separate from AIPs');

    $gad = import_budget_total_only_sheet_rows('GAD 2026 Updated', [
        ['_sourceRow' => '4', 'A' => 'Office', 'B' => 'Program / Project / Activity', 'E' => 'Proposed Budget'],
        ['_sourceRow' => '5', 'A' => 'CENRO', 'B' => 'Solid Waste Management Livelihood Program', 'C' => '1000000', 'E' => '500000'],
        ['_sourceRow' => '6', 'E' => '100000'],
        ['_sourceRow' => '7', 'B' => 'Environmental Protection Management Program', 'E' => '500000'],
        ['_sourceRow' => '8', 'B' => 'Sub-Total', 'E' => '1000000'],
        ['_sourceRow' => '9', 'B' => 'TOTAL APPROPRIATIONS', 'E' => '1000000'],
        ['_sourceRow' => '10', 'B' => '5% GAD', 'E' => '50000'],
    ]);
    check_same(2, count($gad['items']), 'the proposed-budget column is used while subtotals and blanks are ignored');
    check_same(500000.0, $gad['items'][0]['amount'], 'the GAD proposed budget is retained instead of its plan amount');
    check_same('CENRO', $gad['items'][1]['office'], 'the office carries forward across grouped project rows');
};

$tests['executive object rows match one posted AIP by exact title and office or skip'] = function (): void {
    $header = "AIP Ref Code,Description,Funding Source,PS,MOOE,FE,CO,Remarks,Import Warnings,Import Source Row,Import Action,Office,Expense Name,Account Code,Register Category,Appropriation,Import Source Sheet\n";
    $row = ",Bridge Rehabilitation,,0,0,0,0,,Schedule,13,register,Office of the City Engineer,Bridge Rehabilitation,5-04-04-010,coAmount,500,Engineer\n";
    $entry = [
        'id' => 'aip-engineer-1',
        'aipRefCode' => '2026-ENG-1',
        'ppaDescription' => 'Bridge Rehabilitation',
        'status' => 'POSTED',
        'officeCode' => office_code_for_department('Office of the City Engineer'),
        'hasLinkedBudget' => true,
        'cpdoRegister' => ['indexes' => []],
        'coAmount' => 1000,
    ];
    $matched = import_validate('budget', $header . $row, [], [], false, false, [$entry]);
    check_same('register', $matched['rows'][0]['action'], 'the uniquely matched row targets the CPDO register');
    check_same('aip-engineer-1', $matched['rows'][0]['aipEntryId'], 'the target AIP is included in the preview');
    check_same(0, $matched['summary']['error'], 'the valid exact match is not an error');
    check_same(500.0, $matched['totals']['co'], 'the matched appropriation appears in preview totals');

    $wrongOffice = $entry;
    $wrongOffice['officeCode'] = office_code_for_department('Office of the City Mayor');
    $unmatched = import_validate('budget', $header . $row, [], [], false, false, [$wrongOffice]);
    check_same(1, $unmatched['summary']['skip'], 'a title match in a different office is skipped');
    check_same(0, $unmatched['summary']['error'], 'a non-match is reported as a skip rather than blocking the file');
    check(str_contains($unmatched['rows'][0]['warnings'][1], 'no POSTED AIP'), 'the preview explains why the row was skipped');

    $ambiguous = import_validate('budget', $header . $row, [], [], false, false, [$entry, [...$entry, 'id' => 'aip-engineer-2']]);
    check_same(1, $ambiguous['summary']['skip'], 'multiple exact matches in the same office are skipped');

    $unlinked = import_validate('budget', $header . $row, [], [], false, false, [[...$entry, 'hasLinkedBudget' => false]]);
    check_same(1, $unlinked['summary']['skip'], 'a matched AIP without a linked budget entry is skipped');

    $overBudget = import_validate('budget', str_replace(',500,Engineer', ',1500,Engineer', $header . $row), [], [], false, false, [$entry]);
    check_same(1, $overBudget['summary']['error'], 'appropriation cannot exceed the AIP category amount');
};

$tests['CPDO imported index source metadata is validated and idempotent by source row'] = function (): void {
    $entry = ['psAmount' => 0, 'mooeAmount' => 0, 'feAmount' => 0, 'coAmount' => 1000];
    $index = [
        'accountCode' => '5-04-04-010',
        'expense' => 'Bridge rehabilitation',
        'category' => 'coAmount',
        'appropriation' => 500,
        'adjustments' => [],
        'obligations' => [],
        'source' => 'executive-budget:' . hash('sha256', 'Engineer|13'),
    ];
    check(valid_cpdo_register(['indexes' => [$index]], $entry), 'an imported index with its source marker is valid');
    $index['source'] = str_repeat('x', 161);
    check(!valid_cpdo_register(['indexes' => [$index]], $entry), 'oversized source markers are refused');
};

$tests['import preview accepts a clean AIP file without writing'] = function (): void {
    $csv = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n"
        . "1000-001-1-1-01,Health station,City Health Officer,2026-01-01,2026-12-31,One station,General Fund,100,200,0,300,100,0\n";
    $preview = import_validate('aip', $csv);
    check_same(1, $preview['summary']['rows'], 'one data row is read');
    check_same(1, $preview['summary']['ok'], 'the row is clean');
    check_same(0, $preview['summary']['error'], 'no errors');
    check_same(2, $preview['rows'][0]['line'], 'the first data row is reported as line 2');
    check_same(600.0, $preview['totals']['total'], 'amounts are totalled');
    check_same(hash('sha256', $csv . "\0duplicateMode:skip"), $preview['hash'], 'the preview hash covers the file and the duplicate policy');
    check_same('skip', $preview['duplicateMode'], 'the default duplicate policy is skip');
    check_same($csv, $preview['normalizedCsv'], 'the preview returns the exact CSV that its hash covers');
};

$tests['import preview rejects an unrecognized implementing office'] = function (): void {
    $csv = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n"
        . "1000-001-1-1-01,Health station,Office of City Health,2026-01-01,2026-12-31,One station,General Fund,100,200,0,300,100,0\n";
    $preview = import_validate('aip', $csv);
    check_same(1, $preview['summary']['error'], 'the row cannot be committed with an unrecognized office');
    check(str_contains($preview['rows'][0]['errors'][0], 'official office list'), 'the row explains how to fix its office');
};

$tests['the planning office can retain an unrecognized office for later assignment'] = function (): void {
    $header = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n";
    $row = "1000-001-1-1-01,Community safety,PNP-Laoag City,2026-01-01,2026-12-31,One activity,General Fund,100,200,0,300,0,0\n";
    $newEntry = import_validate('aip', $header . $row, [], [], true);
    check_same(0, $newEntry['summary']['error'], 'the planning administrator may import an office not in the canonical list');
    check_same(1, $newEntry['summary']['warn'], 'the unresolved office is surfaced as a warning');
    check(str_contains($newEntry['rows'][0]['warnings'][0], 'without an office assignment'), 'the warning explains the office must be assigned');

    $existingEntry = import_validate('aip', $header . $row, ['1000-001-1-1-01'], [], true);
    check_same(0, $existingEntry['summary']['error'], 'an existing code is not an error');
    check_same(1, $existingEntry['summary']['duplicate'], 'an existing code is a duplicate instead');
};

$tests['an authorized import can explicitly mark new AIPs as previously approved'] = function (): void {
    $header = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n";
    $row = "1000-001-1-1-01,Health station,City Health Officer,2026-01-01,2026-12-31,One station,General Fund,100,200,0,300,100,0\n";
    $preview = import_validate('aip', $header . $row, [], [], false, true);
    check_same(0, $preview['summary']['error'], 'an approved import can omit the quarterly plan');
    check(str_contains(implode(' ', $preview['rows'][0]['warnings']), 'already approved and posted'), 'the preview explains the selected approval status');
    check_validation_error(fn() => import_validate('budget', "AIP Ref Code,Description,Funding Source,PS,MOOE,FE,CO\n1000-001-1-1-01,Equipment,General Fund,1,2,3,4\n", [], [], false, true), 'Only AIP entries', 'the approval choice cannot apply to budget imports');

    $api = (string)file_get_contents(__DIR__ . '/../api.php');
    check(str_contains($api, "aip_require(\$user, 'aip.review', 'Only an authorized AIP reviewer can import entries as already approved.')"), 'the API limits the choice to AIP reviewers');
    $store = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    check(str_contains($store, "record_review_event(\$db, \$id, \$targetYear, 'APPROVE'"), 'the imported approval is added to review history');
};

$tests['a blank AIP reference is numbered at commit, not reserved by a preview'] = function (): void {
    $csv = "Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n"
        . ",,,,,,0,0,0,0,0,0\n";
    $first = import_validate('aip', $csv);
    $second = import_validate('aip', $csv);
    check_same(0, $first['summary']['error'], 'blank AIP fields do not block import');
    check_same(1, $first['summary']['warn'], 'the missing code is disclosed as a warning');
    check($first['rows'][0]['generatedRefCode'], 'the row is marked as one whose code is assigned on commit');
    check(str_contains(implode(' ', $first['rows'][0]['warnings']), 'next number for the implementing office'), 'the warning says the number comes from the office sequence');
};

$tests['import preview rejects a missing required column'] = function (): void {
    $csv = "AIP Ref Code,Programs Projects and Activities\n1000-001-1-1-01,Health station\n";
    check_validation_error(fn() => import_validate('aip', $csv), 'missing required columns', 'a short header is refused');
};

$tests['a duplicate reference code is a skip, never an error'] = function (): void {
    $header = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n";
    $row = "1000-001-1-1-01,Health station,City Health Officer,2026-01-01,2026-12-31,One station,General Fund,100,200,0,300,100,0\n";
    $preview = import_validate('aip', $header . $row . $row);
    check_same(0, $preview['summary']['error'], 'the file can still be committed');
    check_same(1, $preview['summary']['duplicate'], 'the duplicate is counted on its own');
    check_same(1, $preview['summary']['skip'], 'the duplicate is counted as skipped');
    check_same('skip', $preview['rows'][1]['action'], 'the repeated row is skipped');
    check_same(1, $preview['summary']['ok'], 'the first occurrence still imports');
    check(str_contains(implode(' ', $preview['rows'][1]['warnings']), 'will be skipped'), 'the row says what will happen to it');
    $corrected = import_validate('aip', $header . $row . str_replace('1000-001-1-1-01', '1000-001-1-1-02', $row));
    check_same(0, $corrected['summary']['duplicate'], 'editing the duplicate code makes the row ready');
};

$tests['a reference code already in the year is a duplicate, and duplicates are skipped'] = function (): void {
    $csv = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n"
        . "1000-001-1-1-01,Health station,City Health Officer,2026-01-01,2026-12-31,One station,General Fund,100,200,0,300,100,0\n";
    $preview = import_validate('aip', $csv, ['1000-001-1-1-01']);
    check_same(0, $preview['summary']['update'], 'an import never overwrites an existing AIP');
    check_same(1, $preview['summary']['duplicate'], 'the existing code is counted as a duplicate');
    check_same('skip', $preview['rows'][0]['action'], 'the row is skipped');
    check_same(0, $preview['summary']['error'], 'a duplicate never blocks the file');
};

$tests['only skip is an accepted duplicate mode, and the mode is part of the preview hash'] = function (): void {
    $csv = "AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation\n"
        . "1000-001-1-1-01,Health station,City Health Officer,2026-01-01,2026-12-31,One station,General Fund,100,200,0,300,100,0\n";
    $preview = import_validate('aip', $csv, [], [], false, false, [], 'skip');
    check_validation_error(fn() => import_validate('aip', $csv, [], [], false, false, [], 'overwrite'), 'not available', 'an unbuilt duplicate mode is refused');
    check($preview['hash'] !== hash('sha256', $csv), 'the mode is covered by the hash');
};

$tests['choosing a duplicate mode is a planning-office capability'] = function (): void {
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'aip.duplicate.override'), 'the planning administrator chooses the duplicate policy');
    foreach (['BUDGET_ADMIN', 'MONITORING', 'ENCODER', 'IT_ADMIN'] as $role) {
        check(!aip_role_allows(office_user($role), 'aip.duplicate.override'), $role . ' cannot choose a duplicate policy');
    }
    $api = (string)file_get_contents(__DIR__ . '/../api.php');
    check(str_contains($api, "aip_require(\$user, 'aip.duplicate.override'"), 'the API gates the choice on the capability');
    check(str_contains($api, '$duplicateMode !== \'skip\''), 'the API refuses a mode that is not built');
    $store = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    check(str_contains($store, "duplicateMode:" ), 'the commit hash covers the chosen mode');
};

$tests['budget preview requires a posted AIP and a real funding source'] = function (): void {
    $header = "AIP Ref Code,Description,Funding Source,PS,MOOE,FE,CO\n";
    $matching = $header . "1000-001-1-1-01,Health station supplies,General Fund,100,200,0,300\n";
    $unknown = $header . "9999-999-9-9-99,Unknown,General Fund,1,2,3,4\n";
    $badFunding = $header . "1000-001-1-1-01,Health station supplies,Slush Fund,1,2,3,4\n";
    $blankOptional = $header . "1000-001-1-1-01,,,1,2,3,4\n";
    check_same(0, import_validate('budget', $matching, [], ['1000-001-1-1-01'])['summary']['error'], 'a posted AIP is accepted');
    check_same(1, import_validate('budget', $unknown, [], ['1000-001-1-1-01'])['summary']['error'], 'an unposted AIP is refused');
    check_same(1, import_validate('budget', $badFunding, [], ['1000-001-1-1-01'])['summary']['error'], 'an unknown funding source is refused');
    check_same(0, import_validate('budget', $blankOptional, [], ['1000-001-1-1-01'])['summary']['error'], 'blank budget description and funding source are accepted when the AIP reference is present');
    check_same(1, import_validate('budget', $header . ",,General Fund,1,2,3,4\n", [], ['1000-001-1-1-01'])['summary']['error'], 'a blank AIP reference cannot link a budget row');
    $sameAipDifferentLines = $header
        . "1000-001-1-1-01,Training,General Fund,0,100,0,0\n"
        . "1000-001-1-1-01,Equipment,General Fund,0,0,0,250\n";
    check_same(0, import_validate('budget', $sameAipDifferentLines, [], ['1000-001-1-1-01'])['summary']['error'], 'multiple budget lines may link to the same posted AIP');
};

// ---------------------------------------------------------------------------------------------
// analytics.php
// ---------------------------------------------------------------------------------------------
function posted_entry(float $appropriation, array $performance, array $physical = [], float $ccAdaptation = 0.0): array
{
    // `$performance` is often given as a short list (e.g. one quarter). Read it defensively so a
    // test that only cares about Q1 does not raise "Undefined array key" for the other three.
    $quarters = [];
    foreach (analytics_quarters() as $index => $quarter) {
        $quarters[$quarter] = ['released' => (float)($performance[$index] ?? 0.0), 'obligated' => 0.0, 'disbursed' => 0.0, 'accomplishment' => 0.0, 'remarks' => '', 'proofOfPayment' => false];
    }
    $entry = entry_with_status('POSTED', [
        'psAmount' => $appropriation,
        'mooeAmount' => 0.0,
        'feAmount' => 0.0,
        'coAmount' => 0.0,
        'ccAdaptation' => $ccAdaptation,
        'budgetPerformance' => $quarters,
    ]);
    if ($physical !== []) {
        $physicalBlocks = [];
        foreach (analytics_quarters() as $index => $quarter) {
            $physicalBlocks[$quarter] = ['target' => (float)($physical[$index][0] ?? 0.0), 'actual' => (float)($physical[$index][1] ?? 0.0)];
        }
        $entry['physicalPerformance'] = $physicalBlocks + ['varianceAsOf' => '2026-06-30', 'remarks' => ''];
    }
    return $entry;
}

function set_obligated(array &$entry, float $amount): void
{
    $entry['budgetPerformance']['Q1']['obligated'] = $amount;
}

function analytics_kinds_of(array $report): array
{
    return $report['rows'][0]['kinds'] ?? [];
}

$tests['analytics ignores anything that is not posted'] = function (): void {
    $report = analytics_report([entry_with_status('DRAFT'), entry_with_status('PENDING')]);
    check_same(0, $report['kpis']['projects'], 'draft and pending rows are excluded');
    check_same([], $report['rows'], 'nothing is flagged');
};

$tests['analytics flags over-obligation'] = function (): void {
    $entry = posted_entry(1000.0, [1000.0, 0.0, 0.0, 0.0]);
    set_obligated($entry, 1500.0);
    $report = analytics_report([$entry]);
    check(in_array('over_obligation', analytics_kinds_of($report), true), 'spending beyond the appropriation is flagged');
    check_same('danger', $report['rows'][0]['severity'], 'over-obligation is the danger severity');
};

$tests['analytics flags idle allotment'] = function (): void {
    $entry = posted_entry(1000.0, [500.0, 0.0, 0.0, 0.0]);
    $report = analytics_report([$entry]);
    check(in_array('idle_funds', analytics_kinds_of($report), true), 'released but unobligated funds are flagged');
};

$tests['analytics flags spending without physical progress'] = function (): void {
    $entry = posted_entry(1000.0, [1000.0, 0.0, 0.0, 0.0], [[0, 0], [10, 0], [0, 0], [0, 0]]);
    set_obligated($entry, 500.0);
    $report = analytics_report([$entry]);
    check(in_array('spending_without_progress', analytics_kinds_of($report), true), 'money spent with no output is flagged');
};

$tests['analytics flags a financial and physical gap'] = function (): void {
    // fully obligated against a small target (100% financial, 10% physical): a 90-point gap.
    $entry = posted_entry(1000.0, [1000.0, 0.0, 0.0, 0.0], [[10, 1], [0, 0], [0, 0], [0, 0]]);
    set_obligated($entry, 1000.0);
    $report = analytics_report([$entry]);
    check(in_array('unspent_progress', analytics_kinds_of($report), true), 'a wide utilization/progress gap is flagged');
    check_same(100.0, $report['rows'][0]['utilization'], 'financial utilization is computed');
    check_same(10.0, $report['rows'][0]['progress'], 'physical progress is computed');
};

$tests['analytics reports an empty rate as null, not zero'] = function (): void {
    $entry = posted_entry(1000.0, [0.0, 0.0, 0.0, 0.0]);
    $report = analytics_report([$entry]);
    check_same(null, $report['kpis']['utilization'], 'no released funds means no utilization rate');
    check_same(null, $report['kpis']['progress'], 'no target means no progress rate');
};

$tests['an office report counts only that office, KPIs included'] = function (): void {
    $mine = entry_with_office(posted_entry(1000.0, [1000.0, 0.0, 0.0, 0.0]), 'CPDO');
    $theirs = entry_with_office(posted_entry(400.0, [400.0, 0.0, 0.0, 0.0]), 'OCBO');
    $city = analytics_report([$mine, $theirs]);
    check_same(2, $city['kpis']['projects'], 'the city-wide report counts both offices');
    check_same(1400.0, $city['kpis']['appropriation'], 'and both appropriations');
    $scoped = analytics_report([$mine, $theirs], 'CPDO');
    check_same(1, $scoped['kpis']['projects'], 'the office report counts one office only');
    check_same(1000.0, $scoped['kpis']['appropriation'], 'and only its appropriation, so the headline figures cannot leak the rest');
    check_same('CPDO', $scoped['rows'][0]['officeCode'], 'the row carries the derived office code');
    check_same(1, $scoped['kpis']['flagged'], 'the flagged count is scoped too');
};

$tests['an office report excludes a row whose office cannot be resolved'] = function (): void {
    $legacy = entry_with_office(posted_entry(100.0, [100.0]), null);
    $known = entry_with_office(posted_entry(100.0, [100.0]), 'CPDO');
    $scoped = analytics_report([$legacy, $known], 'CPDO');
    check_same(1, $scoped['kpis']['projects'], 'a row that belongs to no department appears in no department report');
    check_same(2, analytics_report([$legacy, $known])['kpis']['projects'], 'while it still counts city-wide');
};

$tests['a report for nobody is still a well-formed report'] = function (): void {
    $report = analytics_report([], 'CPDO');
    check_same(0, $report['kpis']['projects'], 'it counts nothing');
    check_same([], $report['rows'], 'and flags nothing');
    check(isset($report['kinds']['over_obligation'], $report['thresholds']['idle_allotment']), 'but keeps the shape every reader renders from');
};

// ---------------------------------------------------------------------------------------------
// password policy
// ---------------------------------------------------------------------------------------------
$tests['password policy enforces length and character classes'] = function (): void {
    check_validation_error(fn() => validate_password_policy('Short1!', 'juan'), 'at least 12', 'a short password is refused');
    check_validation_error(fn() => validate_password_policy('alllowercase1!', 'juan'), 'upper case', 'a missing upper-case letter is refused');
    check_validation_error(fn() => validate_password_policy('ALLUPPERCASE1!', 'juan'), 'lower case', 'a missing lower-case letter is refused');
    check_validation_error(fn() => validate_password_policy('NoNumberHere!!', 'juan'), 'number', 'a missing number is refused');
    check_validation_error(fn() => validate_password_policy('NoSymbolHere11', 'juan'), 'symbol', 'a missing symbol is refused');
    validate_password_policy('StrongPass1!x', 'juan');
    check(true, 'a compliant password is accepted');
};

$tests['password policy refuses the username itself'] = function (): void {
    check_validation_error(fn() => validate_password_policy('Juan_DelaCruz1!', 'juan_delacruz1!'), 'same as the username', 'a username-shaped password is refused');
};

// ---------------------------------------------------------------------------------------------
// permissions.php -- the capability matrix
// ---------------------------------------------------------------------------------------------
$tests['the capability matrix only names roles that exist'] = function (): void {
    $known = aip_user_roles();
    foreach (aip_capability_matrix() as $capability => $roles) {
        check($roles !== [], $capability . ' is granted to at least one role');
        foreach ($roles as $role) {
            check(in_array($role, $known, true), $capability . ' names the declared role ' . $role);
        }
    }
};

$tests['every writable entry field is owned by a capability that exists'] = function (): void {
    $matrix = aip_capability_matrix();
    $rules = entry_field_capabilities();
    foreach ($rules as $field => $capability) {
        check(isset($matrix[$capability]), $field . ' is governed by the declared capability ' . $capability);
    }
    foreach (entry_content_fields() as $field) {
        check(isset($rules[$field]), $field . ' is AIP content and therefore has a rule');
    }
};

$tests['the browser receives the whole capability map'] = function (): void {
    $client = aip_client_capabilities(office_user('IT_ADMIN', 'CPDO'));
    check_same(array_keys(aip_capability_matrix()), array_keys($client), 'the map shipped with the session is the server matrix');
    check_same(true, $client['manage.users'], 'IT sees the account controls');
    check_same(false, aip_client_capabilities(office_user('MONITORING'))['manage.users'], 'monitoring cannot manage accounts');
};

$tests['IT administration holds accounts and the audit trail and nothing else'] = function (): void {
    $it = office_user('IT_ADMIN');
    $held = [];
    foreach (array_keys(aip_capability_matrix()) as $capability) {
        if (aip_role_allows($it, $capability)) {
            $held[] = $capability;
        }
    }
    sort($held);
    check_same(['manage.users', 'view.audit', 'view.users'], $held, 'the administrator holds exactly accounts and the audit trail');
    // Every row a program role holds, named here so removing one from IT cannot be undone silently.
    foreach (['view.ledger', 'view.budget', 'view.ppa.budget', 'view.obligations', 'view.analytics', 'view.analytics.all', 'view.approvals', 'view.reports', 'aip.create', 'aip.edit', 'aip.submit', 'aip.review', 'aip.delete', 'aip.delete.entry', 'aip.remarks', 'aip.plan', 'aip.performance', 'review.comment', 'fiscal.select', 'fiscal.manage', 'budget.write', 'budget.delete.bulk', 'obligation.write', 'obligation.request.create', 'obligation.request.decide', 'obligation.request.delete', 'approval.submit', 'approval.decide', 'import.aip', 'import.budget', 'import.monitoring'] as $capability) {
        check(!aip_role_allows($it, $capability), 'IT does not hold ' . $capability);
    }
    check(aip_role_allows($it, 'view.audit'), 'IT reads the audit trail');
    check(aip_role_allows($it, 'manage.users'), 'IT administers accounts');
    // The powers IT used to carry alone now belong to the offices that own the work.
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'aip.delete'), 'CPDC clears a year’s AIP program');
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'fiscal.manage'), 'CPDC opens, closes and carries a fiscal year');
    check(aip_role_allows(office_user('BUDGET_ADMIN'), 'budget.delete.bulk'), 'the budget office clears budget entries');
    check(!aip_role_allows(office_user('CPDC_ADMIN'), 'budget.delete.bulk'), 'clearing budget entries is not the planning office’s act');
    check(!aip_role_allows($it, 'aip.duplicate.override'), 'IT does not choose how duplicates are handled');
    check(!aip_role_allows($it, 'reset.system'), 'the system reset is not a web capability at all');
};

$tests['the role matrix grants AIP authoring to encoders and CPDC, not IT'] = function (): void {
    foreach (['BUDGET_ADMIN', 'MONITORING'] as $role) {
        check(!aip_role_allows(office_user($role, 'CPDO'), 'aip.create'), $role . ' cannot create an AIP');
        check(!aip_role_allows(office_user($role, 'CPDO'), 'aip.edit'), $role . ' cannot edit an AIP');
    }
    check(aip_role_allows(office_user('ENCODER', 'CPDO'), 'aip.edit'), 'an encoder may curate its assigned office');
    check(aip_role_allows(office_user('ENCODER', 'OCE'), 'aip.edit'), 'the same encoder role may be assigned to another office');
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'aip.edit'), 'CPDC has city-wide planning access');
    foreach (['aip.create', 'aip.edit', 'aip.submit'] as $capability) {
        check(!aip_role_allows(office_user('IT_ADMIN'), $capability), 'IT does not author AIP entries (' . $capability . ')');
    }
};

$tests['review and oversight permissions follow the HTML role matrix'] = function (): void {
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'aip.review'), 'CPDC reviews AIP submissions');
    check(!aip_role_allows(office_user('IT_ADMIN'), 'aip.review'), 'IT does not decide AIP submissions');
    check(!aip_role_allows(office_user('BUDGET_ADMIN'), 'aip.review'), 'Budget Admin does not approve AIP submissions');
    check(!aip_role_allows(office_user('BUDGET_ADMIN'), 'review.comment'), 'Budget Admin does not act in the AIP review thread');
    foreach (['CPDC_ADMIN', 'BUDGET_ADMIN'] as $role) {
        check(aip_role_allows(office_user($role), 'obligation.request.decide'), $role . ' reviews ObR requests');
    }
    foreach (['MONITORING', 'ENCODER'] as $role) {
        check(!aip_role_allows(office_user($role), 'obligation.request.decide'), $role . ' cannot approve ObR requests');
    }
    check(aip_role_allows(office_user('MONITORING'), 'view.audit'), 'Monitoring has audit oversight');
    check(aip_role_allows(office_user('IT_ADMIN'), 'view.audit'), 'IT has audit oversight');
};

$tests['monitoring is read-only except for accomplishment updates'] = function (): void {
    $monitor = office_user('MONITORING');
    foreach (['view.ledger', 'view.analytics', 'view.analytics.all', 'view.obligations', 'view.reports', 'aip.performance'] as $capability) {
        check(aip_role_allows($monitor, $capability), 'monitoring holds ' . $capability);
    }
    foreach (['view.budget', 'view.users', 'aip.create', 'aip.edit', 'aip.submit', 'aip.review', 'aip.delete', 'aip.delete.entry', 'budget.write', 'budget.delete.bulk', 'obligation.write', 'approval.submit', 'approval.decide', 'manage.users', 'reset.system'] as $capability) {
        check(!aip_role_allows($monitor, $capability), 'monitoring does not hold ' . $capability);
    }
    check(aip_role_allows($monitor, 'view.audit'), 'monitoring can review the audit trail');
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'view.ppa.budget'), 'CPDC can access the PPA monitoring dashboard data');
    check(!aip_role_allows(office_user('CPDC_ADMIN'), 'aip.performance'), 'dashboard access does not grant CPDC monitoring write access');
};

$tests['analytics is city-wide for oversight and office-scoped for encoders'] = function (): void {
    foreach (['CPDC_ADMIN', 'BUDGET_ADMIN', 'MONITORING'] as $role) {
        check_same(null, aip_analytics_office_scope(office_user($role, 'CPDO')), $role . ' reads the whole city');
    }
    check_same('CPDO', aip_analytics_office_scope(office_user('ENCODER', 'CPDO')), 'the encoder is confined to its department');
    check_same('', aip_analytics_office_scope(office_user('ENCODER')), 'an unassigned encoder is confined to nothing');
};

$tests['assigned office data scope applies only to encoders and fails closed when unassigned'] = function (): void {
    check_same('CPDO', aip_assigned_office_scope(office_user('ENCODER', 'CPDO')), 'an encoder reads only its assigned office');
    check_same('', aip_assigned_office_scope(office_user('ENCODER')), 'an unassigned encoder receives an empty data scope');
    foreach (['CPDC_ADMIN', 'BUDGET_ADMIN', 'MONITORING', 'IT_ADMIN'] as $role) {
        check_same(null, aip_assigned_office_scope(office_user($role, 'CPDO')), $role . ' retains its role-based city-wide data access');
    }
};

$tests['the encoder reads its office exceptions and cannot widen that'] = function (): void {
    $encoder = office_user('ENCODER', 'CPDO');
    check(aip_role_allows($encoder, 'view.analytics'), 'the encoder may read analytics');
    check(!aip_role_allows($encoder, 'view.analytics.all'), 'the encoder has no city-wide scope');
    check(!aip_role_allows(office_user('IT_ADMIN'), 'view.analytics.all'), 'IT does not read the program analytics');
};

$tests['monitoring writes performance and nothing else'] = function (): void {
    $monitor = office_user('MONITORING');
    check(aip_role_allows($monitor, 'import.monitoring'), 'monitoring can import PPA monitoring data');
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'import.monitoring'), 'CPDC Admin can import PPA monitoring data');
    check(!aip_role_allows(office_user('IT_ADMIN'), 'import.monitoring'), 'IT does not import PPA monitoring data');
    check(!aip_role_allows(office_user('BUDGET_ADMIN'), 'import.monitoring'), 'Budget Admin cannot import PPA monitoring data');
    check(aip_role_allows($monitor, 'aip.performance'), 'monitoring records performance');
    check(aip_role_allows($monitor, 'view.obligations'), 'monitoring follows obligations');
    check(aip_role_allows($monitor, 'view.ppa.budget'), 'monitoring reads linked PPA budget totals');
    check(!aip_role_allows($monitor, 'view.budget'), 'monitoring does not read individual budget entries');
    check(!aip_role_allows(office_user('CPDC_ADMIN'), 'aip.performance'), 'CPDC does not record monitoring performance');
    check(!aip_role_allows(office_user('BUDGET_ADMIN'), 'aip.performance'), 'Budget Admin does not record monitoring performance');
    foreach (['aip.create', 'aip.edit', 'aip.submit', 'aip.review', 'aip.delete', 'aip.delete.entry', 'aip.remarks', 'aip.plan', 'budget.write', 'budget.delete.bulk', 'obligation.write', 'approval.submit', 'approval.decide', 'import.aip', 'import.budget', 'manage.users', 'reset.system'] as $capability) {
        check(!aip_role_allows($monitor, $capability), 'monitoring does not hold ' . $capability);
    }
};

$tests['individual and bulk deletion follow separate permissions'] = function (): void {
    foreach (aip_user_roles() as $role) {
        check(
            aip_role_allows(office_user($role), 'manage.users') === ($role === 'IT_ADMIN'),
            $role . ' account management remains IT-only'
        );
        check(
            aip_role_allows(office_user($role), 'aip.delete') === ($role === 'CPDC_ADMIN'),
            $role . ' bulk AIP deletion follows the planning office'
        );
        check(
            aip_role_allows(office_user($role), 'budget.delete.bulk') === ($role === 'BUDGET_ADMIN'),
            $role . ' bulk budget deletion follows the budget office'
        );
    }
    check(aip_role_allows(office_user('IT_ADMIN'), 'manage.users'), 'IT manages accounts');
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'aip.delete.entry'), 'CPDC may delete individual AIP entries');
    check(!aip_role_allows(office_user('IT_ADMIN'), 'aip.delete.entry'), 'IT does not delete individual AIP entries');
    check(!aip_role_allows(office_user('BUDGET_ADMIN'), 'aip.delete.entry'), 'Budget Admin cannot delete AIP entries');
    check(aip_role_allows(office_user('CPDC_ADMIN'), 'budget.write'), 'CPDC retains individual budget-entry delete access');
    check(aip_role_allows(office_user('BUDGET_ADMIN'), 'budget.write'), 'Budget Admin retains individual budget-entry delete access');
    $api = (string)file_get_contents(__DIR__ . '/../api.php');
    check(str_contains($api, "aip_require(\$user, 'aip.delete.entry'"), 'the individual AIP delete route uses its dedicated capability');
    $store = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    check(str_contains($store, "aip_require(\$user, 'aip.delete.entry'"), 'the store independently enforces individual AIP delete access');
};

$tests['encoders submit obligation work for independent approval'] = function (): void {
    check(aip_role_allows(office_user('BUDGET_ADMIN'), 'approval.decide'), 'the budget administrator decides queued work');
    check(aip_role_allows(office_user('ENCODER', 'OCHO'), 'approval.submit'), 'an encoder raises requests');
    check(aip_role_allows(office_user('ENCODER', 'OCE'), 'approval.submit'), 'the encoder role works for another assigned office');
    check(!aip_role_allows(office_user('ENCODER', 'OCHO'), 'approval.decide'), 'an encoder cannot approve its own request');
    check(aip_role_allows(office_user('ENCODER', 'OCHO'), 'obligation.write'), 'encoders can submit obligation requests');
};

$tests['standalone ObR requests follow the role permission matrix'] = function (): void {
    foreach (['ENCODER', 'CPDC_ADMIN', 'BUDGET_ADMIN'] as $role) {
        check(aip_role_allows(office_user($role), 'obligation.request.create'), $role . ' can create an ObR request');
    }
    foreach (['ENCODER'] as $role) {
        check(aip_role_allows(office_user($role), 'obligation.request.delete'), $role . ' has pending-request withdrawal capability');
    }
    foreach (['MONITORING'] as $role) {
        check(!aip_role_allows(office_user($role), 'obligation.request.create'), $role . ' cannot create an ObR request');
    }
    foreach (['CPDC_ADMIN', 'BUDGET_ADMIN', 'MONITORING'] as $role) {
        check(!aip_role_allows(office_user($role), 'obligation.request.delete'), $role . ' cannot withdraw requests');
    }
    foreach (['CPDC_ADMIN', 'BUDGET_ADMIN'] as $role) {
        check(aip_role_allows(office_user($role), 'obligation.request.decide'), $role . ' can decide an ObR request');
    }
    foreach (['ENCODER', 'MONITORING'] as $role) {
        check(!aip_role_allows(office_user($role), 'obligation.request.decide'), $role . ' cannot decide an ObR request');
    }
};

$tests['ObR register posting targets an exact appropriation index'] = function (): void {
    $register = ['indexes' => [
        ['accountCode' => '5-02-13-040', 'expense' => 'Training', 'category' => 'mooeAmount', 'appropriation' => 1000, 'adjustments' => [['direction' => 'LESS', 'amount' => 100]], 'obligations' => [['amount' => 200]]],
        ['accountCode' => '5-02-13-041', 'expense' => 'Supplies', 'category' => 'mooeAmount', 'appropriation' => 500, 'adjustments' => [], 'obligations' => []],
    ]];
    check_same(0, obligation_request_register_index($register, '5-02-13-040', 'Training', 'mooeAmount'), 'request resolves the exact account index');
    check_same(['adjusted' => 900.0, 'obligated' => 200.0, 'remaining' => 700.0], obligation_request_index_balance($register['indexes'][0]), 'index balance accounts for adjustments and existing obligations');
    try {
        obligation_request_register_index($register, '5-02-13-999', 'Unknown', 'mooeAmount');
        check(false, 'unknown register account is refused');
    } catch (ValidationException) {
        check(true, 'unknown register account is refused');
    }
};

$tests['account-code quarterly plans fit the adjusted appropriation'] = function (): void {
    $register = ['indexes' => [[
        'accountCode' => '5-02-13-040',
        'expense' => 'Training',
        'category' => 'mooeAmount',
        'appropriation' => 1000,
        'adjustments' => [['date' => '2026-01-01', 'direction' => 'LESS', 'description' => 'Transfer', 'amount' => 100]],
        'obligations' => [],
        'quarterlyPlan' => ['Q1' => 300, 'Q2' => 250, 'Q3' => 200, 'Q4' => 150],
    ]]];
    $entry = ['mooeAmount' => 1000];
    check(valid_cpdo_register($register, $entry), 'a quarterly account plan within adjusted appropriation is valid');
    $register['indexes'][0]['quarterlyPlan']['Q4'] = 151;
    check(!valid_cpdo_register($register, $entry), 'a quarterly account plan above adjusted appropriation is rejected');
    $register['indexes'][0]['quarterlyPlan'] = ['Q1' => 300, 'Q2' => -1, 'Q3' => 200, 'Q4' => 150];
    check(!valid_cpdo_register($register, $entry), 'negative quarterly account plans are rejected');
};

$tests['authoring is scoped to the encoder office'] = function (): void {
    $encoder = office_user('ENCODER', 'CPDO');
    check(aip_can($encoder, 'aip.edit', ['officeCode' => 'CPDO']), 'an encoder edits its assigned office');
    check(!aip_can($encoder, 'aip.edit', ['officeCode' => 'OCHO']), 'an encoder is refused another office');
    check(!aip_can($encoder, 'aip.create', ['officeCode' => null]), 'nothing can be created without an office');
    check(!aip_can(office_user('ENCODER'), 'aip.create', ['officeCode' => 'CPDO']), 'an unassigned encoder cannot create');
    check(aip_can($encoder, 'view.ledger', ['officeCode' => 'OCHO']), 'the shared register is readable across offices');
    check(!aip_can(office_user('MONITORING'), 'aip.edit', ['officeCode' => 'CPDO']), 'row context cannot grant a missing capability');
};

$tests['CPDC has city-wide authoring and repairs legacy rows, and IT has none'] = function (): void {
    $admin = office_user('CPDC_ADMIN', 'CPDO');
    check(aip_can($admin, 'aip.edit', ['officeCode' => 'CPDO']), 'CPDC edits AIP entries');
    check(aip_can($admin, 'aip.edit', ['officeCode' => 'OCHO']), 'CPDC can act city-wide');
    check(aip_can($admin, 'aip.edit', ['officeCode' => null, 'legacy' => true]), 'CPDC repairs a row with no resolvable office');
    check(!aip_can(office_user('IT_ADMIN'), 'aip.edit', ['officeCode' => null, 'legacy' => true]), 'IT cannot repair a legacy row');
    check(!aip_can(office_user('ENCODER', 'CPDO'), 'aip.edit', ['officeCode' => 'OCHO', 'legacy' => true]), 'legacy repair is restricted to the planning office');
};

// ---------------------------------------------------------------------------------------------
// offices.php -- resolving a department title to a canonical code
// ---------------------------------------------------------------------------------------------
$tests['the canonical office list is complete and unique'] = function (): void {
    // 32, not the 29 the workbook prints: CPD, OCPDC and OCPDO are three distinct departments in
    // the owner's structure, so they are listed as their own offices rather than folded into CPDO.
    check_same(32, count(aip_offices()), 'the list holds every office, including the three planning offices');
    check_same(32, count(array_unique(aip_office_codes())), 'office codes are unique');
    check(aip_office_exists(aip_budget_office_code()), 'the budget office code is part of the list');
    foreach (aip_offices() as $office) {
        check($office['code'] !== '' && $office['name'] !== '', 'every office has a code and a title');
        check_same($office['name'], aip_office_name($office['code']), 'a code resolves back to its title');
    }
};

$tests['a department title resolves to its office, or to nothing at all'] = function (): void {
    check_same('OCHO', office_code_for_department('Office of the City Health Officer'), 'the full title resolves');
    check_same('OCHO', office_code_for_department('City Health Officer'), 'the abbreviated title resolves');
    check_same('OCHO', office_code_for_department('Office of the City Health Officer (Main)'), 'an annotated title resolves');
    check_same('OCBO', office_code_for_department('ocbo'), 'a code resolves regardless of case');
    check_same('CMO', office_code_for_department('OCM-CSU'), 'a workbook mayor-office abbreviation resolves');
    check_same('PDAO', office_code_for_department('OCPDAO'), 'a workbook PDAO abbreviation resolves');
    check_same('OCICTO', office_code_for_department('OCICTO, DPS'), 'a collaboration row uses its first recognized office');
    check_same('CMO', office_code_for_department('DILG / OCM'), 'a collaboration row skips a partner not in the office list');
    check_same('OCE', office_code_for_department('OCE / OCSWDO'), 'a collaboration row keeps the listed lead office');
    check_same('OCAg', office_code_for_department('OCAg/OCE'), 'normalized workbook office codes resolve in collaboration rows');
    // The matcher is deliberately literal: a spelling the list does not use is refused rather
    // than guessed, because the code it resolves to is what scopes an encoder's authority.
    check_same(null, office_code_for_department('Office of the City Agriculture'), 'a differently spelled title is not guessed at');
    check_same(null, office_code_for_department('Some Office We Invented'), 'an invented office resolves to nothing');
    check_same(null, office_code_for_department('Office of the City'), 'an ambiguous fragment resolves to nothing');
    check_same(null, office_code_for_department('   '), 'a blank office resolves to nothing');
};

$tests['CPD, OCPDC and OCPDO are separate offices, never spellings of CPDO'] = function (): void {
    // `cpd` and `ocpdc` used to be aliases for CPDO, so a row typed as one planning office was
    // coded as another and handed to that office's encoder. Each code and title must now resolve
    // to its own office, and the CPDO title must still reach CPDO.
    foreach (['CPD', 'OCPDC', 'OCPDO', 'CPDO'] as $code) {
        check_same($code, office_code_for_department($code), $code . ' resolves to itself when typed as a code');
        check_same($code, office_code_for_department(strtolower($code)), $code . ' resolves to itself in lower case');
        check_same($code, office_code_for_department(aip_office_name($code)), $code . ' resolves to itself from its own title');
    }
    check_same('CPDO', office_code_for_department('Office of the City Planning and Development Coordinator'), 'the CPDO title still resolves to CPDO');
};

$tests['an alias maps one spelling to one canonical office'] = function (): void {
    $codes = aip_office_codes();
    $codeByNormalised = array_combine(array_map('aip_normalize_office', $codes), $codes);
    $aliases = aip_office_aliases();
    check(count($aliases) > 0, 'the workbook abbreviations are declared');
    foreach ($aliases as $alias => $code) {
        check_same($alias, aip_normalize_office($alias), 'the alias ' . $alias . ' is stored in normalised form');
        check(in_array($code, $codes, true), 'the alias ' . $alias . ' points at a canonical office');
        // An alias may repeat a canonical code spelling ('oacct' for OAcct) only when it points
        // at that same office; it must never redirect one office's spelling to another office.
        check(($codeByNormalised[$alias] ?? $code) === $code, 'the alias ' . $alias . ' does not shadow another office\'s code');
        // A second alias may repeat the target office's own spelling, but must not redirect it.
        $chained = $aliases[aip_normalize_office($code)] ?? null;
        check($chained === null || $chained === $code, 'the alias ' . $alias . ' does not chain to another office');
    }
};

$tests['no office resolves to another office'] = function (): void {
    $offices = aip_offices();
    $byCode = [];
    $byTitle = [];
    foreach ($offices as $office) {
        $byCode[$office['code']] = office_code_for_department($office['code']);
        $byTitle[$office['code']] = office_code_for_department($office['name']);
        check_same($office['code'], $byCode[$office['code']], 'the code ' . $office['code'] . ' resolves to its own office');
        check_same($office['code'], $byTitle[$office['code']], 'the title of ' . $office['code'] . ' resolves to its own office');
    }
    check_same(count($offices), count(array_unique($byCode)), 'no two offices resolve to the same code');
    check_same(count($offices), count(array_unique($byTitle)), 'no two offices resolve to the same title');
};

$tests['an office assignment must be a canonical code'] = function (): void {
    check(aip_valid_office_code('CPDO'), 'a canonical code is a valid assignment');
    check(aip_valid_office_code(''), 'a blank assignment is allowed for an oversight account');
    check(aip_valid_office_code(null), 'no assignment is allowed');
    check(!aip_valid_office_code('Office of the City Health Officer'), 'a title is not a code');
    check(!aip_valid_office_code('NOPE'), 'an unknown code is refused');
};

$tests['encoder office is chosen independently from its role'] = function (): void {
    check_same('CPDO', normalize_role_office('ENCODER', 'CPDO'), 'an encoder can be assigned to CPDO');
    check_same('OCE', normalize_role_office('ENCODER', 'OCE'), 'the same encoder role can be assigned to OCE');
    check_validation_error(fn() => normalize_role_office('ENCODER', null), 'Choose an office', 'an encoder must be assigned to an office');
    check_validation_error(fn() => normalize_role_office('ENCODER', 'NOPE'), 'official list', 'an unknown office is refused');
    check_same(null, normalize_role_office('MONITORING', null), 'city-wide roles may remain unassigned');
    check_same('CPDO', normalize_role_office('IT_ADMIN', 'CPDO'), 'office affiliation is not hard-coded to a role');
};

$tests['the declared roles, their labels and the SQL ENUMs agree'] = function (): void {
    $roles = aip_user_roles();
    foreach ($roles as $role) {
        check(isset(aip_role_labels()[$role]), $role . ' has a display label');
    }
    foreach (aip_role_labels() as $role => $label) {
        check(in_array($role, $roles, true), 'the label ' . $label . ' belongs to a declared role');
    }
    // The original defect: the ENUM omitted a role the code offered, and MySQL (not in strict
    // mode) stored an empty string instead of refusing. Whitespace is ignored so each file's own
    // formatting is allowed, but the names and their order must match exactly.
    $compact = static fn(string $sql): string => strtolower((string)preg_replace('/\s+/', '', $sql));
    $expected = strtolower("enum('" . implode("','", $roles) . "')");
    foreach (['annual_investment_program_ledger.sql', 'setup.php'] as $file) {
        $sql = (string)file_get_contents(__DIR__ . '/../' . $file);
        check(str_contains($compact($sql), $expected), $file . ' declares the same roles in the same order as aip_user_roles()');
    }
    // schema.php writes the ENUM as DDL it builds at run time, so what must hold there is that it
    // derives the list from aip_user_roles() instead of keeping a second hard-copied list.
    $schema = $compact((string)file_get_contents(__DIR__ . '/../schema.php'));
    check(str_contains($schema, 'implode("\',\'",aip_user_roles())'), 'schema.php builds the role ENUM from aip_user_roles()');
    check(str_contains($schema, "updateuserssetrole='encoder'whererolein('encoder_cho','encoder_ceo')"), 'legacy encoder roles migrate to the generic Encoder role');
    check(str_contains($schema, "when'encoder_cho'then'ocho'when'encoder_ceo'then'oce'"), 'legacy encoder office assignments are preserved');
};

$tests['standalone ObR storage exists in fresh-install and migration schemas'] = function (): void {
    $install = (string)file_get_contents(__DIR__ . '/../annual_investment_program_ledger.sql');
    $migration = (string)file_get_contents(__DIR__ . '/../schema.php');
    foreach ([$install, $migration] as $schema) {
        check(str_contains($schema, 'obligation_requests'), 'the schema defines persistent ObR requests');
        foreach (['obr_number', 'aip_entry_identifier', 'office_code', 'expense_line', 'account_code', 'account_expense', 'amount', 'status', 'requested_by', 'reviewed_by'] as $column) {
            check(str_contains($schema, $column), 'ObR storage includes ' . $column);
        }
    }
    $store = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    check(str_contains($store, 'FOR UPDATE') && str_contains($store, "status = 'PENDING'") && str_contains($store, "'obreNumber' => (string)\$request['obr_number']"), 'ObR allocation checks reserve pending amounts and approvals post to the register');
    check(str_contains($store, 'assert_fiscal_year_open($db, $fiscalYear)'), 'ObR creation respects closed fiscal years');
};

// ---------------------------------------------------------------------------------------------
// ledger_store.php -- field-level authority
// ---------------------------------------------------------------------------------------------
$tests['audit change summaries identify edited fields and before/after values'] = function (): void {
    $summary = audit_change_summary(
        ['ppaDescription' => 'Old title', 'psAmount' => 100, 'updatedAt' => 'old timestamp'],
        ['ppaDescription' => 'New title', 'psAmount' => 125, 'updatedAt' => 'new timestamp']
    );
    check(str_contains($summary, 'PPA description: "Old title" -> "New title"'), 'audit summary describes the changed PPA title');
    check(str_contains($summary, 'personnel services amount: 100 -> 125'), 'audit summary describes changed budget values');
    check(!str_contains($summary, 'updatedAt'), 'server timestamps are not mistaken for user edits');
};

$tests['audit change summaries identify nested field changes'] = function (): void {
    $summary = audit_change_summary(
        ['budgetPlan' => ['q1' => ['PS' => 100]]],
        ['budgetPlan' => ['q1' => ['PS' => 120]]]
    );
    check(str_contains($summary, 'quarterly budget plan.q1.PS: 100 -> 120'), 'audit summary reports nested budget-plan changes');
};

$tests['a row that names no canonical office is refused as bad input'] = function (): void {
    $draft = entry_with_status('DRAFT');
    $invented = array_merge($draft, ['officeDepartment' => 'Some Office We Invented']);
    check_validation_error(fn() => assert_entry_change_allowed(office_user('ENCODER', 'CPDO'), $draft, $invented, 'CPDO', null), 'official office list', 'an unresolvable office is a payload error, not a scope denial');
};

$tests['the implementing office of an existing AIP cannot be reassigned'] = function (): void {
    $draft = entry_with_status('DRAFT');
    $moved = array_merge($draft, ['officeDepartment' => 'Office of the City Health Officer']);
    check_validation_error(fn() => assert_entry_change_allowed(office_user('ENCODER', 'CPDO'), $draft, $moved, 'CPDO', 'OCHO'), 'cannot be reassigned', 'a row stays with the office that owns it');
};

$tests['a field with no rule cannot be written'] = function (): void {
    $draft = entry_with_status('DRAFT');
    $stray = array_merge($draft, ['strayField' => 'x']);
    check_forbidden(fn() => assert_entry_change_allowed(office_user('ENCODER', 'CPDO'), $draft, $stray, 'CPDO', 'CPDO'), 'cannot be changed from the ledger editor', 'an unruled field is refused');
};

$tests['an encoder edits its own draft and nothing else'] = function (): void {
    $encoder = office_user('ENCODER', 'CPDO');
    $draft = entry_with_status('DRAFT');
    $revised = array_merge($draft, ['ppaDescription' => 'Revised title']);
    assert_entry_change_allowed($encoder, $draft, $revised, 'CPDO', 'CPDO');
    check(true, 'an encoder may revise its own office\'s draft');
    check_forbidden(fn() => assert_entry_change_allowed($encoder, $draft, $revised, 'OCHO', 'OCHO'), 'cannot change', 'another office\'s row is out of reach');
    $posted = entry_with_status('POSTED');
    check_forbidden(fn() => assert_entry_change_allowed($encoder, $posted, array_merge($posted, ['ppaDescription' => 'Revised']), 'CPDO', 'CPDO'), 'Draft, pending or returned', 'a posted AIP is closed to the encoder');
};

$tests['CPDC administration may remark and edit city-wide AIPs'] = function (): void {
    $cpdcAdmin = office_user('CPDC_ADMIN', 'CPDO');
    $draft = entry_with_status('DRAFT');
    $remarked = array_merge($draft, ['adminRemarks' => 'Please itemise the MOOE.']);
    assert_entry_change_allowed($cpdcAdmin, $draft, $remarked, 'CPDO', 'CPDO');
    assert_entry_change_allowed($cpdcAdmin, $draft, array_merge($draft, ['psAmount' => 500.0]), 'CPDO', 'CPDO');
    check(true, 'CPDC can leave remarks and edit AIP allocations');
};

$tests['monitoring records performance only, and only after posting'] = function (): void {
    $monitor = office_user('MONITORING');
    $posted = entry_with_status('POSTED', ['budgetPerformance' => ['Q1' => ['released' => 1.0]]]);
    $updated = $posted;
    $updated['budgetPerformance']['Q1']['released'] = 2.0;
    assert_entry_change_allowed($monitor, $posted, $updated, 'CPDO', 'CPDO');
    check(true, 'monitoring may record performance on a posted AIP');
    check_forbidden(fn() => assert_entry_change_allowed($monitor, $posted, array_merge($posted, ['ppaDescription' => 'Renamed']), 'CPDO', 'CPDO'), 'cannot change', 'monitoring never edits the AIP fields');
    $draft = entry_with_status('DRAFT');
    $draftPerformance = array_merge($draft, ['budgetPerformance' => ['Q1' => ['released' => 1.0]]]);
    check_forbidden(fn() => assert_entry_change_allowed($monitor, $draft, $draftPerformance, 'CPDO', 'CPDO'), 'posted AIP', 'performance is recorded only on a posted AIP');
    check_forbidden(fn() => assert_entry_change_allowed($monitor, $draft, array_merge($draft, ['ppaDescription' => 'Renamed']), 'CPDO', 'CPDO'), 'cannot change', 'monitoring may not touch the AIP itself');
};

$tests['review transitions follow the review capability'] = function (): void {
    $draft = entry_with_status('DRAFT');
    $submitted = array_merge($draft, ['status' => 'PENDING']);
    assert_entry_change_allowed(office_user('ENCODER', 'CPDO'), $draft, $submitted, 'CPDO', 'CPDO');
    check(true, 'an encoder submits its own draft for review');
    assert_entry_change_allowed(office_user('CPDC_ADMIN', 'CPDO'), $draft, $submitted, 'CPDO', 'CPDO');
    check_forbidden(fn() => assert_entry_change_allowed(office_user('ENCODER', 'CPDO'), $submitted, array_merge($submitted, ['status' => 'POSTED']), 'CPDO', 'CPDO'), 'review step', 'an encoder cannot post its own draft');
    $plan = [
        'Q1' => ['psAmount' => 100.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0],
        'Q2' => ['psAmount' => 0.0, 'mooeAmount' => 200.0, 'feAmount' => 0.0, 'coAmount' => 0.0],
        'Q3' => ['psAmount' => 0.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 300.0],
        'Q4' => ['psAmount' => 0.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0],
    ];
    $approved = array_merge($submitted, ['status' => 'POSTED', 'budgetPlan' => $plan]);
    assert_entry_change_allowed(office_user('CPDC_ADMIN'), $submitted, $approved, 'CPDO', 'CPDO');
    check(true, 'CPDC posts an approved AIP');
    check_forbidden(fn() => assert_entry_change_allowed(office_user('CPDC_ADMIN'), $submitted, array_merge($submitted, ['status' => 'POSTED']), 'CPDO', 'CPDO'), 'budget plan', 'posting without a balanced plan is refused');
    $rejected = array_merge($submitted, ['status' => 'REJECTED']);
    assert_entry_change_allowed(office_user('CPDC_ADMIN'), $submitted, $rejected, 'CPDO', 'CPDO');
    check(true, 'CPDC may reject a submitted AIP');
    check_forbidden(fn() => assert_entry_change_allowed(office_user('BUDGET_ADMIN'), $draft, $submitted, 'CPDO', 'CPDO'), 'review step', 'a budget administrator cannot submit an AIP draft as an encoder');
};

// ---------------------------------------------------------------------------------------------
// approvals.php -- queue metadata
// ---------------------------------------------------------------------------------------------
$tests['every queued request type is labelled for the inbox'] = function (): void {
    $types = approval_request_types();
    check($types !== [], 'the queue knows at least one kind of work');
    foreach ($types as $type => $label) {
        check($label !== '' && $label !== $type, $type . ' has a human label');
    }
    check_same(['create', 'update', 'delete'], approval_actions(), 'the three write actions can be queued');
    check_same('PENDING', approval_pending_status(), 'a new request waits for a decision');
};

$tests['every declared queue type can actually be applied'] = function (): void {
    // Submission validates through approval_replay() and approval applies through it, so this
    // guards the shape of the promise: a type the inbox offers must be one the queue can replay.
    // The earlier prototype's table also reserved 'budget_plan' and 'performance', neither of
    // which any role can queue -- declaring them would have offered the approver a request that
    // fails the moment it is approved.
    $source = (string)file_get_contents(__DIR__ . '/../approvals.php');
    $start = strpos($source, 'function approval_replay(');
    $end = strpos($source, 'function approval_apply(');
    check($start !== false && $end !== false && $end > $start, 'the replay function is defined');
    $replay = substr($source, $start, $end - $start);
    foreach (approval_request_types() as $type => $label) {
        check(str_contains($replay, "'" . $type . "'"), 'the queue can apply the declared type ' . $type);
    }
};

// ---------------------------------------------------------------------------------------------
// fiscal.php -- the fiscal-year vocabulary (pure)
// ---------------------------------------------------------------------------------------------
$tests['the fiscal-year vocabulary is the migration baseline year'] = function (): void {
    check_same(2026, aip_baseline_fiscal_year(), 'the baseline year is FY 2026');
    check_same('FY 2026', aip_fiscal_year_label(2026), 'a year has a human label');
    check(aip_valid_fiscal_year(2026), 'an integer year is valid');
    check(aip_valid_fiscal_year('2025'), 'a four-digit string year is valid');
    check(!aip_valid_fiscal_year('26'), 'a two-digit year is not');
    check(!aip_valid_fiscal_year(1800), 'a year before 1900 is not');
    check(!aip_valid_fiscal_year('nope'), 'a non-numeric year is not');
};

$tests['the schema backfills pre-existing rows into the baseline year'] = function (): void {
    // The migration answers "which year does an existing row belong to?" with the baseline year
    // rather than by guessing, and it does it with the column default, which is what MySQL
    // applies to every row already in the table. Both definitions are checked, because a fresh
    // install (annual_investment_program_ledger.sql) and an upgrade (schema.php) must agree.
    $baseline = aip_baseline_fiscal_year();
    $install = (string)file_get_contents(__DIR__ . '/../annual_investment_program_ledger.sql');
    $migration = (string)file_get_contents(__DIR__ . '/../schema.php');

    preg_match_all('/`fiscal_year` int(?:\\(\\d+\\))? unsigned NOT NULL DEFAULT ' . $baseline . '/i', $install, $baselineColumns);
    check_same(2, count($baselineColumns[0]), 'both tables default to the baseline year in the install schema');
    check_same(2, substr_count($migration, 'ADD COLUMN fiscal_year INT UNSIGNED NOT NULL DEFAULT ' . "' . \$baselineYear"), 'and in the migration, which is what backfills an existing install');

    // The baseline year is seeded, and seeded active, in both.
    check(str_contains($install, "($baseline, '" . aip_fiscal_year_label($baseline) . "', 'OPEN', 1,"), 'the install schema seeds the baseline year as active');
    check(str_contains($migration, '$yearCount === 0 ? 1 : 0'), 'the migration seeds it active only when the table was empty');
    check(str_contains($migration, 'fiscal_years active year reselected'), 'and re-selects an active year if the table somehow has none');
    check(str_contains($migration, 'HAVING COUNT(*) > 1'), 'the migration detects duplicate fiscal-year rows');
    check(str_contains($migration, 'duplicate fiscal year group(s) consolidated'), 'the migration reports when duplicate years are consolidated');
    check(str_contains($migration, 'ADD UNIQUE KEY unique_fiscal_years_year (fiscal_year)'), 'the migration restores a unique fiscal-year key');
    check(str_contains($install, 'PRIMARY KEY (`fiscal_year`)'), 'fresh installs enforce one row per fiscal year');

    // The review thread is part of both schemas, with the columns the API writes.
    $installReview = strpos($install, 'CREATE TABLE `review_events`');
    check($installReview !== false, 'the install schema creates review_events');
    $migrationReview = strpos($migration, 'CREATE TABLE review_events');
    check($migrationReview !== false, 'and so does the migration');
    foreach (['action', 'message', 'prior_status', 'new_status', 'revision', 'actor_name'] as $column) {
        check(str_contains($install, '`' . $column . '`'), 'a review event keeps ' . $column);
    }
};

$tests['the migration creates a table, not only alters one'] = function (): void {
    // A definition InnoDB holds but cannot open (a crash mid-write is one way there) makes the
    // table read as simply absent: the budget module fails to load and an AIP with budget rows
    // cannot be deleted. The repair has to be the command the app already documents --
    // `php migrate.php` -- so the migration must create the table, not only add columns to one
    // that exists. Both definitions are read here, because a fresh install and an upgrade must
    // produce the same table.
    $install = (string)file_get_contents(__DIR__ . '/../annual_investment_program_ledger.sql');
    $migration = (string)file_get_contents(__DIR__ . '/../schema.php');

    $blockOf = static function (string $sql, string $marker): string {
        $start = strpos($sql, $marker);
        if ($start === false) {
            return '';
        }
        $end = strpos($sql, 'ENGINE=InnoDB', $start);
        return $end === false ? substr($sql, $start) : substr($sql, $start, $end - $start);
    };
    $installBlock = $blockOf($install, 'CREATE TABLE `executive_budget_entries`');
    $migrationBlock = $blockOf($migration, 'CREATE TABLE executive_budget_entries');
    check($installBlock !== '' && $migrationBlock !== '', 'both definitions of the budget table were found');

    // Column definitions only: a line indented into the table body whose first identifier is
    // followed by one of the types this schema uses. Keys and constraints do not match.
    $columnsOf = static function (string $block): array {
        preg_match_all('/^[ \t]+`?([a-z_]+)`?[ \t]+(?:VARCHAR|INT(?:\\(\\d+\\))? UNSIGNED|INT|DECIMAL|TIMESTAMP|ENUM|JSON|TEXT|MEDIUMTEXT|TINYINT)/im', $block, $matches);
        $found = array_values(array_unique(array_map('strtolower', $matches[1])));
        sort($found);
        return $found;
    };
    $installColumns = $columnsOf($installBlock);
    $migrationColumns = $columnsOf($migrationBlock);
    check(count($installColumns) >= 16, 'the guard reads the whole budget definition, not part of it');
    check_same($installColumns, $migrationColumns, 'the install schema and the migration create the same budget columns');
    check(str_contains($migrationBlock, 'foreign_key_executive_budget_entries_aip'), 'including the link to the AIP a budget row belongs to');
};

$tests['a year is open or closed, and nothing else'] = function (): void {
    check_same(['OPEN', 'CLOSED'], aip_fiscal_year_statuses(), 'the vocabulary is the two statuses the column holds');
    check(aip_valid_fiscal_year_status('OPEN'), 'open is a status');
    check(aip_valid_fiscal_year_status('closed'), 'and is accepted case-insensitively, as the column is');
    check(!aip_valid_fiscal_year_status('CLOSE'), 'a near miss is not');
    check(!aip_valid_fiscal_year_status(''), 'an empty status is not');
    check(!aip_valid_fiscal_year_status(null), 'a missing status is not');
    check(!aip_valid_fiscal_year_status(1), 'and neither is a truthy number');
};

$tests['every year-scoped write is frozen by a closed year'] = function (): void {
    // The freeze is only real if it covers every write, and a new write path that forgets the
    // guard would silently reopen a closed year. This reads the functions themselves: each one
    // that writes a row belonging to a year must call the guard, and the reads must not, because
    // a closed year still has to be readable and reportable.
    $source = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    $bodyOf = static function (string $function) use ($source): string {
        $start = strpos($source, 'function ' . $function . '(');
        if ($start === false) {
            return '';
        }
        $end = strpos($source, "\nfunction ", $start + 1);
        return $end === false ? substr($source, $start) : substr($source, $start, $end - $start);
    };
    $writes = [
        'store_save_entry' => 'a new or edited AIP',
        'store_entry_status' => 'a review transition or comment',
        'store_delete_entry' => 'a deleted AIP',
        'store_clear_active_aips' => 'the active-year AIP test cleanup',
        'store_clear_active_budgets' => 'the active-year budget test cleanup',
        'store_budget_save' => 'an Executive Budget entry',
        'store_budget_delete' => 'a deleted Executive Budget entry',
        'store_cpdo_save' => 'the obligation register',
        'store_reset' => 'the system reset',
        'store_import_commit' => 'a bulk import',
        'store_carry_forward' => 'a carried-forward draft',
    ];
    foreach ($writes as $function => $what) {
        $body = $bodyOf($function);
        check($body !== '', $function . ' exists');
        check(str_contains($body, 'assert_fiscal_year_open('), $function . ' refuses a closed year (' . $what . ')');
    }
    foreach (['store_ledger_entries', 'store_budgets', 'store_cpdo_register_ids', 'store_analytics'] as $function) {
        $body = $bodyOf($function);
        check($body !== '' && !str_contains($body, 'assert_fiscal_year_open('), $function . ' still reads a closed year');
    }
};

$tests['bulk budget cleanup is active-year scoped, IT-only, and preserves AIPs'] = function (): void {
    $store = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    $start = strpos($store, 'function store_clear_active_budgets(');
    $end = strpos($store, "\nfunction ", $start + 1);
    $body = $start === false ? '' : ($end === false ? substr($store, $start) : substr($store, $start, $end - $start));
    check($body !== '', 'the budget bulk cleanup function exists');
    check(str_contains($body, "aip_require(\$user, 'budget.delete.bulk'"), 'cleanup requires the IT-only bulk-delete capability');
    check(str_contains($body, 'store_active_fiscal_year($db)'), 'cleanup always targets the server active year');
    check(str_contains($body, '$expectedYear !== $year'), 'the confirmed year must still be active');
    check(str_contains($body, 'assert_fiscal_year_open($db, $year)'), 'cleanup respects the fiscal-year freeze');
    check(str_contains($body, 'executive_budget_entries WHERE fiscal_year = ?'), 'cleanup is limited to budget entries for the active year');
    check(!str_contains($body, 'DELETE FROM ledger_entries'), 'cleanup preserves AIP entries');
    check(str_contains($body, 'approval_requests'), 'cleanup removes related approval requests');
    check(str_contains($body, "'CLEAR_ACTIVE_BUDGETS'"), 'cleanup is retained in the audit trail');
    $api = (string)file_get_contents(__DIR__ . '/../api.php');
    check(str_contains($api, "if (\$action === 'clear-active-budgets' && \$method === 'POST')"), 'cleanup is available only through the POST API route');
    check(str_contains($api, "aip_require(\$user, 'budget.delete.bulk'"), 'the API independently enforces IT-only bulk deletion');
};

$tests['bulk AIP cleanup is active-year scoped, administrator-only, and removes linked test data'] = function (): void {
    $store = (string)file_get_contents(__DIR__ . '/../ledger_store.php');
    $start = strpos($store, 'function store_clear_active_aips(');
    $end = strpos($store, "\nfunction ", $start + 1);
    $body = $start === false ? '' : ($end === false ? substr($store, $start) : substr($store, $start, $end - $start));
    check($body !== '', 'the bulk cleanup function exists');
    check(str_contains($body, "aip_require(\$user, 'aip.delete'"), 'cleanup requires the bulk deletion capability');
    check(str_contains($body, 'store_active_fiscal_year($db)'), 'cleanup always targets the server active year');
    check(str_contains($body, '$expectedYear !== $year'), 'the confirmed year must still be active');
    check(str_contains($body, 'assert_fiscal_year_open($db, $year)'), 'cleanup respects the fiscal-year freeze');
    foreach (['obligation_requests', 'executive_budget_entries', 'approval_requests', 'review_events', 'ledger_events'] as $table) {
        check(str_contains($body, $table), 'cleanup handles ' . $table);
    }
    check(str_contains($body, 'record_ledger_event($db, \'reset\''), 'cleanup triggers a refresh for connected clients');
    check(str_contains($body, "'CLEAR_ACTIVE_AIPS'"), 'the cleanup is retained in the audit trail');
    $api = (string)file_get_contents(__DIR__ . '/../api.php');
    check(str_contains($api, "if (\$action === 'clear-active-aips' && \$method === 'POST')"), 'cleanup is available only through the POST API route');
    check(str_contains($api, 'verify_csrf();'), 'the cleanup API requires a CSRF token');
};

// ---------------------------------------------------------------------------------------------
// carry_forward.php -- carrying a finished year's posted program into the next one
// ---------------------------------------------------------------------------------------------

/** A row of a source year, as the carry reads one: with its office code and its year attached. */
function carry_entry(string $status, string $officeCode, array $overrides = []): array
{
    $entry = entry_with_status($status, $overrides);
    return entry_with_fiscal_year(entry_with_office($entry, $officeCode), 2026);
}

/** A complete quarterly performance block, the shape a posted row's actuals are stored in. */
function carry_entry_performance(float $released, float $obligated): array
{
    return [
        'Q1' => ['released' => $released, 'obligated' => $obligated, 'disbursed' => 0.0, 'accomplishment' => 0.0, 'remarks' => '', 'proofOfPayment' => false],
        'Q2' => ['released' => 0.0, 'obligated' => 0.0, 'disbursed' => 0.0, 'accomplishment' => 0.0, 'remarks' => '', 'proofOfPayment' => false],
        'Q3' => ['released' => 0.0, 'obligated' => 0.0, 'disbursed' => 0.0, 'accomplishment' => 0.0, 'remarks' => '', 'proofOfPayment' => false],
        'Q4' => ['released' => 0.0, 'obligated' => 0.0, 'disbursed' => 0.0, 'accomplishment' => 0.0, 'remarks' => '', 'proofOfPayment' => false],
    ];
}

$tests['the carry names the fields it takes and the reasons it leaves a row behind'] = function (): void {
    // The carried fields are the AIP content plus the quarterly plan, and this is the check that
    // keeps them so: a field added to the AIP and forgotten here would be dropped from every
    // next-year draft, which is the one failure a planner would not notice until too late.
    $content = entry_content_fields();
    $content[] = 'budgetPlan';
    sort($content);
    $carried = carry_forward_program_fields();
    check_same(count($carried), count(array_unique($carried)), 'no field is listed twice');
    $sorted = $carried;
    sort($sorted);
    check_same($content, $sorted, 'the carried fields are the AIP content and the quarterly plan, and nothing else');
    foreach (['not_posted', 'already_in_year', 'unknown_office', 'invalid'] as $reason) {
        check(isset(carry_forward_skip_reasons()[$reason]), $reason . ' has a label to show the planner');
    }
};

$tests['a schedule moves with the program and keeps its month and day'] = function (): void {
    check_same('2027-01-15', carry_forward_shift_date('2026-01-15', 1), 'a date moves onto the year it lands in');
    check_same('2027-11-30', carry_forward_shift_date('2026-11-30', 1), 'whichever month it is in');
    check_same('2029-02-28', carry_forward_shift_date('2028-02-29', 1), 'a leap day is clamped to the last day of February rather than rolling into March');
    check_same('2032-02-29', carry_forward_shift_date('2028-02-29', 4), 'and is kept when the year it lands in has one');
    check_same('2025-06-30', carry_forward_shift_date('2026-06-30', -1), 'a move the other way moves the other way');
    check_same('2026-03-01', carry_forward_shift_date('2026-03-01', 0), 'no distance is no change');
    check_same('not-a-date', carry_forward_shift_date('not-a-date', 1), 'a value that is not a calendar date is left for validation to refuse');
    check_same('2026-13-01', carry_forward_shift_date('2026-13-01', 1), 'and neither is an impossible one');
};

$tests['a carried draft takes the program and leaves the finished year behind'] = function (): void {
    $source = carry_entry('POSTED', 'CPDO', [
        'id' => 'aip-fy26-0001',
        'aipRefCode' => 'CPDO-001',
        'startDate' => '2026-01-15',
        'completionDate' => '2026-11-30',
        'psAmount' => 1000.0,
        'mooeAmount' => 2000.0,
        'feAmount' => 0.0,
        'coAmount' => 3000.0,
        'budgetPlan' => [
            'Q1' => ['psAmount' => 1000.0, 'mooeAmount' => 2000.0, 'feAmount' => 0.0, 'coAmount' => 3000.0],
            'Q2' => ['psAmount' => 0.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0],
            'Q3' => ['psAmount' => 0.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0],
            'Q4' => ['psAmount' => 0.0, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0],
        ],
        'approvedBy' => 'The budget officer of FY 2026',
        'adminRemarks' => 'Itemise the MOOE before posting.',
        'createdBy' => 'The FY 2026 encoder',
        'cpdoRegister' => ['indexes' => []],
        'spendingAllocations' => [['item' => 'Payroll', 'amount' => 1000.0]],
        'budgetPerformance' => carry_entry_performance(600.0, 300.0),
        'physicalPerformance' => [
            'Q1' => ['target' => 10.0, 'actual' => 5.0],
            'Q2' => ['target' => 0.0, 'actual' => 0.0],
            'Q3' => ['target' => 0.0, 'actual' => 0.0],
            'Q4' => ['target' => 0.0, 'actual' => 0.0],
            'varianceAsOf' => '2026-06-30',
            'remarks' => 'monitored',
        ],
    ]);

    $draft = carry_forward_draft($source, 2026, 2027, 'aip-draft-0001');
    check_same('aip-draft-0001', $draft['id'], 'the draft is a row of its own');
    check_same('DRAFT', $draft['status'], 'and it starts as a draft');
    check_same('CPDO-001', $draft['aipRefCode'], 'the program keeps its reference code, which is unique within a year and not across years');
    check_same('Construction of a city health station', $draft['ppaDescription'], 'and its title');
    check_same('Office of the City Health Officer', $draft['officeDepartment'], 'and its implementing office');
    check_same(1000.0, $draft['psAmount'], 'with its amounts');
    check_same('General Fund', $draft['fundingSource'], 'and its funding source');
    check_same($source['budgetPlan'], $draft['budgetPlan'], 'the quarterly plan travels, because it has to add up to the amounts that travel with it');
    check_same('2027-01-15', $draft['startDate'], 'the schedule moves onto the year it lands in');
    check_same('2027-11-30', $draft['completionDate'], 'both ends of it');
    foreach (['approvedBy', 'adminRemarks', 'createdBy', 'cpdoRegister', 'spendingAllocations', 'budgetPerformance', 'physicalPerformance'] as $leftBehind) {
        check(!array_key_exists($leftBehind, $draft), $leftBehind . ' stays with the year that produced it');
    }
    check(is_array(validate_entry_payload($draft)), 'the draft validates as an AIP, so it can be stored and posted');
    check_same('POSTED', $source['status'], 'the source row is untouched by copying it');
    check_same('2026-01-15', $source['startDate'], 'and so is its schedule');
};

$tests['the carry takes the posted program and reports every row it left'] = function (): void {
    // The carried office code comes from the implementing office, not from the transport hint the
    // browser is handed, so the hint is deliberately wrong here.
    $plan = carry_forward_plan([
        carry_entry('POSTED', 'NOT-THE-OFFICE', ['id' => 'aip-a', 'aipRefCode' => 'CPDO-001', 'officeDepartment' => 'Office of the City Planning and Development Coordinator', 'fundingSource' => 'General Fund']),
        carry_entry('POSTED', 'CPDO', ['id' => 'aip-b', 'aipRefCode' => 'CPDO-002', 'fundingSource' => 'GAD Fund']),
        carry_entry('DRAFT', 'CPDO', ['id' => 'aip-c', 'aipRefCode' => 'CPDO-003']),
        carry_entry('PENDING', 'CPDO', ['id' => 'aip-d', 'aipRefCode' => 'CPDO-004']),
        carry_entry('CHANGES_REQUESTED', 'CPDO', ['id' => 'aip-e', 'aipRefCode' => 'CPDO-005']),
        carry_entry('REJECTED', 'CPDO', ['id' => 'aip-f', 'aipRefCode' => 'CPDO-006']),
    ], 2026, 2027);

    check_same(2, count($plan['carried']), 'only the posted rows travel: the rest are not the year\'s finished program');
    check_same(['CPDO-001', 'CPDO-002'], array_column($plan['carried'], 'refCode'), 'each posted row is carried under its own code');
    check_same(['aip-a', 'aip-b'], array_column($plan['carried'], 'sourceId'), 'and names the row it came from');
    check_same('CPDO', $plan['carried'][0]['officeCode'], 'with the office the draft is scoped to, resolved from the implementing office so that office adjusts it');
    $ids = array_column(array_column($plan['carried'], 'entry'), 'id');
    check_same(2, count(array_unique($ids)), 'each draft is its own row');
    check(str_starts_with($ids[0], 'aip-') && str_starts_with($ids[1], 'aip-'), 'with a fresh server-side identifier');
    check_same(4, count($plan['skipped']), 'and the four rows that stayed behind are reported');
    check_same(['not_posted', 'not_posted', 'not_posted', 'not_posted'], array_column($plan['skipped'], 'reason'), 'each with the reason it was not carried');
};

$tests['a code the target year already holds is not carried twice'] = function (): void {
    $source = carry_entry('POSTED', 'CPDO', ['id' => 'aip-a', 'aipRefCode' => 'CPDO-001']);

    $plan = carry_forward_plan([$source], 2026, 2027, ['cpdo-001']);
    check_same(0, count($plan['carried']), 'a row the target year already holds is skipped rather than duplicated');
    check_same('already_in_year', $plan['skipped'][0]['reason'], 'and says why');
    check(str_contains($plan['skipped'][0]['message'], 'FY 2027'), 'naming the year that already holds the code');

    // Carrying twice is the case this exists for: the first run's rows are the second run's codes.
    $first = carry_forward_plan([$source], 2026, 2027);
    check_same(1, count($first['carried']), 'a first carry takes the row');
    $again = carry_forward_plan([$source], 2026, 2027, array_column($first['carried'], 'refCode'));
    check_same(0, count($again['carried']), 'so running it again adds nothing');
};

$tests['a row the carry cannot turn into a draft is reported, not stored broken'] = function (): void {
    $legacy = carry_entry('POSTED', 'CPDO', ['id' => 'aip-legacy', 'aipRefCode' => 'LEGACY-1', 'officeDepartment' => 'Some Office We Invented']);
    $incomplete = carry_entry('POSTED', 'CPDO', ['id' => 'aip-broken', 'aipRefCode' => 'BROKEN-1']);
    unset($incomplete['expectedOutputs']);

    $plan = carry_forward_plan([$legacy, $incomplete], 2026, 2027);
    check_same(0, count($plan['carried']), 'neither row can become a draft');
    check_same(['unknown_office', 'invalid'], array_column($plan['skipped'], 'reason'), 'and each is reported for the reason it cannot');
    check_same('LEGACY-1', $plan['skipped'][0]['refCode'], 'by the reference code a planner would recognise');
    check(str_contains($plan['skipped'][1]['message'], 'Required AIP fields'), 'with the validator\'s own words for the broken one');
};

$tests['the lifecycle declares the returned statuses'] = function (): void {
    check_same(['DRAFT', 'PENDING', 'POSTED', 'CHANGES_REQUESTED', 'REJECTED'], aip_entry_statuses(), 'changes-requested is part of the lifecycle');
};

// ---------------------------------------------------------------------------------------------
// reviews.php -- the review thread vocabulary and transitions (pure)
// ---------------------------------------------------------------------------------------------
$tests['every review action is labelled and the decisions map to a status'] = function (): void {
    foreach (['SUBMIT', 'RESUBMIT', 'APPROVE', 'REQUEST_CHANGES', 'REJECT', 'COMMENT'] as $action) {
        check(isset(review_actions()[$action]), $action . ' has a label');
    }
    check_same(['approve' => 'POSTED', 'request_changes' => 'CHANGES_REQUESTED', 'reject' => 'REJECTED'], review_decision_statuses(), 'each decision names the status it moves to');
    check(review_decision_requires_message('reject'), 'a rejection needs a reason');
    check(review_decision_requires_message('request_changes'), 'requesting changes needs a reason');
    check(!review_decision_requires_message('approve'), 'approval does not');
};

$tests['a status transition is recorded under the right review action'] = function (): void {
    check_same('SUBMIT', review_action_for_transition('DRAFT', 'PENDING'), 'a draft submission');
    check_same('RESUBMIT', review_action_for_transition('CHANGES_REQUESTED', 'PENDING'), 'a resubmission after changes');
    check_same('RESUBMIT', review_action_for_transition('REJECTED', 'PENDING'), 'a resubmission after rejection');
    check_same('APPROVE', review_action_for_transition('PENDING', 'POSTED'), 'an approval');
    check_same('REQUEST_CHANGES', review_action_for_transition('PENDING', 'CHANGES_REQUESTED'), 'a change request');
    check_same('REJECT', review_action_for_transition('PENDING', 'REJECTED'), 'a rejection');
    check_same('COMMENT', review_action_for_transition('POSTED', 'POSTED'), 'a comment moves nothing');
};

$tests['a returned entry can be revised and resubmitted'] = function (): void {
    $encoder = office_user('ENCODER', 'CPDO');
    $approver = office_user('CPDC_ADMIN');
    $pending = entry_with_status('PENDING');
    // The reviewer returns it with changes requested, then rejects it; both are the reviewer' . chr(39) . 's alone.
    assert_entry_change_allowed($approver, $pending, array_merge($pending, ['status' => 'CHANGES_REQUESTED']), 'CPDO', 'CPDO');
    check(true, 'the reviewer may request changes on a pending entry');
    check_forbidden(fn() => assert_entry_change_allowed($encoder, $pending, array_merge($pending, ['status' => 'CHANGES_REQUESTED']), 'CPDO', 'CPDO'), 'review step', 'an encoder cannot request changes');
    $returned = entry_with_status('CHANGES_REQUESTED');
    assert_entry_change_allowed($encoder, $returned, array_merge($returned, ['status' => 'PENDING']), 'CPDO', 'CPDO');
    check(true, 'the encoder resubmits a changes-requested entry');
    $rejected = entry_with_status('REJECTED');
    assert_entry_change_allowed($encoder, $rejected, array_merge($rejected, ['status' => 'PENDING']), 'CPDO', 'CPDO');
    check(true, 'the encoder resubmits a rejected entry');
    // A returned entry is editable again, which is the point of returning it.
    assert_entry_change_allowed($encoder, $returned, array_merge($returned, ['ppaDescription' => 'Revised after review']), 'CPDO', 'CPDO');
    check(true, 'a changes-requested entry accepts content edits');
};

// ---------------------------------------------------------------------------------------------
// reports.php -- posted-only, year- and office-scoped report building (pure)
// ---------------------------------------------------------------------------------------------
function report_entry(string $status, string $officeCode, int $year, float $ps, string $ref): array
{
    $entry = entry_with_status($status, ['aipRefCode' => $ref, 'psAmount' => $ps, 'mooeAmount' => 0.0, 'feAmount' => 0.0, 'coAmount' => 0.0, 'ccAdaptation' => 0.0, 'ccMitigation' => 0.0]);
    return entry_with_fiscal_year(entry_with_office($entry, $officeCode), $year);
}

/**
 * A posted row for the two-year comparison, with the office *name* the report groups by and the
 * office *code* the scope filter reads. The two are separate on purpose: a row's implementing
 * office is free text, and only the resolved code confines a report to one department.
 *
 * The optional performance figures are the year's recorded release and obligation. They are
 * written into Q1 because the report sums a year's quarters -- which quarter a fixture recorded
 * them in is not what any of these tests are about.
 */
function comparison_entry(string $status, string $officeName, string $officeCode, string $fundingSource, int $year, float $amount, string $ref, array $performance = []): array
{
    $entry = entry_with_status($status, [
        'aipRefCode' => $ref,
        'officeDepartment' => $officeName,
        'fundingSource' => $fundingSource,
        'psAmount' => $amount,
        'mooeAmount' => 0.0,
        'feAmount' => 0.0,
        'coAmount' => 0.0,
        'ccAdaptation' => 0.0,
        'ccMitigation' => 0.0,
    ]);
    if ($performance !== []) {
        $entry['budgetPerformance'] = ['Q1' => [
            'released' => (float)($performance['released'] ?? 0.0),
            'obligated' => (float)($performance['obligated'] ?? 0.0),
            'disbursed' => (float)($performance['disbursed'] ?? 0.0),
            'accomplishment' => 0.0,
            'remarks' => '',
            'proofOfPayment' => false,
            'checkNumber' => '',
        ]];
    }
    return entry_with_fiscal_year(entry_with_office($entry, $officeCode), $year);
}

$tests['the report catalogue names each report once'] = function (): void {
    $catalog = report_catalog();
    foreach (['aip_register', 'project_monitoring', 'exec_budget_recap', 'cpdo_obligation_register', 'analytics_exceptions', 'fiscal_comparison'] as $type) {
        check(isset($catalog[$type]), $type . ' is offered');
        check($catalog[$type]['label'] !== '' && $catalog[$type]['description'] !== '', $type . ' has a label and description');
    }
    check(report_type_exists('aip_register'), 'a known type is accepted');
    check(!report_type_exists('nope'), 'an unknown type is refused');
};

$tests['a register report counts only posted rows in the chosen year and office'] = function (): void {
    $entries = [
        report_entry('POSTED', 'CPDO', 2026, 100.0, 'FY26-CPDO-A'),
        report_entry('POSTED', 'CPDO', 2026, 50.0, 'FY26-CPDO-B'),
        report_entry('DRAFT', 'CPDO', 2026, 999.0, 'FY26-CPDO-DRAFT'),
        report_entry('POSTED', 'OCHO', 2026, 500.0, 'FY26-OCHO'),
        report_entry('POSTED', 'CPDO', 2025, 700.0, 'FY25-CPDO'),
    ];
    $city = build_report('aip_register', ['year' => 2026, 'officeCode' => null, 'entries' => $entries]);
    check_same(3, count($city['rows']), 'the city-wide report counts only posted FY 2026 rows (the draft and FY 2025 are excluded)');
    check_same(650.0, (float)$city['totals']['psAmount'], 'and totals their PS');
    $office = build_report('aip_register', ['year' => 2026, 'officeCode' => 'CPDO', 'officeLabel' => 'CPDO', 'entries' => $entries]);
    check_same(2, count($office['rows']), 'the office report counts only that office, so the rest cannot leak');
    check_same(150.0, (float)$office['totals']['psAmount'], 'and only its total');
    $nomatch = build_report('aip_register', ['year' => 2026, 'officeCode' => 'OCBO', 'entries' => $entries]);
    check($nomatch['empty'], 'a report with no rows is flagged empty');
    check($nomatch['notes'] !== [], 'and says why');
};

$tests['a report CSV carries its metadata, its columns and its totals'] = function (): void {
    $entries = [report_entry('POSTED', 'CPDO', 2026, 100.0, 'FY26-CPDO-A')];
    $report = build_report('aip_register', ['year' => 2026, 'officeCode' => 'CPDO', 'officeLabel' => 'Office of the City Planning and Development Coordinator', 'entries' => $entries]);
    $csv = report_csv($report);
    check(str_contains($csv, 'Annual Investment'), 'the title leads the file');
    check(str_contains($csv, 'FY 2026'), 'the fiscal year is named');
    check(str_contains($csv, 'Office of the City Planning'), 'the office scope is named');
    check(str_contains($csv, 'AIP Ref Code'), 'the column headers are present');
    check(str_contains($csv, 'FY26-CPDO-A'), 'the row is present');
    check(str_contains($csv, 'TOTAL'), 'and the totals row is present');
    check_same('.csv', substr(report_file_name($report), -4), 'the file name is a csv');
    check(!str_contains($csv, "\u{2014}"), 'no em-dash placeholders leak into a CSV');
};

$tests['report values are formatted the way the printable page shows them'] = function (): void {
    check_same("\u{20b1}1,234.50", report_format_value(1234.5, 'currency'), 'currency carries the peso sign');
    check_same('12.00%', report_format_value(12.0, 'percent'), 'a percentage is a number with a sign');
    check_same("\u{2014}", report_format_value(null, 'text'), 'a missing value is an em dash');
    check_same('hello', report_format_value('hello', 'text'), 'text passes through');
};

$tests['only the comparison report reads two fiscal years'] = function (): void {
    check(report_needs_comparison('fiscal_comparison'), 'the comparison is the two-year report');
    foreach (['aip_register', 'project_monitoring', 'exec_budget_recap', 'cpdo_obligation_register', 'analytics_exceptions'] as $type) {
        check(!report_needs_comparison($type), $type . ' covers a single year');
    }
    check_same(['office' => 'Implementing Office', 'funding_source' => 'Funding Source'], report_groups(), 'the offered groupings are the office and the funding source');
    check_same('office', report_resolve_group(null), 'the default grouping is the office');
    check_same('funding_source', report_resolve_group(' FUNDING_SOURCE '), 'a grouping is accepted case-insensitively');
    check_validation_error(fn() => report_resolve_group('sector'), 'implementing office or by funding source', 'an unknown grouping is refused');
};

$tests['a comparison lines two fiscal years up side by side'] = function (): void {
    $cpdo = 'Office of the City Planning and Development Coordinator';
    $ocho = 'Office of the City Health Officer';
    $oct = 'Office of the City Treasurer';
    $later = [
        comparison_entry('POSTED', $cpdo, 'CPDO', 'General Fund', 2026, 300.0, 'FY26-CPDO', ['released' => 300.0, 'obligated' => 150.0]),
        comparison_entry('POSTED', $ocho, 'OCHO', 'General Fund', 2026, 500.0, 'FY26-OCHO', ['released' => 500.0, 'obligated' => 500.0]),
        comparison_entry('DRAFT', $cpdo, 'CPDO', 'General Fund', 2026, 999.0, 'FY26-CPDO-DRAFT', ['released' => 999.0, 'obligated' => 999.0]),
    ];
    $earlier = [
        comparison_entry('POSTED', $cpdo, 'CPDO', 'General Fund', 2025, 200.0, 'FY25-CPDO-A', ['released' => 120.0, 'obligated' => 60.0]),
        comparison_entry('POSTED', $cpdo, 'CPDO', 'General Fund', 2025, 100.0, 'FY25-CPDO-B', ['released' => 80.0, 'obligated' => 40.0]),
        comparison_entry('POSTED', $oct, 'OCT', 'General Fund', 2025, 400.0, 'FY25-OCT', ['released' => 400.0, 'obligated' => 0.0]),
    ];

    $comparison = build_report('fiscal_comparison', [
        'year' => 2026,
        'compareYear' => 2025,
        'officeCode' => null,
        'entries' => $later,
        'compareEntries' => $earlier,
    ]);
    check_same(2025, $comparison['fiscalYear'], 'the earlier year is the base whatever order the pair was given in');
    check_same(2026, $comparison['compareFiscalYear'], 'and the later year is what it is compared with');
    check_same("FY 2025 \u{2192} FY 2026", $comparison['comparisonLabel'], 'the pair is labelled earlier to later');
    check_same('Implementing Office', $comparison['groupLabel'], 'the office is the default grouping');
    check(!$comparison['empty'], 'a comparison with rows is not flagged empty');

    // Every office that posted in either year gets a row: appearing and disappearing are the
    // largest changes there are, and a missing row would be a silent lie.
    check_same([$ocho, $cpdo, $oct], array_column($comparison['rows'], 'entity'), 'both years and both directions produce a row, in label order');
    $byEntity = [];
    foreach ($comparison['rows'] as $row) {
        $byEntity[$row['entity']] = $row;
    }
    check_same(300.0, (float)$byEntity[$cpdo]['baseTotal'], 'the base year sums only its posted rows, so a draft cannot inflate it');
    check_same(300.0, (float)$byEntity[$cpdo]['compareTotal'], 'and so does the later year');
    check_same(0.0, (float)$byEntity[$cpdo]['change'], 'an unchanged office changes by nothing');
    check_same(0.0, (float)$byEntity[$cpdo]['changePercent'], 'and its percentage is zero, not a dash');
    check_same(0.0, (float)$byEntity[$ocho]['baseTotal'], 'an office that only posted in the later year starts from nothing');
    check_same(500.0, (float)$byEntity[$ocho]['compareTotal'], 'with the amount it actually posted');
    check_same(500.0, (float)$byEntity[$ocho]['change'], 'so the whole amount is the change');
    check_same(null, $byEntity[$ocho]['changePercent'], 'and the percentage is null -- a dash -- because there is nothing to grow from');
    check_same(-400.0, (float)$byEntity[$oct]['change'], 'an office that stopped posting shows the fall');
    check_same(-100.0, (float)$byEntity[$oct]['changePercent'], 'as a complete decline');

    // The money movement the comparison reads beside the appropriation: what each year released,
    // what it obligated against those releases, and the utilization the two make up. A draft's
    // figures are excluded from these exactly as they are from its amounts.
    check_same(200.0, (float)$byEntity[$cpdo]['baseReleased'], 'the base year sums the releases of its posted rows, so a draft cannot inflate them');
    check_same(300.0, (float)$byEntity[$cpdo]['compareReleased'], 'and the later year sums its own releases');
    check_same(100.0, (float)$byEntity[$cpdo]['releasedChange'], 'the released column moves by the difference');
    check_same(100.0, (float)$byEntity[$cpdo]['baseObligated'], 'the base obligations are summed the same way');
    check_same(150.0, (float)$byEntity[$cpdo]['compareObligated'], 'and so are the later ones');
    check_same(50.0, (float)$byEntity[$cpdo]['obligatedChange'], 'with their movement');
    check_same(50.0, (float)$byEntity[$cpdo]['baseUtilization'], 'utilization is the year\'s own obligations over its releases');
    check_same(50.0, (float)$byEntity[$cpdo]['compareUtilization'], 'read the same way in the later year');
    check_same(0.0, (float)$byEntity[$cpdo]['utilizationChange'], 'an office using the same share of its releases moves by zero points, not a dash');

    // A dash is not a zero. A year that released nothing has no rate to state, and a movement from
    // -- or toward -- a rate that does not exist is not reported at all rather than guessed at.
    check_same(null, $byEntity[$ocho]['baseUtilization'], 'an office that released nothing in the earlier year has no rate there');
    check_same(100.0, (float)$byEntity[$ocho]['compareUtilization'], 'while the year it did release in states its rate');
    check_same(null, $byEntity[$ocho]['utilizationChange'], 'so its utilization movement is a dash, not a rise from nothing');
    check_same(0.0, (float)$byEntity[$oct]['baseUtilization'], 'an office that released but obligated nothing has a real zero');
    check_same(null, $byEntity[$oct]['compareUtilization'], 'and no rate in the year it did not post in');
    check_same(null, $byEntity[$oct]['utilizationChange'], 'which leaves its movement undetermined rather than a fall to zero');

    // The table total is the sum of the years, and its percentage is computed from those totals
    // rather than added up from the rows (a sum of percentages would be meaningless).
    check_same(700.0, (float)$comparison['totals']['baseTotal'], 'the base column totals');
    check_same(800.0, (float)$comparison['totals']['compareTotal'], 'the later column totals');
    check_same(100.0, (float)$comparison['totals']['change'], 'and so does the change');
    check_same(100.0 / 700.0 * 100.0, (float)$comparison['totals']['changePercent'], 'the change percentage comes from the totals');
    check_same(600.0, (float)$comparison['totals']['baseReleased'], 'the released columns total like the amounts');
    check_same(800.0, (float)$comparison['totals']['compareReleased'], 'on both sides of the pair');
    check_same(200.0, (float)$comparison['totals']['releasedChange'], 'with the movement between them');
    check_same(100.0, (float)$comparison['totals']['baseObligated'], 'and the obligations do too');
    check_same(650.0, (float)$comparison['totals']['compareObligated'], 'for either year');
    check_same(550.0, (float)$comparison['totals']['obligatedChange'], 'with theirs');

    // The table's utilization is the ratio of its two columns, never the average of its rows: a
    // small project must not weigh as much as a large one. The row average would have said
    // something else, which is what this asserts against.
    check_same(100.0 / 600.0 * 100.0, (float)$comparison['totals']['baseUtilization'], 'the base utilization is computed from the summed columns');
    check_same(650.0 / 800.0 * 100.0, (float)$comparison['totals']['compareUtilization'], 'and so is the later one');
    check_same(650.0 / 800.0 * 100.0 - 100.0 / 600.0 * 100.0, (float)$comparison['totals']['utilizationChange'], 'with the movement between those two rates');
    check(abs(75.0 - (float)$comparison['totals']['compareUtilization']) > 1.0, 'a mean of the row rates would have read 75%, so the total is not one');

    // The added columns name the year and the metric -- a bare year repeated four times would not
    // say which figure it holds -- and a rate is never a column the totals may sum.
    $labels = [];
    foreach ($comparison['columns'] as $column) {
        $labels[$column['key']] = $column['label'];
    }
    check_same('FY 2025 Released', $labels['baseReleased'] ?? null, 'the released column names the earlier year and its metric');
    check_same('FY 2026 Obligated', $labels['compareObligated'] ?? null, 'and so does the obligation column');
    check_same('FY 2026 Utilization', $labels['compareUtilization'] ?? null, 'the utilization column names its year');
    check_same('Utilization Change (pp)', $labels['utilizationChange'] ?? null, 'and the movement says it is in percentage points');
    check(in_array('baseReleased', $comparison['moneyKeys'], true) && in_array('obligatedChange', $comparison['moneyKeys'], true), 'the money columns are total-bearing');
    check(!in_array('utilizationChange', $comparison['moneyKeys'], true) && !in_array('compareUtilization', $comparison['moneyKeys'], true), 'while a rate never is');

    // Naming the pair the other way round must build the same report, not the mirror of it.
    $reversed = build_report('fiscal_comparison', [
        'year' => 2025,
        'compareYear' => 2026,
        'officeCode' => null,
        'entries' => $earlier,
        'compareEntries' => $later,
    ]);
    check_same($comparison['rows'], $reversed['rows'], 'the same pair of years builds the same table either way round');
};

$tests['a comparison can group by funding source instead of office'] = function (): void {
    $office = 'Office of the City Health Officer';
    $report = build_report('fiscal_comparison', [
        'year' => 2026,
        'compareYear' => 2025,
        'officeCode' => null,
        'group' => 'funding_source',
        'entries' => [
            comparison_entry('POSTED', $office, 'OCHO', 'General Fund', 2026, 100.0, 'FY26-GF'),
            comparison_entry('POSTED', $office, 'OCHO', 'GAD Fund', 2026, 60.0, 'FY26-GAD'),
            comparison_entry('POSTED', $office, 'OCHO', '', 2026, 10.0, 'FY26-NONE'),
        ],
        'compareEntries' => [
            comparison_entry('POSTED', $office, 'OCHO', 'General Fund', 2025, 40.0, 'FY25-GF'),
            comparison_entry('POSTED', $office, 'OCHO', 'GAD Fund', 2025, 90.0, 'FY25-GAD'),
        ],
    ]);
    check_same('Funding Source', $report['groupLabel'], 'the grouping is named on the report');
    check_same(['GAD Fund', 'General Fund', 'Unspecified funding source'], array_column($report['rows'], 'entity'), 'one row per funding source, with an unlabelled one named rather than dropped');
    $byEntity = [];
    foreach ($report['rows'] as $row) {
        $byEntity[$row['entity']] = $row;
    }
    check_same(-30.0, (float)$byEntity['GAD Fund']['change'], 'a fund that shrank shows the fall');
    check_same(60.0, (float)$byEntity['General Fund']['change'], 'a fund that grew shows the rise');
    check_same(null, $byEntity['Unspecified funding source']['changePercent'], 'a fund with no earlier year has no percentage');
    check_same(130.0, (float)$report['totals']['baseTotal'], 'the base total is the same program whichever way it is grouped');
    check_same(170.0, (float)$report['totals']['compareTotal'], 'and so is the later total');
};

$tests['a comparison keeps the office scope on both years'] = function (): void {
    $cpdo = 'Office of the City Planning and Development Coordinator';
    $ocho = 'Office of the City Health Officer';
    $report = build_report('fiscal_comparison', [
        'year' => 2026,
        'compareYear' => 2025,
        'officeCode' => 'CPDO',
        'officeLabel' => 'CPDO',
        'entries' => [comparison_entry('POSTED', $cpdo, 'CPDO', 'General Fund', 2026, 300.0, 'FY26-CPDO', ['released' => 300.0, 'obligated' => 150.0])],
        'compareEntries' => [
            comparison_entry('POSTED', $cpdo, 'CPDO', 'General Fund', 2025, 200.0, 'FY25-CPDO', ['released' => 200.0, 'obligated' => 100.0]),
            comparison_entry('POSTED', $ocho, 'OCHO', 'General Fund', 2025, 900.0, 'FY25-OCHO', ['released' => 900.0, 'obligated' => 900.0]),
        ],
    ]);
    check_same(1, count($report['rows']), 'a departmental reader sees one row');
    check_same(200.0, (float)$report['rows'][0]['baseTotal'], 'and another office cannot leak into the base year');
    check_same(300.0, (float)$report['rows'][0]['compareTotal'], 'nor into the later one');
    check_same(200.0, (float)$report['rows'][0]['baseReleased'], 'nor into the base year\'s releases');
    check_same(300.0, (float)$report['rows'][0]['compareReleased'], 'nor into the later year\'s');
    check_same(50.0, (float)$report['rows'][0]['compareUtilization'], 'and the utilization is the scoped figures\' own ratio');
    check_same(200.0, (float)$report['totals']['baseReleased'], 'the totals are scoped with the rows');
    // Both years used the same share of what they released, so the movement is a real zero -- and
    // it stays zero only because the other office's releases cannot reach either side of the pair
    // (900 of 1100 would have made the base a different rate).
    check_same(0.0, (float)$report['totals']['utilizationChange'], 'and both years used the same share, so the movement is a real zero');
};

$tests['a comparison refuses a pair it cannot report on'] = function (): void {
    check_validation_error(
        fn() => build_report('fiscal_comparison', ['year' => 2026, 'compareYear' => 2026, 'entries' => []]),
        'different fiscal year',
        'comparing a year with itself is refused rather than reported as no change'
    );
    check_validation_error(
        fn() => build_report('fiscal_comparison', ['year' => 2026, 'entries' => []]),
        'different fiscal year',
        'a comparison with no other year is refused'
    );
    check_validation_error(
        fn() => build_report('fiscal_comparison', ['year' => 2026, 'compareYear' => 2025, 'group' => 'sector', 'entries' => []]),
        'implementing office or by funding source',
        'an unknown grouping is refused'
    );
};

$tests['a comparison names its pair in the query, the file and the CSV'] = function (): void {
    $empty = build_report('fiscal_comparison', [
        'year' => 2026,
        'compareYear' => 2025,
        'officeCode' => 'CPDO',
        'officeLabel' => 'Office of the City Planning and Development Coordinator',
        'group' => 'funding_source',
        'entries' => [],
        'compareEntries' => [],
    ]);
    check_same(
        ['type' => 'fiscal_comparison', 'year' => '2025', 'office' => 'CPDO', 'compare' => '2026', 'group' => 'funding_source'],
        report_query_params($empty),
        'the query re-opens the same pair and grouping the sheet was built from'
    );
    check_same("FY 2025 \u{2192} FY 2026", report_period_label($empty), 'the period label is the pair, not one year');
    check(str_contains(report_file_name($empty), 'FY2025_vs_FY2026'), 'both years are named in the file name');
    check(str_contains(report_file_name($empty), '_CPDO'), 'and the office scope is too');
    check($empty['empty'] && $empty['notes'] !== [], 'a pair with nothing posted is flagged empty and says why');

    // A single-year report carries neither field, so the two can never reach the wrong report.
    $single = build_report('aip_register', ['year' => 2026, 'officeCode' => 'CPDO', 'entries' => []]);
    check_same(['type' => 'aip_register', 'year' => '2026', 'office' => 'CPDO'], report_query_params($single), 'a one-year report has no other year');
    check(str_contains(report_file_name($single), 'FY2026') && !str_contains(report_file_name($single), '_vs_'), 'and its file names the one year');

    $csv = report_csv(build_report('fiscal_comparison', [
        'year' => 2026,
        'compareYear' => 2025,
        'officeCode' => null,
        'entries' => [comparison_entry('POSTED', 'Office of the City Health Officer', 'OCHO', 'General Fund', 2026, 500.0, 'FY26-OCHO', ['released' => 500.0, 'obligated' => 250.0])],
        'compareEntries' => [comparison_entry('POSTED', 'Office of the City Health Officer', 'OCHO', 'General Fund', 2025, 400.0, 'FY25-OCHO', ['released' => 400.0, 'obligated' => 100.0])],
    ]));
    check(str_contains($csv, 'Compared with'), 'the CSV metadata names the other year');
    check(str_contains($csv, 'FY 2025') && str_contains($csv, 'FY 2026'), 'both years appear');
    check(str_contains($csv, 'Grouped by'), 'and the grouping');
    check(str_contains($csv, 'Office of the City Health Officer'), 'the row is present');
    check(str_contains($csv, '100.00'), 'and the change is exported alongside both totals');
    check(str_contains($csv, 'FY 2025 Released'), 'the CSV carries the released columns too');
    check(str_contains($csv, 'FY 2026 Obligated'), 'and the obligated ones');
    check(str_contains($csv, 'Utilization Change (pp)'), 'with the utilization movement');
    check(str_contains($csv, 'Released Change') && str_contains($csv, 'Obligated Change'), 'and the released and obligated movement beside it');
    check(str_contains($csv, '50.00') && str_contains($csv, '25.00'), 'and both years\' utilization as numbers');
};

// ---------------------------------------------------------------------------------------------
// Guard messages
// ---------------------------------------------------------------------------------------------
$tests['a guard message names only a role that holds the capability it guards'] = function (): void {
    // A refusal is copy the user reads, so it has to describe the rule the server enforces. The
    // seven-role vocabulary survived longest in these strings: a message promising the program to
    // IT administration outlived the matrix change that took it away. This pins the two together.
    $retired = ['ADMIN', 'APPROVER', 'OFFICE_ENCODER', 'OFFICE_ADMIN', 'MONITOR', 'AUDITOR'];
    $sources = [
        'api.php' => (string)file_get_contents(__DIR__ . '/../api.php'),
        'ledger_store.php' => (string)file_get_contents(__DIR__ . '/../ledger_store.php'),
    ];
    $found = 0;
    foreach ($sources as $file => $source) {
        preg_match_all("/aip_require\\(\\\$user, '([^']+)', '([^']+)'\\)/", $source, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $found++;
            $capability = (string)$match[1];
            $message = (string)$match[2];
            foreach ($retired as $role) {
                check(
                    preg_match('/\\b' . $role . '\\b/i', $message) !== 1,
                    $file . ' names the retired role ' . $role . ' in a guard message: "' . $message . '"'
                );
            }
            // A message that names IT administration has to guard something IT administration
            // really does, or the refusal points the user at a role that would be refused too.
            if (preg_match('/\\bIT administrator/i', $message) === 1) {
                check(
                    aip_role_allows(office_user('IT_ADMIN'), $capability),
                    $file . ' tells the user IT administration can "' . $capability . '", but the matrix says it cannot'
                );
            }
        }
    }
    check($found >= 10, 'the literal guard calls in api.php and ledger_store.php were found (' . $found . ')');
};

// ---------------------------------------------------------------------------------------------
// Runner
// ---------------------------------------------------------------------------------------------
$passed = 0;
$failures = [];
$started = microtime(true);

foreach ($tests as $name => $test) {
    try {
        $test();
        $passed++;
        fwrite(STDOUT, "  \u{2713} {$name}\n");
    } catch (Throwable $exception) {
        $failures[] = [$name, $exception];
        fwrite(STDOUT, "  \u{2717} {$name}\n      {$exception->getMessage()}\n");
    }
}

$elapsed = number_format((microtime(true) - $started) * 1000, 1);
fwrite(STDOUT, "\n" . $passed . '/' . count($tests) . " PHP tests passed, {$GLOBALS['assertions']} assertions, {$elapsed} ms\n");

if ($failures !== []) {
    fwrite(STDERR, count($failures) . " test(s) failed.\n");
    exit(1);
}
exit(0);
