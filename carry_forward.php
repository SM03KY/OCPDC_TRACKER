<?php

declare(strict_types=1);

/**
 * Carrying a finished year's posted program into another fiscal year, as drafts.
 *
 * Requirement: once a year's program is finished, the next year's AIP starts from it -- a planner
 * adjusts last year's projects rather than retyping them. This module owns the decisions that
 * make up a carry: which fields of a posted row travel, which belong to the year that produced
 * them and are left behind, how a schedule is re-based on the year it lands in, and which rows
 * cannot be carried at all. It is pure: the caller supplies the source rows, the reference codes
 * the target year already uses and the draft identifier. Nothing here opens a database.
 *
 * The unit of the carry is the *posted* row. A draft, a submission still under review, a returned
 * or a rejected entry is not the finished program -- and a second copy of someone's working draft
 * in another year would be a surprise rather than a head start -- so those stay where they are.
 *
 * The write itself -- the row, its audit trail and its change-feed event -- is
 * `store_carry_forward()` in ledger_store.php, which calls the plan built here.
 */

require_once __DIR__ . '/exceptions.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/offices.php';

/**
 * The fields a carried draft takes from the posted row.
 *
 * The program itself: its reference code, title, office, schedule, outputs, indicators, fund
 * source and amounts -- and the quarterly plan, which has to add up to those amounts, so carrying
 * both is what keeps the draft consistent.
 *
 * This list is also what a new field has to be added to. `tests/run.php` pins that it stays equal
 * to `entry_content_fields()` plus the plan, so a field added to the AIP cannot be silently
 * dropped from next year's drafts.
 */
function carry_forward_program_fields(): array
{
    return [
        'aipRefCode', 'ppaDescription', 'officeDepartment', 'startDate', 'completionDate',
        'expectedOutputs', 'majorFinalOutput', 'performanceIndicators', 'outputUnit',
        'fundingSource', 'psAmount', 'mooeAmount', 'feAmount', 'coAmount',
        'ccAdaptation', 'ccMitigation', 'ccTypologyCode',
        'budgetPlan',
    ];
}

/** Why a posted row was not carried. The labels are what a planner is shown. */
function carry_forward_skip_reasons(): array
{
    return [
        'not_posted' => 'not part of the year\'s posted program',
        'already_in_year' => 'the year already holds this reference code',
        'unknown_office' => 'its implementing office is not in the official list',
        'invalid' => 'it does not validate as an AIP',
    ];
}

/**
 * Moves a schedule date onto the year the program is carried into.
 *
 * A project that ran January to June runs January to June again: the calendar year is moved by the
 * distance between the two fiscal years and the month and day are kept, so the schedule keeps both
 * its shape and its relationship to the program year. A 29 February is clamped to the last day of
 * February when the year it lands in has none, so a leap-day schedule stays inside its month
 * rather than rolling into March. A date that is not a calendar date at all -- or one whose year
 * would leave the four-digit range -- is left untouched, and the draft's validation decides what
 * to do with it rather than this function inventing a value.
 */
function carry_forward_shift_date(string $date, int $deltaYears): string
{
    if ($deltaYears === 0 || !valid_iso_date($date)) {
        return $date;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $date));
    $year += $deltaYears;
    if ($year < 1000 || $year > 9999) {
        return $date;
    }
    $lastDay = (int)date('t', (int)mktime(0, 0, 0, $month, 1, $year));
    return sprintf('%04d-%02d-%02d', $year, $month, min($day, $lastDay));
}

/**
 * Builds the draft a posted row becomes in the target year.
 *
 * What travels is the program (see carry_forward_program_fields()), with its schedule re-based on
 * the new year. What is left behind belongs to the year that produced it: the review state becomes
 * DRAFT, the approval (`approvedBy`), the administrator remarks, the quarterly performance actuals
 * and the CPDO obligation register all stay with the finished year, and the draft is authored by
 * the account that carried it (set by the store, which knows who is asking).
 *
 * A field absent from the source is left absent rather than invented, so validation -- not this
 * function -- decides whether a carried row is complete enough to store.
 */
function carry_forward_draft(array $source, int $fromYear, int $toYear, string $id): array
{
    $draft = ['id' => $id, 'status' => 'DRAFT'];
    foreach (carry_forward_program_fields() as $field) {
        if (array_key_exists($field, $source)) {
            $draft[$field] = $source[$field];
        }
    }
    $delta = $toYear - $fromYear;
    foreach (['startDate', 'completionDate'] as $dateField) {
        if (isset($draft[$dateField]) && is_string($draft[$dateField])) {
            $draft[$dateField] = carry_forward_shift_date($draft[$dateField], $delta);
        }
    }
    return $draft;
}

/**
 * The drafts a source year's rows become in the target year, and the rows that stay behind.
 *
 * `$targetRefCodes` are the reference codes the target year already uses: a code already taken
 * there is skipped rather than duplicated, which is what makes running the carry twice safe -- the
 * second run adds nothing. Reference codes are unique within a year and not across years, so a
 * carried row keeps its code; that is what makes it recognisable as the same program.
 *
 * Returns `carried` (each entry with the id it came from, its reference code, the office code the
 * draft is scoped to, and the draft payload) and `skipped` (the id, the code and why). A row that
 * does not validate as an AIP is skipped with the validators' own message rather than being stored
 * broken or failing the whole carry.
 *
 * @return array{carried: list<array{sourceId: string, refCode: string, officeCode: string, entry: array}>, skipped: list<array{sourceId: string, refCode: string, reason: string, message: string}>}
 */
function carry_forward_plan(array $sourceEntries, int $fromYear, int $toYear, array $targetRefCodes = []): array
{
    $used = [];
    foreach ($targetRefCodes as $code) {
        if (is_string($code) && trim($code) !== '') {
            $used[strtoupper(trim($code))] = true;
        }
    }
    $carried = [];
    $skipped = [];
    foreach ($sourceEntries as $source) {
        if (!is_array($source)) {
            continue;
        }
        $sourceId = (string)($source['id'] ?? '');
        $refCode = strtoupper(trim((string)($source['aipRefCode'] ?? '')));
        $skip = static function (string $reason, string $message) use (&$skipped, $sourceId, $refCode): void {
            $skipped[] = ['sourceId' => $sourceId, 'refCode' => $refCode, 'reason' => $reason, 'message' => $message];
        };

        if (strtoupper((string)($source['status'] ?? '')) !== 'POSTED') {
            $skip('not_posted', 'Only the year\'s posted program is carried forward.');
            continue;
        }
        if ($refCode !== '' && isset($used[$refCode])) {
            $skip('already_in_year', aip_fiscal_year_label($toYear) . ' already holds ' . $refCode . '.');
            continue;
        }
        $officeCode = office_code_for_department((string)($source['officeDepartment'] ?? ''));
        if ($officeCode === null) {
            $skip('unknown_office', 'Its implementing office is not in the official office list, so the draft could not be scoped to a department.');
            continue;
        }
        $entry = carry_forward_draft($source, $fromYear, $toYear, 'aip-' . bin2hex(random_bytes(12)));
        try {
            validate_entry_payload($entry);
        } catch (ValidationException $exception) {
            $skip('invalid', $exception->getMessage());
            continue;
        }
        $carried[] = ['sourceId' => $sourceId, 'refCode' => $refCode, 'officeCode' => $officeCode, 'entry' => $entry];
        if ($refCode !== '') {
            // Two rows in one year cannot share a code, but the target must not be handed a
            // duplicate either if a year somehow holds one.
            $used[$refCode] = true;
        }
    }
    return ['carried' => $carried, 'skipped' => $skipped];
}
