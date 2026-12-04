// Budget and monitoring helpers.
//
// Extracted from main.js so the quarterly plan, the performance blocks and the CPDO arithmetic
// are pure, testable functions rather than logic buried in rendering. Everything here takes a
// plain entry object and returns a plain object/array; nothing touches the DOM.

export const QUARTERS = ["Q1", "Q2", "Q3", "Q4"];

export function isPhysicalPerformanceQuarterLocked(fiscalYear, quarter) {
    const year = Number(fiscalYear);
    const cutoffs = {
        Q1: { year, month: 4 },
        Q2: { year, month: 7 },
        Q3: { year, month: 10 },
        Q4: { year: year + 1, month: 1 }
    };
    const cutoff = cutoffs[quarter];
    if (!Number.isInteger(year) || year < 1 || !cutoff) return false;
    const today = Object.fromEntries(new Intl.DateTimeFormat("en-US", {
        timeZone: "Asia/Manila",
        year: "numeric",
        month: "numeric"
    }).formatToParts(new Date()).filter(part => part.type !== "literal").map(part => [part.type, Number(part.value)]));
    return today.year > cutoff.year || (today.year === cutoff.year && today.month >= cutoff.month);
}

export const budgetPlanCategories = [
    { key: "psAmount", label: "Personal Services (PS)" },
    { key: "mooeAmount", label: "Maintenance and Other Operating Expenses (MOOE)" },
    { key: "feAmount", label: "Financial Expenses" },
    { key: "coAmount", label: "Capital Outlay" }
];

const executiveBudgetRecapCategories = [
    { key: "psAmount", label: "Personal Services" },
    { key: "mooeAmount", label: "Maintenance and Other Operating Expenses" },
    { key: "feAmount", label: "Financial Expenses" },
    { key: "coAmount", label: "Capital Outlay" }
];

export function getExecutiveBudgetRecapCategories(entries) {
    const budgetEntries = Array.isArray(entries) ? entries : [];
    return executiveBudgetRecapCategories.filter(({ key }) => budgetEntries.some(entry => {
        const amount = Number(entry && entry[key]);
        return Number.isFinite(amount) && amount > 0;
    }));
}

export function orderExecutiveBudgetRecapEntries(entries) {
    const budgetEntries = Array.isArray(entries) ? entries : [];
    const positions = budgetEntries.map((entry, index) => {
        const match = String(entry && entry.remarks || "").match(/(?:^|;)\s*source\s+(.+?),\s*row\s+(\d+)\b/i);
        return match
            ? { entry, index, source: match[1].trim().toLocaleLowerCase(), row: Number(match[2]) }
            : null;
    });
    const source = positions.length > 0 && positions.every(position => position && position.source === positions[0].source)
        ? positions[0].source
        : "";
    if (!source) return [...budgetEntries];
    return positions
        .sort((left, right) => left.row - right.row || left.index - right.index)
        .map(position => position.entry);
}

export function getBudgetUtilization(entries, categories = budgetPlanCategories) {
    const posted = (Array.isArray(entries) ? entries : []).filter(entry => entry && entry.status === "POSTED");
    return categories.map(category => {
        const budget = posted.reduce((sum, entry) => sum + (Number(entry[category.key]) || 0), 0);
        const obligated = posted.reduce((sum, entry) => sum + (entry.cpdoRegister?.indexes || [])
            .filter(index => index.category === category.key)
            .reduce((indexTotal, index) => indexTotal + (index.obligations || [])
                .reduce((obligationTotal, obligation) => obligationTotal + (Number(obligation.amount) || 0), 0), 0), 0);
        return { label: category.label, budget, obligated };
    });
}

export function getExecutiveBudgetAnnualAmount(entry) {
    const independentSpaSources = [
        "20% Development Fund",
        "LDRRMF (5% Calamity)",
        "GAD Fund",
        "Other Special Purpose Appropriation"
    ];
    if (independentSpaSources.includes(String(entry && entry.fundingSource || ""))) {
        return Number(entry && entry.specialPurposeAmount) || 0;
    }
    return ["psAmount", "mooeAmount", "feAmount", "coAmount"]
        .reduce((sum, key) => sum + (Number(entry && entry[key]) || 0), 0);
}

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
    return Object.fromEntries(QUARTERS.map(quarter => [quarter, { target: "", actual: "" }]));
}

function physicalInputValue(value) {
    return typeof value === "number" && value === 0 ? "" : String(value ?? "");
}

export function physicalNumericValue(value) {
    const text = String(value ?? "").trim();
    if (!/^(?:\d+(?:\.\d*)?|\.\d+)$/.test(text)) return null;
    const number = Number(text);
    return Number.isFinite(number) ? number : null;
}

export function sumPhysicalValues(values) {
    const entered = values.map(value => String(value ?? "").trim()).filter(Boolean);
    if (entered.length === 0) return null;
    const numbers = entered.map(physicalNumericValue);
    if (numbers.some(value => value === null)) return null;
    return numbers.reduce((sum, value) => sum + value, 0);
}

export function aggregatePhysicalValues(values) {
    const entered = values.map(value => String(value ?? "").trim()).filter(Boolean);
    if (entered.length === 0) return "";
    const total = sumPhysicalValues(entered);
    return total === null ? entered.join("; ") : total;
}

export function getPhysicalPerformance(entry) {
    const stored = (entry && entry.physicalPerformance) || {};
    if (Array.isArray(stored.indicators)) {
        return Object.fromEntries(QUARTERS.map(quarter => [
            quarter,
            Object.fromEntries(["target", "actual"].map(field => [
                field,
                aggregatePhysicalValues(stored.indicators.map(indicator =>
                    physicalInputValue(indicator?.[quarter]?.[field])))
            ]))
        ]));
    }
    return Object.fromEntries(QUARTERS.map(quarter => {
        const values = stored[quarter] || {};
        return [quarter, {
            target: physicalInputValue(values.target),
            actual: physicalInputValue(values.actual)
        }];
    }));
}

export function parsePerformanceIndicators(text) {
    return String(text ?? "")
        .split(";")
        .map(part => part.trim())
        .filter(Boolean);
}

export function getPhysicalPerformanceIndicators(entry) {
    const stored = (entry && entry.physicalPerformance) || {};
    if (Array.isArray(stored.indicators)) {
        return stored.indicators.map(indicator => ({
            label: String(indicator && indicator.label || "").trim(),
            ...Object.fromEntries(QUARTERS.map(quarter => {
                const values = indicator && indicator[quarter] || {};
                return [quarter, {
                    target: physicalInputValue(values.target),
                    actual: physicalInputValue(values.actual)
                }];
            }))
        }));
    }
    if (!QUARTERS.some(quarter => stored[quarter])) return [];
    const hasQuarterValues = QUARTERS.some(quarter =>
        physicalInputValue(stored[quarter]?.target).trim() !== ""
        || physicalInputValue(stored[quarter]?.actual).trim() !== "");
    if (!hasQuarterValues) return [];
    return [{
        label: String(entry && entry.performanceIndicators || (entry && entry.outputUnit
            ? `Quarterly output (${entry.outputUnit})`
            : "Quarterly output")).trim(),
        ...Object.fromEntries(QUARTERS.map(quarter => {
            const values = stored[quarter] || {};
            return [quarter, {
                target: physicalInputValue(values.target),
                actual: physicalInputValue(values.actual)
            }];
        }))
    }];
}

export function getEditablePhysicalIndicators(entry) {
    const existing = getPhysicalPerformanceIndicators(entry);
    if (existing.length > 0) return existing;
    const declared = parsePerformanceIndicators(entry && entry.performanceIndicators);
    if (declared.length > 0) {
        return declared.map(label => ({
            label,
            ...emptyPhysicalPerformance()
        }));
    }
    return [{
        label: "",
        ...emptyPhysicalPerformance()
    }];
}

export function getPhysicalMonitoringRows(entry, { includeEmptyEditable = false } = {}) {
    if (!entry) return [];
    const saved = getPhysicalPerformanceIndicators(entry).filter(indicator =>
        indicator.label !== ""
        || QUARTERS.some(quarter =>
            String(indicator[quarter]?.target ?? "").trim() !== ""
            || String(indicator[quarter]?.actual ?? "").trim() !== ""));
    if (saved.length > 0) {
        return saved.map(indicator => {
            const label = indicator.label || parsePerformanceIndicators(entry.performanceIndicators)[0] || "";
            return {
                entry,
                label,
                hasIndicator: label !== "",
                quarters: Object.fromEntries(QUARTERS.map(quarter => [quarter, {
                    target: String(indicator[quarter]?.target ?? ""),
                    actual: String(indicator[quarter]?.actual ?? "")
                }]))
            };
        });
    }
    const declared = parsePerformanceIndicators(entry.performanceIndicators);
    if (declared.length > 0) {
        return declared.map(label => ({
            entry,
            label,
            hasIndicator: true,
            quarters: emptyPhysicalPerformance()
        }));
    }
    if (includeEmptyEditable) {
        return [{
            entry,
            label: "",
            hasIndicator: false,
            quarters: emptyPhysicalPerformance()
        }];
    }
    return [];
}

export function getPhysicalPerformanceMetadata(entry) {
    const stored = (entry && entry.physicalPerformance) || {};
    return {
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
    const specialPurposeAmounts = Object.fromEntries([
        "developmentFund",
        "ldrrmf",
        "gad",
        "otherSpas"
    ].map(key => [key, Number(stored[key]) || 0]));
    return {
        ...amounts,
        ...specialPurposeAmounts,
        isAssignedAnnualBudget: Boolean(stored.isAssignedAnnualBudget),
        totalAmount: budgetPlanCategories.reduce((sum, category) => sum + amounts[category.key], 0)
            + Object.values(specialPurposeAmounts).reduce((sum, amount) => sum + amount, 0)
    };
}

export function buildExecutiveBudgetEntryActions({ canWrite, canAdopt, entry }) {
    const buttons = [];
    const id = entry && entry.id ? entry.id : "";
    const adopted = Boolean(entry && entry.isAdopted);
    if (canWrite) {
        if (!adopted) {
            buttons.push(
                `<button type="button" data-budget-id="${id}" data-action="editExecutiveBudgetEntryInObjectForm" data-arg-from="budgetId" class="rounded border border-blue-200 px-2 py-1 text-[10px] font-semibold text-blue-800 hover:bg-blue-50">Edit</button>`
            );
        }
        buttons.push(
            `<button type="button" data-budget-id="${id}" data-action="deleteExecutiveBudgetEntry" data-arg-from="budgetId" class="rounded border border-red-200 px-2 py-1 text-[10px] font-semibold text-red-800 hover:bg-red-50">Delete</button>`
        );
    }
    if (canAdopt && !adopted) {
        buttons.push(
            `<button type="button" data-budget-id="${id}" data-action="adoptExecutiveBudgetEntry" data-arg-from="budgetId" class="rounded border border-emerald-300 px-2 py-1 text-[10px] font-semibold text-emerald-800 hover:bg-emerald-50">Approve &amp; Adopt</button>`
        );
    }
    if (buttons.length === 0) {
        return '<span class="text-[10px] text-slate-400">Read only</span>';
    }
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
