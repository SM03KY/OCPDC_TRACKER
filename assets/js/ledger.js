// Ledger and AIP form helpers.
//
// The ledger table's filtering, the guided form's field normalization and its saved drafts are
// pure functions over plain data, extracted from main.js so they can be tested and so the same
// rule is applied by the table, the export and the form.

const officeNameCollator = new Intl.Collator(undefined, { numeric: true, sensitivity: "base" });

/** Sort office names naturally, without case affecting their order. */
export function compareOfficeNames(left, right) {
    const leftName = String(left || "").trim();
    const rightName = String(right || "").trim();
    const leftNormalized = leftName.toLocaleLowerCase();
    const rightNormalized = rightName.toLocaleLowerCase();

    if (leftNormalized === "pnp - laoag" && rightNormalized === "pnp") return -1;
    if (leftNormalized === "pnp" && rightNormalized === "pnp - laoag") return 1;
    return officeNameCollator.compare(leftName, rightName);
}

/** Group AIP entries by office, then order each office's references naturally. */
export function compareAipEntriesByOffice(left, right) {
    return compareOfficeNames(left && left.officeDepartment, right && right.officeDepartment)
        || officeNameCollator.compare(String(left && left.aipRefCode || "").trim(), String(right && right.aipRefCode || "").trim())
        || officeNameCollator.compare(String(left && left.ppaDescription || "").trim(), String(right && right.ppaDescription || "").trim());
}

export function entryTotal(entry) {
    return ["psAmount", "mooeAmount", "feAmount", "coAmount"]
        .reduce((sum, key) => sum + (Number(entry && entry[key]) || 0), 0);
}

export function displayFundingSource(value) {
    const source = String(value || "").replace(/^(?:AIP:\s*)+/i, "").trim();
    const normalized = source.toLowerCase().replace(/[^a-z0-9]/g, "");
    if ([
        "5ldrrmftrustfundldrrmf",
        "5ldrrmftrustfundldrrmflothersources",
        "ldrrmfund"
    ].includes(normalized)) {
        return "LDRRMF (5% Calamity)";
    }
    return source;
}

/**
 * The key an office filter compares a row by: the canonical office code when the row has one,
 * otherwise the display name. Codes are what scope an encoder and what the server stores, so a
 * filter must compare them, not the free-text name a row happened to be typed with. Rows saved
 * before offices were coded have no code, and fall back to their name rather than disappearing
 * from every office filter.
 */
export function entryOfficeKey(entry) {
    const code = String((entry && entry.officeCode) || "").trim();
    return code || String((entry && entry.officeDepartment) || "").trim();
}

/**
 * The choices for an office filter: one per distinct office key, labelled with the office name.
 * Keyed by code so two spellings of one office cannot show up as two separate filters.
 */
export function officeFilterOptions(entries) {
    const options = new Map();
    for (const entry of Array.isArray(entries) ? entries : []) {
        const key = entryOfficeKey(entry);
        if (!key) continue;
        const label = String((entry && entry.officeDepartment) || "").trim() || key;
        if (!options.has(key)) options.set(key, label);
    }
    return [...options.entries()]
        .map(([value, label]) => ({ value, label }))
        .sort((left, right) => compareOfficeNames(left.label, right.label));
}

/** Matches one entry against the ledger filter controls' values. */
export function matchesLedgerFilters(entry, filters) {
    const search = String((filters && filters.search) || "").toLowerCase();
    const status = (filters && filters.status) || "ALL";
    const department = (filters && filters.department) || "ALL";
    const funding = (filters && filters.funding) || "ALL";
    const climate = (filters && filters.climate) || "ALL";

    const matchSearch = !search
        || String(entry.aipRefCode || "").toLowerCase().includes(search)
        || String(entry.ppaDescription || "").toLowerCase().includes(search)
        || String(entry.officeDepartment || "").toLowerCase().includes(search);
    if (!matchSearch) return false;
    if (status !== "ALL" && entry.status !== status) return false;
    if (department !== "ALL" && entryOfficeKey(entry) !== department) return false;
    if (funding !== "ALL" && displayFundingSource(entry.fundingSource) !== displayFundingSource(funding)) return false;

    const adaptation = Number(entry.ccAdaptation) || 0;
    const mitigation = Number(entry.ccMitigation) || 0;
    if (climate === "ADAPTATION") return adaptation > 0 && mitigation === 0;
    if (climate === "MITIGATION") return mitigation > 0 && adaptation === 0;
    if (climate === "BOTH") return adaptation > 0 && mitigation > 0;
    if (climate === "NONE") return adaptation === 0 && mitigation === 0;
    return true;
}

/** Normalizes the guided form's raw values into the entry fields the API stores. */
export function buildAipEntryFields(raw) {
    const amount = value => Number.parseFloat(value) || 0;
    return {
        aipRefCode: String(raw.aipRefCode || "").trim().toUpperCase(),
        ppaDescription: String(raw.ppaDescription || "").trim(),
        officeDepartment: String(raw.officeDepartment || "").trim(),
        startDate: String(raw.startDate || ""),
        completionDate: String(raw.completionDate || ""),
        expectedOutputs: String(raw.expectedOutputs || "").trim(),
        majorFinalOutput: String(raw.majorFinalOutput || "").trim(),
        performanceIndicators: String(raw.performanceIndicators || "").trim(),
        outputUnit: String(raw.outputUnit || "").trim(),
        fundingSource: String(raw.fundingSource || ""),
        psAmount: amount(raw.psAmount),
        mooeAmount: amount(raw.mooeAmount),
        feAmount: amount(raw.feAmount),
        coAmount: amount(raw.coAmount),
        ccAdaptation: amount(raw.ccAdaptation),
        ccMitigation: amount(raw.ccMitigation),
        ccTypologyCode: String(raw.ccTypologyCode || "").trim().toUpperCase() || "N/A"
    };
}

/** The localStorage key a form draft is saved under, scoped to the fiscal year and entry. */
export function draftKey(fiscalYear, entryId) {
    return `aip_draft_${fiscalYear}_${entryId || "new"}`;
}
