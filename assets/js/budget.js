// Budget and monitoring helpers.
//
// Extracted from main.js so the quarterly plan, the performance blocks and the CPDO arithmetic
// are pure, testable functions rather than logic buried in rendering. Everything here takes a
// plain entry object and returns a plain object/array; nothing touches the DOM.

export const QUARTERS = ["Q1", "Q2", "Q3", "Q4"];

export const budgetPlanCategories = [
    { key: "psAmount", label: "Personal Services (PS)" },
    { key: "mooeAmount", label: "Maintenance and Other Operating Expenses (MOOE)" },
    { key: "feAmount", label: "Financial Expenses" },
    { key: "coAmount", label: "Capital Outlay" }
];

export function emptyBudgetPerformance() {
    return Object.fromEntries(QUARTERS.map(quarter => [quarter, {
        released: 0,
        obligated: 0,
        disbursed: 0,
        accomplishment: 0,
        remarks: "",
        proofOfPayment: false,
        checkNumber: ""
    }]));
}

export function getBudgetPerformance(entry) {
    const stored = (entry && entry.budgetPerformance) || {};
    return Object.fromEntries(QUARTERS.map(quarter => {
        const values = stored[quarter] || {};
        return [quarter, {
            released: Number(values.released) || 0,
            obligated: Number(values.obligated) || 0,
            disbursed: Number(values.disbursed) || 0,
            accomplishment: Number(values.accomplishment) || 0,
            remarks: String(values.remarks || ""),
            proofOfPayment: values.proofOfPayment === true,
            checkNumber: String(values.checkNumber || "")
        }];
    }));
}

export function emptyPhysicalPerformance() {
    return Object.fromEntries(QUARTERS.map(quarter => [quarter, { target: 0, actual: 0 }]));
}

export function getPhysicalPerformance(entry) {
    const stored = (entry && entry.physicalPerformance) || {};
    return Object.fromEntries(QUARTERS.map(quarter => {
        const values = stored[quarter] || {};
        return [quarter, {
            target: Number(values.target) || 0,
            actual: Number(values.actual) || 0
        }];
    }));
}

export function getPhysicalPerformanceMetadata(entry) {
    const stored = (entry && entry.physicalPerformance) || {};
    return {
        varianceAsOf: String(stored.varianceAsOf || ""),
        remarks: String(stored.remarks || "")
    };
}

export function getBudgetPlan(entry) {
    const stored = (entry && entry.budgetPlan) || {};
    return Object.fromEntries(QUARTERS.map(quarter => [
        quarter,
        Object.fromEntries(budgetPlanCategories.map(category => [category.key, Number(stored[quarter] && stored[quarter][category.key]) || 0]))
    ]));
}

export function getLinkedPpaBudgetSummary(summaries, aipEntryId) {
    if (!summaries || !aipEntryId || !Object.prototype.hasOwnProperty.call(summaries, aipEntryId)) return null;
    const stored = summaries[aipEntryId] || {};
    const amounts = Object.fromEntries(budgetPlanCategories.map(category => [
        category.key,
        Number(stored[category.key]) || 0
    ]));
    return {
        ...amounts,
        totalAmount: budgetPlanCategories.reduce((sum, category) => sum + amounts[category.key], 0)
    };
}

export function buildExecutiveBudgetEntryActions({ canWrite, entry }) {
    if (!canWrite) {
        return '<span class="text-[10px] text-slate-400">Read only</span>';
    }

    const aId = entry && entry.aipEntryId ? String(entry.aipEntryId) : "";
    const buttons = [];

    if (aId) {
        buttons.push(
            `<button type="button" data-aip-entry-id="${aId}" data-action="openCpdoRegister" data-arg-from="aipEntryId" class="rounded border border-emerald-200 px-2 py-1 text-[10px] font-semibold text-emerald-800 hover:bg-emerald-50">Obligation Request</button>`
        );
    }

    buttons.push(
        `<button type="button" data-budget-id="${entry && entry.id ? entry.id : ""}" data-action="openExecutiveBudgetForm" data-arg-from="budgetId" class="rounded border border-blue-200 px-2 py-1 text-[10px] font-semibold text-blue-800 hover:bg-blue-50">Edit</button>`
    );
    buttons.push(
        `<button type="button" data-budget-id="${entry && entry.id ? entry.id : ""}" data-action="deleteExecutiveBudgetEntry" data-arg-from="budgetId" class="rounded border border-red-200 px-2 py-1 text-[10px] font-semibold text-red-800 hover:bg-red-50">Delete</button>`
    );

    return `<div class="flex flex-wrap justify-center gap-2">${buttons.join("")}</div>`;
}

/** Does each fund category's quarterly plan add up to the entry's annual amount? */
export function validateBudgetPlan(entry, plan) {
    return budgetPlanCategories.every(category => {
        const planned = QUARTERS.reduce((sum, quarter) => sum + (Number(plan[quarter] && plan[quarter][category.key]) || 0), 0);
        const annual = Number(entry && entry[category.key]) || 0;
        return Math.abs(planned - annual) < 0.005;
    });
}

/** A CPDO index's adjusted appropriation: base appropriation plus its ADD/LESS adjustments. */
export function getCpdoAdjustedAppropriation(index) {
    const base = Number(index && index.appropriation) || 0;
    const adjustments = (index && index.adjustments) || [];
    return adjustments.reduce((total, adjustment) =>
        total + (adjustment.direction === "LESS" ? -1 : 1) * (Number(adjustment.amount) || 0), base);
}

/** The total obligation recorded against one CPDO index. */
export function getCpdoObligationTotal(index) {
    return ((index && index.obligations) || []).reduce((sum, obligation) => sum + (Number(obligation.amount) || 0), 0);
}
