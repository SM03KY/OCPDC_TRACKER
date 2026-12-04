// Node tests for the browser workflow modules extracted from main.js: the review vocabulary,
// the guided-form validation and payload construction, the ledger filters, the budget/CPDO
// arithmetic, the report-hub helpers and the session/capability state.
// Run with: node --test tests/js/
import test from "node:test";
import assert from "node:assert/strict";

import {
    ENTRY_STATUSES,
    statusLabel,
    statusTone,
    statusCanTransition,
    availableReviewDecisions,
    requiresReviewMessage,
    buildReviewDecisionPayload,
    describeReviewEvent,
    buildReviewSummary,
    validateAipFormFields,
    formProgress
} from "../../assets/js/review.js";
import { entryTotal, matchesLedgerFilters, compareOfficeNames, compareAipEntriesByOffice, buildAipEntryFields, draftKey, entryOfficeKey, officeFilterOptions } from "../../assets/js/ledger.js";
import { REPORT_TYPES, REPORT_GROUPS, reportTypeMeta, reportNeedsCompareYear, defaultCompareYear, buildReportQuery, reportPrintHref, reportCsvHref, formatReportValue } from "../../assets/js/reports.js";
import { budgetPlanCategories, getBudgetPlan, getLinkedPpaBudgetSummary, validateBudgetPlan, getCpdoAdjustedAppropriation, getCpdoObligationTotal, getBudgetPerformance, buildExecutiveBudgetEntryActions } from "../../assets/js/budget.js";
import { capabilityAllows, officeOwnsRow, aipEntryOfficeOptions, orderedFiscalYears, fiscalYearLocked } from "../../assets/js/session.js";

test("the lifecycle declares the returned statuses with labels", () => {
    assert.deepEqual(ENTRY_STATUSES, ["DRAFT", "PENDING", "POSTED", "CHANGES_REQUESTED", "REJECTED"]);
    assert.equal(statusLabel("CHANGES_REQUESTED"), "Changes Requested");
    assert.match(statusTone("POSTED"), /emerald/);
    assert.equal(statusLabel("SOMETHING"), "SOMETHING");
});

test("only the declared transitions are legal", () => {
    assert.ok(statusCanTransition("DRAFT", "PENDING"));
    assert.ok(statusCanTransition("CHANGES_REQUESTED", "PENDING"));
    assert.ok(statusCanTransition("REJECTED", "PENDING"));
    assert.ok(statusCanTransition("PENDING", "CHANGES_REQUESTED"));
    assert.ok(!statusCanTransition("POSTED", "PENDING"));
    assert.ok(statusCanTransition("DRAFT", "POSTED"), 'a reviewer may post a draft directly');
    assert.ok(!statusCanTransition("POSTED", "CHANGES_REQUESTED"));
});

test("review decisions follow the status and the caller's capabilities", () => {
    assert.deepEqual(availableReviewDecisions("PENDING", true, false), ["approve", "request_changes", "reject"]);
    assert.deepEqual(availableReviewDecisions("PENDING", false, false), []);
    assert.deepEqual(availableReviewDecisions("POSTED", false, true), ["comment"]);
});

test("only request-changes and reject require a message", () => {
    assert.ok(requiresReviewMessage("request_changes"));
    assert.ok(requiresReviewMessage("reject"));
    assert.ok(!requiresReviewMessage("approve"));
    assert.ok(!requiresReviewMessage("comment"));
});

test("the review decision payload is shaped for the endpoint", () => {
    assert.deepEqual(buildReviewDecisionPayload("aip-1", "reject", "Unclear outputs", 4), {
        id: "aip-1",
        decision: "reject",
        message: "Unclear outputs",
        baseRevision: 4
    });
    assert.equal(buildReviewDecisionPayload("aip-1", "approve", "", null).baseRevision, null);
});

test("a review event describes the status move", () => {
    assert.equal(
        describeReviewEvent({ action: "REQUEST_CHANGES", priorStatus: "PENDING", newStatus: "CHANGES_REQUESTED" }),
        "Changes requested (Pending Review → Changes Requested)"
    );
    assert.equal(describeReviewEvent({ action: "COMMENT", priorStatus: "POSTED", newStatus: "POSTED" }), "Comment");
});

test("the pre-submission summary groups the entry's facts", () => {
    const summary = buildReviewSummary({
        aipRefCode: "1000-001",
        ppaDescription: "Health station",
        officeDepartment: "Office of the City Health Officer",
        fundingSource: "General Fund",
        startDate: "2026-01-01",
        completionDate: "2026-12-31",
        expectedOutputs: "One station",
        psAmount: 100,
        mooeAmount: 200,
        feAmount: 0,
        coAmount: 300,
        ccAdaptation: 100,
        ccMitigation: 0
    });
    const titles = summary.map(section => section.title);
    assert.deepEqual(titles, ["Project", "Schedule and outputs", "Financial requirement", "Climate tagging"]);
    const financial = summary.find(section => section.title === "Financial requirement");
    assert.ok(financial.pairs.some(([label, value]) => label === "Total investment" && value.includes("600")));
});

test("form validation reports missing required fields but not an empty optional reference code", () => {
    const errors = validateAipFormFields({}, { otherRefCodes: [] });
    const fields = errors.map(error => error.field);
    for (const required of ["ppaDescription", "officeDepartment", "startDate", "completionDate", "expectedOutputs", "fundingSource"]) {
        assert.ok(fields.includes(required), required + " is required");
    }
    assert.ok(!fields.includes("aipRefCode"), "a blank AIP reference code is allowed");
});

test("form validation refuses a reversed schedule, an over-tagged climate and a duplicate code", () => {
    const base = {
        aipRefCode: "1000-001",
        ppaDescription: "Health station",
        officeDepartment: "Office of the City Health Officer",
        fundingSource: "General Fund",
        startDate: "2026-12-31",
        completionDate: "2026-01-01",
        expectedOutputs: "One station",
        psAmount: 100,
        mooeAmount: 0,
        feAmount: 0,
        coAmount: 0,
        ccAdaptation: 500,
        ccMitigation: 0
    };
    const errors = validateAipFormFields(base, { otherRefCodes: ["1000-001"] });
    const fields = errors.map(error => error.field);
    assert.ok(fields.includes("completionDate"), "a reversed schedule is refused");
    assert.ok(fields.includes("ccAdaptation"), "climate above the total is refused");
    assert.ok(fields.includes("aipRefCode"), "a duplicate reference code is refused");
});

test("form progress is the share of required fields filled", () => {
    assert.equal(formProgress([{ fields: [true, true, false, false] }]), 50);
    assert.equal(formProgress([{ fields: [] }]), 0);
});

test("the guided form normalises its payload", () => {
    const fields = buildAipEntryFields({
        aipRefCode: " abc-1 ",
        ppaDescription: " X ",
        fundingSource: "General Fund",
        psAmount: "10.5",
        mooeAmount: "",
        ccTypologyCode: ""
    });
    assert.equal(fields.aipRefCode, "ABC-1");
    assert.equal(fields.ppaDescription, "X");
    assert.equal(fields.psAmount, 10.5);
    assert.equal(fields.mooeAmount, 0);
    assert.equal(fields.ccTypologyCode, "N/A");
});

test("drafts are keyed by fiscal year and entry", () => {
    assert.equal(draftKey(2026, "aip-1"), "aip_draft_2026_aip-1");
    assert.equal(draftKey(2026, null), "aip_draft_2026_new");
});

test("the ledger filters match search, status, office, funding and climate", () => {
    const entry = {
        aipRefCode: "1000-001",
        ppaDescription: "Health station",
        officeDepartment: "Office of the City Health Officer",
        fundingSource: "General Fund",
        status: "POSTED",
        ccAdaptation: 100,
        ccMitigation: 0
    };
    assert.ok(matchesLedgerFilters(entry, { search: "health", status: "ALL", department: "ALL", funding: "ALL", climate: "ALL" }));
    assert.ok(matchesLedgerFilters(entry, { search: "", status: "POSTED", department: "ALL", funding: "ALL", climate: "ADAPTATION" }));
    assert.ok(!matchesLedgerFilters(entry, { search: "", status: "DRAFT", department: "ALL", funding: "ALL", climate: "ALL" }));
    assert.ok(!matchesLedgerFilters(entry, { search: "", status: "ALL", department: "ALL", funding: "ALL", climate: "NONE" }));
});

test("the ledger office filter compares canonical office codes, not typed names", () => {
    const health = { officeCode: "OCHO", officeDepartment: "Office of the City Health Officer" };
    const healthTyped = { officeCode: "OCHO", officeDepartment: "City Health Officer (Main)" };
    const engineer = { officeCode: "OCE", officeDepartment: "Office of the City Engineer" };
    const uncoded = { officeDepartment: "Office of the City Health Officer" };
    assert.equal(entryOfficeKey(health), "OCHO");
    assert.equal(entryOfficeKey(uncoded), "Office of the City Health Officer");
    const filters = { search: "", status: "ALL", department: "OCHO", funding: "ALL", climate: "ALL" };
    assert.ok(matchesLedgerFilters(health, filters));
    // The same code matches however the row's office was spelled when it was typed.
    assert.ok(matchesLedgerFilters(healthTyped, filters));
    assert.ok(!matchesLedgerFilters(engineer, filters));
    // One option per office code, so one office cannot appear as two filters.
    const options = officeFilterOptions([health, healthTyped, engineer, uncoded]);
    assert.deepEqual(options.map(option => option.value), ["OCE", "OCHO", "Office of the City Health Officer"]);
    assert.equal(options.find(option => option.value === "OCHO").label, "Office of the City Health Officer");
});

test("AIP entries sort by office and natural reference code", () => {
    const entries = [
        { officeDepartment: "Office 10", aipRefCode: "AIP-1" },
        { officeDepartment: "Office 2", aipRefCode: "AIP-10" },
        { officeDepartment: "Office 2", aipRefCode: "AIP-2" },
        { officeDepartment: "office 2", aipRefCode: "AIP-1" }
    ];
    assert.deepEqual(entries.sort(compareAipEntriesByOffice).map(entry => [entry.officeDepartment, entry.aipRefCode]), [
        ["office 2", "AIP-1"],
        ["Office 2", "AIP-2"],
        ["Office 2", "AIP-10"],
        ["Office 10", "AIP-1"]
    ]);
    assert.ok(compareOfficeNames("Office 2", "Office 10") < 0);
});

test("entry totals sum the four fund categories", () => {
    assert.equal(entryTotal({ psAmount: 1, mooeAmount: 2, feAmount: 3, coAmount: 4 }), 10);
    assert.equal(entryTotal({}), 0);
});

test("a quarterly plan must add up to the annual category amounts", () => {
    const entry = { psAmount: 100, mooeAmount: 200, feAmount: 0, coAmount: 300 };
    const plan = {
        Q1: { psAmount: 100, mooeAmount: 0, feAmount: 0, coAmount: 0 },
        Q2: { psAmount: 0, mooeAmount: 200, feAmount: 0, coAmount: 0 },
        Q3: { psAmount: 0, mooeAmount: 0, feAmount: 0, coAmount: 300 },
        Q4: { psAmount: 0, mooeAmount: 0, feAmount: 0, coAmount: 0 }
    };
    assert.ok(validateBudgetPlan(entry, plan));
    const short = { ...plan, Q4: { ...plan.Q4, coAmount: 10 } };
    assert.ok(!validateBudgetPlan(entry, short));
    assert.equal(budgetPlanCategories.length, 4);
    assert.equal(getBudgetPlan({ budgetPlan: plan }).Q3.coAmount, 300);
});

test("linked PPA budget totals are distinguishable from missing records", () => {
    assert.equal(getLinkedPpaBudgetSummary({}, "aip-1"), null);
    assert.deepEqual(getLinkedPpaBudgetSummary({
        "aip-1": { psAmount: "100", mooeAmount: 200, feAmount: 50, coAmount: 300 }
    }, "aip-1"), {
        psAmount: 100,
        mooeAmount: 200,
        feAmount: 50,
        coAmount: 300,
        totalAmount: 650
    });
});

test("budget performance normalises a partial stored block", () => {
    const performance = getBudgetPerformance({ budgetPerformance: { Q1: { released: "10", obligated: 5 } } });
    assert.equal(performance.Q1.released, 10);
    assert.equal(performance.Q1.obligated, 5);
    assert.equal(performance.Q2.released, 0);
});

test("the CPDO arithmetic applies adjustments and sums obligations", () => {
    const index = {
        appropriation: 100,
        adjustments: [{ direction: "LESS", amount: 20 }, { direction: "ADD", amount: 5 }],
        obligations: [{ amount: 50 }, { amount: 25 }]
    };
    assert.equal(getCpdoAdjustedAppropriation(index), 85);
    assert.equal(getCpdoObligationTotal(index), 75);
    assert.equal(getCpdoAdjustedAppropriation({ appropriation: 10 }), 10);
});

test("budget entry actions do not add an ObR shortcut", () => {
    const officeLevel = buildExecutiveBudgetEntryActions({
        canWrite: true,
        entry: { id: "budget-1", office: "Office of the Mayor", description: "Contingency support", aipEntryId: "" }
    });

    const linked = buildExecutiveBudgetEntryActions({
        canWrite: true,
        entry: { id: "budget-2", office: "Office of the Mayor", description: "Clinic support", aipEntryId: "aip-2" }
    });

    const readOnly = buildExecutiveBudgetEntryActions({
        canWrite: false,
        entry: { id: "budget-3", office: "Office of the Mayor", description: "Read-only", aipEntryId: "" }
    });

    assert.match(officeLevel, /data-action="deleteExecutiveBudgetEntry"/);
    assert.match(officeLevel, /data-action="openExecutiveBudgetForm"/);
    assert.doesNotMatch(officeLevel, /openCpdoRegister|Obligation Request/);
    assert.doesNotMatch(linked, /openCpdoRegister|Obligation Request/);
    assert.match(readOnly, /Read only/);
});

test("the report hub knows its six reports", () => {
    assert.deepEqual(REPORT_TYPES.map(report => report.type), [
        "aip_register",
        "project_monitoring",
        "exec_budget_recap",
        "cpdo_obligation_register",
        "analytics_exceptions",
        "fiscal_comparison"
    ]);
    assert.equal(reportTypeMeta("aip_register").label, "Annual Investment Program");
    assert.equal(reportTypeMeta("fiscal_comparison").label, "Fiscal Year Comparison");
    assert.equal(reportTypeMeta("nope"), null);
    // The groupings the hub offers mirror the server's; office is the one it opens on.
    assert.deepEqual(REPORT_GROUPS.map(item => item.group), ["office", "funding_source"]);
});

test("the report query carries the type, year and office", () => {
    assert.deepEqual(buildReportQuery("aip_register", 2026, "ALL"), { type: "aip_register", year: "2026" });
    assert.deepEqual(buildReportQuery("aip_register", 2026, "CPDO"), { type: "aip_register", year: "2026", office: "CPDO" });
    assert.match(reportPrintHref("aip_register", 2026, "CPDO"), /^report\.php\?/);
    assert.match(reportCsvHref("aip_register", 2026, "ALL"), /^api\.php\?action=report-csv/);
});

test("only the comparison reads two years", () => {
    assert.ok(reportNeedsCompareYear("fiscal_comparison"));
    for (const meta of REPORT_TYPES) {
        if (meta.type !== "fiscal_comparison") assert.ok(!reportNeedsCompareYear(meta.type));
    }
});

test("the comparison query names the other year and the grouping", () => {
    // An omitted grouping means the server's default (office), so the field is not sent at all.
    assert.deepEqual(
        buildReportQuery("fiscal_comparison", 2026, "ALL", { compareYear: 2025 }),
        { type: "fiscal_comparison", year: "2026", compare: "2025" }
    );
    assert.deepEqual(
        buildReportQuery("fiscal_comparison", 2026, "CPDO", { compareYear: 2025, group: "funding_source" }),
        { type: "fiscal_comparison", year: "2026", office: "CPDO", compare: "2025", group: "funding_source" }
    );
    // A comparison with no other year is sent without one; the server refuses it rather than
    // quietly comparing the year with itself, and nothing is added to a single-year report.
    assert.deepEqual(buildReportQuery("fiscal_comparison", 2026, "ALL"), { type: "fiscal_comparison", year: "2026" });
    assert.deepEqual(buildReportQuery("aip_register", 2026, "ALL", { compareYear: 2025, group: "office" }), { type: "aip_register", year: "2026" });
    assert.match(reportCsvHref("fiscal_comparison", 2026, "ALL", { compareYear: 2025 }), /action=report-csv&type=fiscal_comparison&year=2026&compare=2025$/);
});

test("the comparison defaults to the year before the one on screen", () => {
    const years = [{ year: 2024 }, { year: 2025 }, { year: 2026 }];
    assert.equal(defaultCompareYear(years, 2026), 2025);
    // The earliest year has nothing before it, so the newest other year stands in.
    assert.equal(defaultCompareYear(years, 2024), 2026);
    assert.equal(defaultCompareYear(years, "2025"), 2024);
    // Duplicates and junk are ignored, and a lone year leaves nothing to compare with.
    assert.equal(defaultCompareYear([{ year: 2025 }, { year: 2025 }], 2025), null);
    assert.equal(defaultCompareYear([{ year: 2026 }], 2026), null);
    assert.equal(defaultCompareYear([{ year: "2027" }, { year: "2026" }], 2026), 2027);
    assert.equal(defaultCompareYear(null, 2026), null);
});

test("report values render like the printable page", () => {
    assert.equal(formatReportValue(1234.5, "currency"), "₱1,234.50");
    assert.equal(formatReportValue(12, "percent"), "12.00%");
    assert.equal(formatReportValue(null, "text"), "—");
    assert.equal(formatReportValue("hello", "text"), "hello");
});

test("capabilities are read from the server map, never assumed", () => {
    assert.ok(capabilityAllows({ "aip.edit": true }, "aip.edit"));
    assert.ok(!capabilityAllows({ "aip.edit": false }, "aip.edit"));
    assert.ok(!capabilityAllows({}, "aip.delete"));
});

test("office ownership is the row's office matching the account's", () => {
    assert.ok(officeOwnsRow("CPDO", "CPDO", "ENCODER"));
    assert.ok(officeOwnsRow("cpdo", "CPDO", "ENCODER"));
    assert.ok(!officeOwnsRow("CPDO", "OCHO", "ENCODER"));
    assert.ok(officeOwnsRow("", null, "IT_ADMIN"));
    assert.ok(!officeOwnsRow("", null, "ENCODER"));
});

test("encoder AIP office choices are fixed to their assigned department", () => {
    const offices = [
        { code: "OCHO", name: "Office of the City Health Officer" },
        { code: "OCE", name: "Office of the City Engineer" }
    ];
    assert.deepEqual(aipEntryOfficeOptions(offices, "ENCODER", "OCHO"), [offices[0]]);
    assert.deepEqual(aipEntryOfficeOptions(offices, "ENCODER", "OCE"), [offices[1]]);
    assert.deepEqual(aipEntryOfficeOptions(offices, "ENCODER", ""), []);
    assert.deepEqual(aipEntryOfficeOptions(offices, "IT_ADMIN", ""), offices);
});

test("fiscal years are ordered newest first", () => {
    const years = orderedFiscalYears({ fiscalYears: [{ year: 2025 }, { year: 2027 }, { year: 2026 }] });
    assert.deepEqual(years.map(item => item.year), [2027, 2026, 2025]);
    assert.deepEqual(orderedFiscalYears({}), []);
});

test("a closed fiscal year is the one the shell warns about", () => {
    const session = { fiscalYears: [
        { year: 2027, status: "OPEN", isActive: true },
        { year: 2026, status: "CLOSED", isActive: false }
    ] };
    assert.equal(fiscalYearLocked(session, 2026), true);
    assert.equal(fiscalYearLocked(session, 2027), false);
    assert.equal(fiscalYearLocked({ activeFiscalYear: 2028, fiscalYears: [
        { year: 2027, status: "OPEN" },
        { year: 2028, status: "OPEN", isActive: true }
    ] }, 2027), true, "an older year cannot remain writable just because its stored status was open");
    // The year arrives as a number from the picker and as text from a query, and both must work.
    assert.equal(fiscalYearLocked(session, "2026"), true);
    // A year the session does not list has not been closed, and lower case is the same status.
    assert.equal(fiscalYearLocked(session, 2025), false);
    assert.equal(fiscalYearLocked({ fiscalYears: [{ year: 2026, status: "closed" }] }, 2026), true);
    assert.equal(fiscalYearLocked({}, 2026), false);
    assert.equal(fiscalYearLocked(null, null), false);
});
