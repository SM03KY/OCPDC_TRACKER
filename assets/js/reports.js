// Reports hub helpers.
//
// The report data itself is built server-side (reports.php) and served as JSON, CSV or a
// printable page. These are the browser-side pieces: the catalogue the hub lists, the query the
// hub sends, and the value formatting the on-screen table uses -- kept pure so they match the
// server's columns without duplicating its arithmetic.

export const REPORT_TYPES = [
    { type: "aip_register", label: "Annual Investment Program", icon: "fa-table-list", description: "Posted Programs, Projects and Activities with amounts and schedule." },
    { type: "project_monitoring", label: "Project Monitoring", icon: "fa-chart-line", description: "Released, obligated and physical progress per posted project." },
    { type: "exec_budget_recap", label: "Executive Budget Recap", icon: "fa-sack-dollar", description: "Executive Budget entries and office Objects of Expenditure by office and funding source." },
    { type: "cpdo_obligation_register", label: "Obligation Request", icon: "fa-book-open", description: "Adjusted appropriation and obligations from posted projects and office Objects of Expenditure." },
    { type: "analytics_exceptions", label: "Analytics & Exceptions", icon: "fa-triangle-exclamation", description: "Flagged posted projects and their exception types." },
    { type: "fiscal_comparison", label: "Fiscal Year Comparison", icon: "fa-code-compare", description: "Posted totals per implementing office or per funding source, one fiscal year against another: appropriations, releases, obligations, utilization and their movement." }
];

/** The one report that reads two fiscal years instead of one. */
export const COMPARISON_TYPE = "fiscal_comparison";

/** The groupings that report offers, mirroring the server's `report_groups()`. */
export const REPORT_GROUPS = [
    { group: "office", label: "Implementing Office" },
    { group: "funding_source", label: "Funding Source" }
];

export function reportTypeMeta(type) {
    return REPORT_TYPES.find(item => item.type === type) || null;
}

/** Does this report compare two fiscal years? */
export function reportNeedsCompareYear(type) {
    return type === COMPARISON_TYPE;
}

/**
 * The year to offer as the comparison's other side.
 *
 * The year immediately before the one on screen is what a planner almost always wants --
 * "how did this office move since last year?" -- and the newest remaining year stands in when the
 * selected year is the earliest the ledger holds. Null means there is nothing to compare with.
 */
export function defaultCompareYear(fiscalYears, selectedYear) {
    const selected = Number(selectedYear);
    const years = [...new Set((Array.isArray(fiscalYears) ? fiscalYears : [])
        .map(item => Number(item && item.year))
        .filter(year => Number.isInteger(year)))];
    const others = years.filter(year => year !== selected).sort((a, b) => b - a);
    if (!others.length) return null;
    return others.find(year => year < selected) ?? others[0];
}

/** The query object for `report-data` / `report-csv` / `report.php`. */
export function buildReportQuery(type, fiscalYear, officeCode, options) {
    const query = { type, year: String(fiscalYear) };
    if (officeCode && officeCode !== "ALL") query.office = officeCode;
    // The comparison names its second year and the grouping it reads by; every other report
    // covers exactly one year and carries neither, so those two can never reach the wrong report.
    if (reportNeedsCompareYear(type)) {
        const compareYear = Number(options && options.compareYear);
        if (Number.isInteger(compareYear) && compareYear > 0) query.compare = String(compareYear);
        if (options && options.group) query.group = String(options.group);
    }
    return query;
}

export function reportPrintHref(type, fiscalYear, officeCode, options) {
    const query = buildReportQuery(type, fiscalYear, officeCode, options);
    return "report.php?" + new URLSearchParams(query).toString();
}

export function reportCsvHref(type, fiscalYear, officeCode, options) {
    const query = { action: "report-csv", ...buildReportQuery(type, fiscalYear, officeCode, options) };
    return "api.php?" + new URLSearchParams(query).toString();
}

/** Formats a report cell the way the printable page does (currency/number/percent/text). */
export function formatReportValue(value, format) {
    if (value === null || value === undefined || value === "") return "—";
    const number = Number(value);
    if (format === "currency") return "₱" + number.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    if (format === "number") return number.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    if (format === "percent") return number.toFixed(2) + "%";
    return String(value);
}
