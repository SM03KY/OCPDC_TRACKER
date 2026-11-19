<?php

declare(strict_types=1);

/**
 * CSV import: parsing and row validation, pure and testable.
 *
 * A preview never writes. The commit re-sends the same text and the SHA-256 returned here,
 * so the rows a user approved are the rows that get written; this module produces both the
 * preview rows and that hash.
 *
 * The accepted columns mirror the app's own CSV exports (see assets/js/csv.js) so a
 * downloaded file round-trips. Header matching ignores case, punctuation and a trailing
 * "(n)" legend number.
 */

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/offices.php';

const IMPORT_MAX_ROWS = 5000;
const IMPORT_XLSX_PREFIX = 'xlsx-base64:';

/**
 * RFC4180-style CSV reader: quoted fields may contain commas, quotes and newlines.
 * Returns a list of rows, each a list of string cells.
 */
function import_csv_rows(string $csv): array
{
    $csv = str_replace(["\r\n", "\r"], "\n", $csv);
    if (str_starts_with($csv, "\xEF\xBB\xBF")) {
        $csv = substr($csv, 3); // strip a UTF-8 BOM
    }
    $rows = [];
    $row = [];
    $field = '';
    $inQuotes = false;
    $length = strlen($csv);
    for ($i = 0; $i < $length; $i++) {
        $character = $csv[$i];
        if ($inQuotes) {
            if ($character === '"') {
                if ($i + 1 < $length && $csv[$i + 1] === '"') {
                    $field .= '"';
                    $i++;
                } else {
                    $inQuotes = false;
                }
            } else {
                $field .= $character;
            }
            continue;
        }
        if ($character === '"') {
            $inQuotes = true;
        } elseif ($character === ',') {
            $row[] = $field;
            $field = '';
        } elseif ($character === "\n") {
            $row[] = $field;
            $rows[] = $row;
            $row = [];
            $field = '';
        } else {
            $field .= $character;
        }
    }
    if ($field !== '' || $row !== []) {
        $row[] = $field;
        $rows[] = $row;
    }
    return $rows;
}

function import_xlsx_archive_supported(): bool
{
    return class_exists(ZipArchive::class) || class_exists(PharData::class);
}

function import_xlsx_archive_open(string $path): ZipArchive|PharData
{
    $failures = [];
    if (class_exists(ZipArchive::class)) {
        $archive = new ZipArchive();
        try {
            $result = $archive->open($path, ZipArchive::RDONLY);
            if ($result === true) {
                return $archive;
            }
            $failures[] = 'PHP ZIP open status ' . $result;
        } catch (Throwable $exception) {
            $failures[] = 'PHP ZIP: ' . $exception->getMessage();
        }
    }

    if (class_exists(PharData::class)) {
        try {
            return new PharData($path, 0, null, Phar::ZIP);
        } catch (Throwable $exception) {
            $failures[] = 'Phar ZIP: ' . $exception->getMessage();
        }
    }

    error_log('Excel workbook ZIP archive could not be opened: ' . implode('; ', $failures));
    throw new ValidationException('The server could not open this Excel workbook. Enable the PHP ZIP extension or Phar ZIP support with zlib, or save the workbook as CSV UTF-8 and try again.');
}

function import_xlsx_archive_has(ZipArchive|PharData $archive, string $path): bool
{
    return $archive instanceof ZipArchive
        ? $archive->locateName($path) !== false
        : isset($archive[$path]);
}

function import_xlsx_xml(ZipArchive|PharData $archive, string $path): SimpleXMLElement
{
    if ($archive instanceof ZipArchive) {
        $index = $archive->locateName($path);
        if ($index === false) {
            throw new ValidationException('The Excel workbook is missing ' . $path . '.');
        }
        $entry = $archive->statIndex($index);
        if ($entry === false) {
            throw new ValidationException('The Excel workbook could not read ' . $path . '.');
        }
        $size = (int)$entry['size'];
        if ($size > 20 * 1024 * 1024) {
            throw new ValidationException('The Excel workbook contains an oversized XML file.');
        }
        $content = $archive->getFromIndex($index);
        if (!is_string($content) || strlen($content) !== $size) {
            throw new ValidationException('The Excel workbook could not read ' . $path . '.');
        }
    } else {
        if (!isset($archive[$path])) {
            throw new ValidationException('The Excel workbook is missing ' . $path . '.');
        }
        $entry = $archive[$path];
        if ($entry->getSize() > 20 * 1024 * 1024) {
            throw new ValidationException('The Excel workbook contains an oversized XML file.');
        }
        $stream = $entry->openFile('r');
        $content = '';
        while (!$stream->eof()) {
            $chunk = $stream->fread(8192);
            if ($chunk === '') {
                if (!$stream->eof()) {
                    throw new ValidationException('The Excel workbook could not read ' . $path . '.');
                }
                break;
            }
            $content .= $chunk;
        }
        if (strlen($content) !== $entry->getSize()) {
            throw new ValidationException('The Excel workbook could not read ' . $path . '.');
        }
    }
    $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOBLANKS);
    if ($xml === false) {
        throw new ValidationException('The Excel workbook contains invalid XML.');
    }
    return $xml;
}

function import_xlsx_cell_text(SimpleXMLElement $cell, array $sharedStrings): string
{
    $cellType = (string)($cell['t'] ?? '');
    if ($cellType === 's') {
        $values = $cell->xpath('./*[local-name()="v"]');
        $index = isset($values[0]) ? (int)$values[0] : -1;
        return $sharedStrings[$index] ?? '';
    }
    if ($cellType === 'inlineStr') {
        $texts = $cell->xpath('.//*[local-name()="t"]') ?: [];
        return implode('', array_map(static fn($text): string => (string)$text, $texts));
    }
    $values = $cell->xpath('./*[local-name()="v"]');
    return isset($values[0]) ? (string)$values[0] : '';
}

function import_xlsx_to_monitoring_csv(string $bytes, array $entries = []): string
{
    if (!import_xlsx_archive_supported()) {
        throw new ValidationException('Excel workbook import is unavailable on this server. Save the workbook as CSV UTF-8 and try again.');
    }
    if (strlen($bytes) > 5 * 1024 * 1024 || !str_starts_with($bytes, "PK\x03\x04")) {
        throw new ValidationException('Choose a valid Excel .xlsx workbook no larger than 5 MB.');
    }
    $temporaryFile = tempnam(sys_get_temp_dir(), 'monitoring-import-');
    if ($temporaryFile === false) {
        throw new ValidationException('The server could not prepare the Excel workbook for import.');
    }
    $archiveFile = $temporaryFile . '.zip';
    $archive = null;
    try {
        if (file_put_contents($archiveFile, $bytes) !== strlen($bytes)) {
            throw new ValidationException('The server could not read the complete Excel workbook.');
        }
        $archive = import_xlsx_archive_open($archiveFile);
        $workbook = import_xlsx_xml($archive, 'xl/workbook.xml');
        $relationships = import_xlsx_xml($archive, 'xl/_rels/workbook.xml.rels');
        $targets = [];
        foreach ($relationships->xpath('//*[local-name()="Relationship"]') ?: [] as $relationship) {
            $targets[(string)$relationship['Id']] = (string)$relationship['Target'];
        }
        $sharedStrings = [];
        if (import_xlsx_archive_has($archive, 'xl/sharedStrings.xml')) {
            $stringsXml = import_xlsx_xml($archive, 'xl/sharedStrings.xml');
            foreach ($stringsXml->xpath('//*[local-name()="si"]') ?: [] as $item) {
                $texts = $item->xpath('.//*[local-name()="t"]') ?: [];
                $sharedStrings[] = implode('', array_map(static fn($text): string => (string)$text, $texts));
            }
        }
        $fields = array_keys(import_columns('monitoring'));
        $entriesByRef = [];
        foreach ($entries as $entry) {
            $ref = strtoupper(trim((string)($entry['aipRefCode'] ?? '')));
            if ($ref !== '') {
                $entriesByRef[$ref] = $entry;
            }
        }
        $output = [$fields];
        $foundHeader = false;
        $matchedTemplateRefs = [];
        foreach ($workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') ?: [] as $sheet) {
            $sheetName = trim((string)$sheet['name']);
            $relationshipId = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $sheetTarget = $targets[$relationshipId] ?? '';
            if ($sheetTarget === '') {
                throw new ValidationException('The Excel workbook is missing the worksheet target for "' . $sheetName . '".');
            }
            $target = str_replace('\\', '/', $sheetTarget);
            $target = preg_replace('#^(?:\.\./)+#', '', ltrim($target, '/')) ?? $target;
            $sheetPath = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            $sheetXml = import_xlsx_xml($archive, $sheetPath);
            $rows = [];
            foreach ($sheetXml->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $sheetRow) {
                $cells = [];
                foreach ($sheetRow->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                    $reference = strtoupper((string)($cell['r'] ?? ''));
                    if (preg_match('/^([A-Z]+)/', $reference, $matches) !== 1) {
                        continue;
                    }
                    $column = 0;
                    foreach (str_split($matches[1]) as $letter) {
                        $column = $column * 26 + ord($letter) - 64;
                    }
                    $cells[$column - 1] = import_xlsx_cell_text($cell, $sharedStrings);
                }
                $cells['_rowNumber'] = (int)($sheetRow['r'] ?? count($rows) + 1);
                $rows[] = $cells;
            }

            $templateTitle = import_normalize_header((string)($rows[0][0] ?? ''));
            if (str_contains($templateTitle, 'quarterlyphysicalreportoperations')) {
                $foundHeader = true;
                $officeCode = office_code_for_department($sheetName);
                if ($officeCode === null) {
                    $officeCode = office_code_for_department((string)($rows[1][0] ?? ''));
                }
                if ($officeCode === null) {
                    throw new ValidationException('The PPA monitoring worksheet "' . $sheetName . '" does not identify an official office or department.');
                }
                $officeName = aip_office_name($officeCode);
                $candidates = [];
                foreach ($rows as $cells) {
                    $rowNumber = (int)($cells['_rowNumber'] ?? 0);
                    if ($rowNumber < 10) {
                        continue;
                    }
                    $ref = strtoupper(trim((string)($cells[0] ?? '')));
                    if ($ref === '' || !isset($entriesByRef[$ref]) || ($entriesByRef[$ref]['status'] ?? '') !== 'POSTED') {
                        continue;
                    }
                    $entryOfficeCode = (string)($entriesByRef[$ref]['officeCode'] ?? '');
                    if ($entryOfficeCode === '' && isset($entriesByRef[$ref]['officeDepartment'])) {
                        $entryOfficeCode = office_code_for_department((string)$entriesByRef[$ref]['officeDepartment']) ?? '';
                    }
                    if ($entryOfficeCode === '' || $entryOfficeCode !== $officeCode) {
                        continue;
                    }
                    $title = trim((string)($cells[1] ?? ''));
                    $hasAnnualAmount = trim((string)($cells[6] ?? '')) !== '' || trim((string)($cells[9] ?? '')) !== '';
                    $score = ($hasAnnualAmount ? 10 : 0) + ($title !== '' && strtoupper($title) !== 'MOOE' ? 2 : 0);
                    if (!isset($candidates[$ref]) || $score > $candidates[$ref]['score']) {
                        $values = array_fill_keys($fields, '');
                        $values['aipRefCode'] = $ref;
                        $values['officeDepartment'] = $officeName;
                        $physicalNotes = [];
                        foreach (['q1Target' => 12, 'q2Target' => 13, 'q3Target' => 14, 'q4Target' => 15,
                            'q1Actual' => 17, 'q2Actual' => 18, 'q3Actual' => 19, 'q4Actual' => 20,
                            'physicalRemarks' => 24, 'q1Released' => 26, 'q1Obligated' => 27, 'q1Remarks' => 30,
                            'q2Released' => 31, 'q2Obligated' => 32, 'q2Remarks' => 35,
                            'q3Released' => 36, 'q3Obligated' => 37, 'q3Remarks' => 40,
                            'q4Released' => 41, 'q4Obligated' => 42, 'q4Remarks' => 45] as $field => $columnIndex) {
                            $value = trim((string)($cells[$columnIndex] ?? ''));
                            if (str_ends_with($field, 'Target') || str_ends_with($field, 'Actual')) {
                                $numericValue = str_replace(',', '', $value);
                                if ($value !== '' && !is_numeric($numericValue)) {
                                    if (!in_array(strtolower($value), ['-', '–', '—', 'n/a', 'na'], true)) {
                                        $quarter = strtoupper(substr($field, 0, 2));
                                        $metric = str_ends_with($field, 'Target') ? 'target' : 'actual output';
                                        $physicalNotes[] = $quarter . ' ' . $metric . ': ' . $value;
                                    }
                                    $value = '';
                                } elseif ($value !== '') {
                                    $value = $numericValue;
                                }
                            }
                            $values[$field] = $value;
                        }
                        if ($physicalNotes !== []) {
                            $existingNote = trim((string)$values['physicalRemarks']);
                            $values['physicalRemarks'] = implode('; ', array_filter([$existingNote, ...$physicalNotes], static fn(string $note): bool => $note !== ''));
                        }
                        $candidates[$ref] = ['score' => $score, 'row' => array_values($values), 'rowNumber' => $rowNumber];
                    }
                }
                foreach ($candidates as $ref => $candidate) {
                    $output[] = $candidate['row'];
                    $matchedTemplateRefs[$ref] = true;
                }
                continue;
            }

            $headerIndex = null;
            $map = [];
            foreach ($rows as $index => $cells) {
                $candidateMap = import_map_headers('monitoring', $cells);
                if (isset($candidateMap['aipRefCode'])) {
                    $headerIndex = $index;
                    $map = $candidateMap;
                    break;
                }
            }
            if ($headerIndex === null) {
                continue;
            }
            $foundHeader = true;
            foreach (array_slice($rows, $headerIndex + 1) as $cells) {
                $normalized = [];
                foreach ($fields as $fieldIndex => $field) {
                    $value = isset($map[$field]) ? trim((string)($cells[$map[$field]] ?? '')) : '';
                    if (in_array($field, ['varianceAsOf', 'obligationDate'], true)) {
                        $value = import_aip_schedule_date($value);
                    }
                    $normalized[$fieldIndex] = $value;
                }
                if (count(array_filter($normalized, static fn(string $value): bool => $value !== '')) === 0) {
                    continue;
                }
                $output[] = $normalized;
            }
        }
        if (!$foundHeader) {
            throw new ValidationException('The Excel workbook does not contain a worksheet with an AIP Ref Code column.');
        }
        if ($matchedTemplateRefs === [] && $entriesByRef !== [] && count($output) === 1) {
            throw new ValidationException('No AIP Ref Code in this workbook matches an entry in the selected fiscal year. Check that the workbook and selected year match.');
        }
        return implode("\r\n", array_map(
            static fn(array $row): string => implode(',', array_map(
                static fn(string $value): string => '"' . str_replace('"', '""', $value) . '"',
                array_map(static fn($value): string => (string)$value, $row)
            )),
            $output
        ));
    } finally {
        if ($archive instanceof ZipArchive && !$archive->close()) {
            error_log('Unable to close temporary PPA monitoring workbook import archive.');
        }
        unset($archive);
        if (is_file($archiveFile) && !unlink($archiveFile)) {
            error_log('Unable to remove temporary PPA monitoring workbook import file.');
        }
        if (is_file($temporaryFile) && !unlink($temporaryFile)) {
            error_log('Unable to remove temporary PPA monitoring workbook placeholder.');
        }
    }
}

function import_aip_funding_source(string $source): string
{
    $source = trim(preg_replace('/\s+/', ' ', $source) ?? $source);
    if ($source === '') {
        return '';
    }
    $normalized = strtoupper(preg_replace('/[^A-Z0-9%]/i', '', $source) ?? '');
    $known = [
        'GF' => 'General Fund',
        'GENERALFUND' => 'General Fund',
        '20%DF' => '20% Development Fund',
        '20%DEVELOPMENTFUND' => '20% Development Fund',
        '5%LDRRMF' => 'LDRRMF (5% Calamity)',
        'LDRRMF' => 'LDRRMF (5% Calamity)',
        'GAD' => 'GAD Fund',
        'GADFUND' => 'GAD Fund',
        'SEF' => 'SEF (Special Education Fund)',
        'SPECIALEDUCATIONFUND' => 'SEF (Special Education Fund)',
    ];
    if (isset($known[$normalized])) {
        return $known[$normalized];
    }
    if (in_array($source, aip_funding_sources(), true)) {
        return $source;
    }
    return 'AIP: ' . $source;
}

/** Converts an AIP workbook schedule value to a ledger ISO date. */
function import_aip_schedule_date(string $value, bool $endOfMonth = false): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}$/', $value)) {
        $timestamp = strtotime($value);
        return $timestamp === false ? $value : date('Y-m-d', $timestamp);
    }
    if (is_numeric($value) && (float)$value >= 1 && (float)$value <= 100000) {
        $days = (int)floor((float)$value);
        return (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))
            ->modify('+' . $days . ' days')->format('Y-m-d');
    }
    if (preg_match('/^([A-Za-z]{3,9})\.?\s*(\d{4})$/', $value, $matches)) {
        $date = DateTimeImmutable::createFromFormat('!M Y', ucfirst(strtolower($matches[1])) . ' ' . $matches[2]);
        if ($date === false) {
            $date = DateTimeImmutable::createFromFormat('!F Y', ucfirst(strtolower($matches[1])) . ' ' . $matches[2]);
        }
        if ($date !== false) {
            return $endOfMonth ? $date->format('Y-m-t') : $date->format('Y-m-01');
        }
    }
    return $value;
}

function import_xlsx_to_aip_csv(string $bytes): string
{
    if (!import_xlsx_archive_supported()) {
        throw new ValidationException('Excel workbook import is unavailable on this server. Save the workbook as CSV UTF-8 and try again.');
    }
    if (strlen($bytes) > 5 * 1024 * 1024 || !str_starts_with($bytes, "PK\x03\x04")) {
        throw new ValidationException('Choose a valid Excel .xlsx workbook no larger than 5 MB.');
    }
    $temporaryFile = tempnam(sys_get_temp_dir(), 'aip-import-');
    if ($temporaryFile === false) {
        throw new ValidationException('The server could not prepare the Excel workbook for import.');
    }
    $archive = null;
    try {
        if (file_put_contents($temporaryFile, $bytes) !== strlen($bytes)) {
            throw new ValidationException('The server could not read the complete Excel workbook.');
        }
        $archive = import_xlsx_archive_open($temporaryFile);
        $sharedStrings = [];
        if (import_xlsx_archive_has($archive, 'xl/sharedStrings.xml')) {
            $stringsXml = import_xlsx_xml($archive, 'xl/sharedStrings.xml');
            $stringItems = $stringsXml->xpath('//*[local-name()="si"]') ?: [];
            foreach ($stringItems as $item) {
                $texts = $item->xpath('.//*[local-name()="t"]') ?: [];
                $sharedStrings[] = implode('', array_map(static fn($text): string => (string)$text, $texts));
            }
        }
        $sheetXml = import_xlsx_xml($archive, 'xl/worksheets/sheet1.xml');
        $sheetRows = $sheetXml->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [];
        $rows = [];
        foreach ($sheetRows as $sheetRow) {
            $cells = ['_sourceRow' => (string)($sheetRow['r'] ?? '')];
            foreach ($sheetRow->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                $reference = strtoupper((string)($cell['r'] ?? ''));
                if (!preg_match('/^([A-Z]+)/', $reference, $matches)) {
                    continue;
                }
                $column = 0;
                foreach (str_split($matches[1]) as $letter) {
                    $column = $column * 26 + ord($letter) - 64;
                }
                $cells[$column - 1] = import_xlsx_cell_text($cell, $sharedStrings);
            }
            $rows[] = $cells;
        }

        $headerRow = null;
        foreach ($rows as $index => $cells) {
            $firstCell = trim((string)($cells[0] ?? ''));
            if ($headerRow === null && import_normalize_header($firstCell) === 'aipreferencecode') {
                $headerRow = $index;
            }
        }
        if ($headerRow === null) {
            throw new ValidationException('The Excel workbook does not contain the expected AIP Reference Code heading.');
        }

        $output = [[
            'AIP Ref Code', 'Programs Projects and Activities', 'Implementing Office',
            'Start Date', 'Completion Date', 'Expected Outputs', 'Funding Source',
            'PS', 'MOOE', 'FE', 'CO', 'CC Adaptation', 'CC Mitigation',
            'CC Typology Code', 'Import Warnings', 'Import Source Row',
        ]];
        for ($index = $headerRow + 1; $index < count($rows); $index++) {
            $cells = $rows[$index];
            $reference = trim((string)($cells[0] ?? ''));
            $title = trim((string)($cells[1] ?? ''));
            $officeLabel = trim((string)($cells[2] ?? ''));
            if (preg_match('/^(?:SUMMARY|SERVICES)\s+PER\s+SECTOR$|^(?:GENERAL(?: PUBLIC)?|SOCIAL|ECONOMIC) SERVICES SECTOR$|^GRAND TOTAL$/i', $officeLabel) === 1) {
                continue;
            }
            $hasReference = preg_match('/^\d{4}(?:-[A-Z0-9]+)+$/i', $reference) === 1;
            $hasProjectDetails = false;
            foreach ([2, 3, 4, 6, 7, 8, 9, 10, 12, 13, 14] as $column) {
                $value = trim((string)($cells[$column] ?? ''));
                if ($value === '' || preg_match('/^\(\d+\)$/', $value) === 1) {
                    continue;
                }
                if (in_array($column, [3, 4], true)) {
                    $value = import_aip_schedule_date($value);
                    if (!valid_iso_date($value)) {
                        continue;
                    }
                } elseif (in_array($column, [7, 8, 9, 10, 12, 13], true) && !is_numeric($value)) {
                    continue;
                }
                $hasProjectDetails = true;
                break;
            }
            $isLeafReference = $hasReference && substr_count($reference, '-') >= 4;
            $isTotalRow = preg_match('/^TOTAL\b/i', $title) === 1;
            $isSignoffRow = preg_match('/^(?:PREPARED BY|ATTESTED BY):?$/i', $reference) === 1;
            if ($isTotalRow || $isSignoffRow
                || preg_match('/^\d{4}$/', $reference) === 1
                || (!$hasProjectDetails && !$isLeafReference)) {
                continue;
            }

            $startDate = import_aip_schedule_date((string)($cells[3] ?? ''));
            $completionDate = import_aip_schedule_date((string)($cells[4] ?? ''), true);
            $warnings = [];
            $fundingSource = import_aip_funding_source((string)($cells[6] ?? ''));

            $output[] = [
                $reference,
                trim((string)($cells[1] ?? '')),
                trim((string)($cells[2] ?? '')),
                $startDate,
                $completionDate,
                trim((string)($cells[5] ?? '')),
                $fundingSource,
                (string)($cells[7] ?? ''),
                (string)($cells[8] ?? ''),
                (string)($cells[9] ?? ''),
                (string)($cells[10] ?? ''),
                (string)($cells[12] ?? ''),
                (string)($cells[13] ?? ''),
                trim((string)($cells[14] ?? '')),
                implode(' ', $warnings),
                (string)($cells['_sourceRow'] !== '' ? $cells['_sourceRow'] : ($index + 1)),
            ];
            if (count($output) > IMPORT_MAX_ROWS + 1) {
                throw new ValidationException('The Excel workbook has more than ' . IMPORT_MAX_ROWS . ' AIP rows; split it into smaller files.');
            }
        }
        if (count($output) < 2) {
            throw new ValidationException('No AIP project rows were found in the Excel workbook.');
        }
        return implode("\r\n", array_map(
            static fn(array $row): string => implode(',', array_map(
                static fn($value): string => '"' . str_replace('"', '""', (string)$value) . '"',
                $row
            )),
            $output
        ));
    } finally {
        if ($archive instanceof ZipArchive && !$archive->close()) {
            error_log('Unable to close temporary AIP workbook import archive.');
        }
        unset($archive);
        if (is_file($temporaryFile) && !unlink($temporaryFile)) {
            error_log('Unable to remove temporary AIP workbook import file.');
        }
    }
}

/**
 * Converts the FY 2026 executive workbook's LDRRM project plan to linked budget-import rows.
 * The workbook supplies one budget amount, which is intentionally mapped to MOOE; the linked
 * AIP supplies the authoritative office and funding source when the rows are committed.
 */
function import_budget_plan_rows_to_csv(array $rows): string
{
    $output = [[
        'AIP Ref Code', 'Description', 'Funding Source', 'PS', 'MOOE', 'FE', 'CO', 'Remarks',
        'Import Warnings', 'Import Source Row', 'Import Action', 'Office', 'Expense Name',
        'Account Code', 'Register Category', 'Appropriation', 'Import Source Sheet',
    ]];
    foreach ($rows as $cells) {
        $reference = trim((string)($cells['G'] ?? ''));
        $description = trim((string)($cells['C'] ?? ''));
        $budget = trim((string)($cells['F'] ?? ''));
        if (preg_match('/^\d{4}(?:-[A-Z0-9]+)+$/i', $reference) !== 1 || $description === '' || $budget === '' || !is_numeric($budget) || (float)$budget <= 0) {
            continue;
        }
        $output[] = [
            $reference,
            $description,
            '',
            '0',
            $budget,
            '0',
            '0',
            '',
            'From the 2026 proposed LDRRM Plan; full BUDGET amount mapped to MOOE. Only rows with one exact reference and a positive amount are included; other rows and sheets are skipped. Office and funding source come from the linked posted AIP.',
            (string)($cells['_sourceRow'] ?? ''),
            'budget',
            '',
            '',
            '',
            '',
            '',
            '2026 proposed LDRRM Plan',
        ];
        if (count($output) > IMPORT_MAX_ROWS + 1) {
            throw new ValidationException('The Excel workbook has more than ' . IMPORT_MAX_ROWS . ' linked budget rows; split it into smaller files.');
        }
    }
    if (count($output) < 2) {
        throw new ValidationException('No project rows with one exact AIP reference, a description, and a positive BUDGET amount were found in the 2026 proposed LDRRM Plan sheet.');
    }
    return implode("\r\n", array_map(
        static fn(array $row): string => implode(',', array_map(
            static fn($value): string => '"' . str_replace('"', '""', (string)$value) . '"',
            $row
        )),
        $output
    ));
}

function import_budget_csv(array $rows): string
{
    return implode("\r\n", array_map(
        static fn(array $row): string => implode(',', array_map(
            static fn($value): string => '"' . str_replace('"', '""', (string)$value) . '"',
            $row
        )),
        $rows
    ));
}

/**
 * Reads only a FY 2026 LBP Form No. 2 object-of-expenditure schedule.
 * The proposed amount is column G; account codes, not neighboring totals, determine categories.
 */
function import_budget_office_sheet_rows(string $sheetName, array $rows): ?array
{
    $headerIndex = null;
    $office = '';
    foreach ($rows as $index => $cells) {
        $first = trim((string)($cells['A'] ?? ''));
        if (preg_match('/^Office\/Department:\s*(.+)$/i', $first, $matches) === 1) {
            $office = trim($matches[1]);
        }
        if (import_normalize_header($first) === 'objectofexpenditure'
            && in_array(import_normalize_header((string)($cells['B'] ?? '')), ['accountcode', 'code'], true)) {
            $headerIndex = $index;
        }
    }
    if ($headerIndex === null || $office === '') {
        return null;
    }

    $yearHeader = '';
    for ($index = max(0, $headerIndex - 2); $index <= min(count($rows) - 1, $headerIndex + 2); $index++) {
        $yearHeader .= ' ' . (string)($rows[$index]['G'] ?? '');
    }
    if (preg_match('/2026/', $yearHeader) !== 1) {
        return null;
    }

    $category = '';
    $items = [];
    foreach (array_slice($rows, $headerIndex + 1, null, true) as $cells) {
        $description = trim((string)($cells['A'] ?? ''));
        $accountCode = trim((string)($cells['B'] ?? ''));
        $amountText = trim((string)($cells['G'] ?? ''));
        if ($description !== '' && $accountCode === '') {
            $section = strtolower(preg_replace('/\s+/', ' ', $description) ?? $description);
            $category = match (true) {
                str_contains($section, 'personal services') => 'psAmount',
                str_contains($section, 'maintenance and other operating expenses'),
                str_contains($section, 'mooe') => 'mooeAmount',
                str_contains($section, 'financial expenses') => 'feAmount',
                str_contains($section, 'capital outlay') => 'coAmount',
                default => $category,
            };
            continue;
        }
        if ($description === '' || $accountCode === '' || $amountText === '' || !is_numeric(str_replace(',', '', $amountText))) {
            continue;
        }
        $amount = import_amount($amountText);
        if ($amount <= 0) {
            continue;
        }
        $codeCategory = match (true) {
            preg_match('/^5[-.]?01(?:[-.]|$)/i', $accountCode) === 1 => 'psAmount',
            preg_match('/^5[-.]?02(?:[-.]|$)/i', $accountCode) === 1 => 'mooeAmount',
            preg_match('/^5[-.]?03(?:[-.]|$)/i', $accountCode) === 1 => 'feAmount',
            preg_match('/^5[-.]?04(?:[-.]|$)/i', $accountCode) === 1 => 'coAmount',
            default => '',
        };
        $items[] = [
            'sheet' => $sheetName,
            'row' => (string)($cells['_sourceRow'] ?? ''),
            'office' => $office,
            'expense' => $description,
            'accountCode' => $accountCode,
            'category' => $codeCategory !== '' ? $codeCategory : $category,
            'amount' => $amount,
        ];
    }
    return ['office' => $office, 'items' => $items];
}

function import_budget_total_only_sheet_rows(string $sheetName, array $rows): ?array
{
    $sheetKey = strtolower(trim($sheetName));
    if ($sheetKey === 'fy 2026 20% df') {
        $officeColumn = 'A';
        $descriptionColumn = 'B';
        $amountColumn = 'C';
        $fundingSource = '20% Development Fund';
        $headerFound = false;
        foreach ($rows as $cells) {
            if (strtoupper(trim((string)($cells['B'] ?? ''))) === 'PPAS'
                && strtoupper(trim((string)($cells['C'] ?? ''))) === 'BUDGET') {
                $headerFound = true;
                break;
            }
        }
    } elseif ($sheetKey === 'gad 2026 updated') {
        $officeColumn = 'A';
        $descriptionColumn = 'B';
        $amountColumn = 'E';
        $fundingSource = '';
        $headerFound = false;
        foreach ($rows as $cells) {
            if (strtolower(trim((string)($cells['A'] ?? ''))) === 'office'
                && strtolower(trim((string)($cells['B'] ?? ''))) === 'program / project / activity'
                && strtolower(trim((string)($cells['E'] ?? ''))) === 'proposed budget') {
                $headerFound = true;
                break;
            }
        }
    } else {
        return null;
    }
    if (!$headerFound) {
        return null;
    }

    $office = '';
    $items = [];
    foreach ($rows as $cells) {
        $officeLabel = trim((string)($cells[$officeColumn] ?? ''));
        if ($officeLabel !== '' && !is_numeric($officeLabel)) {
            $office = $officeLabel;
        }
        $description = trim((string)($cells[$descriptionColumn] ?? ''));
        $amountText = trim((string)($cells[$amountColumn] ?? ''));
        $normalizedDescription = strtolower(preg_replace('/\s+/', ' ', $description) ?? $description);
        $isSummaryRow = preg_match('/^(?:sub[\s-]*total|grand\s+total|total(?:\s|$)|\d+(?:\.\d+)?\s*%\s*gad\b)/i', $normalizedDescription) === 1;
        if ($description === '' || $isSummaryRow
            || $office === '' || $amountText === '' || !is_numeric(str_replace(',', '', $amountText))) {
            continue;
        }
        $amount = import_amount($amountText);
        if ($amount <= 0) {
            continue;
        }
        $items[] = [
            'sheet' => $sheetName,
            'row' => (string)($cells['_sourceRow'] ?? ''),
            'office' => $office,
            'expense' => $description,
            'accountCode' => '',
            'category' => 'mooeAmount',
            'amount' => $amount,
            'fundingSource' => $fundingSource,
        ];
    }
    return ['items' => $items];
}

function import_budget_sheet_is_recap_or_history(string $sheetName): bool
{
    return preg_match('/\b(?:recap|summary|histor(?:y|ical|ic)|graph|chart|compar(?:ison|ative)|202[0-5]|prior\s*year)\b/i', $sheetName) === 1;
}

function import_xlsx_to_budget_csv(string $bytes): string
{
    if (!import_xlsx_archive_supported()) {
        throw new ValidationException('Excel workbook import is unavailable on this server. Save the workbook as CSV UTF-8 and try again.');
    }
    if (strlen($bytes) > 5 * 1024 * 1024 || !str_starts_with($bytes, "PK\x03\x04")) {
        throw new ValidationException('Choose a valid Excel .xlsx workbook no larger than 5 MB.');
    }
    $temporaryFile = tempnam(sys_get_temp_dir(), 'budget-import-');
    if ($temporaryFile === false) {
        throw new ValidationException('The server could not prepare the Excel workbook for import.');
    }
    $archive = null;
    try {
        if (file_put_contents($temporaryFile, $bytes) !== strlen($bytes)) {
            throw new ValidationException('The server could not read the complete Excel workbook.');
        }
        $archive = import_xlsx_archive_open($temporaryFile);
        $workbook = import_xlsx_xml($archive, 'xl/workbook.xml');
        $relationships = import_xlsx_xml($archive, 'xl/_rels/workbook.xml.rels');
        $targets = [];
        foreach ($relationships->xpath('//*[local-name()="Relationship"]') ?: [] as $relationship) {
            $targets[(string)$relationship['Id']] = (string)$relationship['Target'];
        }
        $sharedStrings = [];
        if (import_xlsx_archive_has($archive, 'xl/sharedStrings.xml')) {
            $stringsXml = import_xlsx_xml($archive, 'xl/sharedStrings.xml');
            foreach ($stringsXml->xpath('//*[local-name()="si"]') ?: [] as $item) {
                $texts = $item->xpath('.//*[local-name()="t"]') ?: [];
                $sharedStrings[] = implode('', array_map(static fn($text): string => (string)$text, $texts));
            }
        }
        $header = [
            'AIP Ref Code', 'Description', 'Funding Source', 'PS', 'MOOE', 'FE', 'CO', 'Remarks',
            'Import Warnings', 'Import Source Row', 'Import Action', 'Office', 'Expense Name',
            'Account Code', 'Register Category', 'Appropriation', 'Import Source Sheet',
        ];
        $output = [$header];
        $ignoredSheets = [];
        $supportedSheets = [];
        foreach ($workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') ?: [] as $sheet) {
            $sheetName = trim((string)$sheet['name']);
            $relationshipId = (string)$sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
            $sheetTarget = $targets[$relationshipId] ?? '';
            if ($sheetTarget === '') {
                throw new ValidationException('The Excel workbook is missing the worksheet target for "' . $sheetName . '".');
            }
            $target = str_replace('\\', '/', $sheetTarget);
            $target = preg_replace('#^(?:\.\./)+#', '', ltrim($target, '/')) ?? $target;
            $sheetPath = str_starts_with($target, 'xl/') ? $target : 'xl/' . $target;
            $sheetXml = import_xlsx_xml($archive, $sheetPath);
            $rows = [];
            foreach ($sheetXml->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') ?: [] as $sheetRow) {
                $cells = ['_sourceRow' => (string)($sheetRow['r'] ?? '')];
                foreach ($sheetRow->xpath('./*[local-name()="c"]') ?: [] as $cell) {
                    $reference = strtoupper((string)($cell['r'] ?? ''));
                    if (preg_match('/^([A-Z]+)/', $reference, $matches) === 1) {
                        $cells[$matches[1]] = import_xlsx_cell_text($cell, $sharedStrings);
                    }
                }
                $rows[] = $cells;
            }

            if (import_budget_sheet_is_recap_or_history($sheetName)) {
                $ignoredSheets[] = $sheetName;
                continue;
            }
            if (strcasecmp($sheetName, 'FY 2026 LDRRM updated') === 0) {
                $ignoredSheets[] = $sheetName;
                continue;
            }
            if (strcasecmp($sheetName, '2026 proposed LDRRM Plan') === 0) {
                $planCsv = import_budget_plan_rows_to_csv($rows);
                foreach (array_slice(import_csv_rows($planCsv), 1) as $line) {
                    $output[] = array_pad($line, count($header), '');
                }
                $supportedSheets[] = $sheetName;
                continue;
            }
            $totalOnlySheet = import_budget_total_only_sheet_rows($sheetName, $rows);
            if ($totalOnlySheet !== null) {
                $supportedSheets[] = $sheetName;
                foreach ($totalOnlySheet['items'] as $item) {
                    $output[] = [
                        '',
                        $item['expense'],
                        $item['fundingSource'],
                        '0',
                        (string)$item['amount'],
                        '0',
                        '0',
                        '',
                        '',
                        $item['row'],
                        'office',
                        $item['office'],
                        $item['expense'],
                        '',
                        'mooeAmount',
                        (string)$item['amount'],
                        $item['sheet'],
                    ];
                    if (count($output) > IMPORT_MAX_ROWS + 1) {
                        throw new ValidationException('The Excel workbook has more than ' . IMPORT_MAX_ROWS . ' import rows; split it into smaller files.');
                    }
                }
                continue;
            }
            $officeSheet = import_budget_office_sheet_rows($sheetName, $rows);
            if ($officeSheet === null) {
                $ignoredSheets[] = $sheetName;
                continue;
            }
            $supportedSheets[] = $sheetName;
            foreach ($officeSheet['items'] as $item) {
                $output[] = [
                    '',
                    $item['expense'],
                    '',
                    '0',
                    '0',
                    '0',
                    '0',
                    '',
                    '',
                    $item['row'],
                    'office',
                    $item['office'],
                    $item['expense'],
                    $item['accountCode'],
                    $item['category'],
                    (string)$item['amount'],
                    $item['sheet'],
                ];
                if (count($output) > IMPORT_MAX_ROWS + 1) {
                    throw new ValidationException('The Excel workbook has more than ' . IMPORT_MAX_ROWS . ' import rows; split it into smaller files.');
                }
            }
        }
        $output[] = [
            '', '', '', '0', '0', '0', '0', '',
            'Scanned ' . (count($supportedSheets) + count($ignoredSheets)) . ' workbook tabs. Supported FY 2026 schedules: '
                . (count($supportedSheets) > 0 ? implode(', ', $supportedSheets) : 'none')
                . '. Ignored recap/history, the alternate LDRRM version, or unsupported tabs: '
                . (count($ignoredSheets) > 0 ? implode(', ', $ignoredSheets) : 'none') . '.',
            'Workbook scan summary',
            'skip',
            '', '', '', '', '', '',
        ];
        return import_budget_csv($output);
    } finally {
        if ($archive instanceof ZipArchive && !$archive->close()) {
            error_log('Unable to close temporary executive budget workbook import archive.');
        }
        unset($archive);
        if (is_file($temporaryFile) && !unlink($temporaryFile)) {
            error_log('Unable to remove temporary executive budget workbook import file.');
        }
    }
}

function import_normalize_source(string $kind, string $source, array $monitoringEntries = []): string
{
    if (!str_starts_with($source, IMPORT_XLSX_PREFIX)) {
        return $source;
    }
    $bytes = base64_decode(substr($source, strlen(IMPORT_XLSX_PREFIX)), true);
    if ($bytes === false) {
        throw new ValidationException('The Excel workbook upload could not be decoded. Select the file again and retry.');
    }
    return match ($kind) {
        'aip' => import_xlsx_to_aip_csv($bytes),
        'budget' => import_xlsx_to_budget_csv($bytes),
        'monitoring' => import_xlsx_to_monitoring_csv($bytes, $monitoringEntries),
        default => throw new ValidationException('Unknown import kind.'),
    };
}

function import_normalize_header(string $header): string
{
    $normalized = strtolower(preg_replace('/[^a-z0-9]/i', '', $header) ?? '');
    return preg_replace('/[0-9]+$/', '', $normalized) ?? $normalized;
}

function import_normalize_description(string $description): string
{
    $description = preg_replace('/\s+/u', ' ', trim($description)) ?? trim($description);
    return strtolower($description);
}

function import_budget_office_code(string $office): ?string
{
    $aliases = [
        'officeofcityhumanresourcemanagementofficer' => 'OCHRMO',
        'officeofthecityhumanresourcemanagementofficer' => 'OCHRMO',
        'officeoftheinformationandcommunicationtechnologyofficer' => 'OCICTO',
        'sanggunianpanlungsodoffice' => 'OCVM.SP',
        'chrmo' => 'OCHRMO',
        'tourism' => 'OCTO',
        'icto' => 'OCICTO',
        'cho' => 'OCHO',
        'agri' => 'OCAg',
        'cad' => 'CAdmin',
        'cswd' => 'OCSWDO',
        'vet' => 'OCVET',
        'market' => 'LCPMCC',
    ];
    $normalized = aip_normalize_office($office);
    if (isset($aliases[$normalized])) {
        return $aliases[$normalized];
    }
    return office_code_for_department($office);
}

function import_budget_office_name(string $office): string
{
    $code = import_budget_office_code($office);
    if ($code === null) {
        return 'Unassigned office';
    }
    foreach (aip_offices() as $candidate) {
        if ($candidate['code'] === $code) {
            return $candidate['name'];
        }
    }
    return 'Unassigned office';
}

/** Canonical import columns per kind, with the header aliases each accepts. */
function import_columns(string $kind): array
{
    $shared = [
        'aipRefCode' => ['aiprefcode', 'aipreferencecode', 'referencecode', 'aipcode', 'refcode'],
        'fundingSource' => ['fundingsource', 'fundsource'],
        'psAmount' => ['personalservices', 'personalservicesps', 'ps', 'psamount'],
        'mooeAmount' => ['mooe', 'mooeamount', 'maintenanceandotheroperatingexpenses'],
        'feAmount' => ['financialexpenses', 'financialexpensesfe', 'fe', 'feamount'],
        'coAmount' => ['capitaloutlay', 'capitaloutlayco', 'co', 'coamount'],
    ];
    if ($kind === 'budget') {
        return [
            ...$shared,
            'description' => ['description', 'budgetdescription', 'budgetdescriptionline', 'budgetline'],
            'importWarnings' => ['importwarnings'],
            'importSourceRow' => ['importsourcerow'],
            'importAction' => ['importaction'],
            'office' => ['office', 'officedepartment', 'implementingoffice'],
            'expenseName' => ['expensename', 'objectofexpenditure'],
            'accountCode' => ['accountcode'],
            'registerCategory' => ['registercategory', 'category'],
            'appropriation' => ['appropriation', 'appropriationamount'],
            'importSourceSheet' => ['importsourcesheet', 'sourcesheet'],
        ];
    }
    if ($kind === 'monitoring') {
        $columns = [
            'aipRefCode' => ['aiprefcode', 'aipreferencecode', 'referencecode', 'aipcode', 'refcode'],
            'officeDepartment' => ['officedepartment', 'implementingoffice', 'implementingofficedepartment', 'department', 'office'],
            'varianceAsOf' => ['varianceasof'],
            'physicalRemarks' => ['physicalremarks', 'annualphysicalremarks'],
            'accountCode' => ['accountcode'],
            'accountExpense' => ['objectofexpenditure', 'expensename', 'accountexpense'],
            'obligationDate' => ['obligationdate', 'transactiondate', 'date'],
            'obreNumber' => ['obrenumber', 'obligationnumber'],
            'obligationDescription' => ['obligationdescription', 'transactiondescription'],
            'obligationAmount' => ['obligationamount', 'transactionamount'],
        ];
        foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $quarter) {
            $lower = strtolower($quarter);
            foreach (['target', 'actual'] as $field) {
                $columns[$lower . ucfirst($field)] = [$lower . $field, $field . $lower, $lower . 'physical' . $field];
            }
            foreach (['released', 'obligated', 'disbursed', 'accomplishment', 'remarks', 'checkNumber', 'proofOfPayment'] as $field) {
                $normalized = strtolower(preg_replace('/([a-z])([A-Z])/', '$1$2', $field) ?? $field);
                $aliases = [$lower . $normalized, $normalized . $lower];
                if ($field === 'released') {
                    $aliases[] = $lower . 'allotmentreleased';
                } elseif ($field === 'obligated') {
                    $aliases[] = $lower . 'obligations';
                } elseif ($field === 'accomplishment') {
                    $aliases[] = $lower . 'accomplishmentpercent';
                }
                $columns[$lower . ucfirst($field)] = $aliases;
            }
            foreach (['plan', 'quarterlyplan', 'budgetplan', 'accountplan'] as $suffix) {
                $columns[$lower . 'Plan'] = array_values(array_unique([
                    ...($columns[$lower . 'Plan'] ?? []),
                    $lower . $suffix,
                    $suffix . $lower,
                ]));
            }
        }
        return $columns;
    }
    return [
        ...$shared,
        'ppaDescription' => ['ppadescription', 'programsprojectsandactivities', 'programprojectactivity', 'programprojectactivitytitle', 'title', 'projecttitle'],
        'officeDepartment' => ['officedepartment', 'implementingofficedepartment', 'implementingoffice', 'officedept', 'department'],
        'startDate' => ['startdate', 'schedulestartdate'],
        'completionDate' => ['completiondate', 'scheduledcompletiondate', 'schedulcompletiondate'],
        'expectedOutputs' => ['expectedoutputs'],
        'majorFinalOutput' => ['majorfinaloutput', 'mfo'],
        'performanceIndicators' => ['performanceindicators', 'pis'],
        'outputUnit' => ['outputunit', 'physicaloutputunit'],
        'ccAdaptation' => ['ccadaptation', 'climateadaptation', 'climatechangeadaptation'],
        'ccMitigation' => ['ccmitigation', 'climatemitigation', 'climatechangemitigation'],
        'ccTypologyCode' => ['cctypologycode', 'cctypology', 'climatetypologycode'],
        'status' => ['status'],
        'importWarnings' => ['importwarnings'],
        'importSourceRow' => ['importsourcerow'],
    ];
}

/** Maps a header row to canonical field => column index. Unknown headers are ignored. */
function import_map_headers(string $kind, array $header): array
{
    $map = [];
    $aliases = import_columns($kind);
    foreach ($header as $index => $cell) {
        $normalized = import_normalize_header((string)$cell);
        if ($normalized === '') {
            continue;
        }
        foreach ($aliases as $field => $names) {
            if (isset($map[$field])) {
                continue;
            }
            if (in_array($normalized, $names, true)) {
                $map[$field] = $index;
                break;
            }
        }
    }
    return $map;
}

/**
 * Validates monitoring-only updates against existing posted AIP entries. Monitoring imports are
 * deliberately additive: blank cells leave stored values alone, and dated transactions are
 * upserted by date, ObR number, and description rather than replacing the register history.
 */
function import_validate_monitoring(string $csv, array $entries): array
{
    $records = import_csv_rows($csv);
    if (count($records) < 2) {
        throw new ValidationException('The file needs a header row and at least one data row.');
    }
    if (count($records) > IMPORT_MAX_ROWS + 1) {
        throw new ValidationException('The file has more than ' . IMPORT_MAX_ROWS . ' rows; split it into smaller files.');
    }
    $header = array_shift($records) ?? [];
    $map = import_map_headers('monitoring', $header);
    $requiredColumns = ['aipRefCode', 'officeDepartment'];
    $missingColumns = array_values(array_filter($requiredColumns, static fn(string $field): bool => !isset($map[$field])));
    if ($missingColumns !== []) {
        throw new ValidationException('The PPA monitoring file must include AIP Ref Code and Implementing Office/Department columns.');
    }

    $byRef = [];
    foreach ($entries as $entry) {
        $ref = strtoupper(trim((string)($entry['aipRefCode'] ?? '')));
        if ($ref !== '') {
            $byRef[$ref] = $entry;
        }
    }
    $grouped = [];
    $rows = [];
    $hasMonitorFields = false;
    foreach ($records as $index => $cells) {
        $line = $index + 2;
        $get = static function (string $field) use ($map, $cells): string {
            return isset($map[$field]) ? trim((string)($cells[$map[$field]] ?? '')) : '';
        };
        $ref = strtoupper($get('aipRefCode'));
        $row = [
            'line' => $line,
            'sourceRow' => (string)$line,
            'aipRefCode' => $ref,
            'entryId' => null,
            'status' => 'ok',
            'action' => 'update',
            'errors' => [],
            'warnings' => [],
            'fields' => [],
            'account' => null,
        ];
        if ($ref === '') {
            $row['errors'][] = 'AIP Ref Code is required.';
        } elseif (!isset($byRef[$ref])) {
            $row['errors'][] = 'No existing PPA matches this AIP Ref Code.';
        } else {
            $entry = $byRef[$ref];
            $row['entryId'] = $entry['id'] ?? null;
            if (($entry['status'] ?? '') !== 'POSTED') {
                $row['errors'][] = 'PPA monitoring can only be imported for posted entries.';
            }
            $spreadsheetOffice = $get('officeDepartment');
            $spreadsheetOfficeCode = office_code_for_department($spreadsheetOffice);
            $entryOfficeCode = (string)($entry['officeCode'] ?? '');
            if ($entryOfficeCode === '') {
                $entryOfficeCode = office_code_for_department((string)($entry['officeDepartment'] ?? '')) ?? '';
            }
            if ($spreadsheetOffice === '' || $spreadsheetOfficeCode === null) {
                $row['errors'][] = 'Implementing Office/Department is required and must match a recognized office.';
            } elseif ($entryOfficeCode === '' || $spreadsheetOfficeCode !== $entryOfficeCode) {
                $row['errors'][] = 'Implementing Office/Department does not match the office assigned to this AIP Ref Code.';
            }
        }

        foreach (['varianceAsOf' => 'varianceAsOf', 'physicalRemarks' => 'remarks'] as $column => $field) {
            $value = $get($column);
            if ($value !== '') {
                $row['fields']['physicalPerformance'][$field] = $value;
            }
        }
        if ($row['fields']['physicalPerformance']['varianceAsOf'] ?? false) {
            if (!valid_iso_date($row['fields']['physicalPerformance']['varianceAsOf'])) {
                $row['errors'][] = 'Variance As Of must be a valid calendar date.';
            }
        }
        foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $quarter) {
            $lower = strtolower($quarter);
            foreach (['target', 'actual'] as $metric) {
                $value = $get($lower . ucfirst($metric));
                if ($value === '') {
                    continue;
                }
                if (!is_numeric(str_replace(',', '', $value)) || (float)str_replace(',', '', $value) < 0 || (float)str_replace(',', '', $value) > 1000000000) {
                    $row['errors'][] = $quarter . ' physical ' . $metric . ' must be a non-negative number.';
                    continue;
                }
                $row['fields']['physicalPerformance'][$quarter][$metric] = (float)str_replace(',', '', $value);
            }
            foreach (['released', 'obligated', 'disbursed'] as $metric) {
                $value = $get($lower . ucfirst($metric));
                if ($value === '') {
                    continue;
                }
                $amount = str_replace([',', '$', '₱', ' '], '', $value);
                if (!is_numeric($amount) || (float)$amount < 0 || (float)$amount > 1000000000000) {
                    $row['errors'][] = $quarter . ' ' . $metric . ' must be a non-negative amount.';
                    continue;
                }
                $row['fields']['budgetPerformance'][$quarter][$metric] = round((float)$amount, 2);
            }
            $accomplishment = $get($lower . 'Accomplishment');
            if ($accomplishment !== '') {
                if (!is_numeric($accomplishment) || (float)$accomplishment < 0 || (float)$accomplishment > 100) {
                    $row['errors'][] = $quarter . ' accomplishment must be between 0 and 100.';
                } else {
                    $row['fields']['budgetPerformance'][$quarter]['accomplishment'] = (float)$accomplishment;
                }
            }
            foreach (['remarks', 'checkNumber', 'proofOfPayment'] as $textField) {
                $value = $get($lower . ucfirst($textField));
                if ($value === '') {
                    continue;
                }
                if ($textField === 'proofOfPayment') {
                    $normalized = strtolower($value);
                    if (!in_array($normalized, ['yes', 'no', 'true', 'false', '1', '0'], true)) {
                        $row['errors'][] = $quarter . ' proof of payment must be Yes or No.';
                    } else {
                        $row['fields']['budgetPerformance'][$quarter][$textField] = in_array($normalized, ['yes', 'true', '1'], true);
                    }
                } elseif (strlen($value) > ($textField === 'remarks' ? 1000 : 80)) {
                    $row['errors'][] = $quarter . ' ' . $textField . ' is too long.';
                } else {
                    $row['fields']['budgetPerformance'][$quarter][$textField] = $value;
                }
            }
        }

        $accountCode = $get('accountCode');
        $expense = $get('accountExpense');
        $obligationDate = $get('obligationDate');
        $obreNumber = $get('obreNumber');
        $obligationDescription = $get('obligationDescription');
        $obligationAmount = $get('obligationAmount');
        $hasAccountContent = $accountCode !== '' || $expense !== '' || $obligationDate !== '' || $obreNumber !== '' || $obligationDescription !== '' || $obligationAmount !== '';
        $account = null;
        if ($hasAccountContent) {
            if ($accountCode === '' || $expense === '') {
                $row['errors'][] = 'Account Code and Object of Expenditure are both required for account-code data.';
            } else {
                $account = ['accountCode' => $accountCode, 'expense' => $expense, 'quarterlyPlan' => [], 'obligation' => null];
                foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $quarter) {
                    $value = $get(strtolower($quarter) . 'Plan');
                    if ($value === '') {
                        continue;
                    }
                    $amount = str_replace([',', '$', '₱', ' '], '', $value);
                    if (!is_numeric($amount) || (float)$amount < 0 || (float)$amount > 1000000000000) {
                        $row['errors'][] = $quarter . ' account plan must be a non-negative amount.';
                    } else {
                        $account['quarterlyPlan'][$quarter] = round((float)$amount, 2);
                    }
                }
                $transactionParts = [$obligationDate, $obreNumber, $obligationDescription, $obligationAmount];
                if (count(array_filter($transactionParts, static fn(string $part): bool => $part !== '')) > 0) {
                    if ($obligationDate === '' || !valid_iso_date($obligationDate) || $obligationDescription === '' || $obligationAmount === '') {
                        $row['errors'][] = 'Each dated obligation needs a valid date, description, and amount.';
                    } else {
                        $amount = str_replace([',', '$', '₱', ' '], '', $obligationAmount);
                        if (!is_numeric($amount) || (float)$amount <= 0 || (float)$amount > 1000000000000) {
                            $row['errors'][] = 'Obligation amount must be greater than zero.';
                        } else {
                            $account['obligation'] = [
                                'date' => $obligationDate,
                                'obreNumber' => $obreNumber,
                                'description' => $obligationDescription,
                                'amount' => round((float)$amount, 2),
                            ];
                        }
                    }
                }
                $row['account'] = $account;
            }
        }
        if ($row['fields'] !== [] || $account !== null) {
            $hasMonitorFields = true;
        }
        if ($row['errors'] !== []) {
            $row['status'] = 'error';
            $row['action'] = 'skip';
        } else {
            $grouped[$ref][] = $row;
        }
        $rows[] = $row;
    }
    if (!$hasMonitorFields && $rows !== []) {
        foreach ($rows as &$row) {
            $row['errors'][] = 'No monitoring fields or account-code data were supplied.';
            $row['status'] = 'error';
            $row['action'] = 'skip';
        }
        unset($row);
    }

    $updates = [];
    foreach ($grouped as $ref => $groupRows) {
        if (!isset($byRef[$ref])) {
            continue;
        }
        $entry = $byRef[$ref];
        $combinedFields = [];
        $accounts = [];
        $conflicts = [];
        foreach ($groupRows as $groupRow) {
            foreach ($groupRow['fields'] as $field => $value) {
                if (!is_array($value)) {
                    if (isset($combinedFields[$field]) && $combinedFields[$field] !== $value) {
                        $conflicts[] = 'Rows for the same PPA contain conflicting ' . $field . ' values.';
                    } else {
                        $combinedFields[$field] = $value;
                    }
                    continue;
                }
                foreach ($value as $quarter => $quarterValues) {
                    if (!is_array($quarterValues)) {
                        if (isset($combinedFields[$field][$quarter]) && $combinedFields[$field][$quarter] !== $quarterValues) {
                            $conflicts[] = 'Rows for the same PPA contain conflicting ' . $field . ' values.';
                        } else {
                            $combinedFields[$field][$quarter] = $quarterValues;
                        }
                        continue;
                    }
                    foreach ($quarterValues as $metric => $metricValue) {
                        if (isset($combinedFields[$field][$quarter][$metric]) && $combinedFields[$field][$quarter][$metric] !== $metricValue) {
                            $conflicts[] = 'Rows for the same PPA contain conflicting ' . $field . ' values.';
                        } else {
                            $combinedFields[$field][$quarter][$metric] = $metricValue;
                        }
                    }
                }
            }
            if ($groupRow['account'] !== null) {
                $accountKey = strtoupper(trim($groupRow['account']['accountCode'])) . "\0" . strtolower(trim($groupRow['account']['expense']));
                if (!isset($accounts[$accountKey])) {
                    $accounts[$accountKey] = $groupRow['account'];
                    $accounts[$accountKey]['obligations'] = [];
                } else {
                    foreach ($groupRow['account']['quarterlyPlan'] as $quarter => $value) {
                        if (isset($accounts[$accountKey]['quarterlyPlan'][$quarter]) && $accounts[$accountKey]['quarterlyPlan'][$quarter] !== $value) {
                            $conflicts[] = 'Repeated account rows contain conflicting ' . $quarter . ' plan values.';
                        } else {
                            $accounts[$accountKey]['quarterlyPlan'][$quarter] = $value;
                        }
                    }
                }
                if ($groupRow['account']['obligation'] !== null) {
                    $accounts[$accountKey]['obligations'][] = $groupRow['account']['obligation'];
                }
            }
        }
        $updated = $entry;
        foreach ($combinedFields as $field => $value) {
            if ($field === 'physicalPerformance') {
                $current = $updated['physicalPerformance'] ?? ['varianceAsOf' => '', 'remarks' => ''];
                $current = array_merge(['varianceAsOf' => '', 'remarks' => ''], $current);
                foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $quarter) {
                    $current[$quarter] = array_merge(['target' => 0, 'actual' => 0], $current[$quarter] ?? [], $value[$quarter] ?? []);
                    foreach (['varianceAsOf', 'remarks'] as $metadata) {
                        if (isset($value[$metadata])) {
                            $current[$metadata] = $value[$metadata];
                        }
                    }
                }
                $updated['physicalPerformance'] = $current;
            } elseif ($field === 'budgetPerformance') {
                $current = $updated['budgetPerformance'] ?? [];
                foreach (['Q1', 'Q2', 'Q3', 'Q4'] as $quarter) {
                    $current[$quarter] = array_merge([
                        'released' => 0, 'obligated' => 0, 'disbursed' => 0, 'accomplishment' => 0,
                        'remarks' => '', 'checkNumber' => '', 'proofOfPayment' => false,
                    ], $current[$quarter] ?? [], $value[$quarter] ?? []);
                }
                $updated['budgetPerformance'] = $current;
            }
        }
        foreach ($accounts as $account) {
            $indexKey = null;
            foreach (($updated['cpdoRegister']['indexes'] ?? []) as $key => $index) {
                if (strtoupper(trim((string)($index['accountCode'] ?? ''))) === strtoupper(trim($account['accountCode']))
                    && strtolower(trim((string)($index['expense'] ?? ''))) === strtolower(trim($account['expense']))) {
                    $indexKey = $key;
                    break;
                }
            }
            if ($indexKey === null) {
                $conflicts[] = 'Account Code and Object of Expenditure do not match an existing linked register line.';
                continue;
            }
            $index =& $updated['cpdoRegister']['indexes'][$indexKey];
            if ($account['quarterlyPlan'] !== []) {
                $index['quarterlyPlan'] = array_merge(['Q1' => 0, 'Q2' => 0, 'Q3' => 0, 'Q4' => 0], $index['quarterlyPlan'] ?? [], $account['quarterlyPlan']);
            }
            foreach ($account['obligations'] ?? ($account['obligation'] === null ? [] : [$account['obligation']]) as $obligation) {
                $match = null;
                foreach (($index['obligations'] ?? []) as $transactionKey => $existing) {
                    if (($existing['date'] ?? '') === $obligation['date']
                        && strtoupper(trim((string)($existing['obreNumber'] ?? ''))) === strtoupper(trim($obligation['obreNumber']))
                        && strtolower(trim((string)($existing['description'] ?? ''))) === strtolower(trim($obligation['description']))) {
                        $match = $transactionKey;
                        break;
                    }
                }
                if ($match === null) {
                    $index['obligations'][] = $obligation;
                } else {
                    $index['obligations'][$match]['amount'] = $obligation['amount'];
                }
            }
            unset($index);
        }
        if ((isset($updated['budgetPerformance']) && !valid_budget_performance($updated['budgetPerformance']))
            || (isset($updated['physicalPerformance']) && !valid_physical_performance($updated['physicalPerformance']))
            || (isset($updated['cpdoRegister']) && !valid_cpdo_register($updated['cpdoRegister'], $updated))) {
            $conflicts[] = 'The combined monitoring updates violate quarterly performance or linked-register limits.';
        }
        if ($conflicts !== []) {
            foreach ($rows as &$row) {
                if ($row['aipRefCode'] === $ref && $row['status'] !== 'error') {
                    $row['errors'] = array_values(array_unique(array_merge($row['errors'], $conflicts)));
                    $row['status'] = 'error';
                    $row['action'] = 'skip';
                }
            }
            unset($row);
        } else {
            $updates[(string)$entry['id']] = [
                'entry' => $updated,
                'revision' => (int)($entry['revision'] ?? 0),
            ];
        }
    }

    $summary = ['rows' => count($rows), 'error' => 0, 'warn' => 0, 'skip' => 0];
    foreach ($rows as $row) {
        if ($row['status'] === 'error') {
            $summary['error']++;
        } elseif ($row['status'] === 'warn') {
            $summary['warn']++;
        }
        if ($row['action'] === 'skip' && $row['status'] !== 'error') {
            $summary['skip']++;
        }
    }
    return ['kind' => 'monitoring', 'headerMap' => $map, 'rows' => $rows, 'summary' => $summary, 'updates' => $updates];
}

function import_amount(string $value): float
{
    $clean = preg_replace('/[^0-9.\-]/', '', $value) ?? '';
    if ($clean === '' || !is_numeric($clean)) {
        return 0.0;
    }
    return round((float)$clean, 2);
}

/**
 * Parses and validates an import file. Never writes.
 *
 * @return array{kind:string,hash:string,headerMap:array,rows:array,summary:array,totals:array}
 */
function import_validate(string $kind, string $csv, array $existingRefCodes = [], array $postedAipRefs = [], bool $allowUnassignedOffice = false, bool $alreadyApproved = false, array $postedAipEntries = [], string $duplicateMode = 'skip'): array
{
    if ($kind === 'monitoring') {
        if ($alreadyApproved) {
            throw new ValidationException('Only AIP entries can be marked as already approved.');
        }
        $csv = import_normalize_source($kind, $csv, $postedAipEntries);
        $result = import_validate_monitoring($csv, $postedAipEntries);
        $revisionFingerprint = [];
        foreach ($result['updates'] as $entryId => $change) {
            $revisionFingerprint[$entryId] = (int)$change['revision'];
        }
        ksort($revisionFingerprint);
        $result['revisionHash'] = hash('sha256', json_encode($revisionFingerprint, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        $result['hash'] = hash('sha256', $csv . "\0" . $result['revisionHash']);
        $result['normalizedCsv'] = $csv;
        return $result;
    }
    if (!in_array($kind, ['aip', 'budget'], true)) {
        throw new ValidationException('Unknown import kind.');
    }
    // Only `skip` is built: two AIPs sharing a reference code would make every picker and filter
    // that keys on it ambiguous. The parameter exists so the mode is carried by the preview hash
    // and named in the audit trail, and so a future policy is a deliberate addition.
    if ($duplicateMode !== 'skip') {
        throw new ValidationException('That duplicate mode is not available. Duplicate rows are skipped.', 422);
    }
    if ($alreadyApproved && $kind !== 'aip') {
        throw new ValidationException('Only AIP entries can be marked as already approved.');
    }
    $csv = import_normalize_source($kind, $csv);
    $table = import_csv_rows($csv);
    if (count($table) < 2) {
        throw new ValidationException('The file needs a header row and at least one data row.');
    }
    if (count($table) > IMPORT_MAX_ROWS + 1) {
        throw new ValidationException('The file has more than ' . IMPORT_MAX_ROWS . ' rows; split it into smaller files.');
    }
    $header = array_map(static fn($cell) => (string)$cell, $table[0]);
    $map = import_map_headers($kind, $header);
    $required = $kind === 'budget'
        ? ['aipRefCode', 'description', 'fundingSource', 'psAmount', 'mooeAmount', 'feAmount', 'coAmount']
        : ['ppaDescription', 'officeDepartment', 'startDate', 'completionDate', 'expectedOutputs', 'fundingSource', 'psAmount', 'mooeAmount', 'feAmount', 'coAmount', 'ccAdaptation', 'ccMitigation'];
    $missing = array_values(array_diff($required, array_keys($map)));
    if ($missing !== []) {
        throw new ValidationException('The file is missing required columns: ' . implode(', ', $missing) . '.');
    }

    $existing = [];
    foreach ($existingRefCodes as $code) {
        $existing[strtoupper(trim((string)$code))] = true;
    }
    $posted = [];
    foreach ($postedAipRefs as $code) {
        $posted[strtoupper(trim((string)$code))] = true;
    }

    $rows = [];
    $summary = ['rows' => 0, 'ok' => 0, 'warn' => 0, 'error' => 0, 'create' => 0, 'update' => 0, 'register' => 0, 'office' => 0, 'skip' => 0, 'duplicate' => 0];
    $totals = ['ps' => 0.0, 'mooe' => 0.0, 'fe' => 0.0, 'co' => 0.0, 'total' => 0.0];
    $seenRefs = [];
        $duplicate = null;
    $reservedRefs = $existing + $posted;
    $fileFingerprint = hash('sha256', $csv);
    $plannedRegisters = [];
    $plannedOfficeSources = [];

    $value = static function (array $cells, array $map, string $field, string $default = ''): string {
        return isset($map[$field]) ? trim((string)($cells[$map[$field]] ?? '')) : $default;
    };
    $plannedBudgetRefs = [];
    if ($kind === 'budget') {
        foreach (array_slice($table, 1) as $cells) {
            $rowAction = strtolower($value($cells, $map, 'importAction', 'budget'));
            $rowRef = strtoupper($value($cells, $map, 'aipRefCode'));
            if ($rowAction === 'budget' && $rowRef !== '' && isset($posted[$rowRef])) {
                $plannedBudgetRefs[$rowRef] = true;
            }
        }
    }

    for ($line = 1; $line < count($table); $line++) {
        $cells = $table[$line];
        if (array_filter($cells, static fn($cell) => trim((string)$cell) !== '') === []) {
            continue; // skip a blank line
        }
        $summary['rows']++;
        $errors = [];
        $warnings = [];
        $action = 'create';
        $importWarnings = $value($cells, $map, 'importWarnings');
        if ($importWarnings !== '') {
            $warnings[] = $importWarnings;
        }

        $sourceRow = $value($cells, $map, 'importSourceRow');
        $refCode = strtoupper($value($cells, $map, 'aipRefCode'));
        $importAction = strtolower($value($cells, $map, 'importAction', 'budget'));
        $isRegisterImport = $kind === 'budget' && $importAction === 'register';
        $isOfficeBudgetImport = $kind === 'budget' && $importAction === 'office';
        $duplicate = null;
        $generatedRefCode = false;
        if ($kind === 'aip' && $refCode === '') {
            // The number belongs to an office, so a blank code is numbered at commit, when the
            // office has been validated and the row is about to be written. The placeholder only
            // keeps the rows of this preview distinct.
            $seed = $sourceRow === '' ? (string)($line + 1) : $sourceRow;
            $attempt = 0;
            do {
                $refCode = 'AUTO-' . strtoupper(substr(hash('sha256', $fileFingerprint . ':' . $seed . ':' . $attempt), 0, 16));
                $attempt++;
            } while (isset($reservedRefs[$refCode]) || isset($seenRefs[$refCode]));
            $generatedRefCode = true;
            $warnings[] = 'AIP reference code was blank; the next number for the implementing office is assigned when the import is committed.';
        }
        if ($kind === 'aip' && $refCode === '') {
            $errors[] = 'Missing AIP reference code.';
        } elseif ($kind === 'aip' && isset($seenRefs[$refCode])) {
            $duplicate = 'Duplicate AIP reference code within this file (also on ' . $seenRefs[$refCode] . ').';
        } elseif ($kind === 'aip' && isset($existing[$refCode])) {
            $duplicate = 'An AIP with this reference code already exists in this fiscal year.';
        } elseif ($kind === 'aip') {
            $seenRefs[$refCode] = $sourceRow === '' ? 'line ' . ($line + 1) : 'workbook row ' . $sourceRow;
        }

        $amounts = [
            'psAmount' => import_amount($value($cells, $map, 'psAmount', '0')),
            'mooeAmount' => import_amount($value($cells, $map, 'mooeAmount', '0')),
            'feAmount' => import_amount($value($cells, $map, 'feAmount', '0')),
            'coAmount' => import_amount($value($cells, $map, 'coAmount', '0')),
        ];

        if ($kind === 'aip') {
            $status = strtoupper($value($cells, $map, 'status', 'DRAFT'));
            if (!in_array($status, aip_entry_statuses(), true)) {
                $status = 'DRAFT';
                $warnings[] = 'Unrecognised status; defaulted to DRAFT.';
            }
            if ($alreadyApproved && !isset($existing[$refCode])) {
                $status = 'POSTED';
                $warnings[] = 'Will be imported as already approved and posted.';
            }
            $entry = [
                'id' => 'import-row-' . $line,
                'aipRefCode' => $refCode,
                'ppaDescription' => $value($cells, $map, 'ppaDescription'),
                'officeDepartment' => $value($cells, $map, 'officeDepartment'),
                'startDate' => $value($cells, $map, 'startDate'),
                'completionDate' => $value($cells, $map, 'completionDate'),
                'expectedOutputs' => $value($cells, $map, 'expectedOutputs'),
                'majorFinalOutput' => $value($cells, $map, 'majorFinalOutput'),
                'performanceIndicators' => $value($cells, $map, 'performanceIndicators'),
                'outputUnit' => $value($cells, $map, 'outputUnit'),
                'fundingSource' => $value($cells, $map, 'fundingSource'),
                'ccAdaptation' => import_amount($value($cells, $map, 'ccAdaptation', '0')),
                'ccMitigation' => import_amount($value($cells, $map, 'ccMitigation', '0')),
                'ccTypologyCode' => $value($cells, $map, 'ccTypologyCode') === '' ? 'N/A' : $value($cells, $map, 'ccTypologyCode'),
                'status' => $status,
                ...$amounts,
            ];
            $officeDepartment = trim((string)$entry['officeDepartment']);
            if ($officeDepartment !== '' && office_code_for_department($officeDepartment) === null) {
                $message = 'Implementing office "' . substr($officeDepartment, 0, 120) . '" is not in the official office list.';
                if ($allowUnassignedOffice && !isset($existing[$refCode])) {
                    $warnings[] = $message . ' It will be imported without an office assignment and must be assigned by an administrator before an encoder can edit it.';
                } else {
                    $errors[] = $message;
                }
            }
            try {
                validate_entry_payload($entry, true);
            } catch (ValidationException $exception) {
                $errors[] = $exception->getMessage();
            }
        } else {
            $description = $value($cells, $map, 'description');
            $funding = $value($cells, $map, 'fundingSource');
            if ($importAction === 'skip') {
                $action = 'skip';
            } elseif ($isOfficeBudgetImport) {
                $office = $value($cells, $map, 'office');
                $officeName = import_budget_office_name($office);
                $expense = $value($cells, $map, 'expenseName', $description);
                $accountCode = $value($cells, $map, 'accountCode');
                $category = $value($cells, $map, 'registerCategory');
                $appropriation = import_amount($value($cells, $map, 'appropriation'));
                $sourceSheet = $value($cells, $map, 'importSourceSheet');
                $officeSourceRow = $value($cells, $map, 'importSourceRow');
                if ($officeName === 'Unassigned office') {
                    $sourceLabel = $office === '' ? 'blank' : '"' . substr($office, 0, 120) . '"';
                    $warnings[] = 'Source office ' . $sourceLabel . ' is not in the official office list; this line will be imported under Unassigned office.';
                }
                if ($expense === '' || strlen($expense) > 240) {
                    $errors[] = 'Office appropriation descriptions must contain 1 to 240 characters.';
                } elseif ($sourceSheet === '' || $officeSourceRow === '' || strlen($sourceSheet) > 160 || strlen($officeSourceRow) > 40) {
                    $errors[] = 'Office appropriations need a valid source sheet and workbook row for safe repeat imports.';
                } elseif (strlen($accountCode) > 80) {
                    $errors[] = 'Account codes must contain 80 characters or fewer.';
                } elseif ($funding !== '' && !in_array($funding, aip_funding_sources(), true)) {
                    $errors[] = 'Choose a valid funding source.';
                } elseif (!in_array($category, ['psAmount', 'mooeAmount', 'feAmount', 'coAmount'], true)) {
                    $action = 'skip';
                    $warnings[] = 'Skipped: the FY 2026 amount could not be assigned to a supported category from its account code or section.';
                } elseif ($appropriation <= 0) {
                    $errors[] = 'Appropriation amounts must be greater than zero.';
                } else {
                    $sourceKey = hash('sha256', $sourceSheet . '|' . $officeSourceRow);
                    if (isset($plannedOfficeSources[$sourceKey])) {
                        $errors[] = 'This office appropriation source row appears more than once in the file.';
                    } else {
                        $plannedOfficeSources[$sourceKey] = true;
                        $action = 'office';
                        $amounts[$category] = $appropriation;
                    }
                }
            } elseif ($isRegisterImport) {
                $office = $value($cells, $map, 'office');
                $expense = $value($cells, $map, 'expenseName', $description);
                $accountCode = $value($cells, $map, 'accountCode');
                $category = $value($cells, $map, 'registerCategory');
                $appropriation = import_amount($value($cells, $map, 'appropriation'));
                $officeCode = import_budget_office_code($office);
                $matches = [];
                if ($officeCode !== null) {
                    foreach ($postedAipEntries as $entry) {
                        if (($entry['status'] ?? '') !== 'POSTED'
                            || (string)($entry['officeCode'] ?? '') !== $officeCode
                            || import_normalize_description((string)($entry['ppaDescription'] ?? '')) !== import_normalize_description($expense)) {
                            continue;
                        }
                        $matches[] = $entry;
                    }
                }
                if ($officeCode === null) {
                    $action = 'skip';
                    $warnings[] = 'Skipped: source office "' . substr($office, 0, 120) . '" could not be resolved to one official office.';
                } elseif (count($matches) !== 1) {
                    $action = 'skip';
                    $warnings[] = count($matches) === 0
                        ? 'Skipped: no POSTED AIP has this exact project description in the same office.'
                        : 'Skipped: more than one POSTED AIP has this exact project description in the same office.';
                } else {
                    $entry = $matches[0];
                    $refCode = strtoupper((string)($entry['aipRefCode'] ?? ''));
                    $action = 'register';
                    if (empty($entry['hasLinkedBudget']) && !isset($plannedBudgetRefs[$refCode])) {
                        $action = 'skip';
                        $warnings[] = 'Skipped: the matched AIP has no linked Executive Budget entry and none will be added by this import.';
                    } elseif (strlen($expense) > 240 || $expense === '') {
                        $errors[] = 'Expense names must contain 1 to 240 characters.';
                    } elseif ($accountCode === '' || strlen($accountCode) > 80) {
                        $errors[] = 'The account code must contain 1 to 80 characters.';
                    } elseif (!in_array($category, ['psAmount', 'mooeAmount', 'feAmount', 'coAmount'], true)) {
                        $action = 'skip';
                        $warnings[] = 'Skipped: the FY 2026 amount could not be assigned to a supported category from its account code or section.';
                    } elseif ($appropriation <= 0) {
                        $errors[] = 'Appropriation amounts must be greater than zero.';
                    } else {
                        $sourceSheet = $value($cells, $map, 'importSourceSheet');
                        $sourceKey = 'executive-budget:' . hash('sha256', $sourceSheet . '|' . $sourceRow);
                        $aipId = (string)($entry['id'] ?? '');
                        if (!isset($plannedRegisters[$aipId])) {
                            $plannedRegisters[$aipId] = is_array($entry['cpdoRegister'] ?? null)
                                ? $entry['cpdoRegister']
                                : ['indexes' => []];
                        }
                        $indexes = $plannedRegisters[$aipId]['indexes'];
                        $existingIndex = null;
                        foreach ($indexes as $index => $candidate) {
                            if (($candidate['source'] ?? '') === $sourceKey) {
                                $existingIndex = $index;
                                break;
                            }
                        }
                        $indexData = [
                            'accountCode' => $accountCode,
                            'expense' => $expense,
                            'category' => $category,
                            'appropriation' => $appropriation,
                            'adjustments' => $existingIndex === null ? [] : ($indexes[$existingIndex]['adjustments'] ?? []),
                            'obligations' => $existingIndex === null ? [] : ($indexes[$existingIndex]['obligations'] ?? []),
                            'source' => $sourceKey,
                        ];
                        if ($existingIndex === null) {
                            $indexes[] = $indexData;
                        } else {
                            $indexes[$existingIndex] = $indexData;
                        }
                        $candidateRegister = ['indexes' => $indexes];
                        if (!valid_cpdo_register($candidateRegister, $entry)) {
                            $errors[] = 'The imported appropriation exceeds the AIP category budget or the CPDO register index limit.';
                        } else {
                            $plannedRegisters[$aipId] = $candidateRegister;
                            $amounts[$category] = $appropriation;
                        }
                    }
                }
            } else {
                if ($importAction !== '' && $importAction !== 'budget') {
                    $errors[] = 'Unknown budget import action.';
                }
                if (strlen($description) > 240) {
                    $errors[] = 'Enter a budget description of 240 characters or fewer.';
                }
                if ($funding !== '' && !in_array($funding, aip_funding_sources(), true)) {
                    $errors[] = 'Choose a valid funding source.';
                }
                if ($refCode === '') {
                    $errors[] = 'A budget row needs an AIP reference code so it can be linked to a posted AIP.';
                } elseif (!isset($posted[$refCode])) {
                    $errors[] = 'No posted AIP matches this reference code.';
                }
                $remarks = $value($cells, $map, 'remarks');
                if (strlen($remarks) > 1000) {
                    $errors[] = 'Remarks must be 1000 characters or fewer.';
                }
            }
        }

        foreach ($amounts as $amount) {
            if ($amount < 0) {
                $errors[] = 'Amounts cannot be negative.';
                break;
            }
        }

        if ($duplicate !== null) {
            // A duplicate is a skip, never an error: the rest of the file still imports, and the
            // row is named in the result so the user can see exactly what was not written.
            $action = 'skip';
            // Nothing is written for this row, so nothing about it can block the file.
            $errors = [];
            $warnings[] = $duplicate . ' This row will be skipped.';
            $summary['duplicate']++;
        }
        $status = $errors === [] ? ($warnings === [] ? 'ok' : 'warn') : 'error';
        $summary[$status]++;
        if ($action === 'skip') {
            $summary['skip']++;
        } elseif ($status !== 'error') {
            $summary[$action]++;
        }
        if ($status !== 'error' && $action !== 'skip') {
            $totals['ps'] += $amounts['psAmount'];
            $totals['mooe'] += $amounts['mooeAmount'];
            $totals['fe'] += $amounts['feAmount'];
            $totals['co'] += $amounts['coAmount'];
        }
        $rows[] = [
            'line' => $line + 1,
            'sourceRow' => $sourceRow,
            'aipRefCode' => $refCode,
            'aipEntryId' => isset($entry) && $isRegisterImport && $action === 'register' ? (string)($entry['id'] ?? '') : null,
            'status' => $status,
            'action' => $action,
            'generatedRefCode' => $generatedRefCode,
            'duplicate' => $duplicate,
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    $totals['total'] = $totals['ps'] + $totals['mooe'] + $totals['fe'] + $totals['co'];

    return [
        'kind' => $kind,
        'hash' => hash('sha256', $csv . "\0duplicateMode:" . $duplicateMode),
        'duplicateMode' => $duplicateMode,
        'normalizedCsv' => $csv,
        'headerMap' => $map,
        'rows' => $rows,
        'summary' => $summary,
        'totals' => $totals,
    ];
}
