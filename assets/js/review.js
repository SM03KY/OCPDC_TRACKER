// Review workflow helpers.
//
// The lifecycle is DRAFT -> PENDING -> POSTED, plus CHANGES_REQUESTED and REJECTED. These are
// pure functions over that vocabulary and the review thread, shared by the ledger table, the
// guided AIP form and the review inbox so the labels and the legal transitions are declared once.

export const ENTRY_STATUSES = ["DRAFT", "PENDING", "POSTED", "CHANGES_REQUESTED", "REJECTED"];

const STATUS_META = {
    DRAFT: { label: "Draft", tone: "bg-amber-100 text-amber-800 border-amber-200" },
    PENDING: { label: "Pending Review", tone: "bg-blue-100 text-blue-800 border-blue-200" },
    POSTED: { label: "Posted", tone: "bg-emerald-100 text-emerald-800 border-emerald-200" },
    CHANGES_REQUESTED: { label: "Changes Requested", tone: "bg-orange-100 text-orange-900 border-orange-200" },
    REJECTED: { label: "Rejected", tone: "bg-red-100 text-red-800 border-red-200" }
};

export const REVIEW_ACTIONS = {
    SUBMIT: "Submitted for review",
    RESUBMIT: "Resubmitted after revision",
    APPROVE: "Approved and posted",
    REQUEST_CHANGES: "Changes requested",
    REJECT: "Rejected",
    COMMENT: "Comment"
};

/** The decisions a reviewer can take on a pending entry: decision -> the status it moves to. */
export const REVIEW_DECISIONS = {
    approve: "POSTED",
    request_changes: "CHANGES_REQUESTED",
    reject: "REJECTED"
};

export function statusLabel(status) {
    return (STATUS_META[status] && STATUS_META[status].label) || String(status || "");
}

export function statusTone(status) {
    return (STATUS_META[status] && STATUS_META[status].tone) || "bg-slate-100 text-slate-600 border-slate-200";
}

/** The statuses a transition may come from, for a given target status. */
export function statusCanTransition(from, to) {
    const allowed = {
        PENDING: ["DRAFT", "CHANGES_REQUESTED", "REJECTED"],
        POSTED: ["DRAFT", "PENDING"],
        CHANGES_REQUESTED: ["PENDING"],
        REJECTED: ["PENDING"]
    };
    return (allowed[to] || []).includes(from);
}

/** Which review decisions apply to an entry, given its status and the caller's capabilities. */
export function availableReviewDecisions(status, canReview, canComment) {
    if (status === "PENDING" && canReview) return ["approve", "request_changes", "reject", ...(canComment ? ["comment"] : [])];
    if (canComment) return ["comment"];
    return [];
}

export function requiresReviewMessage(decision) {
    return decision === "request_changes" || decision === "reject";
}

/** The payload the review-decision endpoint expects. */
export function buildReviewDecisionPayload(id, decision, message, baseRevision) {
    return { id, decision, message: String(message || ""), baseRevision: Number.isInteger(baseRevision) ? baseRevision : null };
}

/** A short human line describing one event in the thread. */
export function describeReviewEvent(event) {
    const label = REVIEW_ACTIONS[event.action] || event.action;
    if (event.priorStatus && event.newStatus && event.priorStatus !== event.newStatus) {
        return `${label} (${statusLabel(event.priorStatus)} → ${statusLabel(event.newStatus)})`;
    }
    return label;
}

/**
 * The pre-submission review summary: the values a reviewer is about to look at, grouped.
 * Returns sections of { label, value } pairs, with the amounts already summed.
 */
export function buildReviewSummary(entry) {
    const money = value => (Number(value) || 0).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const total = ["psAmount", "mooeAmount", "feAmount", "coAmount"].reduce((sum, key) => sum + (Number(entry[key]) || 0), 0);
    return [
        {
            title: "Project",
            pairs: [
                ["Reference code", entry.aipRefCode || "—"],
                ["Title", entry.ppaDescription || "—"],
                ["Implementing office", entry.officeDepartment || "—"],
                ["Funding source", entry.fundingSource || "—"]
            ]
        },
        {
            title: "Schedule and outputs",
            pairs: [
                ["Start", entry.startDate || "—"],
                ["Completion", entry.completionDate || "—"],
                ["Expected outputs", entry.expectedOutputs || "—"],
                ["Performance indicator", entry.performanceIndicators || "—"]
            ]
        },
        {
            title: "Financial requirement",
            pairs: [
                ["Personal Services", money(entry.psAmount)],
                ["MOOE", money(entry.mooeAmount)],
                ["Financial Expenses", money(entry.feAmount)],
                ["Capital Outlay", money(entry.coAmount)],
                ["Total investment", money(total)]
            ]
        },
        {
            title: "Climate tagging",
            pairs: [
                ["Adaptation", money(entry.ccAdaptation)],
                ["Mitigation", money(entry.ccMitigation)],
                ["Typology code", entry.ccTypologyCode || "—"]
            ]
        }
    ];
}

/** Validates the guided form's fields; returns a list of { field, message } errors. */
export function validateAipFormFields(fields, options = {}) {
    const errors = [];
    const require = (field, label) => {
        if (!String(fields[field] || "").trim()) errors.push({ field, message: `${label} is required.` });
    };
    require("ppaDescription", "Program / project / activity title");
    require("officeDepartment", "Implementing office");
    require("startDate", "Schedule start date");
    require("completionDate", "Completion date");
    require("expectedOutputs", "Expected outputs");
    if (!fields.fundingSource) errors.push({ field: "fundingSource", message: "Choose a funding source." });
    if (fields.startDate && fields.completionDate && new Date(fields.startDate) > new Date(fields.completionDate)) {
        errors.push({ field: "completionDate", message: "The completion date cannot be before the start date." });
    }
    const total = ["psAmount", "mooeAmount", "feAmount", "coAmount"].reduce((sum, key) => sum + (Number(fields[key]) || 0), 0);
    const climate = (Number(fields.ccAdaptation) || 0) + (Number(fields.ccMitigation) || 0);
    if (climate > total + 0.005) {
        errors.push({ field: "ccAdaptation", message: "Climate adaptation and mitigation cannot exceed the total investment." });
    }
    const refCode = String(fields.aipRefCode || "").trim().toUpperCase();
    if (refCode && Array.isArray(options.otherRefCodes) && options.otherRefCodes.includes(refCode)) {
        errors.push({ field: "aipRefCode", message: `AIP Ref Code "${refCode}" is already used in this fiscal year.` });
    }
    return errors;
}

/** How far through the form the encoder is, as a 0..100 percentage. */
export function formProgress(sections) {
    let filled = 0;
    let total = 0;
    for (const section of sections) {
        for (const done of section.fields) {
            total += 1;
            if (done) filled += 1;
        }
    }
    return total === 0 ? 0 : Math.round((filled / total) * 100);
}
