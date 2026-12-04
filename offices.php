<?php

declare(strict_types=1);

/**
 * The canonical 29-office list.
 *
 * Sheet acronyms and office titles follow the supplied office/acronym workbook; AIP reference
 * acronyms are kept separately as explicit resolver aliases below.
 *
 * A ledger row's implementing office is free text (the AIP form and the bulk import both send
 * a name), so this module is what turns that text into a stable `office_code`. The code -- not
 * the display name -- is what scopes a department encoder to their own office, which means a
 * typo in an office title would silently detach a row from its encoder. Matching is therefore
 * generous on the way in and refuses to guess when the input is ambiguous.
 */

/** @return list<array{code:string,name:string,sector:string}> */
function aip_offices(): array
{
    $offices = [
        ['code' => 'CMO', 'name' => 'Office of the City Mayor', 'sector' => 'General Public'],
        ['code' => 'OCVM.SP', 'name' => 'Office of the City Vice-Mayor & Sangguniang Panlungsod', 'sector' => 'General Public'],
        ['code' => 'OSS', 'name' => 'Office of the Secretary to the Sanggunian', 'sector' => 'General Public'],
        ['code' => 'CAdmin', 'name' => 'Office of the City Administrator', 'sector' => 'General Public'],
        ['code' => 'OCHRMO', 'name' => 'Office of the City Human Resources Management Officer', 'sector' => 'General Public'],
        ['code' => 'CPDO', 'name' => 'Office of the City Planning and Development Coordinator', 'sector' => 'General Public'],
        ['code' => 'OCBO', 'name' => 'Office of the City Budget Officer', 'sector' => 'General Public'],
        ['code' => 'OCT', 'name' => 'Office of the City Treasurer', 'sector' => 'General Public'],
        ['code' => 'OAcct', 'name' => 'Office of the City Accountant', 'sector' => 'General Public'],
        ['code' => 'OCCR', 'name' => 'Office of the City Civil Registrar', 'sector' => 'General Public'],
        ['code' => 'OCGSO', 'name' => 'Office of the City General Services Officer', 'sector' => 'General Public'],
        ['code' => 'OCAss', 'name' => 'Office of the City Assessor', 'sector' => 'General Public'],
        ['code' => 'OCICTO', 'name' => 'Office of the City Information and Communications Technology Officer', 'sector' => 'General Public'],
        ['code' => 'OCMAO', 'name' => 'Office of the City Communications and Media Affairs Officer', 'sector' => 'General Public'],
        ['code' => 'OCLO', 'name' => 'Office of the City Legal Officer', 'sector' => 'General Public'],
        ['code' => 'OCCAO', 'name' => 'Office of the City Community Affairs Officer', 'sector' => 'General Public'],
        ['code' => 'OCHO', 'name' => 'Office of the City Health Officer', 'sector' => 'Social Services'],
        ['code' => 'PopCom', 'name' => 'Office of the City Population Officer', 'sector' => 'Social Services'],
        ['code' => 'OCSWDO', 'name' => 'Office of the City Social Welfare and Development Officer', 'sector' => 'Social Services'],
        ['code' => 'OCDRRMO', 'name' => 'Office of the City Disaster Risk Reduction and Management Officer', 'sector' => 'General Public'],
        ['code' => 'PDAO', 'name' => 'Office of the City Persons with Disability Affairs Office', 'sector' => 'Social Services'],
        ['code' => 'OCAg', 'name' => 'Office of the City Agriculturist', 'sector' => 'Economic'],
        ['code' => 'OCTO', 'name' => 'Office of the City Tourism Officer', 'sector' => 'Economic'],
        ['code' => 'OCVET', 'name' => 'Office of the City Veterinarian', 'sector' => 'Economic'],
        ['code' => 'OCENRO', 'name' => 'Office of the City Environmental and Natural Resources Officer', 'sector' => 'Economic'],
        ['code' => 'OCE', 'name' => 'Office of the City Engineer', 'sector' => 'Economic'],
        ['code' => 'LCGH', 'name' => 'Laoag City General Hospital', 'sector' => 'Social Services'],
        ['code' => 'LCPMCC', 'name' => 'Laoag City Public Market and Commercial Complex', 'sector' => 'Economic'],
        ['code' => 'LCSH', 'name' => 'Laoag City Slaughterhouse', 'sector' => 'Economic'],
    ];
    $knownCodes = array_column($offices, 'code');
    foreach (($GLOBALS['aip_runtime_offices'] ?? []) as $office) {
        if (!is_array($office)
            || trim((string)($office['code'] ?? '')) === ''
            || trim((string)($office['name'] ?? '')) === ''
            || in_array((string)$office['code'], $knownCodes, true)
            || aip_is_legacy_office_code((string)$office['code'])) {
            continue;
        }
        $offices[] = [
            'code' => (string)$office['code'],
            'name' => (string)$office['name'],
            'sector' => (string)($office['sector'] ?? ''),
        ];
        $knownCodes[] = (string)$office['code'];
    }
    return $offices;
}

/** Add database-backed offices to this request's directory without replacing canonical entries. */
function aip_set_runtime_offices(array $offices): void
{
    $GLOBALS['aip_runtime_offices'] = array_values(array_filter($offices, static fn($office): bool => is_array($office)));
}

/** Office codes retired by the authoritative office sheet; retained DB rows are legacy only. */
function aip_is_legacy_office_code(string $code): bool
{
    return in_array(strtoupper($code), ['CPD', 'OCPDC', 'OCPDO'], true);
}

/** Add one office created during an import to the directory used for the rest of this request. */
function aip_add_runtime_office(array $office): void
{
    $offices = $GLOBALS['aip_runtime_offices'] ?? [];
    $offices[] = $office;
    aip_set_runtime_offices($offices);
}

/** @return list<string> */
function aip_office_codes(): array
{
    return array_column(aip_offices(), 'code');
}

/**
 * The Budget Office. Requirement: the office-encoder role is exclusive to this office.
 * The AIP's obligation register and Executive Budget both belong to the budget officer's
 * office, so its code is a named constant rather than a literal repeated across the codebase.
 */
function aip_budget_office_code(): string
{
    return 'OCBO';
}

/** Lower-cases and strips everything that is not a letter or a digit, for tolerant matching. */
function aip_normalize_office(string $value): string
{
    return (string)preg_replace('/[^a-z0-9]/', '', strtolower($value));
}

/** AIP reference-code acronyms from the supplied office list, mapped to sheet office codes. */
function aip_office_aliases(): array
{
    return [
        'ocm' => 'CMO',
        'ocvmspo' => 'OCVM.SP',
        'ocvmosp' => 'OCVM.SP',
        'oca' => 'CAdmin',
        'ocacct' => 'OAcct',
        'ccr' => 'OCCR',
        'occr' => 'OCCR',
        'ocpdc' => 'CPDO',
        'cpd' => 'PopCom',
        'cpdao' => 'PDAO',
        'ocv' => 'OCVET',
    ];
}

/**
 * Resolves an office code from the code itself or from its title.
 *
 * Exact matches (the code, then the full normalised title) win outright. After that a
 * containment match is attempted, because office titles are typed by hand and are often
 * abbreviated or annotated ("City Health Officer", "Office of the City Health Officer (Main)")
 * while still identifying exactly one office. When more than one office could match, the answer
 * is null: a department encoder is scoped by this code, so guessing here would be worse than
 * requiring a correction.
 *
 * There is deliberately no fuzzy fallback. A title the list spells differently -- "Office of the
 * City Agriculture" against the canonical "Office of the City Agriculturist" -- does not match,
 * and the write is refused with a message telling the user to choose an office from the official
 * list. Slightly misspelled input is a real cost, but silently attaching a row to the wrong
 * department would hand its editing rights to the wrong encoder, which is worse.
 */
function aip_find_office(string $department): ?array
{
    $trimmed = trim($department);
    if ($trimmed === '') {
        return null;
    }
    $offices = aip_offices();
    foreach ($offices as $office) {
        if (strcasecmp($trimmed, $office['code']) === 0) {
            return $office;
        }
    }
    $aliases = aip_office_aliases();
    $alias = $aliases[aip_normalize_office($trimmed)] ?? null;
    if ($alias !== null) {
        foreach ($offices as $office) {
            if ($office['code'] === $alias) {
                return $office;
            }
        }
    }
    $needle = aip_normalize_office($trimmed);
    if ($needle === '') {
        return null;
    }
    foreach ($offices as $office) {
        if ($needle === aip_normalize_office($office['code'])) {
            return $office;
        }
    }
    // A title that two offices share identifies neither of them. The list is checked for that
    // before the answer is used, so adding an office cannot quietly shadow another one.
    $nameOwners = [];
    foreach ($offices as $office) {
        $normalised = aip_normalize_office($office['name']);
        if ($normalised !== '') {
            $nameOwners[$normalised] = ($nameOwners[$normalised] ?? 0) + 1;
        }
    }
    foreach ($offices as $office) {
        if ($needle === aip_normalize_office($office['name'])) {
            return ($nameOwners[$needle] ?? 0) === 1 ? $office : null;
        }
    }
    $parts = preg_split('/\s*(?:\/|,|&|\band\b)\s*/i', $trimmed) ?: [];
    if (count($parts) > 1) {
        // Collaboration rows are scoped to the first recognized office in workbook order.
        foreach ($parts as $part) {
            $resolved = aip_find_office(trim($part));
            if ($resolved !== null) {
                return $resolved;
            }
        }
        return null;
    }
    // Eight characters is the shortest distinctive title fragment in the list; anything shorter
    // ("City", "Office") would match many offices and is treated as ambiguous.
    if (strlen($needle) < 8) {
        return null;
    }
    $matches = [];
    foreach ($offices as $office) {
        $name = aip_normalize_office($office['name']);
        if ($name === '' || $nameOwners[$name] !== 1) {
            // A shared title cannot single out an office, so it never counts as a match.
            continue;
        }
        if (str_contains($name, $needle) || str_contains($needle, $name)) {
            $matches[] = $office;
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}

/** Similar office titles that are not uniquely resolved by aip_find_office(). */
function aip_similar_offices(string $department): array
{
    $stopWords = ['and', 'city', 'department', 'division', 'for', 'of', 'office', 'the'];
    $tokens = preg_split('/[^a-z0-9]+/i', strtolower(trim($department))) ?: [];
    $tokens = array_values(array_unique(array_filter(
        $tokens,
        static fn(string $token): bool => strlen($token) >= 4 && !in_array($token, $stopWords, true)
    )));
    if ($tokens === []) {
        return trim($department) === '' ? [] : aip_offices();
    }
    $matches = [];
    foreach (aip_offices() as $office) {
        $officeTokens = preg_split('/[^a-z0-9]+/i', strtolower($office['name'])) ?: [];
        $officeTokens = array_values(array_unique($officeTokens));
        if (array_diff($tokens, $officeTokens) === []) {
            $matches[] = $office;
        }
    }
    return $matches;
}

/** Allocate a deterministic import-only code for an office not present in the directory. */
function aip_import_office_code(string $name): ?string
{
    $base = 'IMP' . strtoupper(substr(hash('sha256', aip_normalize_office($name)), 0, 15));
    for ($suffix = 0; $suffix < 100; $suffix++) {
        $code = $base . str_pad((string)$suffix, 2, '0', STR_PAD_LEFT);
        if (!aip_office_exists($code)) {
            return $code;
        }
    }
    return null;
}

/** The office code for a department title, or null when it cannot be resolved unambiguously. */
function office_code_for_department(string $department): ?string
{
    return aip_find_office($department)['code'] ?? null;
}

function aip_office_exists(string $code): bool
{
    return in_array($code, aip_office_codes(), true);
}

/** The canonical title for an office code, for display and for audit details. */
function aip_office_name(string $code): string
{
    foreach (aip_offices() as $office) {
        if ($office['code'] === $code) {
            return $office['name'];
        }
    }
    return $code;
}
