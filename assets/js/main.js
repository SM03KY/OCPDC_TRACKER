import { escapeHTML, formatCurrency, formatTimestamp } from "./format.js";
import { filterAuditLogs } from "./audit.js";
import { csvEscape, buildCsv, parseCsv, downloadCSV } from "./csv.js";
import { createApiClient } from "./api.js";
import { capabilityAllows, officeOwnsRow, aipEntryOfficeOptions, sessionSummary, orderedFiscalYears, fiscalYearLocked } from "./session.js";
import {
    QUARTERS,
    aggregatePhysicalValues,
    budgetPlanCategories,
    getBudgetPerformance,
    emptyPhysicalPerformance,
    getEditablePhysicalIndicators,
    getPhysicalMonitoringRows,
    getPhysicalPerformance,
    getPhysicalPerformanceIndicators,
    getPhysicalPerformanceMetadata,
    isPhysicalPerformanceQuarterLocked,
    sumPhysicalValues,
    getBudgetPlan,
    getLinkedPpaBudgetSummary,
    validateBudgetPlan,
    getCpdoAdjustedAppropriation,
    getCpdoObligationTotal,
    getBudgetUtilization,
    getExecutiveBudgetAnnualAmount,
    buildExecutiveBudgetEntryActions
} from "./budget.js?v=23";
import {
    ENTRY_STATUSES,
    REVIEW_ACTIONS,
    REVIEW_DECISIONS,
    statusLabel,
    statusTone,
    availableReviewDecisions,
    requiresReviewMessage,
    buildReviewDecisionPayload,
    describeReviewEvent,
    buildReviewSummary,
    validateAipFormFields,
    formProgress
} from "./review.js";
import { entryTotal, displayFundingSource, matchesLedgerFilters, compareOfficeNames, compareAipEntriesByOffice, buildAipEntryFields, draftKey, entryOfficeKey, officeFilterOptions } from "./ledger.js?v=19";
import { headerNavigation, navItemIsCurrent, navItemReadOnly, navLabel } from "./navigation.js?v=26";
import { REPORT_TYPES, REPORT_GROUPS, reportTypeMeta, reportNeedsCompareYear, defaultCompareYear, buildReportQuery, reportPrintHref, reportCsvHref, formatReportValue } from "./reports.js?v=18";
import { openModal, closeModal, isModalOpen, notify, setInlineError } from "./ui.js";
import { passwordPolicyChecks } from "./password.js";

// GovPlan Tracker application entry point. Extracted from the former single-file
// aip_role_based_ledger_system.html; the inline <style> and <script> now live in assets/.

        // Global State
        let aipEntries = [];
        let monitoringYearEntries = {};
        let executiveBudgetEntries = [];
        let officeExpenditureObjects = [];
        let executiveBudgetObligationTotals = [];
        let executiveBudgetIndexSaving = false;
        let activeExecutiveBudgetIndexEntryId = "";
        let activeOfficeExpenditureObjectId = "";
        let editingOfficeExpenditureObjectId = "";
        let editingExecutiveBudgetEntryId = "";
        const officeObjectExpenditureCategories = new Set(["PS", "MOOE", "FE", "CO"]);
        const spaExpenseLineByFundingSource = {
            "20% Development Fund": "DEVF",
            "LDRRMF (5% Calamity)": "LDRR",
            "GAD Fund": "GAD",
            "Other Special Purpose Appropriation": "OTHR"
        };
        const spaFundingSources = new Set(Object.keys(spaExpenseLineByFundingSource));
        const officeObjectTypeDetails = {
            PS: { label: "PS — Personal Services", indexCategory: "psAmount", spaSource: "" },
            MOOE: { label: "MOOE — Maintenance and Other Operating Expenses", indexCategory: "mooeAmount", spaSource: "" },
            FE: { label: "FE — Financial Expenses", indexCategory: "feAmount", spaSource: "" },
            CO: { label: "CO — Capital Outlay", indexCategory: "coAmount", spaSource: "" },
            DEVF: { label: "20% Development Fund", indexCategory: "specialPurposeAmount", spaSource: "20% Development Fund" },
            LDRR: { label: "LDRRMF (5% Calamity)", indexCategory: "specialPurposeAmount", spaSource: "LDRRMF (5% Calamity)" },
            GAD: { label: "GAD Fund", indexCategory: "specialPurposeAmount", spaSource: "GAD Fund" },
            OTHR: { label: "Other Special Purpose Appropriation", indexCategory: "specialPurposeAmount", spaSource: "Other Special Purpose Appropriation" }
        };
        let ppaBudgetTotals = {};
        let cpdoLinkedAipIds = [];
        let obligationRequests = [];
        let obligationOfficeBudgets = [];
        let obligationRequestsFilterInitialized = false;
        let auditLogs = [];
        let auditHasMore = false;
        let auditLoadingOlder = false;
        let currentRole = "IT_ADMIN";
        let currentUser = null;
        // The server's capability map for this account. Every control below is decided from it
        // rather than from the role name, so the buttons can no longer disagree with the rules
        // the API enforces.
        let capabilities = {};
        let offices = [];
        let roleLabels = {};
        let csrfToken = "";
        // Fiscal-year state. `activeFiscalYear` is the server's one open year; `selectedFiscalYear`
        // is the year the user is viewing, which defaults to the active one.
        let fiscalYears = [];
        let activeFiscalYear = null;
        let selectedFiscalYear = null;
        let pendingFiscalYear = null;
        let fiscalYearCreationInProgress = false;
        let reviewHistoryCache = {};
        let currentReport = null;
        let reportRequestVersion = 0;
        let reportPage = 0;
        const reportPageSize = 100;
        let xlsxLoadPromise = null;
        let currentReportType = "aip_register";
        // The comparison's second year and its grouping. Both are read back from the controls the
        // hub renders, so the report, its CSV and its printable page always describe the same pair
        // of years rather than whatever the last request happened to use.
        let currentReportGroup = REPORT_GROUPS[0].group;
        let lastEventId = 0;
        let ledgerPage = 1;
        const ledgerPageSize = 50;
        let dashboardView = "ledger";
        let roleDashboardMode = "budget";
        // The landing view is chosen once per session. Every later data load re-runs the role UI
        // (capability changes, a fiscal-year switch, a live refresh), and none of those may throw
        // the user out of the view they are reading.
        let landingViewApplied = false;
        let ledgerRefreshInProgress = false;
        let ledgerSaveRequests = 0;
        let allocationChart = null;
        let utilizationChart = null;
        let specialPurposeChart = null;
        let specialPurposeUtilizationChart = null;
        let dashboardOverviewMode = "aip";
        let dashboardSpaUtilizationPeriod = "annual";

        // Initialization
        let applicationDataLoaded = false;

        /**
         * Is this failure the session being gone, rather than the server being unable to answer?
         *
         * apiRequest() already sends a lost session (401/419) to the sign-in page through its
         * onUnauthorized hook, so the shell only has to keep quiet and let that happen. Every other
         * status -- a 500 from a database that is not answering, a schema that is out of date, a
         * request that never arrived -- is a server fault, and it must not be read as "you are
         * signed out".
         */
        function isLostSession(error) {
            return !!error && (error.status === 401 || error.status === 419);
        }

        /**
         * Says what stopped the shell from loading, in the shell, without signing anyone out.
         *
         * Bouncing to login.php on any failure was the bug that made this page unreachable: with a
         * session that is perfectly valid, login.php answers by redirecting straight back to
         * app.php, which fails the same way -- an endless loop with no reason on screen for it.
         * The body starts hidden and is only revealed once the first load has run, so a failure
         * also has to reveal it, or the reason would be reported to a blank page.
         */
        function reportLoadProblem(message) {
            document.body.style.visibility = "visible";
            const banner = document.getElementById("appLoadError");
            if (!banner) {
                notify(message);
                return;
            }
            banner.textContent = message;
            banner.classList.remove("hidden");
        }

        /** Clears that banner: a load that worked has nothing left to explain. */
        function clearLoadProblem() {
            const banner = document.getElementById("appLoadError");
            if (banner) banner.classList.add("hidden");
        }

        window.onload = async function() {
            applyTheme(localStorage.getItem("aip_theme") || "light");
            try {
                applySession(await apiRequest("me"));
            } catch (error) {
                if (!isLostSession(error)) {
                    reportLoadProblem("Your account could not be read: " + loadErrorMessage(error) + " Reload the page to try again.");
                }
                return;
            }
            if (currentUser.mustChangePassword) {
                // The server refuses every read until a temporary password is replaced, so show the
                // change-password dialog on its own and load the ledger only once it succeeds.
                document.body.style.visibility = "visible";
                updateRoleUI();
                openChangePasswordModal(true);
                return;
            }
            await loadApplicationData();
        };

        function loadErrorMessage(error) {
            return error && error.message ? error.message : "The server did not answer.";
        }

        /**
         * Loads everything this role may see and starts live updates. Safe to call once the
         * session is clear of a forced password change.
         *
         * The ledger is the load: if that read fails there is nothing to render, so the failure is
         * reported and the shell stays where it is. The two panels beside it are not -- a database
         * that cannot answer one of them stops that panel, not the register the user came to read,
         * which is why each is caught on its own and its reason shown as a warning instead.
         */
        async function loadApplicationData() {
            if (!can("view.ledger")) {
                // An account that does not read the program still gets a working shell. The
                // administrator reads the audit trail; nothing else in the dashboard is offered,
                // and asking for the ledger would only earn a 403 the person cannot act on.
                if (can("view.audit")) {
                    try {
                        await refreshAuditTrail();
                    } catch (error) {
                        reportLoadProblem("The audit trail could not be loaded: " + loadErrorMessage(error) + " Reload the page to try again.");
                        return;
                    }
                }

                clearLoadProblem();
                document.body.style.visibility = "visible";
                updateRoleUI();
                return;
            }
            let state;
            try {
                state = await apiRequest("ledger", { query: fiscalYearQuery() });
            } catch (error) {
                if (!isLostSession(error)) {
                    reportLoadProblem("The ledger could not be loaded: " + loadErrorMessage(error) + " Reload the page to try again.");
                }
                return;
            }
            aipEntries = state.entries;
            auditLogs = state.auditLogs;
            lastEventId = Number.isInteger(state.lastEventId) ? state.lastEventId : 0;
            ppaBudgetTotals = {};
            const warnings = [];
            const comparisonState = await loadMonitoringYearEntries(aipEntries);
            if (comparisonState.lostSession) return;
            monitoringYearEntries = comparisonState.entriesByYear;
            warnings.push(...comparisonState.warnings);
            if (can("view.budget.objects")) {
                try {
                    const budgetState = await apiRequest("budgets", { query: fiscalYearQuery() });
                    executiveBudgetEntries = budgetState.entries;
                    officeExpenditureObjects = Array.isArray(budgetState.officeObjects) ? budgetState.officeObjects : [];
                    executiveBudgetObligationTotals = Array.isArray(budgetState.obligationTotals)
                        ? budgetState.obligationTotals
                        : [];
                } catch (error) {
                    if (isLostSession(error)) return;
                    warnings.push("the Executive Budget could not be read: " + loadErrorMessage(error));
                }
            }
            if (can("view.ppa.budget")) {
                try {
                    const summaryState = await apiRequest("ppa-budget-totals", { query: fiscalYearQuery() });
                    ppaBudgetTotals = summaryState.entries || {};
                } catch (error) {
                    if (isLostSession(error)) return;
                    warnings.push("linked PPA budget totals could not be read: " + loadErrorMessage(error));
                }
            }
            if (can("view.obligations")) {
                try {
                    const registerState = await apiRequest("cpdo-registers", { query: fiscalYearQuery() });
                    cpdoLinkedAipIds = registerState.aipEntryIds;
                    const requestState = await apiRequest("obligation-requests", { query: fiscalYearQuery() });
                    obligationRequests = Array.isArray(requestState.requests) ? requestState.requests : [];
                    obligationOfficeBudgets = Array.isArray(requestState.officeBudgets) ? requestState.officeBudgets : [];
                } catch (error) {
                    if (isLostSession(error)) return;
                    warnings.push("the obligation register and ObR requests could not be read: " + loadErrorMessage(error));
                }
            }
            // An empty ledger is a legitimate state -- a new fiscal year starts empty -- so
            // nothing is seeded here. The client used to write four demonstration projects
            // into any empty ledger on the first administrator sign-in, which meant a cleared
            // program silently refilled itself with fictitious PPAs (two of them POSTED, and
            // therefore counted in the official totals and analytics).
            if (warnings.length) {
                // No full stop after the joined reasons: the server's own message usually ends in
                // one, and "configured.. Reload" is exactly the kind of detail that makes an
                // operator distrust the rest of the notice.
                reportLoadProblem("Part of this page could not be loaded, so it may be out of date: " + warnings.join("; ") + " Reload the page to try again.");
            } else {
                clearLoadProblem();
            }
            applicationDataLoaded = true;
            document.body.style.visibility = "visible";
            updateRoleUI();
            populateFilterDropdowns();
            renderLedgerTable();
            renderMetrics();
            renderAuditTrail();
            if (can("view.budget")) renderExecutiveBudget();
            renderObligationRequests();
            renderReviewInbox();
            startLiveUpdates();
        }

        function applyTheme(theme) {
            const isDark = theme === "dark";
            document.documentElement.dataset.theme = isDark ? "dark" : "light";
            const toggle = document.getElementById("themeToggle");
            const icon = document.getElementById("themeIcon");
            toggle.title = isDark ? "Switch to light mode" : "Switch to dark mode";
            toggle.setAttribute("aria-label", toggle.title);
            icon.className = isDark ? "fa-solid fa-sun" : "fa-solid fa-moon";
            if (allocationChart && utilizationChart) updateDashboardCharts();
        }

        function toggleTheme() {
            const nextTheme = document.documentElement.dataset.theme === "dark" ? "light" : "dark";
            localStorage.setItem("aip_theme", nextTheme);
            applyTheme(nextTheme);
        }

        // API access lives in api.js; the client reads the session token lazily so a re-issued
        // CSRF token (a sign-in, a password change) is picked up without re-creating the client.
        const apiRequest = createApiClient({
            getCsrfToken: () => csrfToken,
            onUnauthorized: () => window.location.replace("login.php")
        });

        // Each write touches exactly one ledger entry and carries the revision its editor started
        // from, so two people working on different AIPs never wait on each other. The server answers
        // with the row it actually stored, and that answer is what the table renders.
        function replaceEntry(entry) {
            if (!entry || !entry.id) return entry;
            const index = aipEntries.findIndex(item => item.id === entry.id);
            if (index === -1) aipEntries = [entry, ...aipEntries];
            else aipEntries[index] = entry;
            if (selectedFiscalYear) monitoringYearEntries[selectedFiscalYear] = aipEntries;
            return entry;
        }

        function entryRevision(entry) {
            return entry && Number.isInteger(entry.revision) ? entry.revision : null;
        }

        function adoptEvent(result) {
            if (result && Number.isInteger(result.eventId) && result.eventId > lastEventId) lastEventId = result.eventId;
            return result;
        }

        // The row and revision an open editor was built from. A live refresh may move the row
        // underneath the editor, so every write goes out against what the person actually saw.
        let editorLoadedEntry = null;
        let editorBaseRevision = null;

        function pinEditorEntry(entry) {
            editorLoadedEntry = entry ? { ...entry } : null;
            editorBaseRevision = entryRevision(entry);
            return editorLoadedEntry;
        }

        function clearPinnedEditor() {
            editorLoadedEntry = null;
            editorBaseRevision = null;
        }

        // Budget rows live in their own collection, so the budget form keeps its own baseline.
        let budgetEditorRevision = null;

        async function saveEntry(entry, baseRevision = entryRevision(entry)) {
            ledgerSaveRequests++;
            try {
                const result = adoptEvent(await apiRequest("entry-save", {
                    method: "POST",
                    body: JSON.stringify({ entry, baseRevision })
                }));
                return replaceEntry(result.entry);
            } finally {
                ledgerSaveRequests--;
            }
        }

        async function changeEntryStatus(id, status, baseRevision, extra = {}) {
            ledgerSaveRequests++;
            try {
                const result = adoptEvent(await apiRequest("entry-status", {
                    method: "POST",
                    body: JSON.stringify({ id, status, baseRevision, ...extra })
                }));
                return replaceEntry(result.entry);
            } finally {
                ledgerSaveRequests--;
            }
        }

        async function removeEntry(id, baseRevision) {
            ledgerSaveRequests++;
            try {
                return adoptEvent(await apiRequest("entry-delete", {
                    method: "POST",
                    body: JSON.stringify({ id, baseRevision })
                }));
            } finally {
                ledgerSaveRequests--;
            }
        }

        async function saveCpdoRegisterEntry(entryId, register, baseRevision) {
            ledgerSaveRequests++;
            try {
                const result = adoptEvent(await apiRequest("cpdo-register", {
                    method: "POST",
                    body: JSON.stringify({ aipEntryId: entryId, register, baseRevision })
                }));
                replaceEntry(result.entry);
                return result;
            } finally {
                ledgerSaveRequests--;
            }
        }

        // ---- Concurrent edits -----------------------------------------------------------------
        // A lost race answers 409 with the row the database holds right now. The editor stays open
        // and the dialog lists every field that moved, so no one's text is replaced unseen.
        const entryFieldLabels = {
            aipRefCode: "AIP Ref Code",
            ppaDescription: "PPA Description",
            officeDepartment: "Office / Department",
            startDate: "Schedule Start Date",
            completionDate: "Schedule Completion Date",
            expectedOutputs: "Expected Outputs",
            majorFinalOutput: "Major Final Output",
            performanceIndicators: "Performance Indicators",
            outputUnit: "Output Unit",
            fundingSource: "Funding Source",
            psAmount: "Personal Services",
            mooeAmount: "MOOE",
            feAmount: "Financial Expenses",
            coAmount: "Capital Outlay",
            ccAdaptation: "Climate Adaptation",
            ccMitigation: "Climate Mitigation",
            ccTypologyCode: "CC Typology Code",
            status: "Status",
            createdBy: "Created By",
            approvedBy: "Approved By",
            adminRemarks: "Administrator Remark",
            budgetPlan: "Quarterly Budget Plan",
            budgetPerformance: "Budget Performance",
            physicalPerformance: "Physical Performance",
            cpdoRegister: "Obligation Request"
        };
        const conflictTransportFields = ["id", "revision", "updatedAt"];
        let conflictTask = null;

        function closeConflictModal() {
            document.getElementById("conflictModal").classList.add("hidden");
            conflictTask = null;
        }

        function formatConflictValue(value) {
            if (value === undefined || value === null || value === "") return "—";
            if (typeof value === "number") return formatCurrency(value);
            const text = typeof value === "string" ? value : JSON.stringify(value);
            return text.length > 240 ? `${text.slice(0, 237)}…` : text;
        }

        function conflictDiffRows(mine, theirs) {
            const keys = [...new Set([...Object.keys(mine || {}), ...Object.keys(theirs || {})])]
                .filter(key => !conflictTransportFields.includes(key))
                .filter(key => JSON.stringify(mine?.[key] ?? null) !== JSON.stringify(theirs?.[key] ?? null));
            const rows = keys.map(key => ({
                label: entryFieldLabels[key] || key,
                theirs: formatConflictValue(theirs?.[key]),
                mine: formatConflictValue(mine?.[key])
            }));
            if (rows.length === 0) {
                rows.push({ label: "Revision", theirs: `#${theirs?.revision ?? "?"}`, mine: "your copy already matched" });
            }
            return rows;
        }

        /** Returns true when the conflict dialog has taken ownership of the failed write. */
        function onWriteConflict(exception, task) {
            if (exception.status !== 409 || !exception.current || typeof exception.current !== "object") return false;
            conflictTask = { ...task, theirs: exception.current };
            document.getElementById("conflictDiffBody").innerHTML = conflictDiffRows(task.mine, exception.current)
                .map(row => `
                    <tr>
                        <td class="p-2 align-top font-semibold text-slate-700">${escapeHTML(row.label)}</td>
                        <td class="p-2 align-top break-words text-slate-600">${escapeHTML(row.theirs)}</td>
                        <td class="p-2 align-top break-words text-amber-800">${escapeHTML(row.mine)}</td>
                    </tr>
                `).join("");
            document.getElementById("conflictMessage").textContent = exception.message;
            document.getElementById("conflictModal").classList.remove("hidden");
            return true;
        }

        function conflictReloadTheirs() {
            const task = conflictTask;
            if (!task) return;
            const theirs = task.theirs;
            closeConflictModal();
            replaceEntry(theirs);
            populateFilterDropdowns();
            renderLedgerTable();
            renderMetrics();
            renderCpdoDashboard();
            if (task.rebase) task.rebase(theirs);
        }

        async function conflictSaveMine() {
            const task = conflictTask;
            if (!task) return;
            const button = document.getElementById("conflictSaveMine");
            button.disabled = true;
            try {
                const result = await task.attempt(entryRevision(task.theirs));
                closeConflictModal();
                await task.applied(result);
            } catch (error) {
                closeConflictModal();
                alert(error.message);
            } finally {
                button.disabled = false;
            }
        }

        /**
         * Runs one per-entry write. A lost race opens the diff dialog; any other failure is handed to
         * the caller's own error surface so every editor keeps reporting errors in place.
         */
        async function performEntryWrite({ mine = null, baseRevision = null, attempt, applied, rebase = null, report = error => alert(error.message) }) {
            try {
                await applied(await attempt(baseRevision ?? entryRevision(mine)));
            } catch (error) {
                if (!onWriteConflict(error, { mine, attempt, applied, rebase })) report(error);
            }
        }

        async function refreshLedgerFromServer({ force = false } = {}) {
            // A role without the ledger has nothing to refresh, and polling it would answer 403
            // four seconds at a time.
            if (!can("view.ledger")) return;
            if (ledgerRefreshInProgress) return;
            if (!force && (ledgerSaveRequests > 0 || document.hidden)) return;
            ledgerRefreshInProgress = true;
            try {
                const state = await apiRequest("ledger", { query: fiscalYearQuery() });
                if (Number.isInteger(state.lastEventId) && state.lastEventId > lastEventId) lastEventId = state.lastEventId;
                const budgetState = can("view.budget.objects") ? await apiRequest("budgets", { query: fiscalYearQuery() }) : null;
                const ppaBudgetState = can("view.ppa.budget") ? await apiRequest("ppa-budget-totals", { query: fiscalYearQuery() }) : null;
                const registerState = can("view.obligations") ? await apiRequest("cpdo-registers", { query: fiscalYearQuery() }) : null;
                const requestState = can("view.obligations") ? await apiRequest("obligation-requests", { query: fiscalYearQuery() }) : null;
                if (!force && ledgerSaveRequests > 0) return;
                const nextEntries = Array.isArray(state.entries) ? state.entries : [];
                const entriesChanged = JSON.stringify([...nextEntries].sort((a, b) => String(a.id).localeCompare(String(b.id)))) !==
                    JSON.stringify([...aipEntries].sort((a, b) => String(a.id).localeCompare(String(b.id))));
                const nextAuditLogs = Array.isArray(state.auditLogs) ? state.auditLogs : auditLogs;
                const auditLogsChanged = JSON.stringify(nextAuditLogs) !== JSON.stringify(auditLogs);
                const nextBudgetEntries = budgetState && Array.isArray(budgetState.entries) ? budgetState.entries : executiveBudgetEntries;
                const nextOfficeExpenditureObjects = budgetState && Array.isArray(budgetState.officeObjects)
                    ? budgetState.officeObjects
                    : officeExpenditureObjects;
                const nextBudgetObligationTotals = budgetState && Array.isArray(budgetState.obligationTotals)
                    ? budgetState.obligationTotals
                    : executiveBudgetObligationTotals;
                const nextPpaBudgetTotals = ppaBudgetState && ppaBudgetState.entries ? ppaBudgetState.entries : ppaBudgetTotals;
                const nextCpdoLinkedAipIds = registerState && Array.isArray(registerState.aipEntryIds) ? registerState.aipEntryIds : cpdoLinkedAipIds;
                const nextObligationRequests = requestState && Array.isArray(requestState.requests) ? requestState.requests : obligationRequests;
                const nextObligationOfficeBudgets = requestState && Array.isArray(requestState.officeBudgets) ? requestState.officeBudgets : obligationOfficeBudgets;
                const requestsChanged = JSON.stringify(nextObligationRequests) !== JSON.stringify(obligationRequests) ||
                    JSON.stringify(nextObligationOfficeBudgets) !== JSON.stringify(obligationOfficeBudgets);
                const officeObjectsChanged = JSON.stringify(nextOfficeExpenditureObjects) !== JSON.stringify(officeExpenditureObjects);
                const linkedAipsChanged = JSON.stringify([...nextCpdoLinkedAipIds].sort()) !== JSON.stringify([...cpdoLinkedAipIds].sort());
                const budgetsChanged = JSON.stringify([...nextBudgetEntries].sort((a, b) => String(a.id).localeCompare(String(b.id)))) !==
                    JSON.stringify([...executiveBudgetEntries].sort((a, b) => String(a.id).localeCompare(String(b.id)))) ||
                JSON.stringify(nextBudgetObligationTotals) !== JSON.stringify(executiveBudgetObligationTotals);
                const ppaBudgetTotalsChanged = JSON.stringify(nextPpaBudgetTotals) !== JSON.stringify(ppaBudgetTotals);
                ppaBudgetTotals = nextPpaBudgetTotals;
                cpdoLinkedAipIds = nextCpdoLinkedAipIds;
                obligationRequests = nextObligationRequests;
                obligationOfficeBudgets = nextObligationOfficeBudgets;

                if (entriesChanged) {
                    aipEntries = nextEntries;
                    if (selectedFiscalYear) monitoringYearEntries[selectedFiscalYear] = nextEntries;
                    populateFilterDropdowns();
                    renderLedgerTable();
                    renderMetrics();
                    renderCpdoDashboard();
                }
                if (auditLogsChanged) {
                    auditLogs = nextAuditLogs;
                    renderAuditTrail();
                }
                if (budgetsChanged) {
                    executiveBudgetEntries = nextBudgetEntries;
                    executiveBudgetObligationTotals = nextBudgetObligationTotals;
                }
                if (officeObjectsChanged) officeExpenditureObjects = nextOfficeExpenditureObjects;
                if (budgetsChanged || officeObjectsChanged || (entriesChanged && can("view.budget"))) {
                    renderExecutiveBudget();
                    renderCpdoDashboard();
                }
                if (linkedAipsChanged) renderCpdoDashboard();
                if (requestsChanged) renderObligationRequests();
                if (budgetsChanged || officeObjectsChanged || requestsChanged) renderMetrics();
                if (ppaBudgetTotalsChanged || budgetsChanged) renderMonitoringDashboard();
            } catch (error) {
                console.error("Live ledger refresh failed:", error);
            } finally {
                ledgerRefreshInProgress = false;
            }
        }

        // The server records every ledger event itself; the client only posts the export event
        // (which only it knows about) and then re-reads the trail so it never shows unconfirmed rows.
        async function logAuditAction(action, refCode, details) {
            try {
                if (action === "EXPORT_CSV" || action === "EXPORT_XLSX") {
                    await apiRequest("audit", { method: "POST", body: JSON.stringify({ action, refCode, details }) });
                }
                // A role that cannot read the audit trail must not try to refresh it: the server
                // refuses the read, and the refusal used to surface as a console error on export.
                if (can("view.audit")) await refreshAuditTrail();
            } catch (error) {
                console.error("Audit trail could not be refreshed:", error);
            }
        }

        async function refreshAuditTrail() {
            const state = await apiRequest("audit");
            if (Array.isArray(state.auditLogs)) {
                auditLogs = state.auditLogs;
                renderAuditTrail();
            }
        }

        function getRoleUserName() {
            return currentUser ? currentUser.name : "User";
        }

        // ---- Capabilities ------------------------------------------------------------------
        // `login` and `me` both answer with the caller's capability map, the office list and the
        // role labels. The map is role-level; the office half of the authoring rule is applied
        // per row below, exactly as the server applies it on every write.
        function applySession(session) {
            currentUser = session.user;
            currentRole = currentUser.role;
            csrfToken = session.csrfToken || csrfToken;
            capabilities = session.capabilities || {};
            offices = Array.isArray(session.offices) && session.offices.length
                ? [...session.offices].sort((left, right) => compareOfficeNames(left.name, right.name))
                : offices;
            roleLabels = session.roleLabels || roleLabels;
            const years = orderedFiscalYears(session);
            if (years.length) fiscalYears = years;
            if (Number.isInteger(session.activeFiscalYear)) activeFiscalYear = session.activeFiscalYear;
            // Default every form and view to the active year; keep the user's chosen historical
            // year across a re-read of the session when it still exists.
            if (selectedFiscalYear === null || !fiscalYears.some(item => item.year === selectedFiscalYear)) {
                selectedFiscalYear = activeFiscalYear;
            }
            renderFiscalYearSelector();
        }

        /** The `year` query every year-scoped read carries. */
        function fiscalYearQuery() {
            return selectedFiscalYear ? { year: String(selectedFiscalYear) } : undefined;
        }

        async function loadMonitoringYearEntries(currentEntries) {
            const entriesByYear = selectedFiscalYear ? { [selectedFiscalYear]: currentEntries } : {};
            const warnings = [];
            if (!selectedFiscalYear) return { entriesByYear, warnings };
            const comparisonYears = [selectedFiscalYear - 1, selectedFiscalYear + 1]
                .filter(year => fiscalYears.some(item => item.year === year));
            for (const year of comparisonYears) {
                try {
                    const state = await apiRequest("ledger", { query: { year: String(year) } });
                    entriesByYear[year] = Array.isArray(state.entries) ? state.entries : [];
                } catch (error) {
                    if (isLostSession(error)) return { entriesByYear, warnings, lostSession: true };
                    warnings.push(`FY ${year} comparison data could not be loaded: ${loadErrorMessage(error)}`);
                }
            }
            return { entriesByYear, warnings };
        }

        function renderFiscalYearSelector() {
            const select = document.getElementById("fiscalYearSelect");
            if (!select) return;
            select.replaceChildren();
            let hasSelected = false;
            for (const item of fiscalYears) {
                const option = new Option(item.label + (item.isActive ? " (active)" : ""), String(item.year), false, item.year === selectedFiscalYear);
                select.add(option);
                if (item.year === selectedFiscalYear) hasSelected = true;
            }
            if (!hasSelected && selectedFiscalYear) select.add(new Option(String(selectedFiscalYear), String(selectedFiscalYear), false, true));
            const activeTag = document.getElementById("fiscalYearActiveTag");
            if (activeTag) activeTag.classList.toggle("hidden", selectedFiscalYear !== activeFiscalYear);
            // A closed year says so where the year is chosen, because the refusal that matters is
            // the one the server sends back and this is only the warning before it.
            const closed = fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            const historical = selectedFiscalYear !== null && selectedFiscalYear < activeFiscalYear;
            const closedTag = document.getElementById("fiscalYearClosedTag");
            if (closedTag) closedTag.classList.toggle("hidden", !closed);
            const mayManage = can("fiscal.manage");
            const setActive = document.getElementById("btnSetActiveYear");
            if (setActive) {
                const show = mayManage && !closed && !historical && selectedFiscalYear !== null && selectedFiscalYear !== activeFiscalYear;
                setActive.classList.toggle("hidden", !show);
                setActive.classList.toggle("inline-flex", show);
            }
            // Only an administrator may open a year the ledger has never held.
            const openWrap = document.getElementById("fiscalYearOpenWrap");
            if (openWrap) {
                openWrap.classList.toggle("hidden", !mayManage);
                openWrap.classList.toggle("inline-flex", mayManage);
            }
            // Carrying the program forward starts the next year's AIP, so an administrator is
            // offered it wherever a finished year is on screen; the title names the pair it would
            // act on, since the control itself only shows the year being carried from.
            const carryButton = document.getElementById("btnCarryForward");
            if (carryButton) {
                const canCarry = mayManage && selectedFiscalYear !== null;
                carryButton.classList.toggle("hidden", !canCarry);
                carryButton.classList.toggle("inline-flex", canCarry);
                if (canCarry) {
                    carryButton.title = "Carry the posted program of FY " + selectedFiscalYear + " into FY " + carryForwardTargetYear() + " as drafts";
                }
            }
            // Closing and reopening: offered for a year the administrator may actually change. The
            // active year cannot be closed (new work is written into it), so it only ever shows
            // "Reopen" once it is closed, which cannot happen while it is active.
            const statusButton = document.getElementById("btnFiscalYearStatus");
            if (statusButton) {
                const mayChange = mayManage && selectedFiscalYear !== null && !historical && (closed || selectedFiscalYear !== activeFiscalYear);
                statusButton.classList.toggle("hidden", !mayChange);
                statusButton.classList.toggle("inline-flex", mayChange);
                const label = document.getElementById("fiscalYearStatusLabel");
                const icon = document.getElementById("fiscalYearStatusIcon");
                if (label) label.textContent = closed ? "Reopen year" : "Close year";
                if (icon) icon.className = closed ? "fa-solid fa-lock-open text-[10px]" : "fa-solid fa-lock text-[10px]";
                statusButton.title = closed
                    ? "Reopen this fiscal year so it can be changed again"
                    : "Close this fiscal year: it stays readable, reportable and exportable, but nothing can be written into it";
            }
            // The gear that opens the fiscal-year dialog is offered only to the account that may
            // act on a year; every other role still gets the picker, because reading a year is a
            // read concern the capability map shares with every signed-in account.
            const manageButton = document.getElementById("btnFiscalYearManage");
            if (manageButton) {
                const showManage = mayManage && selectedFiscalYear !== null;
                manageButton.classList.toggle("hidden", !showManage);
                manageButton.classList.toggle("inline-flex", showManage);
            }
            // The dialog names the year it is acting on and says what its state means, so an
            // administrator sees the consequence of "Make active" or "Close year" before pressing
            // it rather than from the refusal afterwards.
            const manageYear = document.getElementById("fiscalYearModalYear");
            if (manageYear) manageYear.textContent = selectedFiscalYear ? "FY " + selectedFiscalYear : "—";
            const manageState = document.getElementById("fiscalYearModalState");
            if (manageState) {
                if (selectedFiscalYear === null) {
                    manageState.textContent = "Choose a fiscal year in the header to manage it.";
                } else if (historical) {
                    manageState.textContent = "Old fiscal year: it remains available for viewing, reports, and exports, but is permanently view-only.";
                } else if (selectedFiscalYear === activeFiscalYear) {
                    manageState.textContent = "The active year: new work is filed here, so it cannot be closed.";
                } else if (closed) {
                    manageState.textContent = "Closed: it stays readable, reportable and exportable, but nothing can be written into it until it is reopened.";
                } else {
                    manageState.textContent = "Readable and reportable, and writable while it is open. Making it active files new work here.";
                }
            }
        }

        /**
         * Opens the fiscal-year dialog, and closes the carry-forward dialog when it opens one.
         *
         * Opening a year, freezing one, making it active and carrying a program forward used to be
         * four permanent buttons in the header; they are acts done a few times a year, so they now
         * live behind this one control next to the year they act on.
         */
        function openFiscalYearModal() {
            if (!can("fiscal.manage")) return;
            renderFiscalYearSelector();
            openModal("fiscalYearModal");
        }

        function closeFiscalYearModal() {
            closeModal("fiscalYearModal");
        }

        // Delegated `change` handlers receive the element, so the new year is read from the picker
        // itself; passing the element around by accident would silently read NaN and never switch.
        async function changeFiscalYear(element) {
            const select = element instanceof Element ? element : document.getElementById("fiscalYearSelect");
            const year = Number(select ? select.value : "");
            if (!Number.isInteger(year) || year === selectedFiscalYear) return;
            selectedFiscalYear = year;
            renderFiscalYearSelector();
            await loadApplicationData();
            await refreshYearScopedViews();
        }

        /**
         * Re-reads the views that are scoped to the selected fiscal year and already on screen.
         *
         * `loadApplicationData()` refreshes the shell -- register, metrics, dashboards, inbox --
         * but the analytics page and an open report carry their own year-scoped reads.
         */
        async function refreshYearScopedViews() {
            if (dashboardView === "analytics") await renderAnalytics();
            // The hub is re-rendered rather than just the table because switching the fiscal year can
            // invalidate the comparison's other year: the picker must never offer the year now on
            // screen, and the report must be rebuilt with the new pair.
            if (dashboardView === "reports" && currentReportType) renderReportsHub();
        }

        /**
         * Closes or reopens the selected fiscal year; administrators only.
         *
         * The server owns the freeze: this only records the decision and re-reads the year list.
         * A write into a closed year is refused by the store with a message naming the year, so an
         * encoder who tries anyway is told why rather than left wondering which button was missing.
         */
        async function toggleFiscalYearStatus() {
            if (!can("fiscal.manage") || !selectedFiscalYear || selectedFiscalYear < activeFiscalYear) return;
            const closing = !fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            const label = "FY " + selectedFiscalYear;
            const question = closing
                ? `Close ${label}? It stays readable, reportable and exportable, but nothing can be written into it until it is reopened.`
                : `Reopen ${label} so it can be changed again?`;
            if (!window.confirm(question)) return;
            try {
                const result = await apiRequest("fiscal-year-status", {
                    method: "POST",
                    body: JSON.stringify({ year: selectedFiscalYear, status: closing ? "CLOSED" : "OPEN" })
                });
                if (Array.isArray(result.years)) fiscalYears = result.years;
                renderFiscalYearSelector();
                await loadApplicationData();
                await refreshYearScopedViews();
            } catch (error) {
                notify(error.message);
            }
        }

        /** Opens (or re-activates) the selected fiscal year; administrators only. */
        async function setActiveFiscalYear() {
            if (!can("fiscal.manage") || !selectedFiscalYear || selectedFiscalYear < activeFiscalYear) return;
            if (!window.confirm(`Set FY ${selectedFiscalYear} as the Proposed Budget Year? New entries default to it and earlier years become view-only.`)) return;
            try {
                const result = await apiRequest("fiscal-year-set", { method: "POST", body: JSON.stringify({ year: selectedFiscalYear }) });
                if (Array.isArray(result.years)) fiscalYears = result.years;
                if (Number.isInteger(result.activeYear)) activeFiscalYear = result.activeYear;
                renderFiscalYearSelector();
                await loadApplicationData();
                await refreshYearScopedViews();
            } catch (error) {
                notify(error.message);
            }
        }

        /**
         * Opens a fiscal year the ledger has never held, and makes it active.
         *
         * The server creates the row on demand, so this is the one action that starts a new
         * program year; years that already exist are reached through the picker instead.
         */
        async function openFiscalYear() {
            if (!can("fiscal.manage")) return;
            const input = document.getElementById("fiscalYearOpenInput");
            const year = Number(input ? input.value : "");
            if (!Number.isInteger(year) || year < 2000 || year > 2100) {
                notify("Enter a four-digit proposed budget year, for example 2027.");
                return;
            }
            if (year < activeFiscalYear) {
                notify("A Proposed Budget Year cannot move backwards. Old fiscal years are view-only.");
                return;
            }
            const label = "FY " + year;
            if (fiscalYears.some(item => item.year === year)) {
                notify(label + " already exists. Choose it in the picker instead.");
                return;
            }
            pendingFiscalYear = year;
            document.getElementById("fiscalYearConfirmNewYear").textContent = label;
            document.getElementById("fiscalYearConfirmOldYear").textContent = "FY " + activeFiscalYear;
            document.getElementById("fiscalYearConfirmError").textContent = "";
            document.getElementById("fiscalYearConfirmError").classList.add("hidden");
            openModal("fiscalYearConfirmModal");
        }

        function closeFiscalYearConfirmation() {
            if (fiscalYearCreationInProgress) return;
            pendingFiscalYear = null;
            closeModal("fiscalYearConfirmModal");
        }

        async function confirmOpenFiscalYear() {
            if (!can("fiscal.manage") || pendingFiscalYear === null || fiscalYearCreationInProgress) return;
            const year = pendingFiscalYear;
            const confirmButton = document.getElementById("fiscalYearConfirmButton");
            const errorNode = document.getElementById("fiscalYearConfirmError");
            fiscalYearCreationInProgress = true;
            confirmButton.disabled = true;
            confirmButton.textContent = "Setting year...";
            errorNode.textContent = "";
            errorNode.classList.add("hidden");
            try {
                const result = await apiRequest("fiscal-year-set", {
                    method: "POST",
                    body: JSON.stringify({ year, previousYear: activeFiscalYear })
                });
                if (Array.isArray(result.years)) fiscalYears = result.years;
                if (Number.isInteger(result.activeYear)) activeFiscalYear = result.activeYear;
                selectedFiscalYear = activeFiscalYear;
                pendingFiscalYear = null;
                const input = document.getElementById("fiscalYearOpenInput");
                if (input) input.value = "";
                renderFiscalYearSelector();
                closeModal("fiscalYearConfirmModal");
                closeModal("fiscalYearModal");
                try {
                    await loadApplicationData();
                    await refreshYearScopedViews();
                } catch (refreshError) {
                    notify("The Proposed Budget Year was set and the previous year is now view-only, but the page could not refresh: " + refreshError.message);
                }
            } catch (exception) {
                errorNode.textContent = exception.message;
                errorNode.classList.remove("hidden");
            } finally {
                fiscalYearCreationInProgress = false;
                confirmButton.disabled = false;
                confirmButton.textContent = "Confirm and set year";
            }
        }

        /**
         * The year a carry-forward would land in by default.
         *
         * The next year the ledger already holds is the one a planner means -- the year the
         * administrator just opened -- and when there is none, the next calendar year, which is
         * what opening it would create.
         */
        function carryForwardTargetYear() {
            const later = fiscalYears.map(item => Number(item.year)).filter(year => year > selectedFiscalYear).sort((a, b) => a - b);
            return later.length ? later[0] : selectedFiscalYear + 1;
        }

        /**
         * Opens the carry-forward dialog on the year the picker is showing.
         *
         * The server owns the rules -- the target year has to exist, be open and differ from the
         * source -- so the dialog only names the pair and asks; what happened is read back from
         * the answer rather than assumed here.
         */
        function openCarryForwardModal() {
            if (!can("fiscal.manage") || !selectedFiscalYear) return;
            document.getElementById("carryForwardSource").value = "FY " + selectedFiscalYear;
            document.getElementById("carryForwardTarget").value = String(carryForwardTargetYear());
            setInlineError("carryForwardError", "");
            document.getElementById("carryForwardResult").classList.add("hidden");
            document.getElementById("carryForwardSkippedWrap").classList.add("hidden");
            document.getElementById("carryForwardSubmit").disabled = false;
            // One dialog at a time: the carry dialog is opened from the fiscal-year dialog, so the
            // dialog underneath is closed rather than left open behind it.
            closeModal("fiscalYearModal");
            openModal("carryForwardModal");
        }

        function closeCarryForwardModal() {
            closeModal("carryForwardModal");
        }

        /**
         * Carries the posted program of the year on screen into the year named in the dialog.
         *
         * What came back is shown as it is -- how many drafts were created and why each row that
         * was not carried was left alone -- instead of being reduced to a count, because a row
         * that silently did not travel is exactly what a planner needs to know about. When drafts
         * were created the register switches to the year they landed in: adjusting them is the
         * point of the carry.
         */
        async function commitCarryForward() {
            if (!can("fiscal.manage") || !selectedFiscalYear) return;
            const target = Number(document.getElementById("carryForwardTarget").value);
            if (!Number.isInteger(target) || target < 1900 || target > 2999) {
                setInlineError("carryForwardError", "Enter a four-digit fiscal year to carry the program into, for example " + carryForwardTargetYear() + ".");
                return;
            }
            const button = document.getElementById("carryForwardSubmit");
            button.disabled = true;
            setInlineError("carryForwardError", "");
            try {
                const result = await apiRequest("fiscal-carry-forward", {
                    method: "POST",
                    body: JSON.stringify({ fromYear: selectedFiscalYear, toYear: target })
                });
                renderCarryForwardResult(result);
                if (Number(result.carried) > 0) {
                    selectedFiscalYear = Number(result.toYear);
                    renderFiscalYearSelector();
                    await loadApplicationData();
                    await refreshYearScopedViews();
                }
            } catch (error) {
                setInlineError("carryForwardError", error.message);
            } finally {
                button.disabled = false;
            }
        }

        function renderCarryForwardResult(result) {
            const summary = document.getElementById("carryForwardSummary");
            summary.textContent = "";
            const cards = [
                ["Carried forward", Number(result.carried).toLocaleString(), "text-emerald-700"],
                ["Not carried", Number(result.skipped).toLocaleString(), Number(result.skipped) > 0 ? "text-amber-700" : "text-slate-800"],
                ["Into", "FY " + result.toYear, "text-slate-800"]
            ];
            for (const [label, value, tone] of cards) {
                const card = document.createElement("div");
                card.className = "rounded-lg border border-slate-200 bg-slate-50 p-3";
                card.innerHTML = `<p class="text-[10px] uppercase tracking-wide text-slate-500">${escapeHTML(label)}</p><p class="mt-1 text-lg font-bold ${tone}">${escapeHTML(String(value))}</p>`;
                summary.appendChild(card);
            }
            const rows = Array.isArray(result.skippedRefs) ? result.skippedRefs : [];
            const body = document.getElementById("carryForwardSkipped");
            body.textContent = "";
            for (const row of rows) {
                const tr = document.createElement("tr");
                tr.innerHTML = `<td class="p-2 font-mono">${escapeHTML(row.refCode || "\u2014")}</td><td class="p-2 text-slate-600">${escapeHTML(row.label || row.reason || "")}</td>`;
                body.appendChild(tr);
            }
            document.getElementById("carryForwardSkippedWrap").classList.toggle("hidden", rows.length === 0);
            document.getElementById("carryForwardResult").classList.remove("hidden");
        }

        function can(capability) {
            return capabilityAllows(capabilities, capability);
        }

        // The two export shapes the workbook always had: the administrator's AIP-only sheet, the
        // budget sheet for the budget roles, and everything else as the combined sheet.
        function isAipOnlyExport() {
            return can("import.aip");
        }

        function isBudgetExport() {
            return !isAipOnlyExport() && can("view.budget");
        }

        function userOfficeCode() {
            return currentUser && currentUser.officeCode ? String(currentUser.officeCode) : "";
        }

        function officeNameFor(code) {
            const found = offices.find(office => office.code === code);
            return found ? found.name : String(code || "");
        }

        /**
         * Which AIP rows this account may edit.
         *
         * The server decides this authoritatively for every write; here it decides whether the
         * pencil is drawn. A row whose implementing office is not in the canonical list has no
         * department encoder to own it, so only the administrator may repair it -- the same
         * exception the server makes.
         */
        function canEditAipEntry(entry, capability = "aip.edit") {
            if (!entry || entry.status === "POSTED" || !can(capability) || fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear)) return false;
            return officeOwnsRow(userOfficeCode(), entry.officeCode, currentRole);
        }

        let activeOfficeDepartmentOption = -1;

        function renderOfficeDepartmentOptions(query = "") {
            const select = document.getElementById("officeDepartment");
            const listbox = document.getElementById("officeDepartmentOptions");
            const noResults = document.getElementById("officeDepartmentNoResults");
            if (!select || !listbox || !noResults) return;

            const needle = query.trim().toLocaleLowerCase();
            const options = [...select.options].filter(option =>
                option.value && option.textContent.toLocaleLowerCase().includes(needle));
            listbox.replaceChildren();
            options.forEach((sourceOption, index) => {
                const option = document.createElement("button");
                option.type = "button";
                option.id = "officeDepartmentOption-" + index;
                option.setAttribute("role", "option");
                option.dataset.officeDepartmentValue = sourceOption.value;
                option.setAttribute("aria-selected", String(sourceOption.value === select.value));
                option.className = "block w-full px-3 py-2 text-left text-xs text-slate-700 hover:bg-brand-50 focus:bg-brand-50 focus:outline-none";
                option.textContent = sourceOption.textContent;
                option.addEventListener("mousedown", event => event.preventDefault());
                option.addEventListener("click", () => selectOfficeDepartment(sourceOption.value));
                listbox.appendChild(option);
            });
            noResults.classList.toggle("hidden", options.length > 0);
            activeOfficeDepartmentOption = -1;
            const input = document.getElementById("officeDepartmentSearch");
            if (input) input.removeAttribute("aria-activedescendant");
        }

        function setActiveOfficeDepartmentOption(index) {
            const input = document.getElementById("officeDepartmentSearch");
            const listbox = document.getElementById("officeDepartmentOptions");
            if (!input || !listbox) return;
            const options = [...listbox.querySelectorAll('[role="option"]')];
            if (options.length === 0) return;
            activeOfficeDepartmentOption = Math.max(0, Math.min(index, options.length - 1));
            options.forEach((option, optionIndex) => {
                const active = optionIndex === activeOfficeDepartmentOption;
                const selected = option.dataset.officeDepartmentValue === document.getElementById("officeDepartment").value;
                option.classList.toggle("bg-brand-50", active || selected);
                option.setAttribute("aria-selected", String(selected));
            });
            input.setAttribute("aria-activedescendant", options[activeOfficeDepartmentOption].id);
            options[activeOfficeDepartmentOption].scrollIntoView({ block: "nearest" });
        }

        function openOfficeDepartmentOptions() {
            const input = document.getElementById("officeDepartmentSearch");
            const dropdown = document.getElementById("officeDepartmentDropdown");
            if (!input || !dropdown || input.disabled) return;
            renderOfficeDepartmentOptions();
            dropdown.classList.remove("hidden");
            input.setAttribute("aria-expanded", "true");
        }

        function closeOfficeDepartmentOptions() {
            const input = document.getElementById("officeDepartmentSearch");
            const dropdown = document.getElementById("officeDepartmentDropdown");
            if (!input || !dropdown) return;
            dropdown.classList.add("hidden");
            input.setAttribute("aria-expanded", "false");
            input.removeAttribute("aria-activedescendant");
            activeOfficeDepartmentOption = -1;
        }

        function filterOfficeDepartmentOptions(input) {
            const select = document.getElementById("officeDepartment");
            const dropdown = document.getElementById("officeDepartmentDropdown");
            if (!select || !dropdown) return;
            const query = input.value.trim().toLocaleLowerCase();
            const exactMatch = [...select.options].find(option =>
                option.value && option.textContent.trim().toLocaleLowerCase() === query);
            select.value = exactMatch ? exactMatch.value : "";
            renderOfficeDepartmentOptions(input.value);
            dropdown.classList.remove("hidden");
            input.setAttribute("aria-expanded", "true");
            updateFormProgress();
        }

        function selectOfficeDepartment(value) {
            const select = document.getElementById("officeDepartment");
            const input = document.getElementById("officeDepartmentSearch");
            if (!select || !input || ![...select.options].some(option => option.value === value)) return;
            select.value = value;
            input.value = select.selectedOptions[0].textContent;
            closeOfficeDepartmentOptions();
            select.dispatchEvent(new Event("change", { bubbles: true }));
            updateFormProgress();
        }

        function syncOfficeDepartmentSearch() {
            const select = document.getElementById("officeDepartment");
            const input = document.getElementById("officeDepartmentSearch");
            if (!select || !input) return;
            input.value = select.value ? select.selectedOptions[0]?.textContent || select.value : "";
            input.disabled = select.disabled;
            input.setAttribute("aria-disabled", String(select.disabled));
            renderOfficeDepartmentOptions();
        }

        function handleOfficeDepartmentSearchKeydown(event) {
            const dropdown = document.getElementById("officeDepartmentDropdown");
            const listbox = document.getElementById("officeDepartmentOptions");
            if (!dropdown || !listbox) return;
            let options = [...listbox.querySelectorAll('[role="option"]')];
            if (event.key === "ArrowDown" || event.key === "ArrowUp") {
                event.preventDefault();
                if (dropdown.classList.contains("hidden")) {
                    openOfficeDepartmentOptions();
                    options = [...listbox.querySelectorAll('[role="option"]')];
                }
                const lastIndex = options.length - 1;
                if (lastIndex < 0) return;
                const nextIndex = activeOfficeDepartmentOption < 0
                    ? (event.key === "ArrowDown" ? 0 : lastIndex)
                    : activeOfficeDepartmentOption + (event.key === "ArrowDown" ? 1 : -1);
                setActiveOfficeDepartmentOption(nextIndex);
            } else if (event.key === "Enter" && !dropdown.classList.contains("hidden")) {
                event.preventDefault();
                if (activeOfficeDepartmentOption >= 0) {
                    selectOfficeDepartment(options[activeOfficeDepartmentOption].dataset.officeDepartmentValue);
                } else {
                    closeOfficeDepartmentOptions();
                }
            } else if (event.key === "Escape" && !dropdown.classList.contains("hidden")) {
                event.preventDefault();
                closeOfficeDepartmentOptions();
            }
        }

        /** Fills the office pickers from the canonical list the server sent with the session. */
        function populateOfficeOptions() {
            const entryOffice = document.getElementById("officeDepartment");
            if (entryOffice) {
                const previous = entryOffice.value;
                const encoder = currentRole === "ENCODER";
                const availableOffices = [...aipEntryOfficeOptions(offices, currentRole, userOfficeCode())]
                    .sort((left, right) => compareOfficeNames(left.name, right.name));
                const assignedOffice = encoder && availableOffices.length === 1 ? availableOffices[0] : null;
                entryOffice.replaceChildren(new Option(
                    encoder
                        ? (assignedOffice ? "Assigned department" : "No department assigned")
                        : "Choose the implementing office",
                    "",
                    !assignedOffice
                ));
                for (const office of availableOffices) {
                    const isAssignedOffice = office === assignedOffice;
                    entryOffice.add(new Option(office.name, office.name, isAssignedOffice, isAssignedOffice));
                }
                entryOffice.disabled = encoder;
                if (encoder) {
                    entryOffice.value = assignedOffice ? assignedOffice.name : "";
                    const help = document.getElementById("officeDepartmentHelp");
                    if (help) {
                        help.textContent = assignedOffice
                            ? `This account is assigned to ${assignedOffice.name}. Contact an administrator to change it.`
                            : "No department is assigned to this encoder account. Contact an administrator.";
                    }
                } else {
                    if (previous && [...entryOffice.options].some(option => option.value === previous)) entryOffice.value = previous;
                    const help = document.getElementById("officeDepartmentHelp");
                    if (help) help.textContent = "The implementing office decides which department encoder owns this entry.";
                }
                syncOfficeDepartmentSearch();
            }
            const createOffice = document.getElementById("createUserOffice");
            if (createOffice) {
                const previous = createOffice.value;
                createOffice.replaceChildren(new Option("Not assigned", ""));
                for (const office of [...offices].sort((left, right) => compareOfficeNames(left.name, right.name))) {
                    createOffice.add(new Option(office.name, office.code));
                }
                if (previous && [...createOffice.options].some(option => option.value === previous)) createOffice.value = previous;
                updateCreateUserRoleDetails();
            }
        }

        const roleDescriptions = {
            ENCODER: "Create AIP projects and ObR requests, view the assigned office's Executive Budget and PPA monitoring, and update physical performance. Valid ObR requests are approved automatically after budget validation.",
            CPDC_ADMIN: "City-wide AIP planning and review; maintain official allocations. Valid ObR requests are approved automatically after budget validation.",
            BUDGET_ADMIN: "Complete or adjust quarterly plans for CPDC-approved AIPs, maintain budget allocations, and process budget-validated ObR requests.",
            IT_ADMIN: "Manage accounts and system settings, record performance updates, review the audit trail, and provide system oversight."
        };

        function updateCreateUserRoleDetails() {
            const role = document.getElementById("createUserRole")?.value || "";
            const office = document.getElementById("createUserOffice");
            const roleHelp = document.getElementById("createUserRoleHelp");
            const officeHelp = document.getElementById("createUserOfficeHelp");
            if (roleHelp) roleHelp.textContent = roleDescriptions[role] || "Select a role to view its responsibilities.";
            if (!office) return;
            office.required = role === "ENCODER";

            const previous = office.value;
            office.disabled = false;
            office.replaceChildren(new Option(
                role === "ENCODER" ? "Choose an office" : "Not assigned (city-wide account)",
                ""
            ));
            for (const item of offices) office.add(new Option(item.name, item.code));
            if (previous && [...office.options].some(option => option.value === previous)) office.value = previous;
            if (officeHelp) officeHelp.textContent = role === "ENCODER"
                ? "Choose the department this Encoder account will manage."
                : "Office affiliation does not change this role's permissions.";
        }

        // === Header navigation =================================================================
        // The header's sections are data (assets/js/navigation.js). This assembles them out of the
        // controls in app.html: which controls are placed, which menu each lands in and what it
        // says are all read from the catalogue, so a role with one section gets one menu, a role
        // with four gets four, and nothing here names a role.

        // The header's controls live in one hidden pool, and rendering *moves* them into the menu
        // they belong to -- so the pool is read once, here, and kept. Reading it by query on every
        // render would find it empty after the first one and quietly empty the header.
        const navControlPool = document.getElementById("navControls");
        const navControlById = new Map(
            [...navControlPool.querySelectorAll("[data-nav-item]")].map(control => [control.dataset.navItem, control])
        );

        function navControls() {
            return [...navControlById.values()];
        }

        function navControlFor(itemId) {
            return navControlById.get(itemId) || null;
        }

        // The sections only stand in the header row when the row can hold them: four named menus,
        // the year control and the account take about 1200px, and a header that wraps or overflows
        // into a scrollbar is worse than one that hands the same items to the drawer. Below the
        // `wide` breakpoint (tailwind-config.js) the hamburger carries them.
        const narrowHeader = window.matchMedia("(max-width: 1365.98px)");
        // Crossing the breakpoint (a rotated tablet, a resized window) rebuilds the header in the
        // layout that width calls for, rather than leaving the sections in the one they started in.
        narrowHeader.addEventListener("change", () => renderHeaderNav());

        /**
         * Paints one catalogue item onto its control.
         *
         * The control is markup -- its id, its `data-action` wiring and its live badges -- so this
         * writes only what the catalogue owns: the label (which follows the role when the item
         * declares an alternate), the icon, the description it identifies itself with, and the
         * read-only note for a register the account may read but not write into.
         */
        function paintNavItem(item) {
            const control = navControlFor(item.id);
            if (!control) return null;
            // Placed: the control leaves the hidden pool for the menu it belongs in.
            control.classList.remove("hidden");
            const icon = control.querySelector("[data-nav-icon]");
            const label = control.querySelector("[data-nav-label]");
            const hint = control.querySelector("[data-nav-hint]");
            if (icon) icon.className = "app-menu-icon " + String(item.icon || "");
            if (label) label.textContent = navLabel(item, currentRole);
            if (hint) hint.textContent = navItemReadOnly(item, capabilities) ? String(item.readOnlyLabel || "Read-only") : "";
            const description = String(item.description || "");
            control.title = navItemReadOnly(item, capabilities)
                ? description + " (" + String(item.readOnlyLabel || "read-only") + " for this role)"
                : description;
            return control;
        }

        /** One section as a dropdown in the header row: a trigger, and a panel of its items. */
        function headerNavGroup(group) {
            const root = document.createElement("div");
            root.className = "relative";
            root.dataset.menu = "nav-" + group.id;

            const trigger = document.createElement("button");
            trigger.type = "button";
            // `whitespace-nowrap` keeps a two-word section name on one line: a wrapped trigger is
            // what used to make the header grow a second and third row.
            trigger.className = "nav-trigger flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2.5 py-2 text-xs font-medium text-slate-200 transition hover:bg-white/10 xl:px-3";
            trigger.dataset.action = "toggleHeaderMenu";
            trigger.dataset.arg = "nav-" + group.id;
            trigger.dataset.menuTrigger = "";
            trigger.setAttribute("aria-haspopup", "menu");
            trigger.setAttribute("aria-expanded", "false");
            trigger.setAttribute("aria-controls", "navPanel-" + group.id);
            const icon = document.createElement("i");
            icon.className = String(group.icon || "") + " text-[11px] opacity-80";
            icon.setAttribute("aria-hidden", "true");
            const label = document.createElement("span");
            label.className = "whitespace-nowrap";
            label.textContent = group.label;
            const chevron = document.createElement("i");
            chevron.className = "fa-solid fa-chevron-down text-[9px] opacity-70";
            chevron.setAttribute("aria-hidden", "true");
            trigger.append(icon, label, chevron);

            const panel = document.createElement("div");
            panel.id = "navPanel-" + group.id;
            panel.className = "absolute left-0 z-40 mt-1.5 hidden w-64 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl";
            panel.dataset.menuPanel = "";
            panel.setAttribute("role", "menu");
            panel.setAttribute("aria-label", group.label);
            panel.append(...group.items.map(item => paintNavItem(item)).filter(Boolean));

            root.append(trigger, panel);
            return root;
        }

        /** A section with `direct` places its items directly in the header without a dropdown. */
        function headerNavDirectItem(item) {
            const control = paintNavItem(item);
            if (!control) return null;
            control.className = "nav-trigger flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2.5 py-2 text-xs font-medium text-slate-200 transition hover:bg-white/10 xl:px-3";
            control.dataset.navDirect = item.id;
            control.removeAttribute("aria-haspopup");
            control.removeAttribute("aria-expanded");
            control.removeAttribute("aria-controls");
            return control;
        }

        /** One section as a stacked block in the narrow layout's drawer: a heading and its items. */
        function headerNavMobileGroup(group) {
            const section = document.createElement("div");
            section.className = "pb-1";
            if (group.direct) {
                section.append(...group.items.map(item => paintNavItem(item)).filter(Boolean));
                return section;
            }
            const heading = document.createElement("p");
            heading.className = "app-menu-note";
            heading.textContent = group.label;
            section.append(heading, ...group.items.map(item => paintNavItem(item)).filter(Boolean));
            return section;
        }

        /**
         * Places every permitted control in the layout the current width calls for.
         *
         * Wide: direct sections appear in the header row and the others are dropdown menus.
         * Narrow: the same items are stacked in the drawer the hamburger opens. They are the same
         * nodes either way, one per item and never a copy, so the ids the shell, the keyboard and
         * the gates address do not depend on the viewport -- and a control the account may not use
         * is left hidden in the pool rather than shown disabled.
         */
        function renderHeaderNav() {
            const desktop = document.getElementById("primaryNav");
            const drawer = document.getElementById("mobileNav");
            if (!desktop || !drawer) return;
            const groups = headerNavigation({ capabilities, role: currentRole });
            closeHeaderMenus();
            // Every control goes back to the hidden pool first: the one menu it may be placed in is
            // about to be rebuilt, and a control the catalogue withholds stays here rather than
            // being shown disabled or left loose in the header.
            for (const control of navControls()) {
                control.classList.add("hidden");
                control.removeAttribute("aria-current");
                navControlPool.append(control);
            }
            const narrow = narrowHeader.matches;
            desktop.classList.toggle("hidden", narrow);
            desktop.replaceChildren(...(narrow ? [] : groups.flatMap(group =>
                group.direct
                    ? group.items.map(headerNavDirectItem).filter(Boolean)
                    : [headerNavGroup(group)]
            )));
            drawer.replaceChildren(...(narrow ? groups.map(headerNavMobileGroup) : []));
            updateNavActiveState();
            updateReviewInboxBadge();
            updateBudgetAdminInboxBadge();
        }

        /**
         * Marks the section on screen: the item itself, and the trigger of the menu it lives in.
         *
         * A dialog item declares no view, so opening the account list or the audit trail never
         * claims the header is "in" a section it is not.
         */
        function updateNavActiveState() {
            for (const control of navControls()) control.removeAttribute("aria-current");
            for (const group of headerNavigation({ capabilities, role: currentRole })) {
                let inSection = false;
                for (const item of group.items) {
                    if (!navItemIsCurrent(item, dashboardView)) continue;
                    inSection = true;
                    const control = navControlFor(item.id);
                    if (control) control.setAttribute("aria-current", "page");
                }
                if (group.direct) {
                    for (const item of group.items) {
                        const control = navControlFor(item.id);
                        if (control) control.dataset.active = navItemIsCurrent(item, dashboardView) ? "true" : "false";
                    }
                }
                const trigger = document.querySelector('[data-menu="nav-' + group.id + '"] [data-menu-trigger]');
                if (trigger) trigger.dataset.active = inSection ? "true" : "false";
            }
        }

        // ---- Header menus ---------------------------------------------------------------------
        // One rule for every popover in the header: the section menus, the account menu and the
        // drawer. Only one is open at a time, a click outside or Escape closes them, and acting on
        // a control inside one closes it -- so a menu never stays open over the view it just
        // switched to, which is what keeps the header from looking like a stack of open boxes.

        function menuRoots() {
            return [...document.querySelectorAll("[data-menu]")];
        }

        function menuPanelOf(root) {
            return root ? root.querySelector("[data-menu-panel]") : null;
        }

        /** Closes every header menu, or every menu but one. */
        function closeHeaderMenus(except) {
            for (const root of menuRoots()) {
                if (except && root.dataset.menu === except) continue;
                const panel = menuPanelOf(root);
                const trigger = root.querySelector("[data-menu-trigger]");
                if (panel) panel.classList.add("hidden");
                if (trigger) trigger.setAttribute("aria-expanded", "false");
            }
        }

        /**
         * Opens or closes one header menu, named by the control that was clicked.
         *
         * A generated section trigger and the account button share this handler, so there is one
         * rule for opening a menu rather than one per menu.
         */
        function toggleHeaderMenu(menu, element) {
            const root = (element instanceof Element ? element.closest("[data-menu]") : null)
                || document.querySelector('[data-menu="' + String(menu) + '"]');
            const panel = menuPanelOf(root);
            if (!root || !panel) return;
            const willOpen = panel.classList.contains("hidden");
            closeHeaderMenus(willOpen ? root.dataset.menu : null);
            panel.classList.toggle("hidden", !willOpen);
            const trigger = root.querySelector("[data-menu-trigger]");
            if (trigger) trigger.setAttribute("aria-expanded", willOpen ? "true" : "false");
        }

        // Registered before the dispatcher's own listener, so an outside click has already closed
        // the menus by the time the click's action runs. A trigger is the exception: it toggles.
        document.addEventListener("click", event => {
            const element = event.target instanceof Element ? event.target : null;
            if (!element) return;
            if (!element.closest("[data-menu]") || (element.closest("[data-action]") && !element.closest("[data-menu-trigger]"))) {
                closeHeaderMenus();
            }
        });
        document.addEventListener("keydown", event => {
            if (event.key === "Escape") closeHeaderMenus();
        });

        /**
         * Fills the account menu: who is signed in, and what the role is called.
         *
         * The role badge and the name are the two things a person checks before acting as an
         * office, so they are on the trigger itself rather than only inside the menu.
         */
        function renderProfileMenu() {
            const name = String((currentUser && currentUser.name) || "User");
            const username = String((currentUser && currentUser.username) || "");
            const office = userOfficeCode();
            const initials = name.split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]).join("");
            const set = (id, text) => {
                const element = document.getElementById(id);
                if (element) element.textContent = text;
            };
            document.getElementById("signedInUser").textContent = name;
            set("profileInitials", initials || "--");
            set("profileFullName", name);
            set("profileUsername", username ? "@" + username : "");
            set("profileOffice", office ? officeNameFor(office) : "City-wide");
            set("profileRoleLabel", roleLabels[currentRole] || currentRole);
            set("signedInRole", currentRole);
        }

        function updateRoleUI() {
            const btnAddNew = document.getElementById("btnAddNew");
            // The export sheet follows what the role can read, so the file a role downloads holds
            // the columns it is allowed to see.
            document.getElementById("exportCsvLabel").textContent = isAipOnlyExport()
                ? "Export AIP CSV"
                : isBudgetExport()
                    ? "Export Budget CSV"
                    : "Export AIP & Budget CSV";
            const selectedYearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            btnAddNew.style.display = can("aip.create") && !selectedYearLocked ? "flex" : "none";

            const hasBudgetView = can("view.budget");
            const roleDashboardModeToggle = document.getElementById("roleDashboardModeToggle");
            const canSwitchRoleDashboardMode = hasBudgetView && can("view.ppa.budget");
            roleDashboardModeToggle.classList.toggle("hidden", !canSwitchRoleDashboardMode);
            roleDashboardModeToggle.classList.toggle("inline-flex", canSwitchRoleDashboardMode);
            // The header is assembled from the catalogue and the account menu is filled in, rather
            // than each button being toggled here. Both read the capability map the server sent, so
            // what the header offers cannot drift from what the API allows.
            renderHeaderNav();
            renderProfileMenu();
            const fiscalControl = document.getElementById("fiscalYearControl");
            if (fiscalControl) fiscalControl.classList.toggle("hidden", !can("fiscal.select"));
            document.getElementById("budgetDashboardExportLabel").textContent = hasBudgetView ? "Export Executive Budget" : "Export PPA Monitoring";
            document.getElementById("budgetDashboardXlsxLabel").textContent = hasBudgetView ? "Export Executive Budget XLSX" : "Export PPA Monitoring XLSX";
            const clearActiveBudgetsButton = document.getElementById("clearActiveBudgets");
            if (clearActiveBudgetsButton) {
                clearActiveBudgetsButton.classList.toggle(
                    "hidden",
                    !can("budget.delete.bulk") || selectedFiscalYear !== activeFiscalYear
                );
            }
            populateOfficeOptions();
            // Every role starts in the Annual Investment Program. This only decides the first view of the session, so
            // a reload, fiscal-year switch, live refresh, or account edit leaves the user where they
            // were.
            if (!landingViewApplied) {
                landingViewApplied = true;
                setDashboardView("ledger");
            }
        }

        function setDashboardView(view) {
            const hasRoleDashboard = can("view.budget") || can("view.ppa.budget");
            document.getElementById("cpdoBudgetDashboardButton").classList.toggle("hidden", !hasRoleDashboard);
            const canAnalytics = can("view.analytics");
            const mayReview = can("aip.review") || can("review.comment");
            // Navigation is capability-driven: a view a role cannot use is not offered, and a
            // request for one falls back to the register rather than drawing an empty page.
            const allowed = {
                ledger: can("view.ledger"),
                review: mayReview,
                budgetInbox: can("budget.augmentation.decide"),
                reports: can("view.reports"),
                analytics: canAnalytics,
                obligation: can("view.obligations"),
                objectExpenditure: can("view.budget.objects"),
                role: hasRoleDashboard,
                // An account that administers accounts and reads the audit trail, and nothing else,
                // lands on its own panel rather than being shown a program it cannot read.
                admin: !can("view.ledger") && !mayReview && !can("view.reports") && !canAnalytics && !can("view.obligations") && !hasRoleDashboard
            };
            const firstAllowed = Object.keys(allowed).find(key => allowed[key]) || "admin";
            dashboardView = allowed[view] ? view : firstAllowed;
            document.getElementById("adminLandingView").classList.toggle("hidden", dashboardView !== "admin");
            document.getElementById("roleDashboardView").classList.toggle("hidden", dashboardView !== "role");
            const isObligationView = dashboardView === "obligation";
            const isObjectExpenditureView = dashboardView === "objectExpenditure";
            document.getElementById("cpdoDashboardView").classList.toggle("hidden", !isObligationView && !isObjectExpenditureView);
            if (isObligationView || isObjectExpenditureView) {
                document.getElementById("cpdoRegisterEditor").classList.add("hidden");
                document.getElementById("cpdoRegisterOverview").classList.remove("hidden");
            }
            document.getElementById("ledgerDashboardView").classList.toggle("hidden", dashboardView !== "ledger");
            document.getElementById("analyticsView").classList.toggle("hidden", dashboardView !== "analytics");
            document.getElementById("reviewInboxView").classList.toggle("hidden", dashboardView !== "review");
            document.getElementById("budgetAdminInboxView").classList.toggle("hidden", dashboardView !== "budgetInbox");
            document.getElementById("reportsView").classList.toggle("hidden", dashboardView !== "reports");
            const canReadBudget = can("view.budget");
            const canReadMonitoring = can("view.ppa.budget");
            if (!canReadBudget) roleDashboardMode = "monitoring";
            else if (!canReadMonitoring) roleDashboardMode = "budget";
            const showsMonitoringReport = canReadMonitoring && (!canReadBudget || roleDashboardMode === "monitoring");
            const showsBudgetReport = canReadBudget && !showsMonitoringReport;
            document.getElementById("ppaMonitoringReport").classList.toggle("hidden", dashboardView !== "role" || !showsMonitoringReport);
            document.getElementById("executiveBudgetReport").classList.toggle("hidden", dashboardView !== "role" || !showsBudgetReport);
            document.getElementById("roleDashboardTitle").textContent = showsBudgetReport ? "Executive Budget Dashboard" : "PPA Monitoring Dashboard";
            document.getElementById("roleDashboardDescription").textContent = showsBudgetReport
                ? "Office-level proposed budget entries and the AIP projects they are linked to."
                : canReadBudget
                    ? "Compare linked account-code budgets and quarterly plans with actual obligations across fiscal years."
                    : "Read-only PPA physical and financial performance monitoring.";
            const modeToggle = document.getElementById("roleDashboardModeToggle");
            modeToggle.classList.toggle("hidden", !(canReadBudget && canReadMonitoring));
            modeToggle.classList.toggle("inline-flex", canReadBudget && canReadMonitoring);
            for (const button of modeToggle.querySelectorAll("[data-action='toggleRoleDashboardMode']")) {
                const active = button.dataset.arg === roleDashboardMode;
                button.classList.toggle("bg-white", active);
                button.classList.toggle("text-slate-900", active);
                button.classList.toggle("shadow-sm", active);
                button.setAttribute("aria-pressed", active ? "true" : "false");
            }
            document.getElementById("budgetDashboardExportLabel").textContent =
                showsBudgetReport ? "Export Executive Budget" : "Export PPA Monitoring";
            document.getElementById("budgetDashboardXlsxLabel").textContent =
                showsBudgetReport ? "Export Executive Budget XLSX" : "Export PPA Monitoring XLSX";
            const encoderBudgetView = currentRole === "ENCODER";
            document.getElementById("cpdoDashboardTitle").textContent = isObjectExpenditureView || encoderBudgetView
                ? "Object of Expenditure"
                : "Obligation Requests";
            document.getElementById("cpdoDashboardDescription").textContent = isObjectExpenditureView
                ? can("budget.write")
                    ? "Create and view office expenditure objects by type."
                    : "View office expenditure objects by type."
                : encoderBudgetView
                    ? "View your assigned office's expenditure objects by PS, MOOE, FE, and CO."
                    : can("obligation.request.create")
                    ? "Review ObR requests and their status. Create new requests from Object of Expenditure."
                        : "View office obligation indexes and balances. This role has read-only access.";
            // The section on screen is marked from the catalogue (the item, and the menu holding it)
            // instead of by remembering one background class per button.
            updateNavActiveState();
            renderBudgetAdminInbox();
            if (isObligationView || isObjectExpenditureView) renderCpdoDashboard();
            if (dashboardView === "analytics") renderAnalytics();
            if (dashboardView === "review") renderReviewInbox();
            if (dashboardView === "reports") renderReportsHub();
        }

        function toggleRoleDashboardMode(mode) {
            if (!can("view.budget") || !can("view.ppa.budget") || !["budget", "monitoring"].includes(mode)) return;
            roleDashboardMode = mode;
            setDashboardView("role");
        }

        // Calculations Helper
        function calculateTotal() {
            const ps = parseFloat(document.getElementById("psAmount").value) || 0;
            const mooe = parseFloat(document.getElementById("mooeAmount").value) || 0;
            const fe = parseFloat(document.getElementById("feAmount").value) || 0;
            const co = parseFloat(document.getElementById("coAmount").value) || 0;

            const total = ps + mooe + fe + co;
            document.getElementById("totalAmountDisplay").textContent = formatCurrency(total);
            return total;
        }



        // Filtering Logic
        function populateFilterDropdowns() {
            const deptSelect = document.getElementById("filterDepartment");
            const fundSelect = document.getElementById("filterFunding");

            const departments = officeFilterOptions(aipEntries);
            const funds = [...new Set(aipEntries.map(e => displayFundingSource(e.fundingSource)).filter(Boolean))]
                .sort((a, b) => a.localeCompare(b));

            deptSelect.innerHTML = '<option value="ALL">All Departments</option>';
            departments.forEach(d => {
                const option = document.createElement("option");
                option.value = d.value;
                option.textContent = d.label;
                deptSelect.appendChild(option);
            });

            fundSelect.innerHTML = '<option value="ALL">All Funding Sources</option>';
            funds.forEach(f => {
                const option = document.createElement("option");
                option.value = f;
                option.textContent = f;
                fundSelect.appendChild(option);
            });
        }

        function applyFilters() {
            ledgerPage = 1;
            renderLedgerTable();
        }

        function changeLedgerPage(direction) {
            ledgerPage += direction;
            renderLedgerTable();
        }

        function currentLedgerFilters() {
            return {
                search: document.getElementById("searchInput").value,
                status: document.getElementById("filterStatus").value,
                department: document.getElementById("filterDepartment").value,
                funding: document.getElementById("filterFunding").value,
                climate: document.getElementById("filterClimate").value
            };
        }

        function getFilteredData() {
            const filters = currentLedgerFilters();
            return aipEntries.filter(item => matchesLedgerFilters(item, filters));
        }

        function renderLedgerTable() {
            const tbody = document.getElementById("ledgerTableBody");
            const emptyState = document.getElementById("emptyState");
            const filtered = getFilteredData().sort(compareAipEntriesByOffice);
            const clearActiveAipsButton = document.getElementById("clearActiveAips");
            if (clearActiveAipsButton) {
                clearActiveAipsButton.classList.toggle(
                    "hidden",
                    !can("aip.delete") || selectedFiscalYear !== activeFiscalYear
                );
            }

            document.getElementById("recordCountBadge").textContent = `${filtered.length.toLocaleString()} projects`;
            document.getElementById("exportCsvCount").textContent = filtered.length.toLocaleString();

            if (filtered.length === 0) {
                tbody.innerHTML = "";
                emptyState.classList.remove("hidden");
                document.getElementById("ledgerPageStatus").textContent = "No projects to display";
                document.getElementById("ledgerPrevious").disabled = true;
                document.getElementById("ledgerNext").disabled = true;
                renderMonitoringDashboard();
                return;
            }

            emptyState.classList.add("hidden");
            tbody.innerHTML = "";
            const pageCount = Math.ceil(filtered.length / ledgerPageSize);
            ledgerPage = Math.min(Math.max(ledgerPage, 1), pageCount);
            const startIndex = (ledgerPage - 1) * ledgerPageSize;
            const visibleEntries = filtered.slice(startIndex, startIndex + ledgerPageSize);
            document.getElementById("ledgerPageStatus").textContent = `Showing ${(startIndex + 1).toLocaleString()}–${Math.min(startIndex + ledgerPageSize, filtered.length).toLocaleString()} of ${filtered.length.toLocaleString()} projects`;
            document.getElementById("ledgerPrevious").disabled = ledgerPage <= 1;
            document.getElementById("ledgerNext").disabled = ledgerPage >= pageCount;

            visibleEntries.forEach(item => {
                const total = entryTotal(item);

                const tr = document.createElement("tr");
                tr.className = "hover:bg-slate-50 transition border-b border-slate-200 text-[11px]";

                // Action Buttons based on Role & Status
                let actionBtns = `<div class="flex items-center justify-center space-x-1">`;
                const safeId = escapeHTML(item.id);
                const yearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, item.fiscalYear || selectedFiscalYear);
                
                // Every button below asks the capability map, and the two authoring ones also ask
                // the office rule -- the same pair of questions the server asks before it writes.
                const mayEdit = canEditAipEntry(item);
                if (mayEdit) {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="editEntry" data-arg-from="entryId" title="Edit" class="p-1 text-blue-600 hover:text-blue-800"><i class="fa-solid fa-pen-to-square"></i></button>`;
                }

                // A draft is submitted; an entry the reviewer returned is resubmitted the same way.
                if (mayEdit && ["DRAFT", "CHANGES_REQUESTED", "REJECTED"].includes(item.status)) {
                    const label = item.status === "DRAFT" ? "Submit for Approval" : "Resubmit for Approval";
                    actionBtns += `<button data-entry-id="${safeId}" data-action="submitForApproval" data-arg-from="entryId" title="${label}" class="p-1 text-emerald-600 hover:text-emerald-800"><i class="fa-solid fa-paper-plane"></i></button>`;
                }

                if (!yearLocked && can("aip.review") && item.status === "PENDING") {
                    actionBtns += `<button data-review-id="${safeId}" data-decision="approve" data-action="decideAipMatrixEntry" title="Approve AIP as Annual Budget" aria-label="Approve AIP as Annual Budget" class="p-1 text-emerald-700 hover:text-emerald-900"><i class="fa-solid fa-circle-check"></i></button>`;
                    actionBtns += `<button data-review-id="${safeId}" data-decision="reject" data-action="decideAipMatrixEntry" title="Deny AIP" aria-label="Deny AIP" class="p-1 text-red-600 hover:text-red-800"><i class="fa-solid fa-ban"></i></button>`;
                    actionBtns += `<button data-entry-id="${safeId}" data-action="openReviewThread" data-arg-from="entryId" title="Review AIP matrix and decide" aria-label="Review AIP matrix and decide" class="p-1 text-violet-700 hover:text-violet-900"><i class="fa-solid fa-clipboard-check"></i></button>`;
                }

                if (can("view.ledger") && !(can("aip.review") && item.status === "PENDING" && !yearLocked)) {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="openReviewThread" data-arg-from="entryId" title="Review thread" class="p-1 text-slate-400 hover:text-violet-700"><i class="fa-solid fa-comments"></i></button>`;
                }

                if (!yearLocked && can("aip.delete.entry")) {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="deleteEntry" data-arg-from="entryId" title="Delete" class="p-1 text-slate-400 hover:text-red-600"><i class="fa-solid fa-trash-can"></i></button>`;
                }

                if ((!yearLocked && can("aip.remarks")) || String(item.adminRemarks || "").trim() !== "") {
                    const hasAdminRemark = String(item.adminRemarks || "").trim() !== "";
                    const remarkStyle = hasAdminRemark ? "text-amber-600 hover:text-amber-800" : "text-slate-400 hover:text-blue-600";
                    const remarkTitle = can("aip.remarks") && !yearLocked ? "Add or edit the office remark" : "View the office remark";
                    actionBtns += `<button data-entry-id="${safeId}" data-action="openAdminRemark" data-arg-from="entryId" title="${remarkTitle}" aria-label="${remarkTitle}" class="p-1 ${remarkStyle}"><i class="fa-solid fa-comment-dots"></i></button>`;
                }

                if (actionBtns === `<div class="flex items-center justify-center space-x-1">`) {
                    actionBtns += `<span class="text-slate-400"><i class="fa-solid fa-lock"></i></span>`;
                }
                actionBtns += `</div>`;

                // Status Badge Styling -- driven by the shared review vocabulary, so the colour and
                // the label of a status are declared once for the table, the form and the inbox.
                const statusBadge = `<span class="px-2 py-0.5 rounded-full text-[10px] font-bold border ${statusTone(item.status)}${item.status === "PENDING" ? " animate-pulse" : ""}">${escapeHTML(statusLabel(item.status).toUpperCase())}</span>`;

                tr.innerHTML = `
                    <td class="p-2 border-r border-slate-200 text-center bg-slate-50">${actionBtns}</td>
                    <td class="p-2 border-r border-slate-200 font-medium">${statusBadge}</td>
                    <td class="p-2 border-r border-slate-200 font-mono font-bold text-slate-900">${escapeHTML(item.aipRefCode)}</td>
                    <td class="p-2 border-r border-slate-200 font-medium text-slate-800 max-w-[240px] truncate" title="${escapeHTML(item.ppaDescription)}">${escapeHTML(item.ppaDescription)}</td>
                    <td class="p-2 border-r border-slate-200 text-slate-600">${escapeHTML(item.officeDepartment)}</td>
                    <td class="p-2 border-r border-slate-200 text-center font-mono text-slate-500">${escapeHTML(item.startDate)}</td>
                    <td class="p-2 border-r border-slate-200 text-center font-mono text-slate-500">${escapeHTML(item.completionDate)}</td>
                    <td class="p-2 border-r border-slate-200 text-slate-600 max-w-[180px] truncate" title="${escapeHTML(item.expectedOutputs)}">${escapeHTML(item.expectedOutputs)}</td>
                    <td class="p-2 border-r border-slate-200 text-slate-600">${escapeHTML(displayFundingSource(item.fundingSource))}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono">${formatCurrency(item.psAmount)}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono">${formatCurrency(item.mooeAmount)}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono">${formatCurrency(item.feAmount)}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono">${formatCurrency(item.coAmount)}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono font-bold bg-emerald-50/50 text-emerald-900">${formatCurrency(total)}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono text-teal-700">${item.ccAdaptation > 0 ? formatCurrency(item.ccAdaptation) : '-'}</td>
                    <td class="p-2 border-r border-slate-200 text-right font-mono text-teal-700">${item.ccMitigation > 0 ? formatCurrency(item.ccMitigation) : '-'}</td>
                    <td class="p-2 border-r border-slate-200 text-center font-mono font-semibold text-slate-700">${escapeHTML(item.ccTypologyCode || '-')}</td>
                `;

                tbody.appendChild(tr);
            });

            renderMetrics();
            renderMonitoringDashboard();
        }

        function indexedTransactionQuarter(date, fiscalYear) {
            const dateParts = String(date || "").trim().match(/^(\d{4})-(\d{2})-(\d{2})$/);
            if (!dateParts || Number(dateParts[1]) !== Number(fiscalYear)) return "";
            const month = Number(dateParts[2]);
            return month >= 1 && month <= 12 ? `Q${Math.ceil(month / 3)}` : "";
        }

        function monitoringBudgetOfficeKey(entry) {
            const officeCode = String(entry.officeCode || "").trim();
            if (officeCode) return officeCode;
            const linkedAip = aipEntries.find(aip => String(aip.id || "") === String(entry.aipEntryId || ""));
            const officeName = String(entry.office || "").trim().toLocaleLowerCase();
            const matchingAip = linkedAip || aipEntries.find(aip =>
                String(aip.officeDepartment || "").trim().toLocaleLowerCase() === officeName);
            return matchingAip ? entryOfficeKey(matchingAip) : String(entry.office || "").trim();
        }

        function renderMonitoringDashboard() {
            const rows = document.getElementById("budgetDashboardRows");
            if (!rows) return;
            const entries = getFilteredData();
            const officeSelect = document.getElementById("projectMonitoringOffice");
            const selectedOffice = officeSelect.value || "ALL";
            const offices = officeFilterOptions([
                ...entries,
                ...executiveBudgetEntries.map(entry => ({
                    officeCode: monitoringBudgetOfficeKey(entry),
                    officeDepartment: entry.office
                }))
            ]).filter(office => String(office.label || "").trim().toLocaleLowerCase() !== "pnp");
            officeSelect.replaceChildren(new Option("All Offices", "ALL"));
            for (const office of offices) officeSelect.add(new Option(office.label, office.value));
            officeSelect.value = offices.some(office => office.value === selectedOffice) ? selectedOffice : "ALL";
            const officeEntries = entries.filter(entry =>
                officeSelect.value === "ALL" || entryOfficeKey(entry) === officeSelect.value);
            let linkedBudgetTotal = 0;
            let linkedBudgetEntryCount = 0;
            let assignedAnnualBudgetCount = 0;
            let firstSemesterTotal = 0;
            let secondSemesterTotal = 0;

            document.getElementById("budgetDashboardProjectCount").textContent = officeEntries.length.toLocaleString();

            for (const entry of officeEntries) {
                const linkedBudget = getLinkedPpaBudgetSummary(ppaBudgetTotals, entry.id);
                const plan = getBudgetPlan(entry);
                if (linkedBudget) {
                    linkedBudgetTotal += linkedBudget.totalAmount;
                    linkedBudgetEntryCount++;
                    if (linkedBudget.isAssignedAnnualBudget) assignedAnnualBudgetCount++;
                }
                secondSemesterTotal += ["Q3", "Q4"].reduce((sum, quarter) =>
                    sum + budgetPlanCategories.reduce((quarterTotal, category) => quarterTotal + plan[quarter][category.key], 0), 0);
            }
            firstSemesterTotal = executiveBudgetEntries.reduce((total, entry) => {
                if (officeSelect.value !== "ALL"
                    && monitoringBudgetOfficeKey(entry) !== officeSelect.value) {
                    return total;
                }
                const indexes = Array.isArray(entry.expenditureIndexes) ? entry.expenditureIndexes : [];
                return total + indexes.reduce((indexTotal, index) =>
                    indexTotal + (Array.isArray(index.transactions) ? index.transactions : [])
                        .reduce((transactionTotal, transaction) => {
                            const quarter = indexedTransactionQuarter(transaction.date, entry.fiscalYear || selectedFiscalYear);
                            return transactionTotal + (quarter === "Q1" || quarter === "Q2"
                                ? Number(transaction.amount) || 0
                                : 0);
                        }, 0), 0);
            }, 0);

            document.getElementById("budgetDashboardLinkedAnnual").textContent = linkedBudgetEntryCount
                ? formatCurrency(linkedBudgetTotal)
                : "—";
            document.getElementById("budgetDashboardLinkedAnnualNote").textContent =
                `${assignedAnnualBudgetCount.toLocaleString()} assigned Budget Office annual budgets; ${linkedBudgetEntryCount.toLocaleString()} projects have assigned or linked amounts`;
            document.getElementById("budgetDashboardFirstSemester").textContent = formatCurrency(firstSemesterTotal);
            document.getElementById("budgetDashboardSecondSemester").textContent = formatCurrency(secondSemesterTotal);
            document.getElementById("budgetDashboardLinkedAnnualTitle").textContent = `Budget Office Annual Budget FY ${selectedFiscalYear}`;
            document.getElementById("budgetDashboardFirstSemesterTitle").textContent = `First Semester Actual FY ${selectedFiscalYear}`;
            document.getElementById("budgetDashboardSecondSemesterTitle").textContent = `Second Semester Estimate FY ${selectedFiscalYear}`;
            renderProjectMonitoringTable(entries);
            renderMonitoringComparisonTable(officeEntries);
            document.getElementById("budgetDashboardUpdated").textContent = `Updated ${new Date().toLocaleTimeString([], { hour: "numeric", minute: "2-digit" })}`;
        }

        function renderProjectMonitoringTable(entries) {
            const physicalHead = document.getElementById("physicalMonitoringHead");
            const physicalBody = document.getElementById("physicalMonitoringRows");
            const physicalEmpty = document.getElementById("physicalMonitoringEmpty");
            const financialHead = document.getElementById("financialMonitoringHead");
            const financialBody = document.getElementById("financialMonitoringRows");
            const financialEmpty = document.getElementById("financialMonitoringEmpty");
            if (!physicalHead || !physicalBody || !physicalEmpty || !financialHead || !financialBody || !financialEmpty) return;
            const quarters = ["Q1", "Q2", "Q3", "Q4"];
            const quarterLabels = { Q1: "1st Quarter", Q2: "2nd Quarter", Q3: "3rd Quarter", Q4: "4th Quarter" };
            const projectHeader = `<th rowspan="2" class="sticky left-0 z-20 w-80 border-r border-slate-200 bg-slate-100 p-2.5 text-left">Performance Indicator / AIP Ref / Office</th>`;
            const physicalActionHeader = can("aip.physical.performance")
                ? '<th rowspan="2" class="w-28 border-r border-slate-200 p-2 text-center">Action</th>'
                : "";
            physicalHead.innerHTML = `
                <tr>
                    ${projectHeader}
                    ${quarters.map(quarter => `<th colspan="2" class="border-r border-slate-200 p-2 text-center">${quarter}</th>`).join("")}
                    ${physicalActionHeader}
                </tr>
                <tr>
                    ${quarters.map(() => `
                        <th class="border-r border-slate-200 p-2 text-right">Physical Target</th>
                        <th class="border-r border-slate-200 p-2 text-right">Physical Actual</th>`).join("")}
                </tr>`;
            financialHead.innerHTML = `
                <tr>
                    <th rowspan="3" class="sticky left-0 top-0 z-30 w-80 border-r border-slate-200 bg-slate-100 p-2.5 text-left">AIP Ref / Project / Object of Expenditure / Implementing Office</th>
                    ${quarters.map(quarter => `<th colspan="5" class="sticky top-0 z-20 h-8 border-r border-slate-200 bg-slate-100 p-2 text-center">${quarterLabels[quarter]}</th>`).join("")}
                    <th colspan="5" class="sticky top-0 z-20 h-8 border-r border-slate-200 bg-slate-100 p-2 text-center">Annual</th>
                </tr>
                <tr>
                    ${quarters.map(() => `
                        <th colspan="5" class="sticky top-8 z-20 h-8 border-r border-slate-200 bg-slate-100 p-2 text-center">Financial Performance</th>`).join("")}
                    <th colspan="5" class="sticky top-8 z-20 h-8 border-r border-slate-200 bg-slate-100 p-2 text-center">Financial Performance</th>
                </tr>
                <tr>
                    ${quarters.map(() => `
                        <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Allotment Released</th>
                        <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Actual Obligations Incurred</th>
                        <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Variance</th>
                        <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Absorptive Capacity (financial accomplishment)</th>
                        <th class="sticky top-16 z-20 w-52 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-left">Remarks</th>`).join("")}
                    <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Allotment Released</th>
                    <th class="sticky top-16 z-20 w-32 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Actual Obligations Incurred</th>
                    <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Variance</th>
                    <th class="sticky top-16 z-20 w-28 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-right">Absorptive Capacity (financial accomplishment)</th>
                    <th class="sticky top-16 z-20 w-52 whitespace-normal border-r border-slate-200 bg-slate-100 p-2 text-left">Remarks</th>
                </tr>`;
            physicalBody.textContent = "";
            financialBody.textContent = "";
            const addPhysicalPerformanceButton = document.getElementById("addPhysicalPerformanceTableButton");
            if (addPhysicalPerformanceButton) {
                addPhysicalPerformanceButton.classList.toggle(
                    "hidden",
                    !can("aip.physical.performance") || getPhysicalPerformanceAddEntries().length === 0
                );
            }
            const renderValue = value => Number.isFinite(Number(value)) ? Number(value).toLocaleString(undefined, {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            }) : "—";
            const renderPhysicalValue = value => String(value ?? "").trim() ? String(value) : "—";
            const search = document.getElementById("projectMonitoringSearch").value.trim().toLocaleLowerCase();
            const selectedOffice = document.getElementById("projectMonitoringOffice").value || "ALL";
            const createPhysicalRow = (body, item) => {
                const { entry, label, hasIndicator } = item;
                const row = document.createElement("tr");
                row.className = "align-top hover:bg-slate-50";
                const indicatorMarkup = hasIndicator
                    ? `<div class="mt-1 font-semibold text-slate-800">${escapeHTML(label)}</div>`
                    : `<div class="mt-1 italic text-slate-400">No performance indicator set</div>`;
                row.innerHTML = `
                    <td class="sticky left-0 z-10 min-w-[300px] border-r border-slate-200 bg-white p-2.5">
                        <div class="font-mono text-[10px] font-semibold text-brand-700">${escapeHTML(entry.aipRefCode || "No AIP reference")}</div>
                        ${indicatorMarkup}
                        ${entry.ppaDescription ? `<div class="mt-1 text-[10px] text-slate-500">${escapeHTML(entry.ppaDescription)}</div>` : ""}
                        <div class="mt-0.5 text-[10px] text-slate-400">${escapeHTML(entry.officeDepartment || "Office unavailable")}</div>
                    </td>`;
                body.appendChild(row);
                return row;
            };
            const filteredEntries = getFilteredProjectMonitoringEntries(entries).sort(compareAipEntriesByOffice);
            const physicalRows = [];
            const physicalProjectIds = new Set();
            let physicalIndicatorCount = 0;
            for (const entry of filteredEntries) {
                if (!entry) continue;
                const includeEmptyEditable = can("aip.physical.performance") && entry.status === "POSTED";
                let entryRows = getPhysicalMonitoringRows(entry, { includeEmptyEditable });
                if (search && entryRows.length > 0) {
                    const entryMatchesSearch = [entry.aipRefCode, entry.ppaDescription, entry.officeDepartment]
                        .some(value => String(value || "").toLocaleLowerCase().includes(search));
                    if (!entryMatchesSearch) {
                        entryRows = entryRows.filter(item =>
                            String(item.label || "").toLocaleLowerCase().includes(search));
                    }
                }
                for (const item of entryRows) {
                    physicalRows.push(item);
                    physicalProjectIds.add(entry.id || entry.aipRefCode);
                    if (item.hasIndicator) physicalIndicatorCount++;
                }
            }
            for (const item of physicalRows) {
                const { entry } = item;
                const row = createPhysicalRow(physicalBody, item);
                for (const quarter of quarters) {
                    const target = document.createElement("td");
                    target.className = "border-r border-slate-100 p-2 text-right font-mono";
                    target.textContent = renderPhysicalValue(item.quarters[quarter].target);
                    const actual = document.createElement("td");
                    actual.className = "border-r border-slate-100 p-2 text-right font-mono";
                    actual.textContent = renderPhysicalValue(item.quarters[quarter].actual);
                    row.append(target, actual);
                }
                if (can("aip.physical.performance")) {
                    const editable = entry.status === "POSTED"
                        && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
                    row.insertAdjacentHTML("beforeend", `<td class="border-r border-slate-100 p-2 text-center">
                        ${editable
                            ? `<button type="button" data-entry-id="${escapeHTML(entry.id)}" data-action="openBudgetPerformance" data-arg-from="entryId" class="rounded border border-teal-300 px-2 py-1 text-[10px] font-semibold text-teal-800 hover:bg-teal-50">Edit</button>`
                            : "—"}
                    </td>`);
                }
            }
            const financialObjectKey = index =>
                `${String(index.accountCode || "").trim().toLocaleUpperCase()}|${String(index.expense || "").trim().replace(/\s+/g, " ").toLocaleLowerCase()}`;
            const indexedAipObjects = new Set();
            const financialObjects = [];
            const unindexedBudgetObjects = [];
            for (const entry of executiveBudgetEntries) {
                const indexes = Array.isArray(entry.expenditureIndexes) ? entry.expenditureIndexes : [];
                if (indexes.length === 0) {
                    unindexedBudgetObjects.push({
                        aipEntryId: String(entry.aipEntryId || ""),
                        officeCode: monitoringBudgetOfficeKey(entry),
                        officeDepartment: String(entry.office || "").trim(),
                        aipRefCode: String(entry.aipRefCode || "").trim(),
                        description: String(entry.description || "").trim(),
                        accountCode: String(entry.accountCode || "").trim(),
                        expense: String(entry.description || "").trim(),
                        appropriation: getExecutiveBudgetAnnualAmount(entry),
                        fiscalYear: Number(entry.fiscalYear) || Number(selectedFiscalYear),
                        transactions: []
                    });
                }
                for (const index of indexes) {
                    if (!index || typeof index !== "object") continue;
                    const aipEntryId = String(entry.aipEntryId || "");
                    if (aipEntryId) indexedAipObjects.add(`${aipEntryId}|${financialObjectKey(index)}`);
                    financialObjects.push({
                        officeCode: monitoringBudgetOfficeKey(entry),
                        officeDepartment: String(entry.office || "").trim(),
                        aipRefCode: String(entry.aipRefCode || "").trim(),
                        description: String(entry.description || "").trim(),
                        accountCode: String(index.accountCode || "").trim(),
                        expense: String(index.expense || "").trim(),
                        appropriation: Number(index.appropriation) || 0,
                        fiscalYear: Number(entry.fiscalYear) || Number(selectedFiscalYear),
                        transactions: Array.isArray(index.transactions) ? index.transactions : []
                    });
                }
            }
            for (const object of officeExpenditureObjects) {
                if (Number(object.fiscalYear) !== Number(selectedFiscalYear)) continue;
                const indexes = Array.isArray(object.expenditureIndexes) ? object.expenditureIndexes : [];
                const annualBudget = Number(object.annualBudget) || 0;
                const officeReference = String(object.aipRefOffice || "").trim();
                let indexedAppropriation = 0;
                if (indexes.length === 0) {
                    unindexedBudgetObjects.push({
                        officeCode: String(object.officeCode || ""),
                        officeDepartment: String(object.officeName || "").trim(),
                        aipRefCode: officeReference,
                        description: "",
                        accountCode: String(object.accountCode || "").trim(),
                        expense: String(object.accountExpense || "").trim(),
                        appropriation: annualBudget,
                        fiscalYear: Number(object.fiscalYear) || Number(selectedFiscalYear),
                        transactions: []
                    });
                }
                for (const index of indexes) {
                    if (!index || typeof index !== "object") continue;
                    const appropriation = Number(index.appropriation) || 0;
                    indexedAppropriation += appropriation;
                    financialObjects.push({
                        officeCode: String(object.officeCode || ""),
                        officeDepartment: String(object.officeName || "").trim(),
                        aipRefCode: officeReference,
                        description: "",
                        accountCode: String(index.accountCode || object.accountCode || "").trim(),
                        expense: String(index.expense || object.accountExpense || "").trim(),
                        appropriation,
                        fiscalYear: Number(object.fiscalYear) || Number(selectedFiscalYear),
                        transactions: Array.isArray(index.transactions) ? index.transactions : []
                    });
                }
                const unallocatedBudget = Math.max(0, annualBudget - indexedAppropriation);
                if (indexes.length > 0 && unallocatedBudget > 0.005) {
                    unindexedBudgetObjects.push({
                        officeCode: String(object.officeCode || ""),
                        officeDepartment: String(object.officeName || "").trim(),
                        aipRefCode: officeReference,
                        description: "Unallocated budget balance",
                        accountCode: String(object.accountCode || "").trim(),
                        expense: String(object.accountExpense || "").trim(),
                        appropriation: unallocatedBudget,
                        fiscalYear: Number(object.fiscalYear) || Number(selectedFiscalYear),
                        transactions: []
                    });
                }
            }
            for (const entry of aipEntries) {
                const entryFiscalYear = Number(entry.fiscalYear);
                if (Number.isFinite(entryFiscalYear) && entryFiscalYear !== Number(selectedFiscalYear)) continue;
                for (const index of Array.isArray(entry.cpdoRegister?.indexes) ? entry.cpdoRegister.indexes : []) {
                    if (!index || typeof index !== "object") continue;
                    const aipEntryId = String(entry.id || "");
                    if (indexedAipObjects.has(`${aipEntryId}|${financialObjectKey(index)}`)) continue;
                    financialObjects.push({
                        officeCode: entryOfficeKey(entry),
                        officeDepartment: String(entry.officeDepartment || "").trim(),
                        aipRefCode: String(entry.aipRefCode || "").trim(),
                        description: String(entry.ppaDescription || "").trim(),
                        accountCode: String(index.accountCode || "").trim(),
                        expense: String(index.expense || "").trim(),
                        appropriation: getCpdoAdjustedAppropriation(index),
                        fiscalYear: Number(entry.fiscalYear) || Number(selectedFiscalYear),
                        transactions: Array.isArray(index.obligations) ? index.obligations : []
                    });
                    indexedAipObjects.add(`${aipEntryId}|${financialObjectKey(index)}`);
                }
            }
            for (const index of unindexedBudgetObjects) {
                const aipEntryId = String(index.aipEntryId || "");
                if (aipEntryId && indexedAipObjects.has(`${aipEntryId}|${financialObjectKey(index)}`)) continue;
                financialObjects.push(index);
            }
            const visibleFinancialObjects = financialObjects.filter(index => {
                if (selectedOffice !== "ALL" && entryOfficeKey(index) !== selectedOffice) return false;
                if (!search) return true;
                return [index.aipRefCode, index.description, index.accountCode, index.expense, index.officeDepartment]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search));
            }).sort((left, right) =>
                compareOfficeNames(left.officeDepartment, right.officeDepartment)
                || left.accountCode.localeCompare(right.accountCode, undefined, { numeric: true, sensitivity: "base" })
                || compareOfficeNames(left.expense, right.expense)
                || left.aipRefCode.localeCompare(right.aipRefCode, undefined, { numeric: true, sensitivity: "base" })
                || left.description.localeCompare(right.description, undefined, { numeric: true, sensitivity: "base" }));
            for (const index of visibleFinancialObjects) {
                const row = document.createElement("tr");
                row.className = "align-top hover:bg-slate-50";
                row.innerHTML = `<td class="sticky left-0 z-10 w-80 border-r border-slate-200 bg-white p-2.5">
                    ${index.accountCode ? `<div class="font-mono text-[10px] text-slate-500">${escapeHTML(index.accountCode)}</div>` : ""}
                    <div class="font-semibold text-slate-800">${escapeHTML(index.expense || index.description || "Unnamed Object of Expenditure")}</div>
                    ${index.aipRefCode || index.description ? `<div class="mt-1 text-[10px] text-slate-500">${escapeHTML([index.aipRefCode, index.description].filter(Boolean).join(" · "))}</div>` : ""}
                    <div class="mt-1 text-[10px] text-slate-500">${escapeHTML(index.officeDepartment || "Office unavailable")}</div>
                </td>`;
                const quarterly = Object.fromEntries(quarters.map(quarter => [quarter, { obligated: 0, remarks: [] }]));
                for (const transaction of index.transactions) {
                    const date = String(transaction.date || "").trim();
                    const quarter = indexedTransactionQuarter(date, index.fiscalYear);
                    if (!quarter) continue;
                    const amount = Number(transaction.amount);
                    if (Number.isFinite(amount)) quarterly[quarter].obligated += amount;
                    const obreNumber = String(transaction.obreNumber || "").trim();
                    quarterly[quarter].remarks.push([date, obreNumber ? `ObRe ${obreNumber}` : ""].filter(Boolean).join(" · "));
                }
                let annualObligated = 0;
                let nextQuarterAllotment = Number(index.appropriation) || 0;
                for (const quarter of quarters) {
                    const obligated = quarterly[quarter].obligated;
                    const released = nextQuarterAllotment;
                    const variance = released - obligated;
                    nextQuarterAllotment = variance;
                    annualObligated += obligated;
                    const capacity = released > 0
                        ? `${renderValue(obligated / released * 100)}%`
                        : "—";
                    const remarks = quarterly[quarter].remarks
                        .sort((left, right) => left.localeCompare(right))
                        .map(remark => escapeHTML(remark))
                        .join("<br>");
                    row.insertAdjacentHTML("beforeend", `
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(released)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(obligated)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(variance)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${capacity}</td>
                        <td class="whitespace-nowrap border-r border-slate-100 p-2 text-left font-mono text-[10px]">${remarks || "—"}</td>`);
                }
                const annualCapacity = index.appropriation > 0
                    ? `${renderValue(annualObligated / index.appropriation * 100)}%`
                    : "—";
                const annualRemarks = [...new Set(quarters.flatMap(quarter => quarterly[quarter].remarks))]
                    .sort((left, right) => left.localeCompare(right))
                    .map(remark => escapeHTML(remark))
                    .join("<br>");
                row.insertAdjacentHTML("beforeend", `
                    <td class="border-r border-slate-200 bg-emerald-50 p-2 text-right font-mono">${formatCurrency(index.appropriation)}</td>
                    <td class="border-r border-slate-200 bg-emerald-50 p-2 text-right font-mono font-semibold">${formatCurrency(annualObligated)}</td>
                    <td class="border-r border-slate-200 bg-emerald-50 p-2 text-right font-mono">${formatCurrency(index.appropriation - annualObligated)}</td>
                    <td class="border-r border-slate-200 bg-emerald-50 p-2 text-right font-mono font-semibold">${annualCapacity}</td>
                    <td class="whitespace-nowrap border-r border-slate-200 bg-emerald-50 p-2 text-left font-mono text-[10px]">${annualRemarks || "—"}</td>`);
                financialBody.appendChild(row);
            }
            physicalEmpty.classList.toggle("hidden", physicalRows.length > 0);
            financialEmpty.classList.toggle("hidden", visibleFinancialObjects.length > 0);
            const physicalSummary = physicalIndicatorCount > 0
                ? `${physicalIndicatorCount.toLocaleString()} Performance Indicator(s) (${physicalProjectIds.size.toLocaleString()} project(s))`
                : `${physicalRows.length.toLocaleString()} Performance Indicator(s)`;
            document.getElementById("projectMonitoringDescription").textContent =
                `Physical data: ${physicalSummary} · Financial data: ${visibleFinancialObjects.length.toLocaleString()} Object(s) of Expenditure, sorted by office · FY ${selectedFiscalYear}.`;
            setProjectMonitoringTab(projectMonitoringTab);
        }

        function getFilteredProjectMonitoringEntries(entries) {
            const search = document.getElementById("projectMonitoringSearch").value.trim().toLocaleLowerCase();
            const office = document.getElementById("projectMonitoringOffice").value || "ALL";
            return entries.filter(entry => {
                if (!entry || (office !== "ALL" && entryOfficeKey(entry) !== office)) return false;
                if (!search) return true;
                const indicatorLabels = getPhysicalPerformanceIndicators(entry).map(indicator => indicator.label);
                return [entry.aipRefCode, entry.ppaDescription, entry.officeDepartment, entry.performanceIndicators, ...indicatorLabels]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search));
            });
        }

        function filterProjectMonitoring() {
            renderMonitoringDashboard();
        }

        let projectMonitoringTab = "physical";

        function setProjectMonitoringTab(tab) {
            if (!["physical", "financial"].includes(tab)) return;
            projectMonitoringTab = tab;
            for (const type of ["physical", "financial"]) {
                const active = type === tab;
                document.getElementById(`${type}MonitoringPanel`).classList.toggle("hidden", !active);
                const button = document.getElementById(`${type}MonitoringTab`);
                button.setAttribute("aria-selected", active ? "true" : "false");
                button.classList.toggle("border-brand-600", active);
                button.classList.toggle("text-brand-700", active);
                button.classList.toggle("border-transparent", !active);
                button.classList.toggle("text-slate-500", !active);
            }
        }

        function renderMonitoringComparisonTable(currentEntries) {
            const head = document.getElementById("budgetDashboardHead");
            const rows = document.getElementById("budgetDashboardRows");
            const empty = document.getElementById("budgetDashboardEmpty");
            if (!head || !rows || !empty || !selectedFiscalYear) return;
            const years = [selectedFiscalYear - 1, selectedFiscalYear, selectedFiscalYear + 1];
            const yearLabels = ["Prior Year", "Selected Year", "Proposed Year"];
            head.innerHTML = `
                <tr>
                    <th rowspan="2" class="sticky left-0 z-20 border-r border-slate-200 bg-slate-100 p-2.5 text-left">AIP Project / Object of Expenditure / Account Code</th>
                    ${years.map((year, index) => `<th colspan="9" class="border-r border-slate-200 p-2 text-center">FY ${year} · ${yearLabels[index]}</th>`).join("")}
                </tr>
                <tr>
                    ${years.map(() => `<th class="border-r border-slate-200 p-2 text-right">Annual Appropriation</th>${["Q1", "Q2", "Q3", "Q4"].map(quarter => `
                        <th class="border-r border-slate-200 p-2 text-right">${quarter} Plan</th>
                        <th class="border-r border-slate-200 p-2 text-right">${quarter} Actual</th>`).join("")}`).join("")}
                </tr>`;
            rows.textContent = "";

            const groupedRows = new Map();
            const filters = currentLedgerFilters();
            const selectedOffice = document.getElementById("projectMonitoringOffice").value || "ALL";
            const matchesOffice = entry => selectedOffice === "ALL" || entryOfficeKey(entry) === selectedOffice;
            for (const year of years) {
                const yearEntries = year === selectedFiscalYear
                    ? currentEntries.filter(matchesOffice)
                    : (monitoringYearEntries[year] || []).filter(entry => matchesLedgerFilters(entry, filters) && matchesOffice(entry));
                for (const entry of yearEntries) {
                    if (!entry || !Array.isArray(entry.cpdoRegister?.indexes)) continue;
                    const reference = String(entry.aipRefCode || "").trim().toUpperCase();
                    const office = String(entry.officeDepartment || "").trim().toLowerCase();
                    const projectKey = reference
                        ? `${office}|${reference}`
                        : `${office}|${String(entry.ppaDescription || "").trim().toLowerCase()}|${entry.id}`;
                    for (const index of entry.cpdoRegister.indexes) {
                        const accountCode = String(index.accountCode || "").trim();
                        const expense = String(index.expense || "").trim();
                        if (!accountCode || !expense) continue;
                        const rowKey = `${projectKey}|${accountCode.toUpperCase()}|${expense.toLowerCase()}`;
                        if (!groupedRows.has(rowKey)) {
                            groupedRows.set(rowKey, {
                                reference,
                                office: String(entry.officeDepartment || ""),
                                description: String(entry.ppaDescription || ""),
                                accountCode,
                                expense,
                                years: {}
                            });
                        }
                        const row = groupedRows.get(rowKey);
                        const values = row.years[year] || {
                            exists: false,
                            annualBudget: 0,
                            plans: Object.fromEntries(["Q1", "Q2", "Q3", "Q4"].map(quarter => [quarter, null])),
                            actuals: Object.fromEntries(["Q1", "Q2", "Q3", "Q4"].map(quarter => [quarter, 0])),
                            currentEntry: null
                        };
                        values.exists = true;
                        values.annualBudget += getCpdoAdjustedAppropriation(index);
                        if (year === selectedFiscalYear) values.currentEntry = entry;
                        if (!row.reference && reference) row.reference = reference;
                        if ((year === selectedFiscalYear || !row.description) && entry.ppaDescription) {
                            row.description = String(entry.ppaDescription);
                        }
                        if (Array.isArray(index.obligations)) {
                            for (const obligation of index.obligations) {
                                const month = Number(String(obligation.date || "").slice(5, 7));
                                const quarter = month >= 1 && month <= 12 ? `Q${Math.ceil(month / 3)}` : null;
                                if (quarter) values.actuals[quarter] += Number(obligation.amount) || 0;
                            }
                        }
                        if (index.quarterlyPlan && typeof index.quarterlyPlan === "object") {
                            for (const quarter of ["Q1", "Q2", "Q3", "Q4"]) {
                                if (Number.isFinite(Number(index.quarterlyPlan[quarter]))) {
                                    values.plans[quarter] = (values.plans[quarter] ?? 0) + Number(index.quarterlyPlan[quarter]);
                                }
                            }
                        }
                        row.years[year] = values;
                    }
                }
            }

            const sortedRows = [...groupedRows.values()].sort((left, right) =>
                compareOfficeNames(left.office, right.office) ||
                left.description.localeCompare(right.description) ||
                left.accountCode.localeCompare(right.accountCode) ||
                left.expense.localeCompare(right.expense));
            for (const item of sortedRows) {
                const row = document.createElement("tr");
                row.className = "hover:bg-slate-50";
                const current = item.years[selectedFiscalYear]?.currentEntry;
                const canOpenPhysicalPerformance = current && ["POSTED", "PENDING"].includes(current.status)
                    && can("aip.physical.performance");
                const details = canOpenPhysicalPerformance
                    ? `<button data-entry-id="${escapeHTML(current.id)}" data-action="openBudgetPerformance" data-arg-from="entryId" class="mt-1 rounded border border-teal-200 px-2 py-1 text-[10px] font-semibold text-teal-800 transition hover:bg-teal-50">Physical Performance</button>`
                    : "";
                const fiscalColumns = years.map(year => {
                    const values = item.years[year];
                    if (!values) return `<td class="border-r border-slate-100 p-2 text-right font-mono text-slate-400">—</td>${["Q1", "Q2", "Q3", "Q4"].map(() => `<td class="border-r border-slate-100 p-2 text-right font-mono text-slate-400">—</td><td class="border-r border-slate-100 p-2 text-right font-mono text-slate-400">—</td>`).join("")}`;
                    return `<td class="border-r border-slate-100 p-2 text-right font-mono font-semibold">${formatCurrency(values.annualBudget)}</td>${["Q1", "Q2", "Q3", "Q4"].map(quarter => `
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${values.plans[quarter] === null ? "—" : formatCurrency(values.plans[quarter])}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(values.actuals[quarter])}</td>`).join("")}`;
                }).join("");
                row.innerHTML = `
                    <td class="sticky left-0 z-10 min-w-[300px] border-r border-slate-200 bg-white p-2.5">
                        <div class="font-semibold text-slate-800">${escapeHTML(item.description || "Project description unavailable")}</div>
                        <div class="mt-0.5 text-[10px] text-slate-500">${escapeHTML(item.reference || "No AIP reference")} · ${escapeHTML(item.office || "Office unavailable")}</div>
                        <div class="mt-1 text-[11px] font-medium text-slate-700">${escapeHTML(item.expense)}</div>
                        <div class="font-mono text-[10px] text-slate-500">${escapeHTML(item.accountCode)}</div>
                        ${details}
                    </td>
                    ${fiscalColumns}`;
                rows.appendChild(row);
            }
            empty.classList.toggle("hidden", groupedRows.size > 0);
            if (groupedRows.size === 0) {
                empty.textContent = "No linked account-code budget records match the selected projects.";
            }
        }

        function populateExecutiveBudgetFilters() {
            const officeFilter = document.getElementById("executiveBudgetOfficeFilter");
            const fundingFilter = document.getElementById("executiveBudgetFundingFilter");
            if (!officeFilter || !fundingFilter) return;
            const previousOffice = officeFilter.value || "ALL";
            const previousFunding = fundingFilter.value || "ALL";
            const recapEntries = getExecutiveBudgetRecapEntries();
            const offices = [...new Set(recapEntries.map(entry => String(entry.office || "").trim()).filter(Boolean))]
                .sort(compareOfficeNames);
            const fundingSources = [...new Set(recapEntries.map(entry => displayFundingSource(entry.fundingSource)).filter(Boolean))]
                .sort((a, b) => a.localeCompare(b));

            officeFilter.replaceChildren(new Option("All Offices", "ALL"));
            for (const office of offices) officeFilter.add(new Option(office, office));
            officeFilter.value = offices.includes(previousOffice) ? previousOffice : "ALL";

            fundingFilter.replaceChildren(new Option("All Funding Sources", "ALL"));
            for (const source of fundingSources) fundingFilter.add(new Option(source, source));
            fundingFilter.value = fundingSources.includes(previousFunding) ? previousFunding : "ALL";
        }

        function getExecutiveBudgetRecapEntries() {
            return executiveBudgetEntries.filter(entry =>
                entry.isAipAllocation !== true && !String(entry.aipEntryId || "").trim());
        }

        function getFilteredExecutiveBudgetEntries() {
            const search = document.getElementById("executiveBudgetSearch").value.trim().toLocaleLowerCase();
            const office = document.getElementById("executiveBudgetOfficeFilter").value;
            const fundingSource = document.getElementById("executiveBudgetFundingFilter").value;
            const executiveEntries = getExecutiveBudgetRecapEntries().filter(entry => {
                const matchesSearch = !search || [entry.aipRefCode, entry.office, entry.description, entry.remarks]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search));
                return matchesSearch &&
                    (office === "ALL" || entry.office === office) &&
                    (fundingSource === "ALL" || displayFundingSource(entry.fundingSource) === fundingSource);
            });
            const officeEntries = officeExpenditureObjects
                .filter(object => {
                    const officeCode = String(object.officeCode || "").trim();
                    const officeName = String(object.officeName || officeNameFor(officeCode) || "").trim();
                    const source = displayFundingSource(object.fundingSource || object.spaSource || "General Fund");
                    const matchesSearch = !search || [
                        officeName,
                        object.accountCode,
                        object.accountExpense,
                        object.aipRefOffice
                    ].some(value => String(value || "").toLocaleLowerCase().includes(search));
                    return matchesSearch
                        && (office === "ALL" || officeCode === office || officeName === office)
                        && (fundingSource === "ALL" || source === fundingSource);
                })
                .map(object => {
                    const category = String(object.category || "").toUpperCase();
                    const source = displayFundingSource(object.fundingSource || object.spaSource || "General Fund");
                    const amount = Number(object.annualBudget) || 0;
                    const isSpecialPurpose = independentSpaSources.has(source);
                    return {
                        office: String(object.officeName || officeNameFor(object.officeCode) || "Unassigned office"),
                        officeCode: String(object.officeCode || ""),
                        fundingSource: source,
                        description: String(object.accountExpense || ""),
                        accountCode: String(object.accountCode || ""),
                        psAmount: !isSpecialPurpose && category === "PS" ? amount : 0,
                        mooeAmount: !isSpecialPurpose && category === "MOOE" ? amount : 0,
                        feAmount: !isSpecialPurpose && category === "FE" ? amount : 0,
                        coAmount: !isSpecialPurpose && category === "CO" ? amount : 0,
                        specialPurposeAmount: isSpecialPurpose ? amount : 0
                    };
                });
            return [...executiveEntries, ...officeEntries];
        }

        const executiveBudgetRecapSources = [
            "General Fund",
            "20% Development Fund",
            "LDRRMF (5% Calamity)",
            "GAD Fund",
            "Other Special Purpose Appropriation",
            "SEF (Special Education Fund)",
            "National Subsidy / Grant",
            "External Borrowings"
        ];
        const independentSpaSources = new Set([
            "20% Development Fund",
            "LDRRMF (5% Calamity)",
            "GAD Fund",
            "Other Special Purpose Appropriation"
        ]);

        function getAssignedAipAnnualRecapEntries() {
            const entries = [];
            const search = String(document.getElementById("executiveBudgetSearch")?.value || "").trim().toLocaleLowerCase();
            const officeFilter = document.getElementById("executiveBudgetOfficeFilter")?.value || "ALL";
            const fundingFilter = document.getElementById("executiveBudgetFundingFilter")?.value || "ALL";
            for (const aip of aipEntries) {
                if (String(aip.status || "").toUpperCase() !== "POSTED"
                    || Number(aip.fiscalYear) !== Number(selectedFiscalYear)) continue;
                const linkedBudget = getLinkedPpaBudgetSummary(ppaBudgetTotals, aip.id);
                if (!linkedBudget || !linkedBudget.isAssignedAnnualBudget) continue;
                const officeCode = String(aip.officeCode || "");
                const office = String(aip.officeDepartment || officeNameFor(officeCode) || "Unassigned office").trim();
                if (officeFilter !== "ALL" && officeCode !== officeFilter && office !== officeFilter) continue;
                if (search && ![office, aip.aipRefCode, aip.ppaDescription]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search))) continue;
                if (linkedBudget.psAmount || linkedBudget.mooeAmount || linkedBudget.feAmount || linkedBudget.coAmount) {
                    if (fundingFilter === "ALL" || fundingFilter === "General Fund") entries.push({
                        office,
                        officeCode,
                        fundingSource: "General Fund",
                        psAmount: linkedBudget.psAmount,
                        mooeAmount: linkedBudget.mooeAmount,
                        feAmount: linkedBudget.feAmount,
                        coAmount: linkedBudget.coAmount,
                        specialPurposeAmount: 0
                    });
                }
                for (const [fundingSource, amount] of [
                    ["20% Development Fund", linkedBudget.developmentFund],
                    ["LDRRMF (5% Calamity)", linkedBudget.ldrrmf],
                    ["GAD Fund", linkedBudget.gad],
                    ["Other Special Purpose Appropriation", linkedBudget.otherSpas]
                ]) {
                    if (Number(amount) > 0 && (fundingFilter === "ALL" || fundingFilter === fundingSource)) {
                        entries.push({
                            office,
                            officeCode,
                            fundingSource,
                            psAmount: 0,
                            mooeAmount: 0,
                            feAmount: 0,
                            coAmount: 0,
                            specialPurposeAmount: amount
                        });
                    }
                }
            }
            return entries;
        }

        function summarizeExecutiveBudgetByOffice(entries, obligationTotals = [], annualEntries = []) {
            const offices = new Map();
            const officesByCode = new Map();
            const emptySummary = office => ({
                office,
                officeCode: "",
                psAmount: 0,
                mooeAmount: 0,
                coAmount: 0,
                feAmount: 0,
                developmentFund: 0,
                ldrrmFund: 0,
                gadFund: 0,
                otherSpas: 0,
                specialPurposeAppropriations: 0,
                otherFunds: 0,
                sefFund: 0,
                nationalSubsidyFund: 0,
                externalBorrowingsFund: 0,
                unclassifiedFund: 0,
                sourceBudgets: Object.create(null),
                obligations: Object.create(null),
                proposedBudget: 0
            });
            for (const entry of [...entries, ...annualEntries]) {
                if (entry.isAipAllocation === true || String(entry.aipEntryId || "").trim()) continue;
                const office = String(entry.office || "Unassigned office").trim() || "Unassigned office";
                const officeCode = String(entry.officeCode || "");
                let row = officeCode ? officesByCode.get(officeCode) : null;
                if (!row) {
                    row = offices.get(office);
                    if (!row) {
                        row = emptySummary(office);
                        offices.set(office, row);
                    }
                    if (officeCode) officesByCode.set(officeCode, row);
                }
                row.officeCode = officeCode || row.officeCode;
                const rawSource = displayFundingSource(entry.fundingSource);
                const source = executiveBudgetRecapSources.includes(rawSource) ? rawSource : "Unclassified";
                const sourceBudget = row.sourceBudgets[source] || (row.sourceBudgets[source] = {
                    annualBudget: 0,
                    lines: { PS: 0, MOOE: 0, FE: 0, CO: 0 }
                });
                if (["20% Development Fund", "LDRRMF (5% Calamity)", "GAD Fund", "Other Special Purpose Appropriation"].includes(source)) {
                    sourceBudget.annualBudget += Number(entry.specialPurposeAmount) || 0;
                } else {
                    for (const [line, field] of [["PS", "psAmount"], ["MOOE", "mooeAmount"], ["FE", "feAmount"], ["CO", "coAmount"]]) {
                        sourceBudget.lines[line] += Number(entry[field]) || 0;
                    }
                }
            }

            for (const item of obligationTotals) {
                const officeCode = String(item.officeCode || "");
                const office = officesByCode.get(officeCode);
                if (!office) continue;
                const source = String(item.fundingSource || "Unclassified");
                const line = String(item.expenseLine || "").toUpperCase();
                const sourceObligations = office.obligations[source] || (office.obligations[source] = Object.create(null));
                const lineObligations = sourceObligations[line] || (sourceObligations[line] = { obligated: 0, pending: 0 });
                lineObligations.obligated += Number(item.obligated) || 0;
                lineObligations.pending += Number(item.pending) || 0;
            }

            for (const row of offices.values()) {
                for (const [source, sourceBudget] of Object.entries(row.sourceBudgets)) {
                    if (!["20% Development Fund", "LDRRMF (5% Calamity)", "GAD Fund", "Other Special Purpose Appropriation"].includes(source)) {
                        sourceBudget.annualBudget = Object.values(sourceBudget.lines)
                            .reduce((sum, amount) => sum + (Number(amount) || 0), 0);
                    }
                    if (source === "General Fund") {
                        row.psAmount = sourceBudget.lines.PS;
                        row.mooeAmount = sourceBudget.lines.MOOE;
                        row.feAmount = sourceBudget.lines.FE;
                        row.coAmount = sourceBudget.lines.CO;
                    } else if (source === "20% Development Fund") {
                        row.developmentFund = sourceBudget.annualBudget;
                    } else if (source === "LDRRMF (5% Calamity)") {
                        row.ldrrmFund = sourceBudget.annualBudget;
                    } else if (source === "GAD Fund") {
                        row.gadFund = sourceBudget.annualBudget;
                    } else if (source === "Other Special Purpose Appropriation") {
                        row.otherSpas = sourceBudget.annualBudget;
                    } else if (source === "SEF (Special Education Fund)") {
                        row.sefFund = sourceBudget.annualBudget;
                    } else if (source === "National Subsidy / Grant") {
                        row.nationalSubsidyFund = sourceBudget.annualBudget;
                    } else if (source === "External Borrowings") {
                        row.externalBorrowingsFund = sourceBudget.annualBudget;
                    } else {
                        row.unclassifiedFund += sourceBudget.annualBudget;
                    }
                    row.proposedBudget += sourceBudget.annualBudget;
                }
                row.specialPurposeAppropriations =
                    row.developmentFund + row.ldrrmFund + row.gadFund + row.otherSpas;
                row.otherFunds = row.sefFund + row.nationalSubsidyFund + row.externalBorrowingsFund;
            }
            return [...offices.values()].sort((left, right) => compareOfficeNames(left.office, right.office));
        }

        function executiveBudgetRecapMetrics(rows, sources, line = "") {
            let annualBudget = 0;
            for (const row of rows) {
                for (const source of sources) {
                    const sourceBudget = row.sourceBudgets[source];
                    if (sourceBudget) {
                        annualBudget += line
                            ? Number(sourceBudget.lines[line]) || 0
                            : Number(sourceBudget.annualBudget) || 0;
                    }
                }
            }
            return { annualBudget };
        }

        function executiveBudgetRecapCell(rows, sources, line = "", emphasize = false) {
            const values = executiveBudgetRecapMetrics(rows, sources, line);
            return `<td class="border-r border-slate-100 p-2.5 text-right font-mono ${emphasize ? "font-bold text-slate-900" : "text-slate-800"}">${formatCurrency(values.annualBudget)}</td>`;
        }

        function executiveBudgetObligationTotal(obligationTotals) {
            return obligationTotals.reduce((total, item) =>
                total + (Number(item.obligated) || 0) + (Number(item.pending) || 0), 0);
        }

        function executiveBudgetRecapObligationTotal(rows) {
            return rows.reduce((total, row) =>
                total + Object.values(row.obligations).reduce((sourceTotal, lines) =>
                    sourceTotal + Object.values(lines).reduce((lineTotal, values) =>
                        lineTotal + (Number(values.obligated) || 0) + (Number(values.pending) || 0), 0), 0), 0);
        }

        function getFilteredExecutiveBudgetObligationTotals(filteredEntries) {
            const selectedSource = document.getElementById("executiveBudgetFundingFilter")?.value || "ALL";
            const selectedOffice = document.getElementById("executiveBudgetOfficeFilter")?.value || "ALL";
            const search = String(document.getElementById("executiveBudgetSearch")?.value || "").trim().toLocaleLowerCase();
            const visibleOfficeCodes = new Set(filteredEntries.map(entry => String(entry.officeCode || "")).filter(Boolean));
            return executiveBudgetObligationTotals.filter(item => {
                const officeCode = String(item.officeCode || "");
                if (selectedOffice !== "ALL" && officeCode !== selectedOffice) return false;
                if (selectedSource !== "ALL") {
                    const source = displayFundingSource(item.fundingSource);
                    const normalizedSource = executiveBudgetRecapSources.includes(source) ? source : "Unclassified";
                    const normalizedFilter = executiveBudgetRecapSources.includes(selectedSource) ? selectedSource : "Unclassified";
                    if (normalizedSource !== normalizedFilter) return false;
                }
                if (search && !visibleOfficeCodes.has(officeCode)
                    && !String(officeNameFor(officeCode) || "").toLocaleLowerCase().includes(search)
                    && !String(item.fundingSource || "").toLocaleLowerCase().includes(search)) {
                    return false;
                }
                return true;
            });
        }

        function renderExecutiveBudget() {
            const body = document.getElementById("executiveBudgetRows");
            const footer = document.getElementById("executiveBudgetTotals");
            if (!body || !footer) return;
            const clearActiveBudgetsButton = document.getElementById("clearActiveBudgets");
            if (clearActiveBudgetsButton) {
                clearActiveBudgetsButton.classList.toggle(
                    "hidden",
                    !can("budget.delete.bulk") || selectedFiscalYear !== activeFiscalYear
                );
            }
            const yearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            populateExecutiveBudgetFilters();
            const filteredEntries = getFilteredExecutiveBudgetEntries();
            const filteredObligations = getFilteredExecutiveBudgetObligationTotals(filteredEntries);
            const annualEntries = getAssignedAipAnnualRecapEntries();
            const officeRows = summarizeExecutiveBudgetByOffice(filteredEntries, filteredObligations, annualEntries);
            const cell = (rows, sources, line = "", emphasize = false) =>
                executiveBudgetRecapCell(rows, sources, line, emphasize);
            const moneyCell = (amount, emphasize = false) =>
                `<td class="border-r border-slate-100 p-2.5 text-right font-mono ${emphasize ? "font-bold text-slate-900" : "text-slate-800"}">${formatCurrency(amount)}</td>`;
            const generalFund = ["General Fund"];
            const developmentFund = ["20% Development Fund"];
            const ldrrmf = ["LDRRMF (5% Calamity)"];
            const gadFund = ["GAD Fund"];
            const otherSpas = ["Other Special Purpose Appropriation"];
            const allSpas = [...developmentFund, ...ldrrmf, ...gadFund, ...otherSpas];
            const sefFund = ["SEF (Special Education Fund)"];
            const nationalSubsidy = ["National Subsidy / Grant"];
            const externalBorrowings = ["External Borrowings"];
            const unclassified = ["Unclassified"];
            const renderFundCells = rows => [
                cell(rows, generalFund, "PS"),
                cell(rows, generalFund, "MOOE"),
                cell(rows, generalFund, "CO"),
                cell(rows, generalFund, "FE"),
                cell(rows, developmentFund),
                cell(rows, ldrrmf),
                cell(rows, gadFund),
                cell(rows, otherSpas),
                cell(rows, allSpas, "", true),
                cell(rows, sefFund),
                cell(rows, nationalSubsidy),
                cell(rows, externalBorrowings),
                cell(rows, unclassified),
                moneyCell(executiveBudgetRecapObligationTotal(rows), true),
                moneyCell(rows.reduce((total, row) => total + row.proposedBudget, 0), true)
            ].join("");
            body.innerHTML = officeRows.map(row => `<tr class="hover:bg-slate-50">
                <th class="border-r border-slate-200 p-2.5 text-left font-semibold text-slate-800"><button type="button" data-action="viewExecutiveBudgetOfficeObjects" data-arg="${escapeHTML(row.office)}" aria-label="View objects of expenditures for ${escapeHTML(row.office)}" class="text-left text-brand-700 hover:underline">${escapeHTML(row.office)}</button></th>
                ${renderFundCells([row])}
            </tr>`).join("");
            footer.innerHTML = officeRows.length ? `<tr>
                <th class="border-r border-slate-200 p-2.5 text-left">Totals by Fund / Obligation</th>
                ${renderFundCells(officeRows)}
            </tr>` : "";

            const officeCount = officeRows.length;
            document.getElementById("executiveBudgetRecapTitle").textContent = "Executive Budget";
            document.getElementById("executiveBudgetProposedBudgetHeader").textContent = `Original Annual Budget FY ${selectedFiscalYear}`;
            document.getElementById("executiveBudgetOfficeCount").textContent = `${officeCount.toLocaleString()} offices`;
            document.getElementById("executiveBudgetEmpty").classList.toggle("hidden", officeCount > 0);
            renderCpdoDashboard();
        }

        function openExecutiveBudgetRecapForm() {
            if (!can("budget.write")
                || !Number.isInteger(activeFiscalYear)
                || selectedFiscalYear !== activeFiscalYear
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const form = document.getElementById("executiveBudgetRecapForm");
            form.reset();
            document.getElementById("executiveBudgetRecapAipSearch").value = "";
            populateExecutiveBudgetRecapAips();
            updateExecutiveBudgetRecapMode();
            document.getElementById("executiveBudgetRecapFormError").classList.add("hidden");
            document.getElementById("saveExecutiveBudgetRecap").disabled = false;
            updateExecutiveBudgetRecapTotal();
            openModal("executiveBudgetRecapModal");
        }

        function closeExecutiveBudgetRecapForm() {
            closeModal("executiveBudgetRecapModal");
        }

        function populateExecutiveBudgetRecapAips(preserveSelection = false) {
            const select = document.getElementById("executiveBudgetRecapAip");
            const selectedId = preserveSelection ? select.value : "";
            const search = document.getElementById("executiveBudgetRecapAipSearch").value.trim().toLocaleLowerCase();
            const approvedAips = aipEntries
                .filter(entry => entry.status === "POSTED"
                    && Number(entry.fiscalYear) === Number(selectedFiscalYear))
                .sort(compareAipEntriesByOffice);
            const matchingAips = approvedAips.filter(entry => [
                entry.aipRefCode, entry.ppaDescription, entry.officeDepartment
            ].some(value => String(value || "").toLocaleLowerCase().includes(search)));
            const selectedAip = approvedAips.find(entry => entry.id === selectedId);
            const options = selectedAip && !matchingAips.some(entry => entry.id === selectedId)
                ? [selectedAip, ...matchingAips]
                : matchingAips;
            const prompt = approvedAips.length
                ? "Choose an approved AIP"
                : "No approved AIPs for this fiscal year";
            select.replaceChildren(new Option(prompt, ""));
            for (const aip of options) {
                select.add(new Option(
                    `${aip.aipRefCode || "AIP"} — ${aip.officeDepartment || "Unknown office"} — ${truncateText(aip.ppaDescription || "Untitled project", 70)}`,
                    aip.id
                ));
            }
            select.value = selectedAip ? selectedId : "";
            select.disabled = approvedAips.length === 0;
        }

        function updateExecutiveBudgetRecapMode() {
            const aipId = document.getElementById("executiveBudgetRecapAip").value;
            const aip = aipEntries.find(entry => entry.id === aipId);
            document.getElementById("executiveBudgetRecapOfficeHelp").textContent = aip
                ? `Implementing office: ${aip.officeDepartment || "Unknown office"}`
                : "Choose an approved AIP to determine its implementing office.";
            document.getElementById("executiveBudgetRecapLinkHelp").textContent = "These amounts replace the selected AIP's unadopted Budget Office annual budget for this fiscal year. The AIP's proposed amounts remain unchanged; General Fund categories and SPA sources are stored separately.";
            document.getElementById("executiveBudgetRecapSubmitNote").textContent = "Saves or replaces the selected AIP's unadopted official annual budget.";
            document.getElementById("saveExecutiveBudgetRecap").textContent = "Assign AIP Annual Budget";
        }

        function filterExecutiveBudgetRecapAips() {
            populateExecutiveBudgetRecapAips(true);
        }

        function updateExecutiveBudgetRecapTotal() {
            const amountIds = [
                "budgetRecapGeneralPs",
                "budgetRecapGeneralMooe",
                "budgetRecapGeneralCo",
                "budgetRecapGeneralFe",
                "budgetRecapDevelopment",
                "budgetRecapLdrrmf",
                "budgetRecapGad",
                "budgetRecapOtherSpas"
            ];
            const total = amountIds.reduce((sum, id) =>
                sum + (Number(document.getElementById(id).value) || 0), 0);
            document.getElementById("executiveBudgetRecapTotal").textContent = formatCurrency(total);
        }

        async function saveExecutiveBudgetRecap(event) {
            event.preventDefault();
            const error = document.getElementById("executiveBudgetRecapFormError");
            const button = document.getElementById("saveExecutiveBudgetRecap");
            if (!can("budget.write")
                || !Number.isInteger(activeFiscalYear)
                || selectedFiscalYear !== activeFiscalYear
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) {
                error.textContent = "Budget creation is available only in the active, open fiscal year.";
                error.classList.remove("hidden");
                return;
            }
            const recapAipEntryId = document.getElementById("executiveBudgetRecapAip").value;
            if (!recapAipEntryId) {
                error.textContent = "Choose an approved AIP to assign its annual budget.";
                error.classList.remove("hidden");
                return;
            }
            const linkedAip = aipEntries.find(entry => entry.id === recapAipEntryId
                && entry.status === "POSTED"
                && Number(entry.fiscalYear) === Number(selectedFiscalYear));
            if (!linkedAip) {
                error.textContent = "Choose an approved AIP for the active fiscal year.";
                error.classList.remove("hidden");
                return;
            }
            const officeCode = String(linkedAip.officeCode || "");
            const amounts = {
                generalFundPs: Number(document.getElementById("budgetRecapGeneralPs").value),
                generalFundMooe: Number(document.getElementById("budgetRecapGeneralMooe").value),
                generalFundCo: Number(document.getElementById("budgetRecapGeneralCo").value),
                generalFundFe: Number(document.getElementById("budgetRecapGeneralFe").value),
                developmentFund: Number(document.getElementById("budgetRecapDevelopment").value),
                ldrrmf: Number(document.getElementById("budgetRecapLdrrmf").value),
                gad: Number(document.getElementById("budgetRecapGad").value),
                otherSpas: Number(document.getElementById("budgetRecapOtherSpas").value)
            };
            const values = Object.values(amounts);
            if (values.some(amount => !Number.isFinite(amount) || amount < 0 || Math.abs(amount - Math.round(amount * 100) / 100) > 0.000001)) {
                error.textContent = "Enter valid, non-negative amounts with no more than two decimal places.";
                error.classList.remove("hidden");
                return;
            }
            if (values.every(amount => amount === 0)) {
                error.textContent = "Enter at least one positive Budget Office amount.";
                error.classList.remove("hidden");
                return;
            }
            if (!window.confirm(
                `Assign these amounts as the official annual budget for AIP ${linkedAip.aipRefCode || ""}? This replaces any previous unadopted annual budget for this AIP. Its proposed AIP amounts will not change.`
            )) return;

            error.classList.add("hidden");
            button.disabled = true;
            try {
                const result = await apiRequest("budget-recap-save", {
                    method: "POST",
                    body: JSON.stringify({
                        fiscalYear: selectedFiscalYear,
                        recapAipEntryId,
                        amounts,
                        remarks: document.getElementById("executiveBudgetRecapRemarks").value.trim()
                    })
                });
                ppaBudgetTotals[recapAipEntryId] = {
                    psAmount: amounts.generalFundPs,
                    mooeAmount: amounts.generalFundMooe,
                    feAmount: amounts.generalFundFe,
                    coAmount: amounts.generalFundCo,
                    developmentFund: amounts.developmentFund,
                    ldrrmf: amounts.ldrrmf,
                    gad: amounts.gad,
                    otherSpas: amounts.otherSpas,
                    isAssignedAnnualBudget: true,
                    totalAmount: Object.values(amounts).reduce((sum, amount) => sum + amount, 0)
                };
                closeExecutiveBudgetRecapForm();
                const successMessage = result.assignedAipBudget
                    ? `Assigned the FY ${result.fiscalYear} Budget Office annual budget to AIP ${result.recapAipRefCode}. The AIP's proposed amounts were not changed.`
                    : `Created the FY ${result.fiscalYear} office budget recap for ${result.office} using ${result.entryCount} fund entr${result.entryCount === 1 ? "y" : "ies"}.`;
                try {
                    await reloadExecutiveBudgetEntries();
                    await refreshLedgerFromServer();
                    notify(successMessage, "success");
                } catch (refreshError) {
                    notify(`${successMessage} Refresh failed: ${refreshError.message}`, "error");
                }
            } catch (exception) {
                error.textContent = exception.message;
                error.classList.remove("hidden");
            } finally {
                button.disabled = false;
            }
        }

        function viewExecutiveBudgetOfficeObjects(officeName) {
            const selectedOffice = String(officeName || "").trim() || "Unassigned office";
            const officeEntries = getExecutiveBudgetRecapEntries().filter(entry =>
                (String(entry.office || "Unassigned office").trim() || "Unassigned office") === selectedOffice);
            const officeObjects = officeExpenditureObjects.filter(object =>
                Number(object.fiscalYear) === Number(selectedFiscalYear)
                && String(object.officeName || officeNameFor(object.officeCode) || "").trim() === selectedOffice);
            if (!officeEntries.length && !officeObjects.length) {
                notify("No Objects of Expenditure are available for this office.", "error");
                return;
            }

            const indexes = new Map();
            const indexKey = (categoryCode, accountCode, expense) =>
                JSON.stringify([categoryCode, accountCode, expense]);
            const addIndexTarget = (index, type, id) => {
                const normalizedId = String(id || "");
                if (!normalizedId || index.targets.some(target => target.type === type && target.id === normalizedId)) return;
                index.targets.push({ type, id: normalizedId });
            };
            for (const entry of officeEntries) {
                for (const category of budgetPlanCategories) {
                    const annualBudget = Number(entry[category.key]) || 0;
                    if (annualBudget <= 0) continue;
                    const categoryCode = category.key.replace("Amount", "").toUpperCase();
                    const accountCode = String(entry.accountCode || "");
                    const expense = String(entry.description || "");
                    const key = indexKey(categoryCode, accountCode, expense);
                    if (!indexes.has(key)) {
                        indexes.set(key, {
                            targets: [],
                            category,
                            categoryCode,
                            accountCode,
                            expense,
                            annualBudget: 0,
                            obligated: 0,
                            fundingSources: new Set()
                        });
                    }
                    const index = indexes.get(key);
                    const balance = executiveBudgetEntryBalance(entry, category.key, annualBudget);
                    index.annualBudget += annualBudget + balance.augmentation;
                    index.obligated += balance.obligated;
                    index.fundingSources.add(displayFundingSource(entry.fundingSource) || "Unspecified");
                    addIndexTarget(index, "executive", entry.id);
                }
            }
            for (const object of officeObjects) {
                const categoryCode = String(object.category || "").trim().toUpperCase();
                const category = budgetPlanCategories.find(item =>
                    item.key.replace("Amount", "").toUpperCase() === categoryCode) || null;
                const accountCode = String(object.accountCode || "");
                const expense = String(object.accountExpense || "");
                const key = indexKey(categoryCode, accountCode, expense);
                if (!indexes.has(key)) {
                    indexes.set(key, {
                        targets: [],
                        category,
                        categoryCode,
                        categoryLabel: String(object.typeLabel || category?.label || categoryCode),
                        accountCode,
                        expense,
                        annualBudget: 0,
                        obligated: 0,
                        fundingSources: new Set()
                    });
                }
                const index = indexes.get(key);
                index.fundingSources.add(displayFundingSource(object.fundingSource || object.spaSource) || "General Fund");
                const indexCategory = officeObjectTypeDetails[categoryCode]?.indexCategory || "";
                if (indexCategory) {
                    const balance = budgetAugmentationObjectBalance(
                        normalizeBudgetAugmentationObject(object, "OFFICE"),
                        indexCategory
                    );
                    index.annualBudget += (Number(object.annualBudget) || 0) + (Number(balance.augmentation) || 0);
                    index.obligated += Number(balance.obligated) || 0;
                } else {
                    index.annualBudget += Number(object.annualBudget) || 0;
                }
                addIndexTarget(index, "office", object.id);
            }

            const categoryOrder = new Map(budgetPlanCategories.map((category, index) => [
                category.key.replace("Amount", "").toUpperCase(),
                index
            ]));
            const specialCategoryOrder = new Map(["DEVF", "LDRR", "GAD", "OTHR"].map((category, index) => [
                category,
                budgetPlanCategories.length + index
            ]));
            const sortedIndexes = [...indexes.values()].sort((left, right) =>
                (categoryOrder.get(left.categoryCode) ?? specialCategoryOrder.get(left.categoryCode) ?? Number.MAX_SAFE_INTEGER)
                    - (categoryOrder.get(right.categoryCode) ?? specialCategoryOrder.get(right.categoryCode) ?? Number.MAX_SAFE_INTEGER)
                || left.accountCode.localeCompare(right.accountCode, undefined, { numeric: true, sensitivity: "base" })
                || left.expense.localeCompare(right.expense));
            document.getElementById("executiveBudgetOfficeObjectsTitle").textContent = `${selectedOffice} — Object of Expenditures`;
            document.getElementById("executiveBudgetOfficeObjectsSubtitle").textContent =
                `FY ${selectedFiscalYear} · Funding sources include Special Purpose Appropriations where recorded.`;
            document.getElementById("executiveBudgetOfficeObjectsRows").innerHTML = sortedIndexes.length
                ? sortedIndexes.map(index => {
                    const annualBudget = Number(index.annualBudget) || 0;
                    const obligated = Number(index.obligated) || 0;
                    const available = Math.max(0, annualBudget - obligated);
                    const categoryLabel = String(index.category?.label || index.categoryLabel || index.categoryCode)
                        .replace(/\s+\((?:PS|MOOE)\)$/, "");
                    const primaryTarget = index.targets[0];
                    const primaryAction = primaryTarget?.type === "office"
                        ? "viewOfficeExpenditureObjectIndex"
                        : "viewExecutiveBudgetObjectIndex";
                    const primaryLink = primaryTarget
                        ? `<button type="button" data-action="${primaryAction}" data-arg-from="id" data-id="${escapeHTML(primaryTarget.id)}" aria-label="Open ${escapeHTML(categoryLabel)} index for ${escapeHTML(index.expense || "this object")}" class="text-left font-semibold text-brand-700 hover:underline">${escapeHTML(index.expense || "No object of expenditure")}</button>`
                        : escapeHTML(index.expense || "No object of expenditure");
                    const additionalLinks = index.targets.slice(1).map(target => {
                        const action = target.type === "office"
                            ? "viewOfficeExpenditureObjectIndex"
                            : "viewExecutiveBudgetObjectIndex";
                        const label = target.type === "office" ? "Office OoE index" : "Executive Budget index";
                        return `<button type="button" data-action="${action}" data-arg-from="id" data-id="${escapeHTML(target.id)}" class="rounded border border-brand-200 px-2 py-1 text-[10px] font-semibold text-brand-700 hover:bg-brand-50">${label}</button>`;
                    }).join("");
                    return `<tr>
                        <td class="p-3 font-semibold text-slate-700">${index.categoryCode} — ${escapeHTML(categoryLabel)}</td>
                        <td class="p-3 text-slate-700">${escapeHTML([...index.fundingSources].sort((left, right) => left.localeCompare(right)).join(", "))}</td>
                        <td class="p-3 font-mono">${escapeHTML(index.accountCode || "Not assigned")}</td>
                        <td class="p-3"><div>${primaryLink}</div>${additionalLinks ? `<div class="mt-1 flex flex-wrap gap-1">${additionalLinks}</div>` : ""}</td>
                        <td class="p-3 text-right font-mono">${formatCurrency(annualBudget)}</td>
                        <td class="p-3 text-right font-mono">${formatCurrency(obligated)}</td>
                        <td class="p-3 text-right font-mono font-semibold">${formatCurrency(available)}</td>
                    </tr>`;
                }).join("")
                : '<tr><td colspan="7" class="p-6 text-center text-slate-500">No objects of expenditure are recorded for this office.</td></tr>';
            openModal("executiveBudgetOfficeObjectsModal");
        }

        function closeExecutiveBudgetOfficeObjects() {
            closeModal("executiveBudgetOfficeObjectsModal");
        }

        function updateExecutiveBudgetEntryTotal() {
            const categoryTotal = ["executiveBudgetPs", "executiveBudgetMooe", "executiveBudgetFe", "executiveBudgetCo"]
                .reduce((sum, id) => sum + (Number(document.getElementById(id).value) || 0), 0);
            const specialPurposeTotal = Number(document.getElementById("executiveBudgetSpecialPurposeAmount").value) || 0;
            document.getElementById("executiveBudgetEntryTotal").textContent = formatCurrency(categoryTotal);
            document.getElementById("executiveBudgetSpaTotal").textContent = formatCurrency(specialPurposeTotal);
        }

        function syncExecutiveBudgetAllocationFields() {
            const isIndependentSpa = !document.getElementById("executiveBudgetAip").value
                && independentSpaSources.has(document.getElementById("executiveBudgetFundingSource").value);
            document.getElementById("executiveBudgetLegacyAllocations").classList.toggle("hidden", isIndependentSpa);
            document.getElementById("executiveBudgetSpaAllocation").classList.toggle("hidden", !isIndependentSpa);
            for (const input of document.querySelectorAll(".executive-budget-amount")) {
                input.required = !isIndependentSpa;
            }
            document.getElementById("executiveBudgetSpecialPurposeAmount").required = isIndependentSpa;
        }

        function getBudgetableAipEntries() {
            return aipEntries.filter(entry => entry.status === "POSTED" && String(entry.aipRefCode || "").trim());
        }

        function truncateText(value, maxLength = 65) {
            const text = String(value ?? "").trim();
            if (text.length <= maxLength) return text;
            return `${text.slice(0, Math.max(0, maxLength - 1)).trimEnd()}…`;
        }

        function populateExecutiveBudgetAipOptions(selectedAipEntryId = "") {
            const select = document.getElementById("executiveBudgetAip");
            const postedEntries = getBudgetableAipEntries();
            const search = String(document.getElementById("executiveBudgetAipSearch")?.value || "").trim().toLocaleLowerCase();
            const matchingEntries = postedEntries.filter(entry => [entry.aipRefCode, entry.ppaDescription, entry.officeDepartment]
                .some(value => String(value || "").toLocaleLowerCase().includes(search)));
            const selectedEntry = postedEntries.find(entry => entry.id === selectedAipEntryId);
            const entriesToShow = selectedEntry && !matchingEntries.some(entry => entry.id === selectedEntry.id)
                ? [selectedEntry, ...matchingEntries]
                : matchingEntries;
            select.replaceChildren(new Option(
                "Select approved AIP or leave blank for office-level entry",
                ""
            ));
            for (const entry of entriesToShow) {
                const shortDescription = truncateText(entry.ppaDescription || "Untitled project", 52);
                const shortOffice = truncateText(entry.officeDepartment || "Unassigned office", 28);
                const outsideSearch = entry.id === selectedAipEntryId && !matchingEntries.some(item => item.id === entry.id);
                const label = `${entry.aipRefCode || "AIP"} • ${shortDescription} • ${shortOffice}${outsideSearch ? " • current selection" : ""}`;
                select.add(new Option(label, entry.id));
            }
            const shouldSelect = selectedEntry ? selectedAipEntryId : "";
            select.value = shouldSelect;
            return postedEntries;
        }

        function filterExecutiveBudgetAips() {
            const selectedAipEntryId = document.getElementById("executiveBudgetAip")?.value || "";
            populateExecutiveBudgetAipOptions(selectedAipEntryId);
        }

        function syncExecutiveBudgetAip() {
            const officeInput = document.getElementById("executiveBudgetOffice");
            const fundingSourceInput = document.getElementById("executiveBudgetFundingSource");
            const aipEntryId = document.getElementById("executiveBudgetAip").value;
            const aipEntry = getBudgetableAipEntries().find(entry => entry.id === aipEntryId);
            if (aipEntry) {
                officeInput.readOnly = true;
                officeInput.value = aipEntry.officeDepartment || "";
                fundingSourceInput.value = aipEntry.fundingSource || "General Fund";
                fundingSourceInput.disabled = true;
                document.getElementById("executiveBudgetDescription").value = aipEntry.ppaDescription || "";
                document.getElementById("executiveBudgetPs").value = Number(aipEntry.psAmount) || 0;
                document.getElementById("executiveBudgetMooe").value = Number(aipEntry.mooeAmount) || 0;
                document.getElementById("executiveBudgetFe").value = Number(aipEntry.feAmount) || 0;
                document.getElementById("executiveBudgetCo").value = Number(aipEntry.coAmount) || 0;
            } else {
                officeInput.readOnly = false;
                const currentOffice = officeInput.value.trim();
                if (!currentOffice) {
                    officeInput.value = "";
                }
                fundingSourceInput.disabled = false;
                if (!fundingSourceInput.value) {
                    fundingSourceInput.value = "General Fund";
                }
                document.getElementById("executiveBudgetDescription").value = document.getElementById("executiveBudgetDescription").value.trim();
                document.getElementById("executiveBudgetPs").value = Number(document.getElementById("executiveBudgetPs").value) || 0;
                document.getElementById("executiveBudgetMooe").value = Number(document.getElementById("executiveBudgetMooe").value) || 0;
                document.getElementById("executiveBudgetFe").value = Number(document.getElementById("executiveBudgetFe").value) || 0;
                document.getElementById("executiveBudgetCo").value = Number(document.getElementById("executiveBudgetCo").value) || 0;
            }
            updateExecutiveBudgetEntryTotal();
            syncExecutiveBudgetAllocationFields();
        }

        function openExecutiveBudgetForm(entryId) {
            if (!entryId || !can("budget.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const entry = executiveBudgetEntries.find(item => item.id === entryId);
            if (!entry) return;
            const adopted = Boolean(entry.isAdopted);
            budgetEditorRevision = entryRevision(entry);
            const form = document.getElementById("executiveBudgetForm");
            form.reset();
            document.getElementById("executiveBudgetAdoptedNotice").classList.toggle("hidden", !adopted);
            document.getElementById("executiveBudgetLegacyAllocations").classList.remove("hidden");
            document.getElementById("executiveBudgetAip").required = false;
            document.getElementById("executiveBudgetAccountCode").required = Boolean(entry.accountCode);
            for (const input of document.querySelectorAll(".executive-budget-amount")) {
                input.disabled = false;
                input.required = true;
            }
            document.getElementById("executiveBudgetEntryId").value = entry.id;
            document.getElementById("executiveBudgetFundingSource").disabled = false;
            document.getElementById("executiveBudgetOffice").readOnly = false;
            document.getElementById("executiveBudgetFormError").classList.add("hidden");
            populateExecutiveBudgetAipOptions(entry.aipEntryId || "");
            syncExecutiveBudgetAip();
            document.getElementById("executiveBudgetOffice").value = entry.office || "";
            document.getElementById("executiveBudgetFundingSource").value = entry.fundingSource || "General Fund";
            if (entry.description && entry.description !== aipEntries.find(item => item.id === entry.aipEntryId)?.ppaDescription) {
                document.getElementById("executiveBudgetDescription").value = entry.description;
            }
            document.getElementById("executiveBudgetAccountCode").value = entry.accountCode || "";
            document.getElementById("executiveBudgetPs").value = Number(entry.psAmount) || 0;
            document.getElementById("executiveBudgetMooe").value = Number(entry.mooeAmount) || 0;
            document.getElementById("executiveBudgetFe").value = Number(entry.feAmount) || 0;
            document.getElementById("executiveBudgetCo").value = Number(entry.coAmount) || 0;
            document.getElementById("executiveBudgetSpecialPurposeAmount").value = Number(entry.specialPurposeAmount) || 0;
            document.getElementById("executiveBudgetRemarks").value = entry.remarks || "";
            for (const field of form.querySelectorAll("input:not([type='hidden']), select, textarea")) {
                field.disabled = adopted;
            }
            syncExecutiveBudgetAllocationFields();
            document.getElementById("executiveBudgetModalTitle").textContent =
                adopted ? "View Adopted Executive Budget Entry" : "Edit Executive Budget Entry";
            const saveButton = document.getElementById("saveExecutiveBudgetEntry");
            saveButton.textContent = adopted ? "Entry Locked" : "Update Budget Entry";
            saveButton.disabled = adopted;
            updateExecutiveBudgetEntryTotal();
            const modal = document.getElementById("executiveBudgetModal");
            modal.classList.remove("hidden");
            modal.classList.add("flex");
        }

        function closeExecutiveBudgetForm() {
            const modal = document.getElementById("executiveBudgetModal");
            modal.classList.add("hidden");
            modal.classList.remove("flex");
            budgetEditorRevision = null;
        }

        async function reloadExecutiveBudgetEntries() {
            const result = await apiRequest("budgets", { query: fiscalYearQuery() });
            executiveBudgetEntries = result.entries;
            officeExpenditureObjects = Array.isArray(result.officeObjects) ? result.officeObjects : officeExpenditureObjects;
            renderMetrics();
            renderExecutiveBudget();
            renderCpdoDashboard();
            if (can("view.ppa.budget")) {
                try {
                    const summary = await apiRequest("ppa-budget-totals", { query: fiscalYearQuery() });
                    ppaBudgetTotals = summary.entries || {};
                    renderMonitoringDashboard();
                } catch (error) {
                    console.error("PPA budget totals refresh failed:", error);
                }
            }
        }

        async function saveExecutiveBudgetEntry(event) {
            event.preventDefault();
            if (!can("budget.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const button = document.getElementById("saveExecutiveBudgetEntry");
            const error = document.getElementById("executiveBudgetFormError");
            const office = document.getElementById("executiveBudgetOffice").value.trim();
            const fundingSource = document.getElementById("executiveBudgetFundingSource").value;
            const aipEntryId = document.getElementById("executiveBudgetAip").value.trim();
            const budgetId = document.getElementById("executiveBudgetEntryId").value;
            const selectedEntry = executiveBudgetEntries.find(entry => entry.id === budgetId);
            if (!budgetId || !selectedEntry) {
                error.textContent = "Budget entry not found. Reload the dashboard and try again.";
                error.classList.remove("hidden");
                return;
            }
            if (selectedEntry.isAdopted) {
                error.textContent = "This approved and adopted Executive Budget entry is fully locked.";
                error.classList.remove("hidden");
                return;
            }
            const isIndependentSpa = !aipEntryId && independentSpaSources.has(fundingSource);
            const amounts = {
                psAmount: isIndependentSpa ? Number(selectedEntry.psAmount) || 0 : Number(document.getElementById("executiveBudgetPs").value),
                mooeAmount: isIndependentSpa ? Number(selectedEntry.mooeAmount) || 0 : Number(document.getElementById("executiveBudgetMooe").value),
                feAmount: isIndependentSpa ? Number(selectedEntry.feAmount) || 0 : Number(document.getElementById("executiveBudgetFe").value),
                coAmount: isIndependentSpa ? Number(selectedEntry.coAmount) || 0 : Number(document.getElementById("executiveBudgetCo").value)
            };
            if (Object.values(amounts).some(amount => !Number.isFinite(amount) || amount < 0)) {
                error.textContent = "Enter valid, non-negative amounts in all budget categories.";
                error.classList.remove("hidden");
                return;
            }
            if (!aipEntryId && !office) {
                error.textContent = "Enter the implementing office for this office-level budget entry.";
                error.classList.remove("hidden");
                return;
            }
            if (!aipEntryId && !fundingSource) {
                error.textContent = "Choose a funding source for this office-level budget entry.";
                error.classList.remove("hidden");
                return;
            }
            const specialPurposeAmount = isIndependentSpa
                ? Number(document.getElementById("executiveBudgetSpecialPurposeAmount").value)
                : 0;
            if (!Number.isFinite(specialPurposeAmount) || specialPurposeAmount < 0) {
                error.textContent = "Enter a valid, non-negative Special Purpose Appropriation amount.";
                error.classList.remove("hidden");
                return;
            }
            error.classList.add("hidden");
            const baseRevision = budgetEditorRevision;
            button.disabled = true;
            try {
                const result = await apiRequest("budget-save", {
                    method: "POST",
                    body: JSON.stringify({
                        entry: {
                            id: budgetId,
                            aipEntryId,
                            office,
                            fundingSource,
                            description: document.getElementById("executiveBudgetDescription").value.trim(),
                            accountCode: document.getElementById("executiveBudgetAccountCode").value.trim(),
                            ...amounts,
                            specialPurposeAmount,
                            remarks: document.getElementById("executiveBudgetRemarks").value.trim()
                        },
                        baseRevision
                    })
                });
                await reloadExecutiveBudgetEntries();
                await refreshLedgerFromServer();
                closeExecutiveBudgetForm();
            } catch (exception) {
                // Budget rows carry no diff payload, so the stale copy is reloaded for the editor.
                if (exception.status === 409) await reloadExecutiveBudgetEntries().catch(() => {});
                error.textContent = exception.message;
                error.classList.remove("hidden");
            } finally {
                button.disabled = false;
            }
        }

        async function deleteExecutiveBudgetEntry(entryId) {
            if (!can("budget.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const entry = executiveBudgetEntries.find(item => item.id === entryId);
            if (!entry) return;
            const adoptedWarning = entry.isAdopted ? " This entry was approved and adopted." : "";
            if (!confirm(`Delete budget entry "${entry.description}" for ${entry.office}?${adoptedWarning} This cannot be undone.`)) return;
            try {
                const result = await apiRequest("budget-delete", {
                    method: "POST",
                    body: JSON.stringify({ id: entryId, baseRevision: entryRevision(entry) })
                });
                await reloadExecutiveBudgetEntries();
                await refreshLedgerFromServer();
            } catch (error) {
                if (error.status === 409) await reloadExecutiveBudgetEntries().catch(() => {});
                alert(error.message);
            }
        }

        async function adoptExecutiveBudgetEntry(entryId) {
            if (!can("budget.adopt") || selectedFiscalYear !== activeFiscalYear
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const entry = executiveBudgetEntries.find(item => item.id === entryId);
            if (!entry || entry.isAdopted) return;
            const confirmed = confirm(
                `Approve and adopt "${entry.description}" for ${entry.office}?\n\nAfter adoption, its funding source, budget amounts, and existing indexes are locked. Authorized users can still add new indexes, and Budget users can delete the entry while the fiscal year is open.`
            );
            if (!confirmed) return;
            try {
                await apiRequest("budget-adopt", {
                    method: "POST",
                    body: JSON.stringify({ id: entryId, baseRevision: entryRevision(entry) })
                });
                await reloadExecutiveBudgetEntries();
                await refreshLedgerFromServer();
                notify("Executive Budget entry approved and adopted. Budget amounts and existing indexes are locked; authorized users can add new indexes.");
            } catch (error) {
                if (error.status === 409) await reloadExecutiveBudgetEntries().catch(() => {});
                alert(error.message);
            }
        }

        async function adoptOfficeExpenditureObject(id) {
            if (!can("budget.adopt") || selectedFiscalYear !== activeFiscalYear
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const object = officeExpenditureObjects.find(item => String(item.id) === String(id));
            if (!object || object.isAdopted) return;
            const confirmed = confirm(
                `Approve and adopt "${object.accountExpense}" for ${object.officeName}?\n\nIts current budget details and indexes will be preserved. After adoption, authorized users may append a new index when allocation remains, or add obligation transactions without changing saved allocations.`
            );
            if (!confirmed) return;
            try {
                await apiRequest("office-expenditure-object-adopt", {
                    method: "POST",
                    body: JSON.stringify({
                        id: Number(object.id),
                        baseRevision: Number(object.revision)
                    })
                });
                await reloadExecutiveBudgetEntries();
                notify("Office Object of Expenditure approved and adopted. Existing budget details and indexes were preserved.");
            } catch (error) {
                if (error.status === 409) await reloadExecutiveBudgetEntries().catch(() => {});
                alert(error.message);
            }
        }

        async function clearActiveBudgets() {
            if (!can("budget.delete.bulk") || activeFiscalYear === null || selectedFiscalYear !== activeFiscalYear) return;
            const confirmation = window.prompt(
                `This permanently deletes Executive Budget entries, office-created OoEs, their augmentation records, and office-budget ObR requests for active FY ${activeFiscalYear}. AIP register entries and AIP-linked ObR requests are preserved.\n\nType CLEAR BUDGET ${activeFiscalYear} to continue.`
            );
            if (confirmation !== `CLEAR BUDGET ${activeFiscalYear}`) return;
            try {
                const result = await apiRequest("clear-active-budgets", {
                    method: "POST",
                    body: JSON.stringify({ fiscalYear: activeFiscalYear })
                });
                await reloadExecutiveBudgetEntries();
                await refreshLedgerFromServer({ force: true });
                alert(
                    `Cleared FY ${result.fiscalYear}: ${result.deletedBudgets} Executive Budget entries, `
                    + `${result.deletedOfficeObjects} office OoEs, ${result.deletedAugmentations} augmentation records, `
                    + `${result.deletedOfficeBudgetRequests} office-budget ObR requests, and `
                    + `${result.deletedAipAnnualBudgets} legacy AIP budget assignments.`
                );
            } catch (error) {
                alert(error.message);
            }
        }

        function getCpdoRegister(entry) {
            return entry.cpdoRegister && Array.isArray(entry.cpdoRegister.indexes)
                ? entry.cpdoRegister
                : { indexes: [] };
        }

        function getCpdoLinkedAips() {
            const linkedAips = new Map();
            const linkedIds = can("view.budget.objects")
                ? executiveBudgetEntries.map(budget => budget.aipEntryId).filter(Boolean)
                : cpdoLinkedAipIds;
            for (const aipEntryId of linkedIds) {
                if (linkedAips.has(aipEntryId)) continue;
                const aip = aipEntries.find(entry => entry.id === aipEntryId && entry.status === "POSTED");
                if (aip) linkedAips.set(aip.id, aip);
            }
            return [...linkedAips.values()].sort((left, right) =>
                compareAipEntriesByOffice(left, right));
        }

        const obrExpenseLines = [
            { code: "PS", label: "Personal Services", field: "psAmount" },
            { code: "MOOE", label: "Maintenance and Other Operating Expenses", field: "mooeAmount" },
            { code: "FE", label: "Financial Expenses", field: "feAmount" },
            { code: "CO", label: "Capital Outlay", field: "coAmount" }
        ];
        const aipCategoryObrAccountCode = "__AIP_CATEGORY__";
        const aipCategoryObrAccountExpense = "AIP Category";

        function obligationRequestsForIndex(officeCode, expenseLine, accountCode, accountExpense, aipEntryId = "") {
            return obligationRequests.filter(request =>
                String(request.officeCode || "") === String(officeCode || "")
                && String(request.expenseLine || "").toUpperCase() === String(expenseLine || "").toUpperCase()
                && String(request.accountCode || "") === String(accountCode || "")
                && String(request.accountExpense || "") === String(accountExpense || "")
                && (!aipEntryId || String(request.aipEntryId || "") === aipEntryId));
        }

        function renderObligationIndexHistory(requests, emptyMessage = "No ObR records are listed for this object of expenditure.") {
            if (!requests.length) {
                return `<tr><td colspan="4" class="p-3 text-center text-slate-500">${escapeHTML(emptyMessage)}</td></tr>`;
            }
            return requests.map(request => `<tr>
                <td class="p-2"><span class="font-mono font-semibold">${escapeHTML(request.obrNo || "")}</span><span class="mt-0.5 block text-slate-500">${escapeHTML(request.requestDate || "")}</span></td>
                <td class="p-2"><span class="font-semibold">${escapeHTML(request.payee || "")}</span><span class="mt-0.5 block text-slate-500">${escapeHTML(request.particulars || "")}</span></td>
                <td class="p-2 text-right font-mono">${formatCurrency(request.amount)}</td>
                <td class="p-2 font-semibold">${escapeHTML(request.status || "")}</td>
            </tr>`).join("");
        }

        function executiveBudgetIndexObligationRecords(requests, expenditureIndexes, budgetEntryId = "") {
            const records = [];
            for (const [indexPosition, index] of (expenditureIndexes || []).entries()) {
                for (const [transactionPosition, transaction] of (index.transactions || []).entries()) {
                    records.push({
                        sourceType: "index",
                        budgetEntryId,
                        indexSource: String(index.source || ""),
                        indexPosition,
                        transactionPosition,
                        date: transaction.date || "",
                        obreNumber: transaction.obreNumber || "",
                        description: transaction.description || "",
                        amount: Number(transaction.amount) || 0,
                        category: index.category
                    });
                }
            }
            for (const request of requests) {
                const category = budgetPlanCategories.find(item =>
                    item.key.replace("Amount", "").toUpperCase() === String(request.expenseLine || "").toUpperCase());
                records.push({
                    sourceType: "request",
                    requestId: String(request.id || ""),
                    date: request.requestDate || "",
                    obreNumber: request.obrNo || "",
                    description: request.particulars || request.payee || "",
                    amount: Number(request.amount) || 0,
                    category: category?.key || ""
                });
            }

            const seen = new Set();
            const uniqueRecords = records.filter(record => {
                const key = [
                    record.date,
                    record.obreNumber.trim().toLocaleLowerCase(),
                    record.amount.toFixed(2),
                    record.category,
                    record.obreNumber ? "" : record.description.trim().toLocaleLowerCase()
                ].join("|");
                if (seen.has(key)) return false;
                seen.add(key);
                return true;
            }).sort((left, right) =>
                left.date.localeCompare(right.date) || left.obreNumber.localeCompare(right.obreNumber));
            return uniqueRecords;
        }

        function isBudgetAugmentationCategory(category) {
            return ["mooeAmount", "feAmount", "coAmount"].includes(category);
        }

        function executiveBudgetAugmentationNet(entry, category) {
            if (!isBudgetAugmentationCategory(category)) return 0;
            return (entry.budgetAugmentations || []).reduce((net, augmentation) => {
                if (augmentation.status !== "APPROVED" || augmentation.category !== category) return net;
                const objectType = entry.objectType || "EXECUTIVE";
                if ((augmentation.borrowerType || "EXECUTIVE") === objectType
                    && String(augmentation.borrowerId) === String(entry.id)) return net + (Number(augmentation.amount) || 0);
                if ((augmentation.lenderType || "EXECUTIVE") === objectType
                    && String(augmentation.lenderId) === String(entry.id)) return net - (Number(augmentation.amount) || 0);
                return net;
            }, 0);
        }

        function executiveBudgetEntryBalance(entry, category, annualBudget = Number(entry?.[category]) || 0) {
            const line = category.replace("Amount", "").toUpperCase();
            const requests = obligationRequestsForIndex(
                entry.officeCode,
                line,
                entry.accountCode,
                entry.description,
                entry.aipEntryId || ""
            ).filter(request => ["PENDING", "APPROVED", "DISBURSED"].includes(String(request.status || "").toUpperCase()));
            const settledRequests = requests.filter(request =>
                ["APPROVED", "DISBURSED"].includes(String(request.status || "").toUpperCase()));
            const obligations = executiveBudgetIndexObligationRecords(
                settledRequests,
                entry.expenditureIndexes || []
            ).filter(record => record.category === category);
            const obligated = obligations.reduce((sum, record) => sum + record.amount, 0);
            const reserved = requests
                .filter(request => String(request.status || "").toUpperCase() === "PENDING")
                .reduce((sum, request) => sum + (Number(request.amount) || 0), 0);
            const augmentation = executiveBudgetAugmentationNet(entry, category);
            return {
                annualBudget,
                obligated,
                reserved,
                augmentation,
                available: Math.max(0, annualBudget + augmentation - obligated - reserved)
            };
        }

        function renderExecutiveBudgetIndexObrHistory(requests, expenditureIndexes, annualBudgets, entry, emptyMessage = "No ObR records are listed for this object of expenditure.", allowIndexEdits = true) {
            const uniqueRecords = executiveBudgetIndexObligationRecords(requests, expenditureIndexes, entry.id);
            if (!uniqueRecords.length) {
                return `<tr><td colspan="6" class="p-3 text-center text-slate-500">${escapeHTML(emptyMessage)}</td></tr>`;
            }
            const balances = { ...annualBudgets };
            return uniqueRecords.map(record => {
                const balance = Number(balances[record.category]) || 0;
                const remaining = balance - record.amount;
                if (record.category) balances[record.category] = remaining;
                const canEditRecord = entry.objectType === "OFFICE"
                    ? (entry.isAdopted ? can("budget.write") : can("obligation.request.create"))
                        && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear)
                    : canEditExecutiveBudgetIndexes(entry);
                const editButton = allowIndexEdits && record.sourceType === "index" && canEditRecord
                    ? `<button type="button" data-action="editExecutiveBudgetIndexObrRecord" data-record-date="${escapeHTML(record.date)}" data-record-obre="${escapeHTML(record.obreNumber)}" data-record-description="${escapeHTML(record.description)}" data-record-amount="${record.amount}" data-index-source="${escapeHTML(record.indexSource)}" data-index-position="${record.indexPosition}" data-transaction-position="${record.transactionPosition}" class="rounded border border-brand-200 px-2 py-1 text-[9px] font-semibold text-brand-700 hover:bg-brand-50">Edit</button>`
                    : record.sourceType === "request" ? '<span class="text-slate-400">ObR workflow</span>' : "—";
                return `<tr>
                    <td class="p-2">${escapeHTML(record.date)}</td>
                    <td class="p-2 font-mono font-semibold">${escapeHTML(record.obreNumber)}</td>
                    <td class="p-2">${escapeHTML(record.description)}</td>
                    <td class="p-2 text-right font-mono">${formatCurrency(record.amount)}</td>
                    <td class="p-2 text-right font-mono">${formatCurrency(remaining)}</td>
                    <td class="p-2 text-center">${editButton}</td>
                </tr>`;
            }).join("");
        }

        function scrollExecutiveBudgetIndexTo(targetId) {
            requestAnimationFrame(() => {
                const content = document.getElementById("executiveBudgetIndexModalContent");
                const target = document.getElementById(targetId);
                if (!content || !target) return;
                const top = content.scrollTop
                    + target.getBoundingClientRect().top
                    - content.getBoundingClientRect().top;
                content.scrollTo({ top, behavior: "smooth" });
            });
        }

        function editExecutiveBudgetIndexObrRecord(button) {
            const row = button.closest("tr");
            const officeObject = activeOfficeExpenditureObjectId
                ? officeExpenditureObjects.find(item => String(item.id) === activeOfficeExpenditureObjectId)
                : null;
            const entry = officeObject
                || executiveBudgetEntries.find(item => item.id === activeExecutiveBudgetIndexEntryId);
            const canEditRecord = officeObject
                ? (officeObject.isAdopted ? can("budget.write") : can("obligation.request.create"))
                    && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, officeObject.fiscalYear)
                : Boolean(entry && canEditExecutiveBudgetIndexes(entry));
            if (!row || !entry || !canEditRecord) return;
            const input = (type, value, label) => {
                const field = document.createElement("input");
                field.type = type;
                field.value = value;
                field.setAttribute("aria-label", label);
                field.className = "w-full min-w-24 rounded border border-slate-300 p-1.5 text-[10px]";
                if (type === "text") field.maxLength = label === "ObRe number" ? 80 : 1000;
                if (type === "number") {
                    field.min = "0.01";
                    field.step = "0.01";
                }
                field.required = true;
                return field;
            };
            const date = input("date", button.dataset.recordDate || "", "Obligation date");
            date.required = !officeObject;
            const obreNumber = input("text", button.dataset.recordObre || "", "ObRe number");
            obreNumber.required = Boolean(officeObject);
            const description = input("text", button.dataset.recordDescription || "", "Obligation description");
            const amount = input("number", button.dataset.recordAmount || "", "Obligation amount");
            const cells = [...row.cells];
            [date, obreNumber, description, amount].forEach((field, index) => {
                cells[index].textContent = "";
                cells[index].appendChild(field);
            });
            cells[5].textContent = "";
            const save = document.createElement("button");
            save.type = "button";
            save.textContent = "Save";
            save.className = "rounded bg-brand-700 px-2 py-1 text-[9px] font-semibold text-white hover:bg-brand-800";
            const cancel = document.createElement("button");
            cancel.type = "button";
            cancel.textContent = "Cancel";
            cancel.className = "ml-1 rounded border border-slate-300 px-2 py-1 text-[9px] font-semibold text-slate-700";
            const error = document.createElement("p");
            error.className = "mt-1 text-left text-[9px] text-rose-700";
            cells[5].append(save, cancel, error);
            cancel.addEventListener("click", () => officeObject
                ? viewOfficeExpenditureObjectIndex(officeObject.id)
                : viewExecutiveBudgetObjectIndex(entry.id));
            save.addEventListener("click", async () => {
                if (![date, obreNumber, description, amount].every(field => field.reportValidity())) return;
                const currentEntry = officeObject
                    ? officeExpenditureObjects.find(item => String(item.id) === String(officeObject.id))
                    : executiveBudgetEntries.find(item => item.id === entry.id);
                if (!currentEntry) {
                    error.textContent = "This Object of Expenditure is no longer available. Reload and try again.";
                    return;
                }
                save.disabled = true;
                error.textContent = "";
                try {
                    await apiRequest(officeObject
                        ? "office-expenditure-object-index-transaction-edit"
                        : "budget-index-transaction-edit", {
                        method: "POST",
                        body: JSON.stringify({
                            id: currentEntry.id,
                            indexSource: button.dataset.indexSource,
                            indexPosition: Number(button.dataset.indexPosition),
                            transactionPosition: Number(button.dataset.transactionPosition),
                            baseRevision: entryRevision(currentEntry),
                            transaction: {
                                date: date.value,
                                obreNumber: obreNumber.value.trim(),
                                description: description.value.trim(),
                                amount: Number(amount.value)
                            }
                        })
                    });
                    await reloadExecutiveBudgetEntries();
                    if (officeObject) {
                        viewOfficeExpenditureObjectIndex(currentEntry.id);
                    } else {
                        viewExecutiveBudgetObjectIndex(currentEntry.id);
                    }
                } catch (exception) {
                    error.textContent = exception.message;
                    save.disabled = false;
                }
            });
        }

        function populateObligationRequestOfficeSelect(selectedOfficeCode = "") {
            const officeSelect = document.getElementById("obrOfficeSelect");
            if (!officeSelect) return;
            const previousOffice = officeSelect.value || selectedOfficeCode;
            const assignedOfficeCode = String(currentUser?.officeCode || "");
            const availableOffices = offices.filter(office =>
                ["CPDC_ADMIN", "BUDGET_ADMIN", "IT_ADMIN"].includes(currentRole)
                || String(office.code || "") === assignedOfficeCode);
            officeSelect.replaceChildren(new Option(
                availableOffices.length
                    ? "Choose an office"
                    : "No offices available",
                ""
            ));
            for (const office of [...availableOffices].sort((left, right) => compareOfficeNames(left.name, right.name))) {
                officeSelect.add(new Option(office.name, office.code));
            }
            officeSelect.value = [...officeSelect.options].some(option => option.value === previousOffice)
                ? previousOffice
                : "";
            updateOfficeExpenditureObjectForm();
        }

        function openObligationRequestForm(officeCodeOrButton = "") {
            const officeCode = typeof officeCodeOrButton === "string" ? officeCodeOrButton : "";
            editingOfficeExpenditureObjectId = "";
            editingExecutiveBudgetEntryId = "";
            clearLegacyOfficeObjectCategoryOption();
            document.getElementById("obrObjectCategory").disabled = false;
            document.getElementById("obrObjectFundingSource").disabled = false;
            document.getElementById("obrObjectFundingSource").value = "General Fund";
            const officeSelect = document.getElementById("obrOfficeSelect");
            if (officeSelect) {
                officeSelect.value = "";
                officeSelect.disabled = false;
            }
            document.getElementById("obrObjectCategory").value = "";
            document.getElementById("obrObjectAccountCode").value = "";
            document.getElementById("obrObjectAipRefOffice").value = "";
            document.getElementById("obrObjectExpense").value = "";
            document.getElementById("obrObjectAnnualBudget").value = "";
            populateObligationRequestOfficeSelect(officeCode);
            updateOfficeExpenditureObjectForm();
            openModal("obrObjectPickerModal");
        }

        function editOfficeExpenditureObject(id) {
            if (!can("obligation.request.create") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const object = officeExpenditureObjects.find(item => String(item.id) === String(id));
            if (!object) {
                notify("That office Object of Expenditure is no longer available. Reload the page and try again.", "error");
                return;
            }
            editingOfficeExpenditureObjectId = String(object.id);
            editingExecutiveBudgetEntryId = "";
            clearLegacyOfficeObjectCategoryOption();
            populateObligationRequestOfficeSelect(object.officeCode);
            document.getElementById("obrOfficeSelect").value = object.officeCode;
            const normalizedCategory = String(object.category || "").toUpperCase();
            const resolvedSpaSource = object.spaSource
                || (spaFundingSources.has(String(object.fundingSource || "")) ? String(object.fundingSource) : "");
            const isSpaObject = Boolean(resolvedSpaSource) || Boolean(officeObjectTypeDetails[normalizedCategory]?.spaSource);
            document.getElementById("obrObjectCategory").value = isSpaObject
                ? "SPA"
                : officeObjectExpenditureCategories.has(normalizedCategory)
                    ? normalizedCategory
                    : "";
            document.getElementById("obrObjectCategory").disabled = false;
            document.getElementById("obrOfficeSelect").disabled = false;
            document.getElementById("obrObjectFundingSource").value = resolvedSpaSource || object.fundingSource || "General Fund";
            document.getElementById("obrObjectFundingSource").disabled = false;
            document.getElementById("obrObjectAccountCode").value = object.accountCode || "";
            document.getElementById("obrObjectAipRefOffice").value = object.aipRefOffice || "";
            document.getElementById("obrObjectExpense").value = object.accountExpense || "";
            document.getElementById("obrObjectAnnualBudget").value = Number(object.annualBudget) || "";
            updateOfficeExpenditureObjectForm();
            openModal("obrObjectPickerModal");
        }

        function editExecutiveBudgetEntryInObjectForm(id) {
            if (!can("budget.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const entry = executiveBudgetEntries.find(item => String(item.id) === String(id));
            if (!entry || entry.isAdopted) {
                notify("That Executive Budget entry is no longer available for editing.", "error");
                return;
            }
            const spaCategoryBySource = Object.fromEntries(
                Object.entries(officeObjectTypeDetails)
                    .filter(([, details]) => details.spaSource)
                    .map(([category, details]) => [details.spaSource, category])
            );
            const amountFieldByCategory = {
                PS: "psAmount",
                MOOE: "mooeAmount",
                FE: "feAmount",
                CO: "coAmount",
                DEVF: "specialPurposeAmount",
                LDRR: "specialPurposeAmount",
                GAD: "specialPurposeAmount",
                OTHR: "specialPurposeAmount"
            };
            const spaCategory = spaCategoryBySource[String(entry.fundingSource || "")];
            const category = spaCategory && Number(entry.specialPurposeAmount) > 0
                ? spaCategory
                : ["PS", "MOOE", "FE", "CO"].find(key => Number(entry[amountFieldByCategory[key]]) > 0)
                    || spaCategory;
            if (!category) {
                notify("This entry has no positive expenditure allocation to edit in the Object of Expenditure form.", "error");
                return;
            }
            const office = offices.find(item => String(item.code) === String(entry.officeCode || ""))
                || offices.find(item => String(item.name || "").trim().toLocaleLowerCase()
                    === String(entry.office || "").trim().toLocaleLowerCase());
            if (!office) {
                notify("This entry's office is not in the current office list, so it cannot be edited with the Object of Expenditure form.", "error");
                return;
            }
            editingOfficeExpenditureObjectId = "";
            editingExecutiveBudgetEntryId = String(entry.id);
            clearLegacyOfficeObjectCategoryOption();
            const categorySelect = document.getElementById("obrObjectCategory");
            if (category && ![...categorySelect.options].some(option => option.value === category)) {
                const legacyOption = new Option(`Existing SPA allocation (${entry.fundingSource})`, category);
                legacyOption.dataset.legacyCategory = "true";
                categorySelect.add(legacyOption);
            }
            const fundingSourceSelect = document.getElementById("obrObjectFundingSource");
            if (entry.fundingSource && ![...fundingSourceSelect.options].some(option => option.value === entry.fundingSource)) {
                const legacySourceOption = new Option(entry.fundingSource, entry.fundingSource);
                legacySourceOption.dataset.legacyFundingSource = "true";
                fundingSourceSelect.add(legacySourceOption);
            }
            document.getElementById("obrObjectCategory").disabled = true;
            populateObligationRequestOfficeSelect(office.code);
            document.getElementById("obrOfficeSelect").value = office.code;
            document.getElementById("obrOfficeSelect").disabled = Boolean(entry.aipEntryId);
            fundingSourceSelect.value = entry.fundingSource || "General Fund";
            fundingSourceSelect.disabled = Boolean(entry.aipEntryId) || Number(entry.specialPurposeAmount) > 0;
            document.getElementById("obrObjectCategory").value = category;
            document.getElementById("obrObjectAccountCode").value = entry.accountCode || "";
            document.getElementById("obrObjectAipRefOffice").value = entry.aipRefOffice || "";
            document.getElementById("obrObjectExpense").value = entry.description || "";
            document.getElementById("obrObjectAnnualBudget").value = Number(entry[amountFieldByCategory[category]]) || "";
            updateOfficeExpenditureObjectForm();
            openModal("obrObjectPickerModal");
        }

        function clearLegacyOfficeObjectCategoryOption() {
            const categorySelect = document.getElementById("obrObjectCategory");
            for (const option of [...categorySelect.options]) {
                if (option.dataset.legacyCategory === "true") option.remove();
            }
            const fundingSourceSelect = document.getElementById("obrObjectFundingSource");
            for (const option of [...fundingSourceSelect.options]) {
                if (option.dataset.legacyFundingSource === "true") option.remove();
            }
        }

        function updateOfficeExpenditureObjectForm() {
            const officeSelect = document.getElementById("obrOfficeSelect");
            const office = offices.find(item => item.code === officeSelect?.value);
            const detailsForm = document.getElementById("obrDetailsForm");
            const subtitle = document.getElementById("obrObjectPickerSubtitle");
            const title = document.getElementById("obrObjectPickerTitle");
            const submit = document.querySelector("#obrObjectPickerModal [data-action='createOfficeExpenditureObject']");
            const editing = Boolean(editingOfficeExpenditureObjectId);
            const editingExecutiveEntry = Boolean(editingExecutiveBudgetEntryId);
            const executiveEntry = editingExecutiveEntry
                ? executiveBudgetEntries.find(item => String(item.id) === editingExecutiveBudgetEntryId)
                : null;
            const categorySelect = document.getElementById("obrObjectCategory");
            const fundingSourceSelect = document.getElementById("obrObjectFundingSource");
            let category = String(categorySelect?.value || "");
            let fundingSource = String(fundingSourceSelect?.value || "");
            if (!editingExecutiveEntry && categorySelect && fundingSourceSelect) {
                if (!category && spaFundingSources.has(fundingSource)) {
                    categorySelect.value = "SPA";
                    category = "SPA";
                }
                if (category === "SPA") {
                    for (const option of [...fundingSourceSelect.options]) {
                        const allowed = option.value === "" || spaFundingSources.has(option.value);
                        option.hidden = !allowed;
                        option.disabled = !allowed;
                    }
                    if (!spaFundingSources.has(fundingSource)) {
                        fundingSourceSelect.value = "";
                        fundingSource = "";
                    }
                } else if (officeObjectExpenditureCategories.has(category)) {
                    for (const option of [...fundingSourceSelect.options]) {
                        const allowed = option.value === "" || !spaFundingSources.has(option.value);
                        option.hidden = !allowed;
                        option.disabled = !allowed;
                    }
                    if (!fundingSource || spaFundingSources.has(fundingSource)) {
                        fundingSourceSelect.value = "General Fund";
                        fundingSource = "General Fund";
                    }
                } else {
                    for (const option of [...fundingSourceSelect.options]) {
                        option.hidden = false;
                        option.disabled = false;
                    }
                }
            }
            const accountCode = String(document.getElementById("obrObjectAccountCode")?.value || "").trim();
            const expense = String(document.getElementById("obrObjectExpense")?.value || "").trim();
            const annualBudget = Number(document.getElementById("obrObjectAnnualBudget")?.value);
            const legacyExecutiveSpaCategory = editingExecutiveEntry
                && Object.prototype.hasOwnProperty.call(officeObjectTypeDetails, category)
                && !officeObjectExpenditureCategories.has(category);
            if (detailsForm) detailsForm.classList.toggle("hidden", !office);
            if (title) title.textContent = editing || editingExecutiveEntry ? "Edit Object of Expenditure" : "New Object of Expenditure";
            if (subtitle) subtitle.textContent = office
                ? editingExecutiveEntry
                    ? `Update ${executiveEntry?.fundingSource || "office-level"} expenditure details for ${office.name}. Other category allocations and saved indexes will be preserved.`
                    : category === "SPA"
                        ? `${editing ? "Update" : "Create"} a Special Purpose Appropriations object for ${office.name}. Select its SPA funding source (20% Development Fund, LDRRMF, GAD, or Other SPAs). No AIP is required.`
                        : `${editing ? "Update" : "Create"} an object of expenditure for ${office.name}. Choose PS/MOOE/FE/CO or Special Purpose Appropriations (connected to Funding Source). No AIP is required.`
                : "Choose an office and enter the object's details and annual budget.";
            if (submit) submit.textContent = editing || editingExecutiveEntry ? "Save Changes" : "Create Object";
            const accountCodeRequired = !editingExecutiveEntry || Boolean(executiveEntry?.accountCode);
            const isSpaCategory = category === "SPA";
            const categoryIsValid = officeObjectExpenditureCategories.has(category)
                || isSpaCategory
                || legacyExecutiveSpaCategory;
            const fundingSourceIsValid = Boolean(fundingSource) && (!isSpaCategory || spaFundingSources.has(fundingSource));
            if (submit) submit.disabled = !office || !categoryIsValid || !fundingSourceIsValid
                || (accountCodeRequired && !accountCode) || accountCode.length > 80 || !expense || expense.length > 240
                || !Number.isFinite(annualBudget) || annualBudget <= 0 || annualBudget > 9999999999999.99
                || Math.abs(annualBudget - Math.round(annualBudget * 100) / 100) > 0.000001;
        }

        function closeObligationObjectPicker() {
            editingOfficeExpenditureObjectId = "";
            editingExecutiveBudgetEntryId = "";
            clearLegacyOfficeObjectCategoryOption();
            document.getElementById("obrObjectCategory").disabled = false;
            document.getElementById("obrOfficeSelect").disabled = false;
            document.getElementById("obrObjectFundingSource").disabled = false;
            closeModal("obrObjectPickerModal");
            updateOfficeExpenditureObjectForm();
        }

        async function createOfficeExpenditureObject(button) {
            if (editingExecutiveBudgetEntryId) {
                await saveExecutiveBudgetEntryFromObjectForm(button);
                return;
            }
            if (!can("obligation.request.create") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const submit = button instanceof Element ? button : document.querySelector("#obrObjectPickerModal [data-action='createOfficeExpenditureObject']");
            if (submit) submit.disabled = true;
            try {
                const editingObject = editingOfficeExpenditureObjectId
                    ? officeExpenditureObjects.find(item => String(item.id) === editingOfficeExpenditureObjectId)
                    : null;
                if (editingOfficeExpenditureObjectId && !editingObject) {
                    throw new Error("That office Object of Expenditure is no longer available. Reload the page and try again.");
                }
                const officeCode = document.getElementById("obrOfficeSelect")?.value || "";
                const selectedCategory = document.getElementById("obrObjectCategory")?.value || "";
                const fundingSource = document.getElementById("obrObjectFundingSource")?.value || "";
                const expenseLine = selectedCategory === "SPA"
                    ? (spaExpenseLineByFundingSource[fundingSource] || "")
                    : selectedCategory;
                const accountCode = document.getElementById("obrObjectAccountCode")?.value.trim() || "";
                const aipRefOffice = document.getElementById("obrObjectAipRefOffice")?.value.trim() || "";
                const accountExpense = document.getElementById("obrObjectExpense")?.value.trim() || "";
                const annualBudget = Number(document.getElementById("obrObjectAnnualBudget")?.value);
                const validLine = selectedCategory === "SPA"
                    ? Boolean(expenseLine)
                    : officeObjectExpenditureCategories.has(expenseLine) && !spaFundingSources.has(fundingSource);
                if (!officeCode || !validLine || !fundingSource || !accountCode || !accountExpense
                    || !Number.isFinite(annualBudget) || annualBudget <= 0
                    || annualBudget > 9999999999999.99
                    || Math.abs(annualBudget - Math.round(annualBudget * 100) / 100) > 0.000001) {
                    throw new Error("Choose an office, complete the object details, and enter a valid positive annual budget.");
                }
                const action = editingObject ? "office-expenditure-object-update" : "office-expenditure-object";
                const payload = {
                    fiscalYear: selectedFiscalYear,
                    officeCode,
                    expenseLine,
                    fundingSource,
                    accountCode,
                    aipRefOffice,
                    accountExpense,
                    annualBudget
                };
                if (editingObject) {
                    payload.id = Number(editingObject.id);
                    payload.baseRevision = Number(editingObject.revision);
                }
                const result = await apiRequest(action, {
                    method: "POST",
                    body: JSON.stringify(payload)
                });
                document.getElementById("obrOfficeSelect").value = "";
                document.getElementById("obrObjectCategory").value = "";
                document.getElementById("obrObjectAccountCode").value = "";
                document.getElementById("obrObjectAipRefOffice").value = "";
                document.getElementById("obrObjectExpense").value = "";
                document.getElementById("obrObjectAnnualBudget").value = "";
                closeObligationObjectPicker();
                await refreshLedgerFromServer({ force: true });
                notify(editingObject
                    ? `${result.object.accountExpense} was updated.`
                    : `${result.object.accountExpense} was created for ${result.object.officeName}.`, "success");
            } catch (error) {
                if (error.status === 409) await refreshLedgerFromServer({ force: true }).catch(() => {});
                notify(error.message || "The object of expenditure could not be created.", "error");
            } finally {
                updateOfficeExpenditureObjectForm();
            }
        }

        async function saveExecutiveBudgetEntryFromObjectForm(button) {
            if (!can("budget.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear)) return;
            const entry = executiveBudgetEntries.find(item => String(item.id) === editingExecutiveBudgetEntryId);
            if (!entry || entry.isAdopted) {
                notify("That Executive Budget entry is no longer available for editing.", "error");
                return;
            }
            const submit = button instanceof Element ? button : document.querySelector("#obrObjectPickerModal [data-action='createOfficeExpenditureObject']");
            if (submit) submit.disabled = true;
            try {
                const office = offices.find(item => String(item.code) === String(document.getElementById("obrOfficeSelect")?.value || ""));
                const category = String(document.getElementById("obrObjectCategory")?.value || "");
                const fundingSource = String(document.getElementById("obrObjectFundingSource")?.value || "");
                const categoryField = {
                    PS: "psAmount",
                    MOOE: "mooeAmount",
                    FE: "feAmount",
                    CO: "coAmount",
                    DEVF: "specialPurposeAmount",
                    LDRR: "specialPurposeAmount",
                    GAD: "specialPurposeAmount",
                    OTHR: "specialPurposeAmount"
                }[category];
                const accountCode = document.getElementById("obrObjectAccountCode")?.value.trim() || "";
                const aipRefOffice = document.getElementById("obrObjectAipRefOffice")?.value.trim() || "";
                const description = document.getElementById("obrObjectExpense")?.value.trim() || "";
                const annualBudget = Number(document.getElementById("obrObjectAnnualBudget")?.value);
                if (!office || !categoryField || !fundingSource || accountCode.length > 80 || aipRefOffice.length > 160
                    || !description || description.length > 240 || !Number.isFinite(annualBudget)
                    || annualBudget <= 0 || annualBudget > 9999999999999.99
                    || Math.abs(annualBudget - Math.round(annualBudget * 100) / 100) > 0.000001) {
                    throw new Error("Complete the Object of Expenditure details and enter a valid positive annual budget.");
                }
                const amounts = {
                    psAmount: Number(entry.psAmount) || 0,
                    mooeAmount: Number(entry.mooeAmount) || 0,
                    feAmount: Number(entry.feAmount) || 0,
                    coAmount: Number(entry.coAmount) || 0,
                    specialPurposeAmount: Number(entry.specialPurposeAmount) || 0
                };
                amounts[categoryField] = annualBudget;
                await apiRequest("budget-save", {
                    method: "POST",
                    body: JSON.stringify({
                        entry: {
                            id: entry.id,
                            aipEntryId: entry.aipEntryId || "",
                            office: office.name,
                            fundingSource,
                            description,
                            accountCode,
                            aipRefOffice,
                            psAmount: amounts.psAmount,
                            mooeAmount: amounts.mooeAmount,
                            feAmount: amounts.feAmount,
                            coAmount: amounts.coAmount,
                            specialPurposeAmount: amounts.specialPurposeAmount,
                            remarks: entry.remarks || ""
                        },
                        baseRevision: entryRevision(entry)
                    })
                });
                document.getElementById("obrOfficeSelect").value = "";
                document.getElementById("obrObjectCategory").value = "";
                document.getElementById("obrObjectAccountCode").value = "";
                document.getElementById("obrObjectAipRefOffice").value = "";
                document.getElementById("obrObjectExpense").value = "";
                document.getElementById("obrObjectAnnualBudget").value = "";
                closeObligationObjectPicker();
                try {
                    await reloadExecutiveBudgetEntries();
                    await refreshLedgerFromServer();
                } catch (error) {
                    notify(`${description} was updated, but the budget view could not be refreshed: ${error.message}`, "error");
                    return;
                }
                notify(`${description} was updated.`, "success");
            } catch (error) {
                notify(error.message || "The Object of Expenditure could not be updated.", "error");
            } finally {
                if (submit) submit.disabled = false;
                updateOfficeExpenditureObjectForm();
            }
        }

        async function deleteOfficeExpenditureObject(id) {
            if (!can("obligation.request.create")) return;
            const object = officeExpenditureObjects.find(item => String(item.id) === String(id));
            if (!object) {
                notify("That office Object of Expenditure is no longer available. Reload the page and try again.", "error");
                return;
            }
            if (object.isAdopted && !can("budget.write")) return;
            if (fiscalYearLocked({ fiscalYears, activeFiscalYear }, object.fiscalYear)) return;
            const indexCount = (object.expenditureIndexes || []).length;
            const adoptedWarning = object.isAdopted ? " This object is approved and adopted." : "";
            if (!window.confirm(
                `Permanently delete "${object.accountExpense}" (${object.category}) for ${object.officeName}?${adoptedWarning} This also deletes its annual budget and ${indexCount} saved index record(s). This cannot be undone.`
            )) return;
            try {
                await apiRequest("office-expenditure-object-delete", {
                    method: "POST",
                    body: JSON.stringify({
                        id: Number(object.id),
                        baseRevision: Number(object.revision)
                    })
                });
                await refreshLedgerFromServer({ force: true });
                notify(`${object.accountExpense} was deleted.`, "success");
            } catch (error) {
                if (error.status === 409) await refreshLedgerFromServer({ force: true }).catch(() => {});
                notify(error.message || "The office Object of Expenditure could not be deleted.", "error");
            }
        }

        function renderObligationRequests() {
            const showObligationRequests = dashboardView === "obligation";
            const requestsPanel = document.getElementById("obrRequestsPanel");
            const canViewRequests = can("view.obligations");
            if (requestsPanel) requestsPanel.classList.toggle("hidden", !showObligationRequests || !canViewRequests);
            if (!showObligationRequests) return;
            document.getElementById("obrRequestsTitle").textContent = "List of Obligation Requests";
            document.getElementById("obrRequestsDescription").textContent = "View requests and their current status.";
            const body = document.getElementById("obrRequestsBody");
            if (!body) {
                return;
            }
            const search = String(document.getElementById("obrSearch")?.value || "").trim().toLocaleLowerCase();
            const statusSelect = document.getElementById("obrStatusFilter");
            if (statusSelect && !obligationRequestsFilterInitialized) {
                statusSelect.value = "ALL";
                obligationRequestsFilterInitialized = true;
            }
            const statusFilter = String(statusSelect?.value || "ALL");
            const visible = obligationRequests.filter(request => {
                const matchesStatus = statusFilter === "ALL" || request.status === statusFilter;
                const haystack = [request.obrNo, request.officeName, request.payee, request.particulars, request.budgetReference, request.aipRefCode, request.aipProject, request.accountCode, request.accountExpense]
                    .map(value => String(value || "").toLocaleLowerCase()).join(" ");
                return matchesStatus && haystack.includes(search);
            });
            const summaryBadge = document.getElementById("obrSummaryBadge");
            if (summaryBadge) {
                const total = visible.length;
                const pending = visible.filter(item => item.status === "PENDING").length;
                summaryBadge.textContent = `${total} total request${total === 1 ? "" : "s"}${pending ? ` · ${pending} pending` : ""}`;
            }
            body.innerHTML = visible.map(request => {
                const isAipCategoryRequest = request.accountCode === aipCategoryObrAccountCode
                    && request.accountExpense === aipCategoryObrAccountExpense;
                const statusTone = {
                    PENDING: "bg-amber-100 text-amber-800 border border-amber-200",
                    APPROVED: "bg-emerald-100 text-emerald-800 border border-emerald-200",
                    DISBURSED: "bg-blue-100 text-blue-800 border border-blue-200",
                    REJECTED: "bg-rose-100 text-rose-800 border border-rose-200"
                }[request.status] || "bg-slate-100 text-slate-700 border border-slate-200";
                return `<tr class="align-top hover:bg-slate-50">
                    <td class="border-b border-slate-100 p-3">
                        <div class="font-mono text-[11px] font-bold text-slate-800">${escapeHTML(request.obrNo)}</div>
                        <div class="mt-1 text-[10px] text-slate-500">${escapeHTML(request.requestDate)}</div>
                    </td>
                    <td class="border-b border-slate-100 p-3">
                        <div class="font-semibold text-slate-800">${escapeHTML(request.officeName || "")}</div>
                        <div class="mt-1 text-slate-600">${escapeHTML(request.payee)}</div>
                        <div class="mt-1 max-w-xs text-[10px] text-slate-500" title="${escapeHTML(request.particulars)}">${escapeHTML(request.particulars || "No particulars provided")}</div>
                    </td>
                    <td class="border-b border-slate-100 p-3">
                        <div class="font-mono text-[11px] font-semibold text-slate-800">${escapeHTML(request.budgetReference || (request.aipRefCode ? "AIP " + request.aipRefCode : "Office budget"))}</div>
                        <div class="mt-1 text-slate-600">${escapeHTML(request.aipProject || "")}</div>
                    </td>
                    <td class="border-b border-slate-100 p-3">
                        <div class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">${escapeHTML(obrExpenseLines.find(line => line.code === request.expenseLine)?.label || request.expenseLine || "")}</div>
                        <div class="mt-1 font-semibold text-slate-800">${isAipCategoryRequest ? "AIP expense category" : escapeHTML(request.accountExpense || "No object of expenditure specified")}</div>
                        ${request.accountCode && !isAipCategoryRequest ? `<div class="mt-1 font-mono text-[10px] text-slate-500">${escapeHTML(request.accountCode)}</div>` : ""}
                    </td>
                    <td class="border-b border-slate-100 p-3 text-right font-mono text-[11px] text-slate-700">${formatCurrency(request.annualBudget)}</td>
                    <td class="border-b border-slate-100 p-3 text-right font-mono text-[11px] font-bold text-slate-800">${formatCurrency(request.amount)}</td>
                    <td class="border-b border-slate-100 p-3">
                        <span class="inline-flex rounded-full px-2.5 py-1 text-[10px] font-bold ${statusTone}">${escapeHTML(request.status)}</span>
                        ${request.reviewRemarks ? `<div class="mt-2 max-w-[12rem] text-[10px] text-slate-500" title="${escapeHTML(request.reviewRemarks)}">${escapeHTML(request.reviewRemarks)}</div>` : ""}
                    </td>
                </tr>`;
            }).join("");
            document.getElementById("obrRequestsEmpty")?.classList.toggle("hidden", visible.length > 0);
        }

        function renderCpdoDashboard() {
            const isObjectExpenditureView = dashboardView === "objectExpenditure";
            if (isObjectExpenditureView) {
                document.getElementById("cpdoRegisterEditor").classList.add("hidden");
                document.getElementById("cpdoRegisterOverview").classList.remove("hidden");
            }
            renderObligationRequests();
            renderBudgetAdminInbox();
            renderExecutiveBudgetManagerEntries();
        }

        function canEditExecutiveBudgetIndexes(entry) {
            return can("budget.write")
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
        }

        function updateExecutiveBudgetIndexCard(card) {
            const container = card.closest("#executiveBudgetExpenditureIndexes");
            const cards = [...(container?.querySelectorAll("[data-expenditure-index-card]") || [])]
                .filter(candidate => candidate.dataset.indexSource === card.dataset.indexSource);
            let balance = (Number(card.dataset.appropriation) || 0) - (Number(card.dataset.baseObligated) || 0);
            for (const indexCard of cards) {
                for (const row of indexCard.querySelectorAll("[data-index-transaction-row]")) {
                    const amountInput = row.querySelector('[data-index-transaction-field="amount"]');
                    balance -= amountInput
                        ? Number(amountInput.value) || 0
                        : Number(row.dataset.transactionAmount) || 0;
                    const balanceNode = row.querySelector("[data-index-transaction-balance]");
                    balanceNode.textContent = formatCurrency(balance);
                    balanceNode.classList.toggle("text-red-700", balance < -0.005);
                }
            }
        }

        function appendExecutiveBudgetIndexTransaction(body, transaction = {}, editable = true, isNew = false, editing = false) {
            const row = document.createElement("tr");
            row.dataset.indexTransactionRow = "true";
            row.dataset.newIndexTransaction = isNew ? "true" : "false";
            row.className = "border-t border-slate-200";
            row.dataset.transactionDate = String(transaction.date || "");
            row.dataset.transactionObreNumber = String(transaction.obreNumber || "");
            row.dataset.transactionDescription = String(transaction.description || "");
            row.dataset.transactionAmount = String(Number(transaction.amount) || 0);
            const card = body.closest("[data-expenditure-index-card]");
            const displayOnly = !isNew && !editing;
            const required = isNew || editing ? "required" : "";
            const dateRequired = required && card?.dataset.standaloneObject !== "true";
            const disabled = editable ? "" : "disabled";
            const common = `class="w-full min-w-24 rounded border border-slate-300 p-1.5 text-[10px] disabled:bg-slate-100 disabled:text-slate-500" ${disabled}`;
            const editButton = editable && displayOnly
                ? '<button type="button" data-edit-index-transaction class="rounded border border-brand-200 px-2 py-1 text-[9px] font-semibold text-brand-700 hover:bg-brand-50">Edit</button>'
                : "";
            const removeButton = editable
                ? '<button type="button" data-remove-index-transaction aria-label="Remove this obligation" class="rounded border border-red-200 px-2 py-1 text-[9px] font-semibold text-red-700 hover:bg-red-50">Remove</button>'
                : "—";
            if (displayOnly) {
                row.innerHTML = `
                    <td class="p-2">${escapeHTML(transaction.date || "—")}</td>
                    <td class="p-2 font-mono">${escapeHTML(transaction.obreNumber || "—")}</td>
                    <td class="p-2">${escapeHTML(transaction.description || "—")}</td>
                    <td class="p-2 text-right font-mono">${formatCurrency(Number(transaction.amount) || 0)}</td>
                    <td class="p-2 text-right font-mono" data-index-transaction-balance></td>
                    <td class="p-1 text-center"><div class="flex justify-center gap-1">${editButton}${removeButton}</div></td>`;
            } else {
                row.innerHTML = `
                    <td class="p-1"><input type="date" aria-label="Obligation date" data-index-transaction-field="date" value="${escapeHTML(transaction.date || "")}" ${dateRequired ? "required" : ""} ${common}></td>
                    <td class="p-1"><input type="text" maxlength="80" aria-label="ObRe number" data-index-transaction-field="obreNumber" value="${escapeHTML(transaction.obreNumber || "")}" ${required} ${common}></td>
                    <td class="p-1"><input type="text" maxlength="1000" aria-label="Obligation description" data-index-transaction-field="description" value="${escapeHTML(transaction.description || "")}" ${required} ${common}></td>
                    <td class="p-1"><input type="number" min="0.01" step="0.01" aria-label="Obligation amount" data-index-transaction-field="amount" value="${escapeHTML(transaction.amount ?? "")}" ${required} ${common}></td>
                    <td class="p-2 text-right font-mono" data-index-transaction-balance></td>
                    <td class="p-1 text-center">${removeButton}</td>`;
            }
            row.addEventListener("input", () => updateExecutiveBudgetIndexCard(card));
            row.querySelector("[data-edit-index-transaction]")?.addEventListener("click", () => {
                const transactionData = {
                    date: row.dataset.transactionDate,
                    obreNumber: row.dataset.transactionObreNumber,
                    description: row.dataset.transactionDescription,
                    amount: Number(row.dataset.transactionAmount) || 0
                };
                const nextRow = row.nextSibling;
                row.remove();
                const editingRow = appendExecutiveBudgetIndexTransaction(body, transactionData, editable, false, true);
                if (nextRow && nextRow.parentNode === body) body.insertBefore(editingRow, nextRow);
                updateExecutiveBudgetIndexCard(card);
            });
            row.querySelector("[data-remove-index-transaction]")?.addEventListener("click", () => {
                row.remove();
                if (!body.querySelector("[data-index-transaction-row]")) {
                    const empty = document.createElement("tr");
                    empty.innerHTML = '<td colspan="6" class="p-3 text-center text-slate-500">No indexed obligations are recorded for this allocation.</td>';
                    body.appendChild(empty);
                }
                card?.dispatchEvent(new Event("input"));
            });
            body.appendChild(row);
            return row;
        }

        function createExecutiveBudgetExpenditureIndexCard(container, index = {}, editable = true, adopted = false, isNew = false, standaloneObject = false) {
            const card = document.createElement("article");
            card.dataset.expenditureIndexCard = "true";
            card.dataset.indexSource = String(index.source || `manual:${Date.now()}:${Math.random().toString(36).slice(2, 10)}`);
            card.dataset.accountCode = String(index.accountCode || "");
            card.dataset.expense = String(index.expense || "");
            card.dataset.category = String(index.category || "");
            card.dataset.appropriation = String(Number(index.appropriation) || 0);
            card.dataset.baseObligated = String(Number(index.baseObligated) || 0);
            card.dataset.cpdoExcelReference = String(index.cpdoExcelReference || "");
            card.dataset.newIndex = isNew ? "true" : "false";
            card.dataset.standaloneObject = standaloneObject ? "true" : "false";
            card.className = "overflow-hidden rounded-lg border border-slate-200 bg-white";
            const transactionEditable = editable && (!adopted || isNew);
            const indexCardHeader = '<div class="border-b border-slate-200 bg-slate-50 px-3 py-2"><h5 class="text-[11px] font-bold text-slate-800">Index of Expenditure</h5></div>';
            card.innerHTML = `
                ${indexCardHeader}
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[720px] text-left text-[10px]">
                        <thead class="bg-slate-100 text-slate-600"><tr><th class="p-2">Date</th><th class="p-2">ObRe No.</th><th class="p-2">Description</th><th class="p-2 text-right">Obligation</th><th class="p-2 text-right">Balance</th><th class="p-2 text-center">Action</th></tr></thead>
                        <tbody data-index-transactions></tbody>
                    </table>
                </div>`;
            const body = card.querySelector("[data-index-transactions]");
            for (const transaction of index.transactions || []) {
                appendExecutiveBudgetIndexTransaction(body, transaction, transactionEditable);
            }
            if (isNew && !(index.transactions || []).length) {
                appendExecutiveBudgetIndexTransaction(body, {}, true, true);
            }
            if (!body.children.length) {
                const empty = document.createElement("tr");
                empty.innerHTML = '<td colspan="6" class="p-3 text-center text-slate-500">No indexed obligations are recorded for this allocation.</td>';
                body.appendChild(empty);
            }
            const syncStandaloneAnnualBudget = () => {
                if (!standaloneObject) return;
                const cards = [...container.querySelectorAll("[data-expenditure-index-card]")];
                const annualBudgetInput = document.getElementById("officeObjectIndexAnnualBudget");
                if (!annualBudgetInput) return;
                const annualBudget = Number(container.dataset.officeObjectAnnualBudget) || 0;
                const obligated = cards.reduce((sum, item) => sum + (Number(item.dataset.baseObligated) || 0)
                    + [...item.querySelectorAll("[data-index-transaction-row]")]
                        .reduce((indexTotal, row) => {
                            const amountInput = row.querySelector('[data-index-transaction-field="amount"]');
                            return indexTotal + (amountInput
                                ? Number(amountInput.value) || 0
                                : Number(row.dataset.transactionAmount) || 0);
                        }, 0), 0);
                annualBudgetInput.value = annualBudget.toFixed(2);
                const available = document.getElementById("officeObjectIndexAvailable");
                const currentObject = officeExpenditureObjects.find(item =>
                    String(item.id) === String(activeOfficeExpenditureObjectId));
                const category = officeObjectTypeDetails[String(currentObject?.category || "").toUpperCase()]?.indexCategory || "";
                const budgetObject = currentObject ? normalizeBudgetAugmentationObject(currentObject, "OFFICE") : null;
                const balance = budgetObject && category
                    ? budgetAugmentationObjectBalance(budgetObject, category)
                    : { augmentation: 0, reserved: 0 };
                if (available) {
                    available.textContent = formatCurrency(Math.max(
                        0,
                        annualBudget + balance.augmentation - obligated - balance.reserved
                    ));
                }
            };
            const updateCard = () => {
                const appropriation = card.querySelector("[data-index-appropriation]");
                if (appropriation) card.dataset.appropriation = String(Number(appropriation.value) || 0);
                updateExecutiveBudgetIndexCard(card);
                syncStandaloneAnnualBudget();
                updateAddIndexButton();
            };
            card.addEventListener("input", updateCard);
            card.addEventListener("change", updateCard);
            container.appendChild(card);
            updateExecutiveBudgetIndexCard(card);
            syncStandaloneAnnualBudget();
            return card;
        }

        function readExecutiveBudgetIndexCard(card, index) {
            const transactions = [...card.querySelectorAll("[data-index-transaction-row]")].map(row => {
                const value = name => {
                    const input = row.querySelector(`[data-index-transaction-field="${name}"]`);
                    if (input) return input.value.trim();
                    const savedValue = row.dataset[`transaction${name.charAt(0).toUpperCase()}${name.slice(1)}`] || "";
                    return savedValue.trim();
                };
                return {
                    date: value("date"),
                    obreNumber: value("obreNumber"),
                    description: value("description"),
                    amount: Number(value("amount"))
                };
            });
            return {
                source: card.dataset.indexSource || `manual:${Date.now()}:${index}:${Math.random().toString(36).slice(2, 10)}`,
                accountCode: card.dataset.accountCode || "",
                expense: card.dataset.expense || "",
                category: card.dataset.category || "",
                appropriation: Number(card.querySelector("[data-index-appropriation]")?.value || card.dataset.appropriation) || 0,
                cpdoExcelReference: card.dataset.cpdoExcelReference || "",
                transactions
            };
        }

        function readNewExecutiveBudgetExpenditureIndexes() {
            return [...document.querySelectorAll("#executiveBudgetExpenditureIndexes [data-expenditure-index-card][data-new-index='true']")]
                .map((card, index) => readExecutiveBudgetIndexCard(card, index));
        }

        function mergeExecutiveBudgetExpenditureIndexes(savedIndexes, addedIndexes) {
            const indexes = new Map((savedIndexes || []).map(index => [
                index.source,
                { ...index, transactions: [...(index.transactions || [])] }
            ]));
            for (const added of addedIndexes || []) {
                const saved = indexes.get(added.source);
                if (saved) {
                    saved.transactions.push(...added.transactions);
                } else {
                    indexes.set(added.source, { ...added, transactions: [...(added.transactions || [])] });
                }
            }
            return [...indexes.values()];
        }

        function renderExecutiveBudgetExpenditureIndexes(entry) {
            const container = document.getElementById("executiveBudgetExpenditureIndexes");
            const addButton = document.getElementById("addExecutiveBudgetExpenditureIndex");
            const saveButton = document.getElementById("saveExecutiveBudgetExpenditureIndexes");
            const importButton = document.getElementById("importExecutiveBudgetCpdoIndexes");
            const error = document.getElementById("executiveBudgetExpenditureIndexesError");
            const editable = canEditExecutiveBudgetIndexes(entry);
            container.textContent = "";
            error.textContent = "";
            error.classList.add("hidden");
            document.getElementById("executiveBudgetExpenditureIndexesLockNote").classList.toggle("hidden", !entry.isAdopted);
            addButton.classList.toggle("hidden", !editable);
            saveButton.classList.toggle("hidden", !editable);
            importButton.classList.toggle("hidden", !editable || !can("import.budget"));
            const existingIndexes = mergeExecutiveBudgetExpenditureIndexes(
                entry.expenditureIndexes || [],
                readNewExecutiveBudgetExpenditureIndexes()
            );
            const hasExistingBalance = existingIndexes.some(index =>
                (Number(index.appropriation) || 0)
                - (index.transactions || []).reduce((sum, transaction) => sum + (Number(transaction.amount) || 0), 0) > 0.005);
            const hasUnallocatedBudget = budgetPlanCategories.some(category => {
                const allocated = existingIndexes
                    .filter(index => index.category === category.key)
                    .reduce((sum, index) => sum + (Number(index.appropriation) || 0), 0);
                return (Number(entry[category.key]) || 0)
                    + executiveBudgetAugmentationNet(entry, category.key)
                    - allocated > 0.005;
            });
            addButton.disabled = editable
                && !hasExistingBalance
                && (!hasUnallocatedBudget || existingIndexes.length >= 100);
            addButton.title = addButton.disabled ? "This object has no remaining indexed allocation." : "";
            if (!container.querySelector("[data-expenditure-index-card]")) {
                const empty = document.createElement("p");
                empty.dataset.emptyIndex = "true";
                empty.className = "rounded border border-dashed border-slate-300 p-4 text-center text-[10px] text-slate-500";
                empty.textContent = editable
                    ? entry.isAdopted
                        ? "Saved obligations are listed below. Add a new record without changing adopted budget details."
                        : "Saved obligations are listed below. Add a dated record here when needed."
                    : entry.isAdopted
                        ? "Saved obligations are listed below. This approved and adopted object is view-only for your role."
                        : "Saved obligations are listed below.";
                container.appendChild(empty);
            }
            addButton.onclick = () => {
                if (!editable) return;
                const indexes = mergeExecutiveBudgetExpenditureIndexes(
                    entry.expenditureIndexes || [],
                    readNewExecutiveBudgetExpenditureIndexes()
                );
                let targetIndex = null;
                for (const index of indexes) {
                    const used = index.transactions.reduce((sum, transaction) => sum + (Number(transaction.amount) || 0), 0);
                    if (index.appropriation - used > 0.005) {
                        const savedIndex = (entry.expenditureIndexes || []).find(saved => saved.source === index.source);
                        const baseObligated = (savedIndex?.transactions || [])
                            .reduce((sum, transaction) => sum + (Number(transaction.amount) || 0), 0);
                        targetIndex = { ...index, baseObligated, transactions: [] };
                        break;
                    }
                }
                if (!targetIndex) {
                    const category = budgetPlanCategories.find(item => {
                        const allocated = indexes
                            .filter(index => index.category === item.key)
                            .reduce((sum, index) => sum + (Number(index.appropriation) || 0), 0);
                        return (Number(entry[item.key]) || 0)
                            + executiveBudgetAugmentationNet(entry, item.key)
                            - allocated > 0.005;
                    });
                    if (!category || indexes.length >= 100) {
                        error.textContent = "There is no remaining budget allocation for another index record.";
                        error.classList.remove("hidden");
                        return;
                    }
                    const allocated = indexes
                        .filter(index => index.category === category.key)
                        .reduce((sum, index) => sum + (Number(index.appropriation) || 0), 0);
                    targetIndex = {
                        source: `manual:${Date.now()}:${Math.random().toString(36).slice(2, 10)}`,
                        accountCode: entry.accountCode || "",
                        expense: entry.description || "",
                        category: category.key,
                        appropriation: Math.max(
                            0,
                            (Number(entry[category.key]) || 0)
                                + executiveBudgetAugmentationNet(entry, category.key)
                                - allocated
                        ),
                        cpdoExcelReference: "",
                        transactions: []
                    };
                }
                const card = createExecutiveBudgetExpenditureIndexCard(container, targetIndex, true, Boolean(entry.isAdopted), true);
                container.querySelector("[data-empty-index]")?.remove();
                const totalTransactions = [...container.querySelectorAll("[data-index-transaction-row]")].length;
                addButton.disabled = totalTransactions >= 2000
                    || (indexes.length >= 100 && !indexes.some(index =>
                        index.appropriation - index.transactions.reduce((sum, transaction) => sum + (Number(transaction.amount) || 0), 0) > 0.005));
                card.scrollIntoView({ block: "center", behavior: "smooth" });
            };
            saveButton.onclick = async () => {
                if (!editable || executiveBudgetIndexSaving) return;
                const newIndexes = readNewExecutiveBudgetExpenditureIndexes();
                const indexes = mergeExecutiveBudgetExpenditureIndexes(entry.expenditureIndexes || [], newIndexes);
                if (entry.isAdopted && newIndexes.length === 0) {
                    error.textContent = "Add at least one new record. Existing adopted index records cannot be changed.";
                    error.classList.remove("hidden");
                    return;
                }
                const categories = Object.fromEntries(budgetPlanCategories.map(category => [category.key, 0]));
                let invalid = indexes.length > 100
                    || indexes.reduce((sum, index) => sum + index.transactions.length, 0) > 2000;
                for (const index of indexes) {
                    const category = budgetPlanCategories.find(item => item.key === index.category);
                    if (!index.source || index.source.length > 160 || index.accountCode.length > 80
                        || !index.expense || index.expense.length > 240 || !category
                        || !Number.isFinite(index.appropriation) || index.appropriation < 0
                        || index.cpdoExcelReference.length > 160
                        || index.transactions.length > 2000
                        || index.transactions.some(transaction => !transaction.date || !transaction.description
                            || transaction.description.length > 1000 || transaction.obreNumber.length > 80
                            || !Number.isFinite(transaction.amount) || transaction.amount <= 0)) {
                        invalid = true;
                        break;
                    }
                    categories[index.category] += index.appropriation;
                    const obligated = index.transactions.reduce((sum, transaction) => sum + transaction.amount, 0);
                    if (obligated > index.appropriation + 0.005) {
                        invalid = true;
                        break;
                    }
                }
                if (!invalid && budgetPlanCategories.some(category =>
                    categories[category.key] > (Number(entry[category.key]) || 0)
                        + executiveBudgetAugmentationNet(entry, category.key) + 0.005)) {
                    invalid = true;
                }
                if (!invalid && newIndexes.some(index =>
                    index.transactions.length !== 1
                    || index.transactions.some(transaction => !transaction.date || !transaction.obreNumber
                        || !transaction.description || !Number.isFinite(transaction.amount) || transaction.amount <= 0))) {
                    invalid = true;
                }
                if (invalid) {
                    error.textContent = "Complete each new record and keep its obligations within the Object of Expenditure budget.";
                    error.classList.remove("hidden");
                    return;
                }
                executiveBudgetIndexSaving = true;
                saveButton.disabled = true;
                try {
                    const payload = entry.isAdopted
                        ? { id: entry.id, indexes: newIndexes, baseRevision: entryRevision(entry) }
                        : {
                            entry: {
                                id: entry.id,
                                aipEntryId: entry.aipEntryId || "",
                                office: entry.office || "",
                                fundingSource: entry.fundingSource || "",
                                description: entry.description || "",
                                accountCode: entry.accountCode || "",
                                psAmount: Number(entry.psAmount) || 0,
                                mooeAmount: Number(entry.mooeAmount) || 0,
                                feAmount: Number(entry.feAmount) || 0,
                                coAmount: Number(entry.coAmount) || 0,
                                remarks: entry.remarks || "",
                                expenditureIndexes: indexes
                            },
                            baseRevision: entryRevision(entry)
                        };
                    const result = await apiRequest(entry.isAdopted ? "budget-index-append" : "budget-save", {
                        method: "POST",
                        body: JSON.stringify(payload)
                    });
                    await reloadExecutiveBudgetEntries();
                    viewExecutiveBudgetObjectIndex(entry.id);
                    scrollExecutiveBudgetIndexTo("executiveBudgetIndexObrHistoryTable");
                } catch (exception) {
                    error.textContent = exception.message;
                    error.classList.remove("hidden");
                } finally {
                    executiveBudgetIndexSaving = false;
                    saveButton.disabled = false;
                }
            };
        }

        function normalizeBudgetAugmentationObject(object, type) {
            if (type === "EXECUTIVE") {
                return { ...object, id: String(object.id), objectType: type };
            }
            const typeDetails = officeObjectTypeDetails[String(object.category || "").toUpperCase()];
            const amountField = typeDetails?.indexCategory || "";
            return {
                ...object,
                id: String(object.id),
                objectType: type,
                office: object.officeName || "",
                description: object.accountExpense || "",
                annualBudget: Number(object.annualBudget) || 0,
                ...(amountField ? { [amountField]: Number(object.annualBudget) || 0 } : {})
            };
        }

        function activeBudgetAugmentationObject() {
            const executiveEntry = executiveBudgetEntries.find(item =>
                String(item.id) === String(activeExecutiveBudgetIndexEntryId));
            if (executiveEntry) return normalizeBudgetAugmentationObject(executiveEntry, "EXECUTIVE");
            const officeObject = officeExpenditureObjects.find(item =>
                String(item.id) === String(activeOfficeExpenditureObjectId));
            return officeObject ? normalizeBudgetAugmentationObject(officeObject, "OFFICE") : null;
        }

        function allBudgetAugmentationObjects() {
            return [
                ...executiveBudgetEntries.map(item => normalizeBudgetAugmentationObject(item, "EXECUTIVE")),
                ...officeExpenditureObjects.map(item => normalizeBudgetAugmentationObject(item, "OFFICE"))
            ];
        }

        function budgetAugmentationObjectKey(object) {
            return `${object.objectType}:${object.id}`;
        }

        function findBudgetAugmentationObject(type, id) {
            return allBudgetAugmentationObjects().find(object =>
                object.objectType === type && String(object.id) === String(id));
        }

        function reopenBudgetAugmentationObject(object) {
            if (!object) return;
            if (object.objectType === "OFFICE") {
                viewOfficeExpenditureObjectIndex(object.id);
            } else {
                viewExecutiveBudgetObjectIndex(object.id);
            }
        }

        function budgetAugmentationObjectBalance(object, category) {
            if (object.objectType === "EXECUTIVE") {
                return executiveBudgetEntryBalance(object, category);
            }
            const line = category.replace("Amount", "").toUpperCase();
            const requests = obligationRequestsForIndex(
                object.officeCode,
                line,
                object.accountCode,
                object.description
            ).filter(request => ["PENDING", "APPROVED", "DISBURSED"].includes(String(request.status || "").toUpperCase()));
            const settledRequests = requests.filter(request =>
                ["APPROVED", "DISBURSED"].includes(String(request.status || "").toUpperCase()));
            const obligations = executiveBudgetIndexObligationRecords(
                settledRequests,
                object.expenditureIndexes || [],
                object.id
            ).filter(record => record.category === category);
            const obligated = obligations.reduce((sum, record) => sum + record.amount, 0);
            const reserved = requests
                .filter(request => String(request.status || "").toUpperCase() === "PENDING")
                .reduce((sum, request) => sum + (Number(request.amount) || 0), 0);
            const augmentation = executiveBudgetAugmentationNet(object, category);
            const annualBudget = Number(object[category]) || 0;
            return {
                annualBudget,
                obligated,
                reserved,
                augmentation,
                available: Math.max(0, annualBudget + augmentation - obligated - reserved)
            };
        }

        function updateBudgetAugmentationForm() {
            const panel = document.getElementById("executiveBudgetAugmentationPanel");
            const categoryInput = document.getElementById("executiveBudgetAugmentationCategory");
            const donorInput = document.getElementById("executiveBudgetAugmentationSearch");
            const donorIdInput = document.getElementById("executiveBudgetAugmentationDonor");
            const donorOptions = document.getElementById("executiveBudgetAugmentationDonorOptions");
            const saveButton = document.getElementById("saveExecutiveBudgetAugmentation");
            const object = activeBudgetAugmentationObject();
            if (!panel || !categoryInput || !donorInput || !donorIdInput || !donorOptions || !saveButton) return;

            const categories = budgetPlanCategories.filter(category =>
                isBudgetAugmentationCategory(category.key)
                && (Number(object?.[category.key]) || 0) > 0);
            const editable = Boolean(object?.isAdopted)
                && can("budget.write")
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, object.fiscalYear)
                && String(object.officeCode || "") !== ""
                && categories.length > 0;
            panel.classList.toggle("hidden", !editable);
            if (!editable) return;

            const selectedDonorKey = donorIdInput.value;
            const selectedCategory = categoryInput.value;
            const search = selectedDonorKey ? "" : donorInput.value.trim().toLocaleLowerCase();
            const searchTerms = search.split(/\s+/).filter(Boolean);
            const donors = allBudgetAugmentationObjects()
                .filter(candidate => budgetAugmentationObjectKey(candidate) !== budgetAugmentationObjectKey(object)
                    && candidate.isAdopted
                    && Number(candidate.fiscalYear) === Number(object.fiscalYear)
                    && String(candidate.officeCode || "") === String(object.officeCode || "")
                    && displayFundingSource(candidate.fundingSource) === displayFundingSource(object.fundingSource))
                .flatMap(candidate => categories
                    .filter(category => (Number(candidate[category.key]) || 0) > 0)
                    .map(category => ({
                        object: candidate,
                        category: category.key,
                        categoryLabel: category.label,
                        balance: budgetAugmentationObjectBalance(candidate, category.key),
                        label: `${candidate.description || ""} (${candidate.accountCode || "No account code"})`,
                        searchText: `${candidate.description || ""} ${candidate.accountCode || ""} ${category.label}`.toLocaleLowerCase()
                    })))
                .filter(candidate => candidate.balance.available > 0.005)
                .map(candidate => {
                    const score = !search ? 0
                        : candidate.searchText === search ? 1000
                            : candidate.searchText.startsWith(search) ? 800
                                : searchTerms.every(term => candidate.searchText.includes(term))
                                    ? searchTerms.reduce((total, term) => total + (
                                        candidate.searchText.split(/\s+/).some(word => word.startsWith(term)) ? 100 : 10
                                    ), 0)
                                    : -1;
                    return { ...candidate, score };
                })
                .filter(candidate => candidate.score >= 0)
                .sort((left, right) => right.score - left.score
                    || String(left.object.description || "").localeCompare(String(right.object.description || "")));

            donorOptions.textContent = "";
            if (donors.length === 0) {
                const empty = document.createElement("p");
                empty.className = "px-3 py-2 text-xs text-slate-500";
                empty.textContent = categories.length
                    ? "No matching object has available balance."
                    : "This object has no expenditure category to augment.";
                donorOptions.appendChild(empty);
            } else {
                donors.forEach((donor, index) => {
                    const option = document.createElement("button");
                    option.type = "button";
                    option.dataset.action = "selectBudgetAugmentationDonor";
                    option.dataset.donorId = donor.object.id;
                    option.dataset.donorType = donor.object.objectType;
                    option.dataset.category = donor.category;
                    option.dataset.activeOption = String(index);
                    option.id = `executiveBudgetAugmentationDonorOption${index}`;
                    option.setAttribute("role", "option");
                    option.setAttribute("aria-selected",
                        budgetAugmentationObjectKey(donor.object) === selectedDonorKey
                            && donor.category === selectedCategory ? "true" : "false");
                    option.className = "budget-augmentation-donor-option flex w-full items-center justify-between gap-3 rounded px-3 py-2 text-left text-xs";
                    const name = document.createElement("span");
                    name.className = "min-w-0 truncate font-medium";
                    name.textContent = donor.label;
                    const balance = document.createElement("span");
                    balance.className = "shrink-0 font-mono text-[10px] text-slate-500";
                    balance.textContent = `${donor.categoryLabel} · Available ${formatCurrency(donor.balance.available)}`;
                    option.append(name, balance);
                    donorOptions.appendChild(option);
                });
            }
            if (selectedDonorKey) {
                const selected = donors.find(donor =>
                    budgetAugmentationObjectKey(donor.object) === selectedDonorKey
                    && donor.category === selectedCategory);
                if (selected) {
                    donorInput.value = selected.label;
                } else {
                    donorIdInput.value = "";
                    categoryInput.value = "";
                    donorInput.value = "";
                }
            }
            donorInput.setAttribute("aria-expanded", String(!donorOptions.classList.contains("hidden")));
            donorInput.removeAttribute("aria-activedescendant");
            saveButton.disabled = donors.length === 0 || !donorIdInput.value;
        }

        function filterBudgetAugmentationDonors() {
            document.getElementById("executiveBudgetAugmentationDonor").value = "";
            document.getElementById("executiveBudgetAugmentationCategory").value = "";
            document.getElementById("executiveBudgetAugmentationSearch").removeAttribute("aria-activedescendant");
            updateBudgetAugmentationForm();
            openBudgetAugmentationDonors();
        }

        function openBudgetAugmentationDonors() {
            const input = document.getElementById("executiveBudgetAugmentationSearch");
            const options = document.getElementById("executiveBudgetAugmentationDonorOptions");
            if (!input || !options) return;
            options.classList.remove("hidden");
            input.setAttribute("aria-expanded", "true");
        }

        function closeBudgetAugmentationDonors() {
            const input = document.getElementById("executiveBudgetAugmentationSearch");
            const options = document.getElementById("executiveBudgetAugmentationDonorOptions");
            if (!input || !options) return;
            options.classList.add("hidden");
            input.setAttribute("aria-expanded", "false");
        }

        function selectBudgetAugmentationDonor(button) {
            const donorId = button?.dataset?.donorId || "";
            const donorType = button?.dataset?.donorType || "EXECUTIVE";
            const category = button?.dataset?.category || "";
            const donor = allBudgetAugmentationObjects().find(item =>
                item.objectType === donorType && String(item.id) === String(donorId));
            if (!donor || !isBudgetAugmentationCategory(category)) return;
            document.getElementById("executiveBudgetAugmentationDonor").value = budgetAugmentationObjectKey(donor);
            document.getElementById("executiveBudgetAugmentationCategory").value = category;
            document.getElementById("executiveBudgetAugmentationSearch").value =
                `${donor.description || ""} (${donor.accountCode || "No account code"})`;
            updateBudgetAugmentationForm();
            closeBudgetAugmentationDonors();
        }

        function handleBudgetAugmentationSearchKeydown(event) {
            const options = document.getElementById("executiveBudgetAugmentationDonorOptions");
            if (!options) return;
            const results = [...options.querySelectorAll("[data-active-option]")];
            if (event.key === "Escape") {
                closeBudgetAugmentationDonors();
                return;
            }
            if (event.key === "ArrowDown" || event.key === "ArrowUp") {
                event.preventDefault();
                openBudgetAugmentationDonors();
                if (!results.length) return;
                const current = results.findIndex(option => option.getAttribute("aria-selected") === "true");
                const next = event.key === "ArrowDown"
                    ? (current + 1) % results.length
                    : (current <= 0 ? results.length - 1 : current - 1);
                results.forEach((option, index) =>
                    option.setAttribute("aria-selected", String(index === next)));
                results[next].scrollIntoView({ block: "nearest" });
                document.getElementById("executiveBudgetAugmentationSearch")
                    .setAttribute("aria-activedescendant", results[next].id);
            } else if (event.key === "Enter" && !options.classList.contains("hidden")) {
                const active = results.find(option => option.getAttribute("aria-selected") === "true");
                if (active) {
                    event.preventDefault();
                    selectBudgetAugmentationDonor(active);
                }
            }
        }

        async function submitBudgetAugmentation(button) {
            const error = document.getElementById("executiveBudgetAugmentationError");
            const saveButton = document.getElementById("saveExecutiveBudgetAugmentation");
            const borrower = activeBudgetAugmentationObject();
            const selectedDonorKey = document.getElementById("executiveBudgetAugmentationDonor").value;
            const lender = allBudgetAugmentationObjects().find(item =>
                budgetAugmentationObjectKey(item) === selectedDonorKey);
            const category = document.getElementById("executiveBudgetAugmentationCategory").value;
            const amount = Number(document.getElementById("executiveBudgetAugmentationAmount").value);
            const remarks = document.getElementById("executiveBudgetAugmentationRemarks").value.trim();
            error.classList.add("hidden");
            if (!borrower || !lender || !isBudgetAugmentationCategory(category)
                || !Number.isFinite(amount) || amount <= 0 || !remarks) {
                error.textContent = "Choose a matching lending object, enter a positive amount, and provide remarks.";
                error.classList.remove("hidden");
                return;
            }
            if (readNewExecutiveBudgetExpenditureIndexes().length > 0) {
                error.textContent = "Save the new Index of Expenditure records before submitting a budget augmentation proposal.";
                error.classList.remove("hidden");
                return;
            }
            const lenderBalance = budgetAugmentationObjectBalance(lender, category).available;
            if (amount > lenderBalance + 0.005) {
                error.textContent = `The lending object has only ${formatCurrency(lenderBalance)} available.`;
                error.classList.remove("hidden");
                return;
            }
            if (!can("budget.write")
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, borrower.fiscalYear)
                || !borrower.isAdopted || !lender.isAdopted) {
                error.textContent = "Budget augmenting is available only for adopted objects in an open fiscal year.";
                error.classList.remove("hidden");
                return;
            }

            saveButton.disabled = true;
            if (button instanceof HTMLButtonElement) button.disabled = true;
            try {
                const result = await apiRequest("budget-augment", {
                    method: "POST",
                    body: JSON.stringify({
                        lenderId: lender.id,
                        lenderType: lender.objectType,
                        borrowerId: borrower.id,
                        borrowerType: borrower.objectType,
                        category,
                        amount,
                        remarks,
                        lenderRevision: entryRevision(lender),
                        borrowerRevision: entryRevision(borrower)
                    })
                });
                await reloadExecutiveBudgetEntries();
                if (borrower.objectType === "OFFICE") {
                    viewOfficeExpenditureObjectIndex(borrower.id);
                } else {
                    viewExecutiveBudgetObjectIndex(borrower.id);
                }
                notify(`Budget augmentation proposal submitted for Budget Admin review.`);
                return result;
            } catch (exception) {
                error.textContent = exception.message;
                error.classList.remove("hidden");
            } finally {
                saveButton.disabled = false;
                if (button instanceof HTMLButtonElement) button.disabled = false;
            }
        }

        function pendingBudgetAugmentationProposals() {
            const proposalsById = new Map();
            for (const object of allBudgetAugmentationObjects()) {
                for (const proposal of object.budgetAugmentations || []) {
                    if (proposal.status === "PENDING" && isBudgetAugmentationCategory(proposal.category)) {
                        proposalsById.set(String(proposal.id), proposal);
                    }
                }
            }
            return [...proposalsById.values()].sort((left, right) =>
                String(right.createdAt || "").localeCompare(String(left.createdAt || ""))
                || String(right.id).localeCompare(String(left.id), undefined, { numeric: true }));
        }

        function budgetAdminInboxItems() {
            const items = [];
            const categoryLabels = new Map(budgetPlanCategories.map(category => [category.key, category.label]));
            for (const proposal of pendingBudgetAugmentationProposals()) {
                items.push({
                    kind: "augmentation",
                    id: String(proposal.id),
                    date: String(proposal.createdAt || ""),
                    label: "Budget augmentation proposal",
                    object: String(proposal.borrowerDescription || ""),
                    office: String(proposal.borrowerOffice || "Office unavailable"),
                    details: `From ${proposal.lenderDescription || "Unknown object"} · ${categoryLabels.get(proposal.category) || proposal.category || ""} · ${formatCurrency(proposal.amount)}`,
                    entryId: String(proposal.borrowerId || ""),
                    entryType: String(proposal.borrowerType || "EXECUTIVE")
                });
            }
            const canAdoptNow = can("budget.adopt")
                && selectedFiscalYear === activeFiscalYear
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            if (canAdoptNow) {
                for (const entry of executiveBudgetEntries) {
                    if (entry.isAdopted) continue;
                    items.push({
                        kind: "budget-entry",
                        id: String(entry.id),
                        date: String(entry.updatedAt || ""),
                        label: "Executive Budget awaiting adoption",
                        object: String(entry.description || "No object of expenditure"),
                        office: String(entry.office || "Office unavailable"),
                        details: `${entry.accountCode ? "Account " + entry.accountCode + " · " : ""}${formatCurrency(getExecutiveBudgetAnnualAmount(entry))}`,
                        entryId: String(entry.id)
                    });
                }
            }
            return items.sort((left, right) =>
                right.date.localeCompare(left.date) || right.id.localeCompare(left.id, undefined, { numeric: true }));
        }

        function updateBudgetAdminInboxBadge(items = null) {
            const badge = document.getElementById("budgetAdminInboxBadge");
            if (!badge) return;
            const pendingCount = can("budget.augmentation.decide")
                ? (items || budgetAdminInboxItems()).length
                : 0;
            badge.textContent = pendingCount ? String(pendingCount) : "";
            badge.classList.toggle("hidden", pendingCount === 0);
            badge.title = pendingCount
                ? `${pendingCount} Budget Admin item${pendingCount === 1 ? "" : "s"} need attention`
                : "";
            badge.setAttribute("aria-label", pendingCount
                ? `${pendingCount} Budget Admin item${pendingCount === 1 ? "" : "s"} need attention`
                : "No Budget Admin items need attention");
        }

        function renderBudgetAdminInbox() {
            const panel = document.getElementById("budgetAdminInboxPanel");
            const table = document.getElementById("budgetAdminInboxTable");
            const body = document.getElementById("budgetAdminInboxRows");
            const empty = document.getElementById("budgetAdminInboxEmpty");
            if (!panel || !table || !body || !empty) return;
            const canReview = can("budget.augmentation.decide");
            const allItems = canReview ? budgetAdminInboxItems() : [];
            updateBudgetAdminInboxBadge(allItems);
            panel.classList.toggle("hidden", !canReview || dashboardView !== "budgetInbox");
            if (!canReview || dashboardView !== "budgetInbox") return;

            const search = String(document.getElementById("budgetAdminInboxSearch")?.value || "")
                .trim()
                .toLocaleLowerCase();
            const items = allItems.filter(item => !search || [
                item.date,
                item.label,
                item.object,
                item.office,
                item.details,
                item.id
            ].some(value => String(value || "").toLocaleLowerCase().includes(search)));
            body.textContent = "";
            table.classList.toggle("hidden", items.length === 0);
            empty.classList.toggle("hidden", items.length > 0);
            document.getElementById("budgetAdminInboxEmptyMessage").textContent = search && allItems.length
                ? "No inbox items match your search."
                : "No Budget Admin items need your attention.";
            for (const item of items) {
                const row = document.createElement("tr");
                const cells = [item.date.slice(0, 16), item.label, item.object, item.office, item.details];
                for (const [index, value] of cells.entries()) {
                    const cell = document.createElement("td");
                    cell.className = index === 4 ? "p-2.5 text-right font-mono" : "p-2.5";
                    cell.textContent = value;
                    row.appendChild(cell);
                }
                const actions = document.createElement("td");
                actions.className = "whitespace-nowrap p-2.5 text-center";
                const open = document.createElement("button");
                open.type = "button";
                open.dataset.action = "openBudgetInboxItem";
                open.dataset.inboxKind = item.kind;
                open.dataset.inboxId = item.id;
                open.dataset.entryId = item.entryId;
                open.dataset.entryType = item.entryType || "EXECUTIVE";
                open.className = "rounded border border-brand-200 px-3 py-1.5 text-[10px] font-semibold text-brand-700 hover:bg-brand-50";
                open.textContent = "Open";
                actions.appendChild(open);
                row.appendChild(actions);
                body.appendChild(row);
            }
        }

        function openBudgetInboxItem(button) {
            if (!can("budget.augmentation.decide")) return;
            const kind = button?.dataset?.inboxKind;
            const itemId = button?.dataset?.inboxId || "";
            const entryId = button?.dataset?.entryId || "";
            if (kind === "augmentation") {
                const proposal = pendingBudgetAugmentationProposals().find(item => String(item.id) === itemId);
                if (!proposal) {
                    notify("This proposal is no longer pending. Refresh the Budget Inbox and try again.", "error");
                    return;
                }
                setDashboardView("objectExpenditure");
                reopenBudgetAugmentationObject(findBudgetAugmentationObject(
                    proposal.borrowerType || "EXECUTIVE",
                    proposal.borrowerId
                ));
                return;
            }
            if (kind === "budget-entry" && entryId) {
                const entry = executiveBudgetEntries.find(item => String(item.id) === entryId && !item.isAdopted);
                if (!entry) {
                    notify("This budget entry is no longer awaiting adoption. Refresh the Budget Inbox and try again.", "error");
                    return;
                }
                document.getElementById("executiveBudgetManagerSearch").value = "";
                document.getElementById("executiveBudgetManagerCategoryFilter").value = "ALL";
                document.getElementById("executiveBudgetManagerFundingFilter").value = "ALL";
                document.getElementById("executiveBudgetManagerOfficeFilter").value = "ALL";
                setDashboardView("objectExpenditure");
                const row = [...document.querySelectorAll("#executiveBudgetEntryRows tr[data-budget-entry-id]")]
                    .find(item => item.dataset.budgetEntryId === entryId);
                if (row) row.scrollIntoView({ block: "center", behavior: "smooth" });
            }
        }

        async function refreshBudgetAdminInbox(button) {
            if (!can("budget.augmentation.decide")) return;
            button.disabled = true;
            try {
                await reloadExecutiveBudgetEntries();
                renderBudgetAdminInbox();
            } catch (exception) {
                notify("Budget inbox could not be refreshed: " + exception.message, "error");
            } finally {
                button.disabled = false;
            }
        }

        function filterBudgetAdminInbox() {
            renderBudgetAdminInbox();
        }

        async function decideBudgetAugmentation(value, button) {
            const decision = button?.dataset?.decision;
            const id = /^augmentation:((?:object:)?[1-9]\d*)$/.exec(String(value))?.[1];
            if (!can("budget.augmentation.decide")
                || !id || !["APPROVED", "REJECTED"].includes(decision)) return;
            const proposal = allBudgetAugmentationObjects()
                .flatMap(object => object.budgetAugmentations || [])
                .find(item => String(item.id) === String(id) && item.status === "PENDING");
            if (!proposal) return;
            if (decision === "APPROVED"
                && (selectedFiscalYear !== activeFiscalYear
                    || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear))) {
                notify("Budget augmentation proposals can be accepted only in the active, open fiscal year.", "error");
                return;
            }
            const question = decision === "APPROVED"
                ? `Accept and apply ${formatCurrency(proposal.amount)} from "${proposal.lenderDescription}" to "${proposal.borrowerDescription}"?`
                : `Reject the proposal to transfer ${formatCurrency(proposal.amount)} from "${proposal.lenderDescription}" to "${proposal.borrowerDescription}"?`;
            if (!confirm(question)) return;

            button.disabled = true;
            try {
                await apiRequest("budget-augmentation-decision", {
                    method: "POST",
                    body: JSON.stringify({ id, decision })
                });
                await reloadExecutiveBudgetEntries();
                if (isModalOpen("executiveBudgetIndexModal")) {
                    reopenBudgetAugmentationObject(activeBudgetAugmentationObject());
                }
                notify(decision === "APPROVED"
                    ? "Budget augmentation accepted and applied."
                    : "Budget augmentation proposal rejected.");
            } catch (exception) {
                notify(exception.message, "error");
            } finally {
                button.disabled = false;
            }
        }

        function renderExecutiveBudgetAugmentationHistory(entry, objectType = "EXECUTIVE") {
            const records = (entry.budgetAugmentations || [])
                .filter(record => isBudgetAugmentationCategory(record.category));
            if (records.length === 0) {
                return '<tr><td colspan="7" class="p-3 text-center text-slate-500">No budget augmenting records are listed for this object.</td></tr>';
            }
            const categories = new Map(budgetPlanCategories.map(category => [category.key, category.label]));
            return records.map(record => {
                const borrowed = (record.borrowerType || "EXECUTIVE") === objectType
                    && String(record.borrowerId) === String(entry.id);
                const status = String(record.status || "APPROVED");
                const otherObject = borrowed
                    ? `${record.lenderDescription || ""} (${record.lenderAccountCode || "No account code"})`
                    : `${record.borrowerDescription || ""} (${record.borrowerAccountCode || "No account code"})`;
                const activeOpenYear = selectedFiscalYear === activeFiscalYear
                    && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
                const decisionButtons = status === "PENDING" && can("budget.augmentation.decide")
                    ? `<button type="button" data-action="decideBudgetAugmentation" data-arg="augmentation:${escapeHTML(record.id)}" data-decision="APPROVED" ${activeOpenYear ? "" : "disabled title=\"Approval is available only in the active, open fiscal year\""} class="rounded bg-emerald-700 px-2 py-1 text-[9px] font-semibold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">Accept</button>
                       <button type="button" data-action="decideBudgetAugmentation" data-arg="augmentation:${escapeHTML(record.id)}" data-decision="REJECTED" class="ml-1 rounded border border-red-200 px-2 py-1 text-[9px] font-semibold text-red-700 hover:bg-red-50">Reject</button>`
                    : "";
                const editButton = status === "APPROVED"
                    && can("budget.augmentation.decide")
                    && can("budget.write")
                    && entry.isAdopted
                    && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear)
                    ? `<button type="button" data-action="editExecutiveBudgetAugmentationRecord" data-augmentation-id="${escapeHTML(record.id)}" class="rounded border border-brand-200 px-2 py-1 text-[9px] font-semibold text-brand-700 hover:bg-brand-50">Edit</button>`
                    : "—";
                const action = status === "PENDING"
                    ? "Pending Budget Admin review"
                    : status === "REJECTED"
                        ? "Rejected"
                        : borrowed ? "Augmented from" : "Augmented to";
                return `<tr>
                    <td class="p-2">${escapeHTML(String(record.createdAt || "").slice(0, 10))}</td>
                    <td class="p-2 font-semibold ${status === "APPROVED" ? borrowed ? "text-emerald-700" : "text-amber-700" : status === "REJECTED" ? "text-red-700" : "text-amber-700"}">${escapeHTML(action)}</td>
                    <td class="p-2">${escapeHTML(otherObject)}</td>
                    <td class="p-2">${escapeHTML(categories.get(record.category) || record.category || "")}</td>
                    <td class="p-2 text-right font-mono">${formatCurrency(record.amount)}</td>
                    <td class="p-2">${escapeHTML(record.remarks || "")}</td>
                    <td class="p-2 text-center">${decisionButtons || editButton}</td>
                </tr>`;
            }).join("");
        }

        function editExecutiveBudgetAugmentationRecord(button) {
            const entry = activeBudgetAugmentationObject();
            if (!entry || !can("budget.augmentation.decide") || !can("budget.write")
                || !entry.isAdopted
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear)) return;
            const recordId = button.dataset.augmentationId || "";
            const record = (entry.budgetAugmentations || []).find(item => String(item.id) === recordId);
            const row = button.closest("tr");
            if (!record || !row) return;
            const amount = document.createElement("input");
            amount.type = "number";
            amount.min = "0.01";
            amount.step = "0.01";
            amount.required = true;
            amount.value = String(Number(record.amount) || "");
            amount.setAttribute("aria-label", "Augmentation amount");
            amount.className = "w-32 rounded border border-slate-300 p-1.5 text-right font-mono text-[10px]";
            const remarks = document.createElement("input");
            remarks.type = "text";
            remarks.maxLength = 1000;
            remarks.required = true;
            remarks.value = String(record.remarks || "");
            remarks.setAttribute("aria-label", "Budget augmentation remarks");
            remarks.className = "w-full min-w-40 rounded border border-slate-300 p-1.5 text-[10px]";
            const cells = [...row.cells];
            cells[4].textContent = "";
            cells[4].appendChild(amount);
            cells[5].textContent = "";
            cells[5].appendChild(remarks);
            cells[6].textContent = "";
            const save = document.createElement("button");
            save.type = "button";
            save.textContent = "Save";
            save.className = "rounded bg-brand-700 px-2 py-1 text-[9px] font-semibold text-white hover:bg-brand-800";
            const cancel = document.createElement("button");
            cancel.type = "button";
            cancel.textContent = "Cancel";
            cancel.className = "ml-1 rounded border border-slate-300 px-2 py-1 text-[9px] font-semibold text-slate-700";
            const error = document.createElement("p");
            error.className = "mt-1 text-left text-[9px] text-rose-700";
            cells[6].append(save, cancel, error);
            cancel.addEventListener("click", () => reopenBudgetAugmentationObject(entry));
            save.addEventListener("click", async () => {
                if (!amount.reportValidity() || !remarks.reportValidity()) return;
                const lender = findBudgetAugmentationObject(
                    record.lenderType || "EXECUTIVE",
                    record.lenderId
                );
                const borrower = findBudgetAugmentationObject(
                    record.borrowerType || "EXECUTIVE",
                    record.borrowerId
                );
                if (!lender || !borrower) {
                    error.textContent = "The linked budget objects are no longer available. Reload and try again.";
                    return;
                }
                save.disabled = true;
                error.textContent = "";
                try {
                    await apiRequest("budget-augmentation-edit", {
                        method: "POST",
                        body: JSON.stringify({
                            id: record.id,
                            amount: Number(amount.value),
                            remarks: remarks.value.trim(),
                            lenderRevision: entryRevision(lender),
                            borrowerRevision: entryRevision(borrower)
                        })
                    });
                    await reloadExecutiveBudgetEntries();
                    reopenBudgetAugmentationObject(entry);
                } catch (exception) {
                    error.textContent = exception.message;
                    save.disabled = false;
                }
            });
        }

        function viewExecutiveBudgetObjectIndex(id) {
            const entry = executiveBudgetEntries.find(item => item.id === id);
            if (!entry) {
                notify("That Executive Budget object is no longer available. Reload the page and try again.");
                return;
            }
            activeOfficeExpenditureObjectId = "";
            document.getElementById("executiveBudgetIndexTitle").textContent = "Object of Expenditure";
            document.getElementById("executiveBudgetIndexBudgetHeading").textContent = "Annual Budget";
            document.getElementById("executiveBudgetAugmentationRecordsSection").classList.toggle(
                "hidden",
                !can("budget.write") || !budgetPlanCategories.some(category =>
                    isBudgetAugmentationCategory(category.key) && (Number(entry[category.key]) || 0) > 0)
            );
            document.querySelector("#executiveBudgetExpenditureIndexesTitle + p").textContent =
                "Record dated obligations for this Object of Expenditure.";
            document.getElementById("executiveBudgetIndexObrHistorySection").classList.remove("hidden");
            document.getElementById("executiveBudgetAugmentationHistorySection").classList.remove("hidden");
            activeExecutiveBudgetIndexEntryId = entry.id;
            const officeName = String(entry.office || "Unassigned office").trim() || "Unassigned office";
            const officeCode = String(entry.officeCode || "").trim();
            const officeBudget = obligationOfficeBudgets.find(item =>
                (officeCode && item.officeCode === officeCode)
                || String(item.officeName || "").trim().toLocaleLowerCase() === officeName.toLocaleLowerCase());
            const annualBudgetByCategory = Object.fromEntries(budgetPlanCategories.map(category => {
                const objectIndex = officeBudget?.objects?.find(item =>
                    item.category === category.key.replace("Amount", "").toUpperCase()
                    && String(item.accountCode || "") === String(entry.accountCode || "")
                    && String(item.expense || "") === String(entry.description || ""));
                return [category.key, Number(objectIndex?.annualBudget ?? entry[category.key]) || 0];
            }));
            const indexRequests = budgetPlanCategories
                .filter(category => (Number(entry[category.key]) || 0) > 0)
                .flatMap(category => obligationRequestsForIndex(
                    officeBudget?.officeCode || officeCode,
                    category.key.replace("Amount", "").toUpperCase(),
                    entry.accountCode,
                    entry.description
                ));
            const rows = budgetPlanCategories
                .filter(category => (Number(entry[category.key]) || 0) > 0)
                .map(category => {
                    const annualIndex = annualBudgetByCategory[category.key];
                    const categoryKey = category.key;
                    const balance = executiveBudgetEntryBalance(entry, categoryKey, annualIndex);
                    return `<tr>
                        <th class="p-3 text-left font-semibold text-slate-700">${escapeHTML(category.label)}</th>
                        <td class="p-3 text-right font-mono">${formatCurrency(annualIndex)}</td>
                        <td class="p-3 text-right font-mono">${formatCurrency(balance.obligated)}</td>
                        <td class="p-3 text-right font-mono font-semibold">${formatCurrency(balance.available)}</td>
                    </tr>`;
                });
            document.getElementById("executiveBudgetIndexSubtitle").textContent =
                `${officeName} · ${displayFundingSource(entry.fundingSource) || "Funding source not specified"}`
                + (entry.aipRefCode ? ` · AIP ${entry.aipRefCode}` : "");
            document.getElementById("executiveBudgetIndexAccountCode").textContent = entry.accountCode || "Not assigned";
            document.getElementById("executiveBudgetIndexDescription").textContent = entry.description || "No object of expenditure";
            document.getElementById("executiveBudgetIndexRows").innerHTML = rows.length
                ? rows.join("")
                : '<tr><td colspan="4" class="p-4 text-center text-slate-500">No category allocation is recorded for this object.</td></tr>';
            renderExecutiveBudgetExpenditureIndexes(entry);
            document.getElementById("executiveBudgetAugmentationAmount").value = "";
            document.getElementById("executiveBudgetAugmentationRemarks").value = "";
            document.getElementById("executiveBudgetAugmentationSearch").value = "";
            document.getElementById("executiveBudgetAugmentationDonor").value = "";
            document.getElementById("executiveBudgetAugmentationCategory").value = "";
            closeBudgetAugmentationDonors();
            document.getElementById("executiveBudgetAugmentationError").classList.add("hidden");
            updateBudgetAugmentationForm();
            const indexHistoryBudgets = Object.fromEntries(budgetPlanCategories.map(category => [
                category.key,
                (Number(annualBudgetByCategory[category.key]) || 0)
                    + executiveBudgetAugmentationNet(entry, category.key)
            ]));
            document.getElementById("executiveBudgetIndexObrRows").innerHTML = renderExecutiveBudgetIndexObrHistory(
                indexRequests,
                entry.expenditureIndexes || [],
                indexHistoryBudgets,
                entry
            );
            document.getElementById("executiveBudgetIndexObrHistoryTable").classList.remove("hidden");
            document.getElementById("executiveBudgetAugmentationRows").innerHTML = can("budget.write")
                ? renderExecutiveBudgetAugmentationHistory(entry)
                : "";
            document.getElementById("executiveBudgetIndexModalContent").scrollTop = 0;
            openModal("executiveBudgetIndexModal");
        }

        function viewOfficeExpenditureObjectIndex(id) {
            const object = officeExpenditureObjects.find(item => String(item.id) === String(id));
            if (!object) {
                notify("That office Object of Expenditure is no longer available. Reload the page and try again.");
                return;
            }
            activeExecutiveBudgetIndexEntryId = "";
            activeOfficeExpenditureObjectId = String(object.id);
            document.getElementById("executiveBudgetIndexAccountCode").textContent = object.accountCode || "Not assigned";
            document.getElementById("executiveBudgetIndexDescription").textContent = object.accountExpense || "No object of expenditure";
            document.getElementById("executiveBudgetIndexBudgetHeading").textContent = "Annual Budget";
            const officeCategory = officeObjectTypeDetails[String(object.category || "").toUpperCase()]?.indexCategory || "";
            const hasAugmentationCategory = isBudgetAugmentationCategory(officeCategory);
            const officeBudgetObject = normalizeBudgetAugmentationObject(object, "OFFICE");
            const officeBalance = officeCategory
                ? budgetAugmentationObjectBalance(officeBudgetObject, officeCategory)
                : { available: Number(object.annualBudget) || 0, augmentation: 0 };
            document.getElementById("executiveBudgetAugmentationRecordsSection").classList.toggle(
                "hidden",
                !can("budget.write") || !hasAugmentationCategory
            );
            document.getElementById("executiveBudgetIndexObrHistorySection").classList.remove("hidden");
            document.getElementById("executiveBudgetAugmentationHistorySection").classList.toggle(
                "hidden",
                !hasAugmentationCategory
            );
            document.getElementById("executiveBudgetIndexTitle").textContent = "Object of Expenditure";
            document.getElementById("executiveBudgetIndexSubtitle").textContent =
                `${object.officeName} · ${displayFundingSource(object.fundingSource) || "Funding source not specified"}`;
            document.getElementById("executiveBudgetExpenditureIndexesTitle").textContent = "Index of Expenditure";
            document.querySelector("#executiveBudgetExpenditureIndexesTitle + p").textContent =
                "Record dated obligations for this Object of Expenditure.";
            document.getElementById("executiveBudgetExpenditureIndexesLockNote").classList.toggle("hidden", !object.isAdopted);
            renderOfficeExpenditureObjectIndexes(object);
            const officeBudgetByCategory = officeCategory
                ? { [officeCategory]: (Number(object.annualBudget) || 0) + officeBalance.augmentation }
                : {};
            document.getElementById("executiveBudgetIndexObrRows").innerHTML = renderExecutiveBudgetIndexObrHistory(
                [],
                object.expenditureIndexes || [],
                officeBudgetByCategory,
                { ...object, id: String(object.id), fiscalYear: object.fiscalYear, objectType: "OFFICE" },
                "No ObR records are listed for this object of expenditure."
            );
            document.getElementById("executiveBudgetIndexObrHistoryTable").classList.remove("hidden");
            document.getElementById("executiveBudgetAugmentationAmount").value = "";
            document.getElementById("executiveBudgetAugmentationRemarks").value = "";
            document.getElementById("executiveBudgetAugmentationSearch").value = "";
            document.getElementById("executiveBudgetAugmentationDonor").value = "";
            document.getElementById("executiveBudgetAugmentationCategory").value = "";
            document.getElementById("executiveBudgetAugmentationError").classList.add("hidden");
            closeBudgetAugmentationDonors();
            updateBudgetAugmentationForm();
            document.getElementById("executiveBudgetAugmentationRows").innerHTML = can("budget.write")
                ? renderExecutiveBudgetAugmentationHistory(object, "OFFICE")
                : "";
            document.getElementById("executiveBudgetIndexModalContent").scrollTop = 0;
            openModal("executiveBudgetIndexModal");
        }

        function renderOfficeExpenditureObjectIndexes(object) {
            const container = document.getElementById("executiveBudgetExpenditureIndexes");
            const addButton = document.getElementById("addExecutiveBudgetExpenditureIndex");
            const saveButton = document.getElementById("saveExecutiveBudgetExpenditureIndexes");
            const importButton = document.getElementById("importExecutiveBudgetCpdoIndexes");
            const error = document.getElementById("executiveBudgetExpenditureIndexesError");
            const canEdit = can("obligation.request.create")
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, object.fiscalYear);
            const typeDetails = officeObjectTypeDetails[String(object.category || "").toUpperCase()];
            const category = typeDetails?.indexCategory || "";
            const annualBudget = Number(object.annualBudget) || 0;
            const indexes = Array.isArray(object.expenditureIndexes) ? object.expenditureIndexes : [];
            importButton.classList.toggle(
                "hidden",
                !can("import.budget") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, object.fiscalYear)
            );
            const budgetObject = normalizeBudgetAugmentationObject(object, "OFFICE");
            const balance = category ? budgetAugmentationObjectBalance(budgetObject, category) : {
                obligated: 0,
                available: annualBudget,
                augmentation: 0
            };
            const effectiveAnnualBudget = annualBudget + balance.augmentation;
            container.dataset.officeObjectAnnualBudget = String(annualBudget);
            const cardObligated = card => [...card.querySelectorAll("[data-index-transaction-row]")]
                .reduce((sum, row) => {
                    const amountInput = row.querySelector('[data-index-transaction-field="amount"]');
                    return sum + (amountInput
                        ? Number(amountInput.value) || 0
                        : Number(row.dataset.transactionAmount) || 0);
                }, Number(card.dataset.baseObligated) || 0);
            const updateAddIndexButton = () => {
                const cards = [...container.querySelectorAll("[data-expenditure-index-card]")];
                const allocatedAppropriation = cards.reduce((sum, card) =>
                    sum + (Number(card.dataset.appropriation) || 0), 0);
                const hasExistingBalance = cards.some(card =>
                    (Number(card.dataset.appropriation) || 0) - cardObligated(card) > 0.005);
                const unallocatedBudget = Math.max(0, effectiveAnnualBudget - allocatedAppropriation);
                const canAdd = canEdit && (hasExistingBalance || (unallocatedBudget > 0.005 && cards.length < 100));
                addButton.classList.toggle("hidden", !canEdit);
                addButton.disabled = !canAdd;
                addButton.title = canAdd
                    ? ""
                    : cards.length >= 100 && unallocatedBudget > 0.005
                        ? "This office object has reached the index limit."
                        : "No remaining indexed balance or unallocated budget is available.";
            };
            document.getElementById("executiveBudgetIndexRows").innerHTML = category
                ? `<tr><th class="p-3 text-left font-semibold text-slate-700">${escapeHTML(typeDetails.label)}</th><td class="p-3 text-right font-mono">${formatCurrency(effectiveAnnualBudget)}${canEdit
                    ? `<input id="officeObjectIndexAnnualBudget" type="hidden" value="${escapeHTML(annualBudget)}">`
                    : ""}</td><td class="p-3 text-right font-mono">${formatCurrency(balance.obligated)}</td><td id="officeObjectIndexAvailable" class="p-3 text-right font-mono font-semibold">${formatCurrency(balance.available)}</td></tr>`
                : '<tr><td colspan="4" class="p-4 text-center text-slate-500">The office object has an invalid expenditure type.</td></tr>';
            container.textContent = "";
            error.textContent = "";
            error.classList.add("hidden");
            saveButton.classList.toggle("hidden", !canEdit);
            for (const index of indexes) {
                const baseObligated = (index.transactions || []).reduce((sum, transaction) =>
                    sum + (Number(transaction.amount) || 0), 0);
                const card = createExecutiveBudgetExpenditureIndexCard(container, {
                    ...index,
                    baseObligated,
                    transactions: []
                }, canEdit, Boolean(object.isAdopted), false, true);
                const placeholder = card.querySelector("[data-index-transactions] tr:not([data-index-transaction-row]) td");
                if (placeholder && (index.transactions || []).length > 0) {
                    placeholder.textContent = "Saved obligations are listed in the ObR records table below.";
                }
            }
            updateAddIndexButton();
            if (indexes.length === 0) {
                const empty = document.createElement("p");
                empty.dataset.emptyIndex = "true";
                empty.className = "rounded border border-dashed border-slate-300 p-4 text-center text-[10px] text-slate-500";
                empty.textContent = canEdit
                    ? "No index has been added yet. Saved obligation details appear in the ObR records table below."
                    : "No index records are available. Obligation details appear in the ObR records table below.";
                container.appendChild(empty);
            }
            addButton.onclick = () => {
                const cards = [...container.querySelectorAll("[data-expenditure-index-card]")];
                const allocatedAppropriation = cards.reduce((sum, card) =>
                    sum + (Number(card.dataset.appropriation) || 0), 0);
                const targetCard = cards.find(card =>
                    (Number(card.dataset.appropriation) || 0) - cardObligated(card) > 0.005);
                if (!canEdit || !category) {
                    error.textContent = "You cannot add an index in this fiscal year.";
                    error.classList.remove("hidden");
                    return;
                }
                let destinationCard = targetCard;
                if (!destinationCard) {
                    const unallocatedBudget = Math.max(0, effectiveAnnualBudget - allocatedAppropriation);
                    if (cards.length >= 100 || unallocatedBudget <= 0.005) {
                        error.textContent = "There is no remaining indexed balance or unallocated budget.";
                        error.classList.remove("hidden");
                        return;
                    }
                    destinationCard = createExecutiveBudgetExpenditureIndexCard(container, {
                        source: `office:${object.id}:${Date.now()}:${Math.random().toString(36).slice(2, 10)}`,
                        accountCode: object.accountCode || "",
                        expense: object.accountExpense || "",
                        category,
                        appropriation: unallocatedBudget,
                        cpdoExcelReference: "",
                        transactions: []
                    }, true, Boolean(object.isAdopted), true, true);
                    container.querySelector("[data-empty-index]")?.remove();
                } else {
                    const pendingTransaction = destinationCard.querySelector(
                        "[data-new-index-transaction='true'] input:not([disabled])"
                    );
                    if (pendingTransaction) {
                        pendingTransaction.focus();
                        destinationCard.scrollIntoView({ block: "center", behavior: "smooth" });
                        return;
                    }
                    const body = destinationCard.querySelector("[data-index-transactions]");
                    if (body.querySelectorAll("[data-index-transaction-row]").length >= 2000) {
                        error.textContent = "This index has reached the obligation transaction limit.";
                        error.classList.remove("hidden");
                        return;
                    }
                    body.querySelector("tr:not([data-index-transaction-row])")?.remove();
                    appendExecutiveBudgetIndexTransaction(body, {}, true, true);
                    updateExecutiveBudgetIndexCard(destinationCard);
                }
                destinationCard.scrollIntoView({ block: "center", behavior: "smooth" });
                updateAddIndexButton();
            };
            saveButton.onclick = async () => {
                if (!canEdit || executiveBudgetIndexSaving) return;
                const cardIndexes = [...container.querySelectorAll("[data-expenditure-index-card]")]
                    .map((card, index) => readExecutiveBudgetIndexCard(card, index));
                const savedIndexesBySource = new Map(indexes.map(index => [index.source, index]));
                const nextIndexes = cardIndexes.map(index => {
                    const savedIndex = savedIndexesBySource.get(index.source);
                    return savedIndex
                        ? { ...savedIndex, transactions: [...(savedIndex.transactions || []), ...index.transactions] }
                        : index;
                });
                const transactionCount = nextIndexes.reduce((sum, index) => sum + index.transactions.length, 0);
                const annualBudget = Number(document.getElementById("officeObjectIndexAnnualBudget")?.value);
                if (!Number.isFinite(annualBudget) || annualBudget <= 0 || annualBudget > 9999999999999.99
                    || Math.abs(annualBudget - Math.round(annualBudget * 100) / 100) > 0.000001) {
                    error.textContent = "The office object's annual budget is invalid. Reload the object before saving.";
                    error.classList.remove("hidden");
                    return;
                }
                const invalid = nextIndexes.length > 100
                    || transactionCount > 2000
                    || nextIndexes.some(index =>
                        !index.source || index.source.length > 160
                        || index.accountCode !== String(object.accountCode || "")
                        || index.expense !== String(object.accountExpense || "")
                        || index.category !== category
                        || !Number.isFinite(index.appropriation) || index.appropriation < 0
                        || index.transactions.some(transaction =>
                            (transaction.date && !/^\d{4}-\d{2}-\d{2}$/.test(transaction.date))
                            || !transaction.obreNumber
                            || !transaction.description || transaction.description.length > 1000
                            || !Number.isFinite(transaction.amount) || transaction.amount <= 0)
                    );
                if (invalid) {
                    error.textContent = "Check the index entries. Each obligation needs an ObRe number, description, and positive amount; dates are optional.";
                    error.classList.remove("hidden");
                    return;
                }
                executiveBudgetIndexSaving = true;
                saveButton.disabled = true;
                try {
                    await apiRequest("office-expenditure-object-index-save", {
                        method: "POST",
                        body: JSON.stringify({
                            id: Number(object.id),
                            baseRevision: Number(object.revision),
                            annualBudget,
                            indexes: nextIndexes
                        })
                    });
                    await reloadExecutiveBudgetEntries();
                    viewOfficeExpenditureObjectIndex(object.id);
                    scrollExecutiveBudgetIndexTo("executiveBudgetExpenditureIndexes");
                } catch (exception) {
                    error.textContent = exception.message;
                    error.classList.remove("hidden");
                } finally {
                    executiveBudgetIndexSaving = false;
                    saveButton.disabled = false;
                }
            };
        }

        function closeExecutiveBudgetIndex() {
            activeExecutiveBudgetIndexEntryId = "";
            activeOfficeExpenditureObjectId = "";
            closeModal("executiveBudgetIndexModal");
        }

        function renderExecutiveBudgetManagerEntries() {
            const panel = document.getElementById("executiveBudgetManagerPanel");
            const body = document.getElementById("executiveBudgetEntryRows");
            const empty = document.getElementById("executiveBudgetEntriesEmpty");
            const count = document.getElementById("executiveBudgetEntryCount");
            if (!panel || !body || !empty || !count) return;
            const canManage = can("budget.write") && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            const canAdopt = can("budget.adopt")
                && selectedFiscalYear === activeFiscalYear
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            const canCreateOfficeObject = can("obligation.request.create")
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear);
            const canView = can("view.budget.objects");
            panel.classList.toggle("hidden", !canView || dashboardView !== "objectExpenditure");
            document.getElementById("createObrFromObjects")?.classList.toggle("hidden", !canCreateOfficeObject);
            panel.querySelector("h3").textContent = "Object of Expenditure";
            panel.querySelector("p").textContent = canCreateOfficeObject
                ? "Create office-owned objects with an annual budget, without requiring an AIP; expenditure type and funding source are tracked separately."
                : "View office-owned objects, annual budgets, and indexes by expenditure type and funding source.";
            if (!canView) return;
            const officeFilter = document.getElementById("executiveBudgetManagerOfficeFilter");
            const searchInput = document.getElementById("executiveBudgetManagerSearch");
            const categoryFilter = document.getElementById("executiveBudgetManagerCategoryFilter");
            const fundingFilter = document.getElementById("executiveBudgetManagerFundingFilter");
            const selectedOffice = officeFilter.value || "ALL";
            const previousSearch = searchInput.value;
            const selectedCategory = categoryFilter.value || "ALL";
            const previousFundingSource = fundingFilter.value || "ALL";
            const fundingSources = [...new Set([
                ...executiveBudgetRecapSources,
                ...executiveBudgetEntries.map(entry => displayFundingSource(entry.fundingSource)).filter(Boolean),
                ...officeExpenditureObjects.map(object => object.fundingSource || object.spaSource).filter(Boolean)
            ])];
            const fundingSourceLabels = new Map([
                ["LDRRMF (5% Calamity)", "LDRRMF"],
                ["GAD Fund", "GAD"],
                ["Other Special Purpose Appropriation", "Other SPAs"]
            ]);
            fundingFilter.replaceChildren(new Option("All Funding Sources", "ALL"));
            for (const source of fundingSources) {
                fundingFilter.add(new Option(fundingSourceLabels.get(source) || source, source));
            }
            fundingFilter.value = fundingSources.includes(previousFundingSource) ? previousFundingSource : "ALL";
            const selectedFundingSource = fundingFilter.value;
            const officeOptions = new Map();
            const encoderView = currentRole === "ENCODER";
            const assignedOffice = String(currentUser?.officeCode || "").trim();
            const encoderOfficeFilter = assignedOffice || "__NO_ASSIGNED_OFFICE__";
            for (const entry of executiveBudgetEntries) {
                const code = String(entry.officeCode || "").trim();
                const value = code || String(entry.office || "").trim();
                if (!value) continue;
                officeOptions.set(value, officeNameFor(code) || String(entry.office || value));
            }
            for (const object of officeExpenditureObjects) {
                const code = String(object.officeCode || "").trim();
                if (!code) continue;
                officeOptions.set(code, String(object.officeName || officeNameFor(code) || code));
            }
            officeFilter.replaceChildren(new Option(encoderView ? "Your Assigned Office" : "All Offices", encoderView ? encoderOfficeFilter : "ALL"));
            if (!encoderView) {
                for (const [value, label] of [...officeOptions.entries()].sort(([, left], [, right]) => compareOfficeNames(left, right))) {
                    officeFilter.add(new Option(label, value));
                }
            }
            officeFilter.value = encoderView
                ? encoderOfficeFilter
                : officeOptions.has(selectedOffice) ? selectedOffice : "ALL";
            officeFilter.disabled = encoderView;
            searchInput.value = previousSearch;
            const office = officeFilter.value;
            const search = searchInput.value.trim().toLocaleLowerCase();
            const specialBudgetSources = [
                { filter: "spa-development", source: "20% Development Fund", label: "20% Development Fund", isSpa: true },
                { filter: "spa-ldrrmf", source: "LDRRMF (5% Calamity)", label: "LDRRMF", isSpa: true },
                { filter: "spa-gad", source: "GAD Fund", label: "GAD", isSpa: true },
                { filter: "spa-other", source: "Other Special Purpose Appropriation", label: "Other SPAs", isSpa: true },
                { filter: "fund-budget-augmentation", source: "Budget Augmentation", label: "Budget Augmentation", isSpa: false }
            ];
            const selectedSpecialSource = specialBudgetSources.find(item => item.filter === selectedCategory);
            const entries = executiveBudgetEntries.filter(entry => {
                const officeKey = String(entry.officeCode || entry.office || "").trim();
                if (office !== "ALL" && officeKey !== office) return false;
                if (selectedSpecialSource) {
                    if (displayFundingSource(entry.fundingSource) !== selectedSpecialSource.source) return false;
                } else if (selectedCategory !== "ALL" && (Number(entry[selectedCategory]) || 0) <= 0) {
                    return false;
                }
                if (selectedFundingSource !== "ALL"
                    && displayFundingSource(entry.fundingSource) !== selectedFundingSource) return false;
                return !search || [
                    entry.aipRefCode, entry.recapAipRefCode, entry.office, entry.accountCode,
                    entry.description, entry.remarks, entry.fundingSource
                ]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search));
            });
            const categoryKeyByCode = Object.fromEntries(Object.entries(officeObjectTypeDetails)
                .map(([code, details]) => [code, details.indexCategory]));
            const officeObjectSpaSource = object => {
                if (object.spaSource) return object.spaSource;
                const source = displayFundingSource(object.fundingSource || "");
                return spaFundingSources.has(source) ? source : "";
            };
            const visibleOfficeObjects = officeExpenditureObjects.filter(object => {
                const officeCode = String(object.officeCode || "").trim();
                const spaSource = officeObjectSpaSource(object);
                if (office !== "ALL" && officeCode !== office) return false;
                if (selectedSpecialSource) {
                    if (!selectedSpecialSource.isSpa || spaSource !== selectedSpecialSource.source) return false;
                } else if (selectedCategory !== "ALL"
                    && (Boolean(spaSource)
                        || categoryKeyByCode[String(object.category || "").toUpperCase()] !== selectedCategory)) return false;
                if (selectedFundingSource !== "ALL"
                    && (object.fundingSource || spaSource || "General Fund") !== selectedFundingSource) return false;
                return !search || [
                    object.officeName, object.accountCode, object.accountExpense, object.category,
                    object.fundingSource, spaSource
                ].some(value => String(value || "").toLocaleLowerCase().includes(search));
            });
            body.textContent = "";
            const groups = new Map();
            const getOfficeGroup = (officeCode, officeName) => {
                const code = String(officeCode || "").trim();
                const name = String(officeName || "Unassigned office").trim() || "Unassigned office";
                const key = code ? `code:${code}` : `name:${name.toLocaleLowerCase()}`;
                if (!groups.has(key)) {
                    groups.set(key, {
                        officeName: (offices.find(item => item.code === code)?.name) || name,
                        entries: [],
                        objects: []
                    });
                }
                return groups.get(key);
            };
            for (const entry of entries) {
                getOfficeGroup(entry.officeCode, entry.office).entries.push(entry);
            }
            for (const object of visibleOfficeObjects) {
                getOfficeGroup(object.officeCode, object.officeName).objects.push(object);
            }
            const expenseCategories = [
                { key: "psAmount", code: "PS", label: "Personal Services" },
                { key: "mooeAmount", code: "MOOE", label: "Maintenance and Other Operating Expenses" },
                { key: "feAmount", code: "FE", label: "Financial Expenses" },
                { key: "coAmount", code: "CO", label: "Capital Outlay" }
            ];
            for (const { officeName, entries: officeEntries, objects: officeObjects } of [...groups.values()]
                .sort((left, right) => compareOfficeNames(left.officeName, right.officeName))) {
                const groupRow = document.createElement("tr");
                groupRow.className = "bg-emerald-50";
                groupRow.innerHTML = `<th colspan="6" class="p-2.5 text-left text-emerald-900">${escapeHTML(officeName)}</th>`;
                body.appendChild(groupRow);
                const sortedOfficeEntries = [...officeEntries].sort((left, right) => {
                    const leftCode = String(left.accountCode || "").trim();
                    const rightCode = String(right.accountCode || "").trim();
                    if (!leftCode) return rightCode ? 1 : 0;
                    if (!rightCode) return -1;
                    return leftCode.localeCompare(rightCode, undefined, { numeric: true, sensitivity: "base" })
                        || String(left.description || "").localeCompare(String(right.description || ""));
                });
                const specialSourceSet = new Set(specialBudgetSources.map(item => item.source));
                const regularEntries = sortedOfficeEntries.filter(entry =>
                    !specialSourceSet.has(displayFundingSource(entry.fundingSource)));
                const appendEntryRow = (entry, categoryBudget, categoryKey = "", availableBalance = null) => {
                    const row = document.createElement("tr");
                    row.dataset.budgetEntryId = String(entry.id);
                    const aipReference = entry.aipRefOffice || entry.aipRefCode || (entry.aipEntryId ? "AIP link unavailable" : "Office-level");
                    const recapAipReference = entry.recapAipRefCode
                        ? `<span class="mt-1 block font-sans text-[10px] text-slate-500">Recap link: ${escapeHTML(entry.recapAipRefCode)}</span>`
                        : "";
                    const available = availableBalance ?? (categoryKey
                        ? executiveBudgetEntryBalance(entry, categoryKey, categoryBudget).available
                        : null);
                    const actions = buildExecutiveBudgetEntryActions({
                        canWrite: canManage,
                        canAdopt,
                        entry: { id: entry.id, aipEntryId: entry.aipEntryId || "", isAdopted: entry.isAdopted }
                    });
                    row.innerHTML = `
                        <td class="border-r border-slate-100 p-2.5 font-mono text-[11px] text-brand-700">${escapeHTML(aipReference)}${recapAipReference}</td>
                        <td class="border-r border-slate-100 p-2.5 font-mono text-slate-700">${escapeHTML(entry.accountCode || "Not assigned")}</td>
                        <td class="border-r border-slate-100 p-2.5"><button type="button" data-action="viewExecutiveBudgetObjectIndex" data-arg-from="id" data-id="${escapeHTML(entry.id)}" class="text-left"><span class="font-semibold text-brand-700 hover:underline">${escapeHTML(entry.description || "No object of expenditure")}</span><span class="mt-1 block text-[10px] text-slate-500">${escapeHTML(displayFundingSource(entry.fundingSource) || "Not specified")}</span></button></td>
                        <td class="border-r border-slate-100 p-2.5 text-right font-mono font-semibold">${formatCurrency(categoryBudget)}</td>
                        <td class="border-r border-slate-100 p-2.5 text-right font-mono">${available === null ? "—" : formatCurrency(available)}</td>
                        <td class="p-2.5 text-center">${actions}</td>`;
                    body.appendChild(row);
                };
                const officeObjectAmounts = object => {
                    const category = String(object.category || "").toUpperCase();
                    const categoryKey = categoryKeyByCode[category] || "";
                    const balance = categoryKey
                        ? budgetAugmentationObjectBalance(normalizeBudgetAugmentationObject(object, "OFFICE"), categoryKey)
                        : { available: Number(object.annualBudget) || 0, augmentation: 0 };
                    const baseAnnualBudget = Number(object.annualBudget) || 0;
                    const augmentation = balance.augmentation;
                    const annualBudget = baseAnnualBudget + augmentation;
                    return {
                        annualBudget,
                        available: balance.available
                    };
                };
                const appendOfficeObjectRow = object => {
                    const objectName = String(object.accountExpense || "No object of expenditure");
                    const clickableObjectName = `<button type="button" data-action="viewOfficeExpenditureObjectIndex" data-arg-from="id" data-id="${escapeHTML(String(object.id))}" aria-label="View index for ${escapeHTML(objectName)}" class="text-left font-semibold text-brand-700 hover:underline">${escapeHTML(objectName)}</button>`;
                    const objectActionButtons = [];
                    if (canCreateOfficeObject && !object.isAdopted) {
                        objectActionButtons.push(
                            `<button type="button" data-action="editOfficeExpenditureObject" data-arg-from="id" data-id="${escapeHTML(String(object.id))}" class="rounded border border-brand-200 px-2 py-1 text-[9px] font-semibold text-brand-700 hover:bg-brand-50">Edit</button>`,
                            `<button type="button" data-action="deleteOfficeExpenditureObject" data-arg-from="id" data-id="${escapeHTML(String(object.id))}" class="rounded border border-red-200 px-2 py-1 text-[9px] font-semibold text-red-700 hover:bg-red-50">Delete</button>`
                        );
                    } else if (canManage && object.isAdopted) {
                        objectActionButtons.push(
                            `<button type="button" data-action="deleteOfficeExpenditureObject" data-arg-from="id" data-id="${escapeHTML(String(object.id))}" class="rounded border border-red-200 px-2 py-1 text-[9px] font-semibold text-red-700 hover:bg-red-50">Delete</button>`
                        );
                    }
                    if (canAdopt && !object.isAdopted) {
                        objectActionButtons.push(
                            `<button type="button" data-action="adoptOfficeExpenditureObject" data-arg-from="id" data-id="${escapeHTML(String(object.id))}" class="rounded border border-emerald-300 px-2 py-1 text-[9px] font-semibold text-emerald-800 hover:bg-emerald-50">Approve &amp; Adopt</button>`
                        );
                    }
                    const objectActions = objectActionButtons.length
                        ? `<div class="flex flex-wrap justify-center gap-2">${objectActionButtons.join("")}</div>`
                        : '<span class="text-[10px] text-slate-400">Read only</span>';
                    const fundingSource = object.fundingSource || object.spaSource || "General Fund";
                    const row = document.createElement("tr");
                    row.innerHTML = `
                        <td class="border-r border-slate-100 p-2.5 font-mono text-[11px] text-slate-500">${escapeHTML(object.aipRefOffice || "Office-level")}</td>
                        <td class="border-r border-slate-100 p-2.5 font-mono text-slate-700">${escapeHTML(object.accountCode || "")}</td>
                        <td class="border-r border-slate-100 p-2.5">${clickableObjectName}<span class="mt-1 block text-[10px] text-slate-500">${escapeHTML(fundingSource)}</span></td>
                        <td class="border-r border-slate-100 p-2.5 text-right font-mono font-semibold">${formatCurrency(object.annualBudget)}</td>
                        <td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(officeObjectAmounts(object).available)}</td>
                        <td class="p-2.5 text-center">${objectActions}</td>`;
                    body.appendChild(row);
                };
                const categorizedEntries = new Set();
                for (const category of expenseCategories) {
                    if (selectedSpecialSource || (selectedCategory !== "ALL" && selectedCategory !== category.key)) continue;
                    const categoryEntries = regularEntries.filter(entry => (Number(entry[category.key]) || 0) > 0);
                    const categoryObjects = officeObjects.filter(object =>
                        !officeObjectSpaSource(object)
                        && categoryKeyByCode[String(object.category || "").toUpperCase()] === category.key);
                    if (!categoryEntries.length && !categoryObjects.length) continue;
                    const categoryTotal = categoryEntries.reduce((total, entry) => total + (Number(entry[category.key]) || 0), 0)
                        + categoryObjects.reduce((total, object) => total + officeObjectAmounts(object).annualBudget, 0);
                    const categoryBalances = new Map(categoryEntries.map(entry => [
                        entry,
                        executiveBudgetEntryBalance(entry, category.key).available
                    ]));
                    const categoryAvailable = [...categoryBalances.values()].reduce((total, balance) => total + balance, 0)
                        + categoryObjects.reduce((total, object) => total + officeObjectAmounts(object).available, 0);
                    const categoryRow = document.createElement("tr");
                    categoryRow.className = "bg-slate-50";
                    categoryRow.innerHTML = `
                        <th colspan="3" class="border-y border-slate-200 px-3 py-2 text-left text-slate-700">${category.code} — ${category.label}</th>
                        <th class="border-y border-slate-200 px-3 py-2 text-right font-mono text-slate-700">${formatCurrency(categoryTotal)}</th>
                        <th class="border-y border-slate-200 px-3 py-2 text-right font-mono text-slate-700">${formatCurrency(categoryAvailable)}</th>
                        <th class="border-y border-slate-200"></th>`;
                    body.appendChild(categoryRow);
                    for (const entry of categoryEntries) {
                        categorizedEntries.add(entry);
                        appendEntryRow(entry, Number(entry[category.key]) || 0, category.key, categoryBalances.get(entry));
                    }
                    for (const object of categoryObjects) appendOfficeObjectRow(object);
                }
                const uncategorizedEntries = regularEntries.filter(entry => !categorizedEntries.has(entry));
                if (uncategorizedEntries.length) {
                    const categoryRow = document.createElement("tr");
                    categoryRow.className = "bg-slate-50";
                    categoryRow.innerHTML = '<th colspan="6" class="border-y border-slate-200 px-3 py-2 text-left text-slate-700">No positive category allocation</th>';
                    body.appendChild(categoryRow);
                    for (const entry of uncategorizedEntries) {
                        appendEntryRow(entry, getExecutiveBudgetAnnualAmount(entry));
                    }
                }
                for (const source of specialBudgetSources) {
                    if (selectedSpecialSource && source.source !== selectedSpecialSource.source) continue;
                    const sourceEntries = sortedOfficeEntries.filter(entry =>
                        displayFundingSource(entry.fundingSource) === source.source
                        && (selectedSpecialSource || selectedCategory === "ALL"
                            || (!source.isSpa && (Number(entry[selectedCategory]) || 0) > 0)));
                    const sourceObjects = source.isSpa && (selectedSpecialSource || selectedCategory === "ALL")
                        ? officeObjects.filter(object => officeObjectSpaSource(object) === source.source)
                        : [];
                    if (!sourceEntries.length && !sourceObjects.length) continue;
                    const sourceTotal = sourceEntries.reduce((total, entry) =>
                        total + (source.isSpa || selectedSpecialSource || selectedCategory === "ALL"
                            ? getExecutiveBudgetAnnualAmount(entry)
                            : Number(entry[selectedCategory]) || 0), 0)
                        + sourceObjects.reduce((total, object) => total + officeObjectAmounts(object).annualBudget, 0);
                    const sourceRow = document.createElement("tr");
                    sourceRow.className = source.isSpa ? "bg-amber-50" : "bg-violet-50";
                    const groupLabel = source.isSpa
                        ? `Special Purpose Appropriations — ${source.label}`
                        : source.label;
                    sourceRow.innerHTML = `
                        <th colspan="3" class="border-y border-amber-200 px-3 py-2 text-left font-bold text-amber-900">${escapeHTML(groupLabel)}</th>
                        <th class="border-y border-amber-200 px-3 py-2 text-right font-mono text-amber-900">${formatCurrency(sourceTotal)}</th>
                        <th class="border-y border-amber-200"></th>
                        <th class="border-y border-amber-200"></th>`;
                    body.appendChild(sourceRow);
                    if (source.isSpa) {
                        for (const entry of sourceEntries) {
                            appendEntryRow(entry, getExecutiveBudgetAnnualAmount(entry));
                        }
                        for (const object of sourceObjects) appendOfficeObjectRow(object);
                        continue;
                    }
                    for (const category of expenseCategories) {
                        const categoryEntries = sourceEntries.filter(entry => (Number(entry[category.key]) || 0) > 0);
                        if (!categoryEntries.length) continue;
                        const categoryTotal = categoryEntries.reduce(
                            (total, entry) => total + (Number(entry[category.key]) || 0),
                            0
                        );
                        const categoryBalances = new Map(categoryEntries.map(entry => [
                            entry,
                            executiveBudgetEntryBalance(entry, category.key).available
                        ]));
                        const categoryAvailable = [...categoryBalances.values()].reduce((total, balance) => total + balance, 0);
                        const categoryRow = document.createElement("tr");
                        categoryRow.className = "bg-amber-50";
                        categoryRow.innerHTML = `
                            <th colspan="3" class="border-y border-amber-100 px-3 py-2 text-left text-amber-900">${category.code} — ${category.label}</th>
                            <th class="border-y border-amber-100 px-3 py-2 text-right font-mono text-amber-900">${formatCurrency(categoryTotal)}</th>
                            <th class="border-y border-amber-100 px-3 py-2 text-right font-mono text-amber-900">${formatCurrency(categoryAvailable)}</th>
                            <th class="border-y border-amber-100"></th>`;
                        body.appendChild(categoryRow);
                        for (const entry of categoryEntries) {
                            appendEntryRow(entry, Number(entry[category.key]) || 0, category.key, categoryBalances.get(entry));
                        }
                    }
                }
            }
            const displayedCount = entries.length + visibleOfficeObjects.length;
            const totalCount = executiveBudgetEntries.length + officeExpenditureObjects.length;
            count.textContent = `${displayedCount.toLocaleString()} of ${totalCount.toLocaleString()} entries`;
            empty.classList.toggle("hidden", displayedCount > 0);
        }

        function formatCpdoRegister(entry) {
            return getCpdoRegister(entry).indexes.map(index => {
                const adjustments = (index.adjustments || []).map(item => `${item.direction} ${item.date} ${item.description}: ${formatCurrency(item.amount)}`).join(" | ");
                const obligations = (index.obligations || []).map(item => `${item.date}${item.obreNumber ? ` ObRe ${item.obreNumber}` : ""} ${item.description}: ${formatCurrency(item.amount)}`).join(" | ");
                const sourceReference = index.cpdoExcelReference ? `; CPDO Excel ${index.cpdoExcelReference}` : "";
                return `${index.accountCode} ${index.expense} (${index.category}): Appropriation ${formatCurrency(index.appropriation)}${sourceReference}${adjustments ? `; Adjustments ${adjustments}` : ""}${obligations ? `; Obligations ${obligations}` : ""}`;
            }).join(" || ");
        }

        function cpdoInput(field, value, type = "text", attrs = "") {
            return `<input ${attrs} type="${type}" data-cpdo-field="${field}" value="${escapeHTML(value ?? "")}" class="w-full rounded border border-slate-300 p-2 text-xs disabled:bg-slate-100 disabled:text-slate-500">`;
        }

        function createCpdoIndex(index = {}) {
            const card = document.createElement("article");
            card.className = "overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm";
            card.cpdoAdjustments = Array.isArray(index.adjustments) ? index.adjustments : [];
            card.cpdoSource = typeof index.source === "string" ? index.source : "";
            card.cpdoHasQuarterlyPlan = index.quarterlyPlan && typeof index.quarterlyPlan === "object";
            const yearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, cpdoActiveEntry?.fiscalYear || selectedFiscalYear);
            const canEdit = can("obligation.write") && !yearLocked;
            const disabled = canEdit ? "" : "disabled";
            const canEditQuarterlyPlan = can("budget.write") && !yearLocked;
            const planDisabled = canEditQuarterlyPlan ? "" : "disabled";
            const categories = budgetPlanCategories.map(category =>
                `<option value="${category.key}" ${index.category === category.key ? "selected" : ""}>${escapeHTML(category.label)}</option>`).join("");
            const quarterlyPlanInputs = ["Q1", "Q2", "Q3", "Q4"].map(quarter =>
                `<label class="text-[10px] font-semibold text-slate-500">${quarter}<input type="number" min="0" step="0.01" data-cpdo-quarter-plan="${quarter}" value="${escapeHTML(index.quarterlyPlan?.[quarter] ?? "")}" ${planDisabled} class="mt-1 w-full rounded border border-slate-300 p-1.5 text-right font-mono text-xs disabled:bg-slate-100 disabled:text-slate-500"></label>`
            ).join("");
            card.innerHTML = `
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 bg-slate-50 px-4 py-3">
                    <div class="flex items-center gap-3">
                        <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-emerald-100 text-sm font-bold text-emerald-800"><i class="fa-solid fa-list-ol"></i></span>
                        <div><h4 class="text-sm font-bold text-slate-800">Object of Expenditure</h4><p class="text-[11px] text-slate-500">${card.cpdoAdjustments.length} existing adjustment(s) retained in calculations${card.cpdoSource ? " · Imported from workbook" : ""}</p></div>
                    </div>
                    <button type="button" data-cpdo-remove-index class="${canEdit ? "" : "hidden"} rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-700 transition hover:bg-red-50" aria-label="Remove object expenditure"><i class="fa-solid fa-trash-can mr-1"></i>Remove</button>
                </div>
                <div class="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4">
                    <label class="text-xs font-semibold text-slate-600">Account Code${cpdoInput("accountCode", index.accountCode, "text", `maxlength="80" required placeholder="Account code" ${disabled}`)}</label>
                    <label class="text-xs font-semibold text-slate-600">Expense Name${cpdoInput("expense", index.expense, "text", `maxlength="240" required placeholder="Expense name" ${disabled}`)}</label>
                    <label class="text-xs font-semibold text-slate-600">Type of Expenditure<select data-cpdo-field="category" ${disabled} class="w-full rounded border border-slate-300 p-2 text-xs">${categories}</select></label>
                    <label class="text-xs font-semibold text-slate-600">Base Appropriation${cpdoInput("appropriation", index.appropriation, "number", `min="0" step="0.01" required placeholder="0.00" ${disabled}`)}</label>
                    <label class="text-xs font-semibold text-slate-600 sm:col-span-2">CPDO Excel Reference (sheet / row / ID)${cpdoInput("cpdoExcelReference", index.cpdoExcelReference, "text", `maxlength="160" placeholder="Optional source reference" ${disabled}`)}</label>
                </div>
                <div class="border-t border-slate-100 px-4 py-3">
                    <h5 class="text-xs font-bold uppercase tracking-wide text-slate-700">Quarterly Account Budget Plan</h5>
                    <p class="mt-1 text-[11px] text-slate-500">${canEditQuarterlyPlan ? "Optional; planned quarterly amounts must not exceed the adjusted appropriation." : "Quarterly plans are maintained by budget administrators."}</p>
                    <div class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">${quarterlyPlanInputs}</div>
                </div>
                <div class="border-t border-slate-100 px-4 pb-4">
                    <div class="mb-3 flex items-center justify-between gap-2">
                        <div><h5 class="text-xs font-bold uppercase tracking-wide text-slate-700">Obligation Transactions</h5><p class="mt-1 text-[11px] text-slate-500">Enter each dated obligation; monthly totals are calculated from transaction dates.</p></div>
                        <button type="button" data-cpdo-add-obligation class="${canEdit ? "" : "hidden"} shrink-0 rounded-lg bg-brand-600 px-3 py-2 text-xs font-semibold text-white transition hover:bg-brand-700"><i class="fa-solid fa-plus mr-1"></i>Add obligation</button>
                    </div>
                    <div class="overflow-x-auto rounded-lg border border-slate-200"><table class="w-full min-w-[800px] text-xs"><thead class="bg-slate-100 text-slate-600"><tr><th class="p-2.5 text-left">Date</th><th class="p-2.5 text-left">ObRe No.</th><th class="p-2.5 text-left">Description</th><th class="p-2.5 text-right">Obligation</th><th class="w-12"></th></tr></thead><tbody data-cpdo-obligations></tbody></table></div>
                    <div class="mt-3 grid gap-2 sm:grid-cols-4">
                        <div class="rounded-lg bg-slate-50 p-3 text-xs text-slate-500">Adjusted appropriation<strong data-cpdo-adjusted class="mt-1 block font-mono text-sm text-slate-800"></strong></div>
                        <div class="rounded-lg bg-amber-50 p-3 text-xs text-amber-700">Obligation subtotal<strong data-cpdo-subtotal class="mt-1 block font-mono text-sm text-amber-900"></strong></div>
                        <div class="rounded-lg bg-emerald-50 p-3 text-xs text-emerald-700">Remaining balance<strong data-cpdo-balance class="mt-1 block font-mono text-sm text-emerald-900"></strong></div>
                        <div class="rounded-lg bg-blue-50 p-3 text-xs text-blue-700">Monthly obligations<strong data-cpdo-monthly class="mt-1 block font-mono text-xs text-blue-900"></strong></div>
                    </div>
                </div>`;
            const obligationBody = card.querySelector("[data-cpdo-obligations]");
            for (const obligation of index.obligations || []) appendCpdoRow(obligationBody, obligation, canEdit);
            card.querySelector("[data-cpdo-add-obligation]").addEventListener("click", () => {
                appendCpdoRow(obligationBody, {}, true);
                updateCpdoRegisterSummary();
            });
            card.querySelector("[data-cpdo-remove-index]").addEventListener("click", () => {
                card.remove();
                updateCpdoRegisterSummary();
            });
            card.addEventListener("input", updateCpdoRegisterSummary);
            card.addEventListener("change", updateCpdoRegisterSummary);
            document.getElementById("cpdoIndexCards").appendChild(card);
            updateCpdoRegisterSummary();
        }

        function appendCpdoRow(body, data = {}, canEdit = can("obligation.write")) {
            const row = document.createElement("tr");
            row.className = "border-t border-slate-200";
            const common = `class="w-full min-w-24 rounded border border-slate-300 p-1.5 text-xs disabled:bg-slate-100 disabled:text-slate-500" ${canEdit ? "" : "disabled"}`;
            const date = `<input type="date" data-cpdo-field="date" value="${escapeHTML(data.date || "")}" ${common} required>`;
            const description = `<input type="text" data-cpdo-field="description" maxlength="1000" value="${escapeHTML(data.description || "")}" ${common} required>`;
            const amount = `<input type="number" data-cpdo-field="amount" min="0.01" step="0.01" value="${escapeHTML(data.amount ?? "")}" ${common} required>`;
            row.innerHTML = `<td class="p-1">${date}</td><td class="p-1"><input type="text" data-cpdo-field="obreNumber" maxlength="80" value="${escapeHTML(data.obreNumber || "")}" ${common}></td><td class="p-1">${description}</td><td class="p-1">${amount}</td><td class="p-1"><button type="button" class="${canEdit ? "" : "hidden"} text-red-700" aria-label="Remove obligation"><i class="fa-solid fa-trash-can"></i></button></td>`;
            row.querySelector("button").addEventListener("click", () => {
                row.remove();
                updateCpdoRegisterSummary();
            });
            row.addEventListener("input", updateCpdoRegisterSummary);
            row.addEventListener("change", updateCpdoRegisterSummary);
            body.appendChild(row);
        }

        function readCpdoRegisterForm() {
            return [...document.querySelectorAll("#cpdoIndexCards article")].map(card => {
                const value = field => card.querySelector(`[data-cpdo-field="${field}"]`).value;
                const obligations = [...card.querySelectorAll("[data-cpdo-obligations] tr")].map(row => {
                    const get = field => row.querySelector(`[data-cpdo-field="${field}"]`).value;
                    return {
                        date: get("date"),
                        obreNumber: get("obreNumber").trim(),
                        description: get("description").trim(),
                        amount: Number(get("amount"))
                    };
                });
                return {
                    accountCode: value("accountCode").trim(),
                    expense: value("expense").trim(),
                    category: value("category"),
                    appropriation: Number(value("appropriation")),
                    cpdoExcelReference: value("cpdoExcelReference").trim(),
                    adjustments: card.cpdoAdjustments,
                    obligations,
                    ...(() => {
                        const planInputs = [...card.querySelectorAll("[data-cpdo-quarter-plan]")];
                        const quarterlyPlan = Object.fromEntries(planInputs.map(input => [
                            input.dataset.cpdoQuarterPlan,
                            input.value.trim() === "" ? 0 : Number(input.value)
                        ]));
                        const hasPlan = card.cpdoHasQuarterlyPlan || Object.values(quarterlyPlan).some(amount => amount > 0);
                        return hasPlan ? { quarterlyPlan } : {};
                    })(),
                    ...(card.cpdoSource ? { source: card.cpdoSource } : {})
                };
            });
        }

        function updateCpdoRegisterSummary() {
            const indexes = readCpdoRegisterForm();
            const categoryTotals = Object.fromEntries(budgetPlanCategories.map(category => [category.key, 0]));
            for (const [indexNumber, index] of indexes.entries()) {
                const adjusted = getCpdoAdjustedAppropriation(index);
                const subtotal = index.obligations.reduce((sum, item) => sum + (Number(item.amount) || 0), 0);
                const monthly = Array(12).fill(0);
                for (const obligation of index.obligations) {
                    const month = Number(obligation.date.slice(5, 7)) - 1;
                    if (month >= 0 && month < 12) monthly[month] += Number(obligation.amount) || 0;
                }
                const card = document.querySelectorAll("#cpdoIndexCards article")[indexNumber];
                card.querySelector("[data-cpdo-adjusted]").textContent = formatCurrency(adjusted);
                card.querySelector("[data-cpdo-subtotal]").textContent = formatCurrency(subtotal);
                const balanceNode = card.querySelector("[data-cpdo-balance]");
                balanceNode.textContent = formatCurrency(adjusted - subtotal);
                balanceNode.classList.toggle("text-red-700", subtotal > adjusted + 0.005 || adjusted < 0);
                card.querySelector("[data-cpdo-monthly]").textContent = monthly.map((amount, month) => amount > 0 ? `${new Date(2000, month).toLocaleString("en", { month: "short" })} ${formatCurrency(amount)}` : "").filter(Boolean).join(" · ") || "None";
                if (Object.hasOwn(categoryTotals, index.category)) categoryTotals[index.category] += Number(index.appropriation) || 0;
            }
            const summary = document.getElementById("cpdoRegisterSummary");
            summary.textContent = "";
            const canAddIndex = can("obligation.write")
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, cpdoActiveEntry?.fiscalYear || selectedFiscalYear);
            for (const category of budgetPlanCategories) {
                const approved = Number(cpdoActiveEntry?.[category.key]) || 0;
                const amount = categoryTotals[category.key];
                const remaining = approved - amount;
                const panel = document.createElement(canAddIndex ? "button" : "div");
                panel.className = `rounded border p-2 text-left ${remaining < -0.005 ? "border-red-300 bg-red-50" : "border-slate-200 bg-slate-50"}${canAddIndex ? " transition hover:border-brand-400 hover:bg-brand-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 disabled:cursor-not-allowed disabled:opacity-60" : ""}`;
                panel.textContent = `${category.label}: ${formatCurrency(amount)} appropriated · ${formatCurrency(remaining)} available`;
                if (canAddIndex) {
                    panel.type = "button";
                    panel.disabled = remaining <= 0.005;
                    panel.setAttribute("aria-label", `Add a ${category.label} object of expenditure. ${formatCurrency(remaining)} available.`);
                    panel.title = panel.disabled
                        ? "No unappropriated budget is available in this category."
                        : `Add an object of expenditure for ${category.label}.`;
                    panel.addEventListener("click", () => addCpdoIndex(category.key));
                }
                summary.appendChild(panel);
            }
            const invalid = indexes.some(index => {
                const adjusted = getCpdoAdjustedAppropriation(index);
                const quarterlyPlanned = index.quarterlyPlan
                    ? Object.values(index.quarterlyPlan).reduce((sum, amount) => sum + (Number(amount) || 0), 0)
                    : 0;
                return adjusted < -0.005 ||
                    index.obligations.reduce((sum, item) => sum + (Number(item.amount) || 0), 0) > adjusted + 0.005 ||
                    quarterlyPlanned > adjusted + 0.005;
            }) || budgetPlanCategories.some(category => categoryTotals[category.key] - (Number(cpdoActiveEntry?.[category.key]) || 0) > 0.005);
            const validation = document.getElementById("cpdoRegisterValidation");
            validation.textContent = invalid ? "An object has obligations beyond its adjusted appropriation, a negative adjusted balance, or base appropriations above the approved category amount." : "";
            validation.classList.toggle("hidden", !invalid);
            document.getElementById("cpdoRegisterEmpty").classList.toggle("hidden", indexes.length > 0);
        }

        let cpdoActiveEntry = null;

        function addCpdoIndex(categoryKey = budgetPlanCategories[0].key) {
            if (!can("obligation.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, cpdoActiveEntry?.fiscalYear || selectedFiscalYear)) return;
            const category = budgetPlanCategories.find(item => item.key === categoryKey);
            if (!category) return;
            createCpdoIndex({ category: category.key, adjustments: [], obligations: [] });
            const card = document.querySelector("#cpdoIndexCards article:last-child");
            if (card) {
                card.scrollIntoView({ block: "center", behavior: "smooth" });
                card.querySelector('[data-cpdo-field="accountCode"]')?.focus({ preventScroll: true });
            }
        }

        function openCpdoRegister(entryId) {
            if (!can("view.obligations")) return;
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry) {
                alert("This office record is no longer available. Refresh the dashboard and try again.");
                return;
            }
            const yearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
            if (can("obligation.request.create") && !yearLocked) {
                setDashboardView("objectExpenditure");
                document.getElementById("cpdoRegisterEditor").classList.add("hidden");
                document.getElementById("cpdoRegisterOverview").classList.remove("hidden");
                openObligationRequestForm(entry.officeCode);
                document.getElementById("executiveBudgetManagerPanel").scrollIntoView({ block: "start", behavior: "smooth" });
                return;
            }
            if (entry.status !== "POSTED") {
                alert("This AIP is available for editing only after it has been approved.");
                return;
            }
            const canEdit = can("obligation.write") && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
            cpdoActiveEntry = pinEditorEntry(entry);
            document.getElementById("cpdoRegisterProject").textContent = officeNameFor(entry.officeCode) || entry.officeDepartment || "Office";
            document.getElementById("cpdoReadOnlyBadge").classList.toggle("hidden", canEdit);
            document.getElementById("saveCpdoRegister").classList.toggle("hidden", !canEdit);
            document.getElementById("saveCpdoRegisterFooter").classList.toggle("hidden", !canEdit);
            document.getElementById("cpdoIndexHelp").textContent = canEdit
                ? "Select an available expenditure type above to add an object of expenditure. Select it again to add another item."
                : "Account code, object name, expenditure type, and base appropriation.";
            document.getElementById("cpdoRegisterHelp").textContent = canEdit
                ? "Manage account-code objects and dated obligation entries. Budget administrators can also assign optional quarterly plans; actuals are calculated from obligation dates. Existing Add/Less adjustments remain included in appropriation and balance calculations."
                : "Read-only view of office objects, quarterly plans, dated obligations, and calculated balances. ObR requests cannot be changed from this view.";
            document.getElementById("cpdoRegisterValidation").classList.add("hidden");
            const cards = document.getElementById("cpdoIndexCards");
            cards.textContent = "";
            for (const index of getCpdoRegister(entry).indexes) createCpdoIndex(index);
            updateCpdoRegisterSummary();
            setDashboardView("obligation");
            document.getElementById("cpdoRegisterOverview").classList.add("hidden");
            document.getElementById("cpdoRegisterEditor").classList.remove("hidden");
            window.scrollTo({ top: 0, behavior: "smooth" });
        }

        function closeCpdoRegister() {
            document.getElementById("cpdoRegisterEditor").classList.add("hidden");
            document.getElementById("cpdoRegisterOverview").classList.remove("hidden");
            cpdoActiveEntry = null;
            clearPinnedEditor();
            renderCpdoDashboard();
        }

        async function saveCpdoRegister() {
            if (!can("obligation.write") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, cpdoActiveEntry?.fiscalYear || selectedFiscalYear)) return;
            const entry = cpdoActiveEntry;
            if (!entry) {
                alert("The selected office record is no longer available. Refresh the dashboard and try again.");
                return;
            }
            const register = { indexes: readCpdoRegisterForm() };
            const invalid = register.indexes.some(index =>
                !index.accountCode || index.accountCode.length > 80 || !index.expense || index.expense.length > 240 ||
                !budgetPlanCategories.some(category => category.key === index.category) ||
                !Number.isFinite(index.appropriation) || index.appropriation < 0 ||
                index.obligations.some(item => !item.date || !item.description || !Number.isFinite(item.amount) || item.amount <= 0) ||
                (index.quarterlyPlan && Object.values(index.quarterlyPlan).some(amount => !Number.isFinite(amount) || amount < 0)));
            const overspent = register.indexes.some(index => {
                const adjusted = getCpdoAdjustedAppropriation(index);
                const quarterlyPlanned = index.quarterlyPlan
                    ? Object.values(index.quarterlyPlan).reduce((sum, amount) => sum + amount, 0)
                    : 0;
                return adjusted < -0.005 ||
                    index.obligations.reduce((sum, item) => sum + item.amount, 0) > adjusted + 0.005 ||
                    quarterlyPlanned > adjusted + 0.005;
            }) || budgetPlanCategories.some(category =>
                register.indexes.filter(index => index.category === category.key).reduce((sum, index) => sum + index.appropriation, 0) > (Number(entry[category.key]) || 0) + 0.005);
            const validation = document.getElementById("cpdoRegisterValidation");
            if (invalid || overspent) {
                validation.textContent = invalid ? "Complete each object and every entered adjustment or obligation with valid dates and amounts." : "Quarterly plans and obligations must fit within adjusted appropriations, and object appropriations cannot exceed the approved category amount.";
                validation.classList.remove("hidden");
                validation.scrollIntoView({ block: "center", behavior: "smooth" });
                return;
            }
            const button = document.getElementById("saveCpdoRegister");
            const candidate = { ...(editorLoadedEntry || entry), cpdoRegister: register };
            button.disabled = true;
            try {
                await performEntryWrite({
                    mine: candidate,
                    baseRevision: editorBaseRevision,
                    attempt: baseRevision => saveCpdoRegisterEntry(entry.id, register, baseRevision),
                    applied: async (result) => {
                        closeCpdoRegister();
                        renderLedgerTable();
                        renderCpdoDashboard();
                    },
                    rebase: () => openCpdoRegister(entry.id),
                    report: (exception) => {
                        validation.textContent = exception.message;
                        validation.classList.remove("hidden");
                    }
                });
            } finally {
                button.disabled = false;
            }
        }

        function emptyPhysicalIndicator() {
            return {
                label: "",
                Q1: { target: "", actual: "" },
                Q2: { target: "", actual: "" },
                Q3: { target: "", actual: "" },
                Q4: { target: "", actual: "" }
            };
        }

        function readPhysicalPerformanceIndicators() {
            return [...document.querySelectorAll("#physicalPerformanceRows tr[data-physical-indicator]")].map(row => {
                const indicator = { label: row.querySelector("[data-indicator-label]").value.trim() };
                for (const quarter of QUARTERS) {
                    indicator[quarter] = {};
                    for (const field of ["target", "actual"]) {
                        const input = row.querySelector(`[data-indicator-quarter="${quarter}"][data-indicator-field="${field}"]`);
                        indicator[quarter][field] = input.value;
                    }
                }
                return indicator;
            }).filter(indicator => indicator.label || QUARTERS.some(quarter =>
                indicator[quarter].target.trim() || indicator[quarter].actual.trim()));
        }

        function readPhysicalPerformanceForm() {
            const physical = emptyPhysicalPerformance();
            const indicators = readPhysicalPerformanceIndicators();
            for (const indicator of indicators) {
                for (const quarter of QUARTERS) {
                    physical[quarter].target = aggregatePhysicalValues([
                        physical[quarter].target,
                        indicator[quarter].target
                    ]);
                    physical[quarter].actual = aggregatePhysicalValues([
                        physical[quarter].actual,
                        indicator[quarter].actual
                    ]);
                }
            }
            physical.indicators = indicators;
            physical.remarks = document.getElementById("physicalPerformanceRemarks").value.trim();
            return physical;
        }

        function renderPhysicalPerformanceIndicators(indicators, canEdit, fiscalYear) {
            const body = document.getElementById("physicalPerformanceRows");
            body.textContent = "";
            for (const [index, indicator] of indicators.entries()) {
                const row = document.createElement("tr");
                row.dataset.physicalIndicator = "true";
                row.className = "align-top";
                const labelCell = document.createElement("th");
                labelCell.className = "border border-slate-200 p-2 text-left";
                const labelWrap = document.createElement("div");
                labelWrap.className = "flex min-w-40 items-start gap-1";
                const labelInput = document.createElement("input");
                labelInput.type = "text";
                labelInput.maxLength = 500;
                labelInput.placeholder = "Enter performance indicator";
                labelInput.value = indicator.label;
                labelInput.dataset.indicatorLabel = "true";
                const hasLockedValues = QUARTERS.some(quarter =>
                    isPhysicalPerformanceQuarterLocked(fiscalYear, quarter)
                    && ["target", "actual"].some(field => String(indicator[quarter][field] ?? "").trim()));
                labelInput.disabled = !canEdit || hasLockedValues;
                if (hasLockedValues) labelInput.title = "The indicator name is locked because it has recorded values in a closed quarter.";
                labelInput.className = "min-w-0 flex-1 rounded border border-slate-300 p-1.5 text-xs font-normal disabled:bg-slate-100 disabled:text-slate-500";
                labelWrap.appendChild(labelInput);
                if (canEdit && !hasLockedValues) {
                    const remove = document.createElement("button");
                    remove.type = "button";
                    remove.textContent = "Remove";
                    remove.className = "rounded border border-rose-200 px-1.5 py-1 text-[9px] font-semibold text-rose-700 hover:bg-rose-50";
                    remove.setAttribute("aria-label", `Remove performance indicator ${index + 1}`);
                    remove.addEventListener("click", () => {
                        row.remove();
                        document.getElementById("addPhysicalPerformanceIndicator").disabled =
                            body.querySelectorAll("tr[data-physical-indicator]").length >= 30;
                        updatePhysicalPerformanceRows();
                    });
                    labelWrap.appendChild(remove);
                }
                labelCell.appendChild(labelWrap);
                row.appendChild(labelCell);

                for (const field of ["target", "actual"]) {
                    for (const quarter of QUARTERS) {
                        const cell = document.createElement("td");
                        cell.className = "border border-slate-200 p-2";
                        const input = document.createElement("input");
                        input.type = "text";
                        input.maxLength = 500;
                        input.value = String(indicator[quarter][field] ?? "");
                        input.dataset.indicatorQuarter = quarter;
                        input.dataset.indicatorField = field;
                        const quarterLocked = isPhysicalPerformanceQuarterLocked(fiscalYear, quarter);
                        input.disabled = !canEdit || quarterLocked;
                        if (quarterLocked) input.title = `${quarter} is locked after its three-month period.`;
                        input.setAttribute("aria-label", `${indicator.label || `Indicator ${index + 1}`} ${quarter} ${field}`);
                        input.className = "w-full min-w-20 rounded border border-slate-300 p-1.5 text-right font-mono disabled:bg-slate-100 disabled:text-slate-500";
                        cell.appendChild(input);
                        row.appendChild(cell);
                    }
                    const totalCell = document.createElement("td");
                    totalCell.className = "border border-slate-200 p-2 text-right font-mono";
                    totalCell.dataset.indicatorTotal = field;
                    totalCell.textContent = aggregatePhysicalValues(QUARTERS.map(quarter => indicator[quarter][field]));
                    row.appendChild(totalCell);
                }
                const variance = document.createElement("td");
                variance.className = "border border-slate-200 p-2 text-right font-mono";
                variance.dataset.indicatorVariance = "true";
                const targetTotal = sumPhysicalValues(QUARTERS.map(quarter => indicator[quarter].target));
                const actualTotal = sumPhysicalValues(QUARTERS.map(quarter => indicator[quarter].actual));
                variance.textContent = targetTotal !== null && actualTotal !== null
                    ? String(targetTotal - actualTotal)
                    : "—";
                row.appendChild(variance);
                body.appendChild(row);
            }
        }

        function updatePhysicalPerformanceRows(unit) {
            const rows = [...document.querySelectorAll("#physicalPerformanceRows tr[data-physical-indicator]")];
            const indicators = readPhysicalPerformanceIndicators();
            for (const row of rows) {
                for (const field of ["target", "actual"]) {
                    const values = QUARTERS.map(quarter =>
                        row.querySelector(`[data-indicator-quarter="${quarter}"][data-indicator-field="${field}"]`).value);
                    row.querySelector(`[data-indicator-total="${field}"]`).textContent = aggregatePhysicalValues(values);
                }
                const target = sumPhysicalValues(QUARTERS.map(quarter =>
                    row.querySelector(`[data-indicator-quarter="${quarter}"][data-indicator-field="target"]`).value));
                const actual = sumPhysicalValues(QUARTERS.map(quarter =>
                    row.querySelector(`[data-indicator-quarter="${quarter}"][data-indicator-field="actual"]`).value));
                row.querySelector("[data-indicator-variance]").textContent =
                    target !== null && actual !== null ? String(target - actual) : "—";
            }
            const physical = {
                ...Object.fromEntries(QUARTERS.map(quarter => [quarter, {
                    target: aggregatePhysicalValues(indicators.map(indicator => indicator[quarter].target)),
                    actual: aggregatePhysicalValues(indicators.map(indicator => indicator[quarter].actual))
                }])),
                indicators,
                remarks: document.getElementById("physicalPerformanceRemarks").value.trim()
            };
            updatePhysicalPerformanceSummary(physical, unit || "");
        }

        function updatePhysicalPerformanceSummary(physical, unit) {
            const targetValues = QUARTERS.flatMap(quarter => physical.indicators.map(indicator => indicator[quarter].target));
            const actualValues = QUARTERS.flatMap(quarter => physical.indicators.map(indicator => indicator[quarter].actual));
            const target = sumPhysicalValues(targetValues);
            const actual = sumPhysicalValues(actualValues);
            const targetTotal = aggregatePhysicalValues(targetValues);
            const actualTotal = aggregatePhysicalValues(actualValues);
            document.getElementById("annualPhysicalTarget").textContent = targetTotal === ""
                ? "—"
                : `${targetTotal} ${unit}`.trim();
            document.getElementById("annualPhysicalActual").textContent = actualTotal === ""
                ? "—"
                : `${actualTotal} ${unit}`.trim();
            document.getElementById("annualPhysicalVariance").textContent =
                target !== null && actual !== null ? `${target - actual} ${unit}`.trim() : "—";
        }

        function getPhysicalPerformanceAddEntries() {
            if (!can("aip.physical.performance")) return [];
            return aipEntries.filter(entry => {
                const year = Number(entry.fiscalYear || selectedFiscalYear);
                return entry.status === "POSTED"
                    && year === Number(selectedFiscalYear)
                    && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, year);
            });
        }

        function openPhysicalPerformanceAddModal() {
            const candidates = getPhysicalPerformanceAddEntries();
            const officeSelect = document.getElementById("physicalPerformanceAddOffice");
            const projectSelect = document.getElementById("physicalPerformanceAddProject");
            const continueButton = document.getElementById("physicalPerformanceAddContinue");
            const officeOptions = new Map();
            for (const entry of candidates) {
                const key = entryOfficeKey(entry);
                if (!key || officeOptions.has(key)) continue;
                officeOptions.set(
                    key,
                    String(entry.officeDepartment || "").trim() || officeNameFor(entry.officeCode) || key
                );
            }
            const officeLabels = new Map();
            for (const label of officeOptions.values()) {
                officeLabels.set(label, (officeLabels.get(label) || 0) + 1);
            }

            officeSelect.replaceChildren(new Option(
                officeOptions.size ? "Choose an office" : "No eligible offices",
                ""
            ));
            for (const [key, label] of [...officeOptions.entries()].sort((left, right) =>
                compareOfficeNames(left[1], right[1]))) {
                const displayLabel = officeLabels.get(label) > 1 ? `${label} (${key})` : label;
                officeSelect.add(new Option(displayLabel, key));
            }
            officeSelect.disabled = officeOptions.size === 0;
            projectSelect.replaceChildren(new Option("Choose an office first", ""));
            projectSelect.disabled = true;
            continueButton.disabled = true;
            const error = document.getElementById("physicalPerformanceAddError");
            error.textContent = "";
            error.classList.add("hidden");
            document.getElementById("physicalPerformanceAddModal").classList.remove("hidden");
        }

        function updatePhysicalPerformanceAddProjects() {
            const officeSelect = document.getElementById("physicalPerformanceAddOffice");
            const projectSelect = document.getElementById("physicalPerformanceAddProject");
            const officeKey = officeSelect.value;
            const entries = getPhysicalPerformanceAddEntries()
                .filter(entry => entryOfficeKey(entry) === officeKey)
                .sort(compareAipEntriesByOffice);
            projectSelect.replaceChildren(new Option(
                officeKey ? (entries.length ? "Choose a PPA" : "No eligible PPAs for this office") : "Choose an office first",
                ""
            ));
            for (const entry of entries) {
                const label = [entry.aipRefCode, entry.ppaDescription].filter(Boolean).join(" — ");
                projectSelect.add(new Option(label || "Untitled PPA", String(entry.id)));
            }
            projectSelect.disabled = !officeKey || entries.length === 0;
            updatePhysicalPerformanceAddSelection();
        }

        function updatePhysicalPerformanceAddSelection() {
            const projectId = document.getElementById("physicalPerformanceAddProject").value;
            document.getElementById("physicalPerformanceAddContinue").disabled = !projectId
                || !getPhysicalPerformanceAddEntries().some(entry => String(entry.id) === projectId);
        }

        function closePhysicalPerformanceAddModal() {
            document.getElementById("physicalPerformanceAddModal").classList.add("hidden");
        }

        function addPhysicalPerformanceForSelectedProject() {
            const projectId = document.getElementById("physicalPerformanceAddProject").value;
            const entry = getPhysicalPerformanceAddEntries().find(item => String(item.id) === projectId);
            if (!entry) {
                const error = document.getElementById("physicalPerformanceAddError");
                error.textContent = "Choose an eligible PPA before continuing.";
                error.classList.remove("hidden");
                return;
            }
            closePhysicalPerformanceAddModal();
            openBudgetPerformance(entry.id);
        }

        function openBudgetPerformance(entryId) {
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry) return;
            pinEditorEntry(entry);

            const physicalMetadata = getPhysicalPerformanceMetadata(entry);
            const yearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
            const canEditPhysicalPerformance = can("aip.physical.performance") && entry.status === "POSTED" && !yearLocked;
            const physicalBody = document.getElementById("physicalPerformanceRows");
            physicalBody.textContent = "";
            document.getElementById("budgetPerformanceTitle").textContent = `Physical Performance — FY ${entry.fiscalYear || selectedFiscalYear}`;
            document.getElementById("budgetPerformanceProject").textContent = `${entry.aipRefCode} — ${entry.ppaDescription}`;
            document.getElementById("physicalPerformanceUnit").textContent = `Enter quarterly targets and actual outputs as text (${entry.outputUnit || "unit not specified"}). Numeric totals and variance are calculated when possible; each quarter locks after its three-month period.`;
            document.getElementById("physicalPerformanceRemarks").value = physicalMetadata.remarks;
            document.getElementById("physicalPerformanceRemarks").disabled = !canEditPhysicalPerformance;
            document.getElementById("physicalPerformanceRemarks").classList.toggle("bg-slate-100", !canEditPhysicalPerformance);
            const physicalQuarterNames = {
                Q1: "1st Quarter",
                Q2: "2nd Quarter",
                Q3: "3rd Quarter",
                Q4: "4th Quarter"
            };
            document.querySelectorAll("[data-physical-quarter-label]").forEach(header => {
                const quarter = header.dataset.physicalQuarterLabel;
                const locked = isPhysicalPerformanceQuarterLocked(entry.fiscalYear || selectedFiscalYear, quarter);
                header.textContent = `${physicalQuarterNames[quarter]}${locked ? " (Locked)" : ""}`;
            });
            const addIndicatorButton = document.getElementById("addPhysicalPerformanceIndicator");
            addIndicatorButton.classList.toggle("hidden", !canEditPhysicalPerformance);
            const physicalIndicators = getEditablePhysicalIndicators(entry);
            renderPhysicalPerformanceIndicators(physicalIndicators, canEditPhysicalPerformance, entry.fiscalYear || selectedFiscalYear);
            addIndicatorButton.disabled = physicalIndicators.length >= 30;
            addIndicatorButton.onclick = () => {
                const current = readPhysicalPerformanceIndicators();
                if (current.length >= 30) return;
                current.push(emptyPhysicalIndicator());
                renderPhysicalPerformanceIndicators(current, canEditPhysicalPerformance, entry.fiscalYear || selectedFiscalYear);
                addIndicatorButton.disabled = current.length >= 30;
                updatePhysicalPerformanceRows(entry.outputUnit || "");
            };
            updatePhysicalPerformanceRows(entry.outputUnit || "");
            physicalBody.oninput = () => updatePhysicalPerformanceRows(entry.outputUnit || "");
            physicalBody.onchange = () => updatePhysicalPerformanceRows(entry.outputUnit || "");
            document.getElementById("physicalPerformanceRemarks").oninput = () => updatePhysicalPerformanceRows(entry.outputUnit || "");
            document.getElementById("physicalPerformanceValidation").classList.add("hidden");
            const saveButton = document.getElementById("saveBudgetPerformance");
            saveButton.classList.toggle("hidden", !canEditPhysicalPerformance);
            document.getElementById("budgetPerformanceModal").dataset.entryId = entryId;
            document.getElementById("budgetPerformanceModal").classList.remove("hidden");
        }

        function closeBudgetPerformanceModal() {
            document.getElementById("budgetPerformanceModal").classList.add("hidden");
            clearPinnedEditor();
        }

        function openAdminRemark(entryId) {
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry) return;
            pinEditorEntry(entry);

            const canEdit = can("aip.remarks")
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
            document.getElementById("adminRemarkProject").textContent = `${entry.aipRefCode} — ${entry.ppaDescription}`;
            document.getElementById("adminRemarkAccess").textContent = canEdit
                ? "This remark is visible to the encoder assigned to this AIP entry."
                : "This remark was added by an administrator or office administrator for this AIP entry.";
            document.getElementById("adminRemarkText").value = String(entry.adminRemarks || "");
            document.getElementById("adminRemarkText").readOnly = !canEdit;
            document.getElementById("adminRemarkText").classList.toggle("bg-slate-100", !canEdit);
            document.getElementById("saveAdminRemark").classList.toggle("hidden", !canEdit);
            document.getElementById("adminRemarkError").classList.add("hidden");
            document.getElementById("adminRemarkModal").dataset.entryId = entryId;
            document.getElementById("adminRemarkModal").classList.remove("hidden");
        }

        function closeAdminRemarkModal() {
            document.getElementById("adminRemarkModal").classList.add("hidden");
            clearPinnedEditor();
        }

        async function saveAdminRemark(event) {
            event.preventDefault();
            const modal = document.getElementById("adminRemarkModal");
            const entryId = modal.dataset.entryId;
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry || !can("aip.remarks")
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear)) return;

            const remark = document.getElementById("adminRemarkText").value.trim();
            const candidate = { ...(editorLoadedEntry || entry), adminRemarks: remark };
            const button = document.getElementById("saveAdminRemark");
            const error = document.getElementById("adminRemarkError");
            button.disabled = true;
            error.classList.add("hidden");
            try {
                await performEntryWrite({
                    mine: candidate,
                    baseRevision: editorBaseRevision,
                    attempt: baseRevision => saveEntry(candidate, baseRevision),
                    applied: async () => {
                        closeAdminRemarkModal();
                        renderLedgerTable();
                    },
                    rebase: () => openAdminRemark(entryId),
                    report: (exception) => {
                        error.textContent = exception.message;
                        error.classList.remove("hidden");
                    }
                });
            } finally {
                button.disabled = false;
            }
        }

        async function saveBudgetPerformance(event) {
            event.preventDefault();
            const modal = document.getElementById("budgetPerformanceModal");
            const entryId = modal.dataset.entryId;
            const entry = aipEntries.find(item => item.id === entryId);
            const validation = document.getElementById("physicalPerformanceValidation");
            if (!entry || !can("aip.physical.performance") || entry.status !== "POSTED") return;
            const physicalPerformance = readPhysicalPerformanceForm();
            if (physicalPerformance.indicators.some(indicator => !indicator.label)) {
                validation.textContent = "Enter a name for each physical performance indicator that has target or actual values.";
                validation.classList.remove("hidden");
                return;
            }
            if (fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear)) {
                notify("Old fiscal years are view-only; performance updates cannot be saved.", "error");
                return;
            }
            const loaded = editorLoadedEntry || entry;
            validation.classList.add("hidden");
            const candidate = { ...loaded, physicalPerformance };
            const button = document.getElementById("saveBudgetPerformance");
            button.disabled = true;
            try {
                await performEntryWrite({
                    mine: candidate,
                    baseRevision: editorBaseRevision,
                    attempt: baseRevision => saveEntry(candidate, baseRevision),
                    applied: async () => {
                        closeBudgetPerformanceModal();
                        renderLedgerTable();
                        renderMetrics();
                    },
                    rebase: () => openBudgetPerformance(entryId),
                    report: (exception) => {
                        validation.textContent = exception.message;
                        validation.classList.remove("hidden");
                    }
                });
            } finally {
                button.disabled = false;
            }
        }

        function setDashboardOverviewMode(mode) {
            if (mode !== "aip" && mode !== "budget") return;
            if (mode === "budget" && !can("view.budget.objects")) return;
            dashboardOverviewMode = mode;
            renderMetrics();
        }

        function setDashboardSpaUtilizationPeriod(period) {
            if (period !== "annual" && period !== "quarterly") return;
            dashboardSpaUtilizationPeriod = period;
            document.querySelectorAll("[data-spa-utilization-period]").forEach(button => {
                const selected = button.dataset.spaUtilizationPeriod === period;
                button.setAttribute("aria-pressed", selected ? "true" : "false");
                button.classList.toggle("bg-white", selected);
                button.classList.toggle("text-brand-700", selected);
                button.classList.toggle("shadow-sm", selected);
                button.classList.toggle("text-slate-600", !selected);
            });
            renderMetrics();
        }

        function getDashboardBudgetEntries() {
            const filters = currentLedgerFilters();
            const search = String(filters.search || "").trim().toLocaleLowerCase();
            return executiveBudgetEntries.filter(entry => {
                if (filters.department !== "ALL"
                    && String(entry.officeCode || "") !== String(filters.department)) return false;
                if (filters.funding !== "ALL"
                    && displayFundingSource(entry.fundingSource) !== displayFundingSource(filters.funding)) return false;
                if (!search) return true;
                return [
                    entry.aipRefCode,
                    entry.description,
                    entry.office,
                    entry.accountCode,
                    entry.fundingSource
                ].some(value => String(value || "").toLocaleLowerCase().includes(search));
            });
        }

        function getExecutiveBudgetOverviewData(entries, monitoredEntries = getFilteredData()) {
            const categoryTotals = budgetPlanCategories.map(category =>
                entries.reduce((sum, entry) => sum + (Number(entry[category.key]) || 0), 0));
            const specialPurposeFunds = [
                { label: "20% Development Fund", source: "20% Development Fund" },
                { label: "LDRRMF", source: "LDRRMF (5% Calamity)" },
                { label: "GAD", source: "GAD Fund" },
                { label: "Other SPAs", source: "Other Special Purpose Appropriation" }
            ];
            const specialPurposeAllocations = specialPurposeFunds.map(fund =>
                entries.reduce((sum, entry) =>
                    sum + (displayFundingSource(entry.fundingSource) === fund.source
                        ? Number(entry.specialPurposeAmount) || 0
                        : 0), 0));
            const monitoredByFund = new Map(specialPurposeFunds.map(fund => [
                fund.source,
                { quarterlyObligated: [0, 0, 0, 0] }
            ]));
            for (const entry of monitoredEntries) {
                if (!entry || entry.status !== "POSTED") continue;
                const monitoredFund = monitoredByFund.get(displayFundingSource(entry.fundingSource));
                if (!monitoredFund) continue;
                const performance = getBudgetPerformance(entry);
                for (const [index, quarter] of QUARTERS.entries()) {
                    monitoredFund.quarterlyObligated[index] += Number(performance[quarter].obligated) || 0;
                }
            }
            const utilizationFundOrder = ["GAD Fund", "20% Development Fund", "LDRRMF (5% Calamity)"];
            const specialPurposeUtilizationFunds = specialPurposeFunds
                .filter(fund => utilizationFundOrder.includes(fund.source))
                .sort((left, right) => utilizationFundOrder.indexOf(left.source) - utilizationFundOrder.indexOf(right.source))
                .map(fund => {
                    const fundIndex = specialPurposeFunds.findIndex(item => item.source === fund.source);
                    const annualBudget = specialPurposeAllocations[fundIndex];
                    const quarterlyObligated = monitoredByFund.get(fund.source).quarterlyObligated;
                    let cumulativeObligated = 0;
                    const quarterlyCumulativeObligated = [];
                    const quarterlyCumulativeUtilization = quarterlyObligated.map(amount => {
                        cumulativeObligated += amount;
                        quarterlyCumulativeObligated.push(cumulativeObligated);
                        return annualBudget > 0 ? cumulativeObligated / annualBudget * 100 : null;
                    });
                    const annualObligated = quarterlyObligated.reduce((sum, amount) => sum + amount, 0);
                    return {
                        ...fund,
                        annualBudget,
                        quarterlyObligated,
                        quarterlyCumulativeObligated,
                        quarterlyCumulativeUtilization,
                        annualObligated,
                        annualUtilization: annualBudget > 0 ? annualObligated / annualBudget * 100 : null
                    };
                });
            const specialPurposeTotal = entries.reduce((sum, entry) =>
                sum + (independentSpaSources.has(displayFundingSource(entry.fundingSource))
                    ? Number(entry.specialPurposeAmount) || 0
                    : 0), 0);
            const total = categoryTotals.reduce((sum, amount) => sum + amount, specialPurposeTotal);
            const budgetAugmentation = entries.reduce((sum, entry) =>
                sum + (displayFundingSource(entry.fundingSource) === "Budget Augmentation"
                    ? getExecutiveBudgetAnnualAmount(entry)
                    : 0), 0);
            const approvedRequests = obligationRequests.filter(request =>
                ["APPROVED", "DISBURSED"].includes(String(request.status || "").toUpperCase())
                && request.budgetBasis !== "AIP_REGISTER");
            const indexedObligations = executiveBudgetIndexObligationRecords(
                approvedRequests,
                entries.flatMap(entry => entry.expenditureIndexes || [])
            );
            const utilization = [
                ...budgetPlanCategories.map((category, index) => ({
                    label: category.label,
                    budget: categoryTotals[index],
                    obligated: indexedObligations
                        .filter(record => record.category === category.key)
                        .reduce((sum, record) => sum + record.amount, 0)
                })),
                {
                    label: "Special Purpose Appropriations",
                    budget: specialPurposeTotal,
                    obligated: indexedObligations
                        .filter(record => record.category === "specialPurposeAmount")
                        .reduce((sum, record) => sum + record.amount, 0)
                }
            ];
            return {
                mode: "budget",
                entries,
                total,
                count: entries.length,
                categoryTotals,
                specialPurposeTotal,
                specialPurposeFunds,
                specialPurposeAllocations,
                specialPurposeUtilizationFunds,
                budgetAugmentation,
                allocationLabels: [...budgetPlanCategories.map(category => category.label), "Special Purpose Appropriations"],
                allocations: [...categoryTotals, specialPurposeTotal],
                utilization
            };
        }

        function getAipOverviewData(entries) {
            const utilization = getBudgetUtilization(entries, budgetPlanCategories);
            const categoryTotals = utilization.map(item => item.budget);
            return {
                mode: "aip",
                entries,
                total: categoryTotals.reduce((sum, amount) => sum + amount, 0),
                count: entries.length,
                categoryTotals,
                utilization,
                allocationLabels: budgetPlanCategories.map(category => category.label),
                allocations: categoryTotals
            };
        }

        function updateDashboardOverviewToggle() {
            const budgetButton = document.getElementById("dashboardOverviewBudgetButton");
            if (budgetButton) budgetButton.classList.toggle("hidden", !can("view.budget.objects"));
            if (!can("view.budget.objects") && dashboardOverviewMode === "budget") {
                dashboardOverviewMode = "aip";
            }
            document.querySelectorAll("[data-overview-mode]").forEach(button => {
                const selected = button.dataset.overviewMode === dashboardOverviewMode;
                button.setAttribute("aria-pressed", selected ? "true" : "false");
                button.classList.toggle("bg-white", selected);
                button.classList.toggle("text-brand-700", selected);
                button.classList.toggle("shadow-sm", selected);
                button.classList.toggle("text-slate-600", !selected);
            });
        }

        function renderMetrics() {
            updateDashboardOverviewToggle();
            const budgetMode = dashboardOverviewMode === "budget";
            const postedEntries = getFilteredData().filter(entry => entry.status === "POSTED");
            const budgetEntries = budgetMode ? getDashboardBudgetEntries() : [];
            const overview = budgetMode
                ? getExecutiveBudgetOverviewData(budgetEntries, postedEntries)
                : getAipOverviewData(postedEntries);
            const categoryTotals = overview.categoryTotals;
            const totalAdaptation = budgetMode ? 0 : postedEntries.reduce((sum, entry) => sum + (Number(entry.ccAdaptation) || 0), 0);
            const totalMitigation = budgetMode ? 0 : postedEntries.reduce((sum, entry) => sum + (Number(entry.ccMitigation) || 0), 0);
            const totalClimateExpenditure = totalAdaptation + totalMitigation;
            const climateShare = overview.total > 0 ? totalClimateExpenditure / overview.total * 100 : 0;
            const augmentationShare = overview.total > 0
                ? (Number(overview.budgetAugmentation) || 0) / overview.total * 100
                : 0;

            document.getElementById("metricTotalBudgetLabel").textContent = budgetMode ? "Total Executive Budget" : "Total AIP Budget";
            document.getElementById("metricTotalBudget").textContent = formatCurrency(overview.total);
            document.getElementById("metricPostedCount").textContent = overview.count;
            document.getElementById("metricCountLabel").textContent = budgetMode
                ? "Executive Budget entries"
                : "Approved / Posted PPAs";

            document.getElementById("metricPS").textContent = formatCurrency(categoryTotals[0]);
            document.getElementById("metricMOOE").textContent = formatCurrency(categoryTotals[1]);
            document.getElementById("metricFE").textContent = formatCurrency(categoryTotals[2]);
            document.getElementById("metricCO").textContent = formatCurrency(categoryTotals[3]);

            document.getElementById("metricClimateLabel").textContent = budgetMode
                ? "Special Purpose Appropriations"
                : "Climate Expenditure";
            document.getElementById("metricClimateIcon").className = budgetMode
                ? "fa-solid fa-layer-group text-lg"
                : "fa-solid fa-cloud-sun-rain text-lg";
            document.getElementById("metricCCTotal").textContent = formatCurrency(
                budgetMode ? overview.specialPurposeTotal : totalClimateExpenditure
            );
            document.getElementById("metricCCAdapt").textContent = formatCurrency(totalAdaptation);
            document.getElementById("metricCCMitig").textContent = formatCurrency(totalMitigation);
            document.getElementById("metricCCAdaptItem").classList.toggle("hidden", budgetMode);
            document.getElementById("metricCCMitigItem").classList.toggle("hidden", budgetMode);
            document.getElementById("metricSpecialPurposeNote").classList.toggle("hidden", !budgetMode);

            document.getElementById("metricCCPercentLabel").textContent = budgetMode
                ? "Budget Augmentation"
                : "CC Tagging Ratio";
            document.getElementById("metricCCPercentIcon").className = budgetMode
                ? "fa-solid fa-arrow-trend-up text-lg"
                : "fa-solid fa-percent text-lg";
            document.getElementById("metricCCPercent").textContent = budgetMode
                ? formatCurrency(overview.budgetAugmentation)
                : `${climateShare.toFixed(1)}%`;
            document.getElementById("metricCCPercentSuffix").textContent = budgetMode
                ? `${augmentationShare.toFixed(1)}% of Executive Budget`
                : "of total AIP budget";
            document.getElementById("metricProgressBar").style.width =
                `${Math.min(budgetMode ? augmentationShare : climateShare, 100)}%`;
            document.getElementById("metricProgressBar").classList.toggle("bg-amber-500", budgetMode);
            document.getElementById("metricProgressBar").classList.toggle("bg-teal-600", !budgetMode);

            document.getElementById("visualReportDescription").textContent = budgetMode
                ? "Executive Budget allocations and indexed obligations by expenditure type, with a separate breakdown of Special Purpose Appropriations."
                : "AIP Matrix allocations and registered obligations by expenditure type.";
            document.getElementById("specialPurposeChartPanel").classList.toggle("hidden", !budgetMode);
            document.getElementById("allocationChartTitle").textContent = budgetMode
                ? "Executive Budget allocation"
                : "AIP Matrix allocation";
            document.getElementById("utilizationChartTitle").textContent = budgetMode
                ? "Executive Budget utilization by expenditure type"
                : "AIP utilization by expenditure type";
            document.getElementById("allocationChart").setAttribute(
                "aria-label",
                budgetMode
                    ? "Doughnut chart of Executive Budget allocation by expenditure type and special purpose appropriations"
                    : "Doughnut chart of approved AIP Matrix amounts by PS, MOOE, FE, and CO"
            );
            document.getElementById("utilizationChart").setAttribute(
                "aria-label",
                budgetMode
                    ? "Horizontal bar chart comparing Executive Budget allocation and indexed obligations by expenditure type"
                    : "Horizontal bar chart comparing AIP Matrix allocations and obligations by expenditure type"
            );
            updateDashboardCharts(overview);
        }

        function updateDashboardCharts(overview = null) {
            if (typeof Chart === "undefined") return;
            const chartData = overview || (dashboardOverviewMode === "budget"
                ? getExecutiveBudgetOverviewData(
                    getDashboardBudgetEntries(),
                    getFilteredData().filter(entry => entry.status === "POSTED")
                )
                : getAipOverviewData(getFilteredData().filter(entry => entry.status === "POSTED")));
            const dark = document.documentElement.dataset.theme === "dark";
            const textColor = dark ? "#c9d5e6" : "#475569";
            const gridColor = dark ? "#24304a" : "#e2e8f0";
            const allocationCanvas = document.getElementById("allocationChart");
            const utilizationCanvas = document.getElementById("utilizationChart");
            const budgetLabel = chartData.mode === "budget" ? "Executive Budget" : "AIP Matrix";
            const colors = ["#1c2a4a", "#4a5d8c", "#dd9314", "#009f6c", "#0ea5a4"];
            const syncChartSize = chart => {
                const frame = chart?.canvas?.parentElement;
                if (!chart || !frame) return;
                const width = Math.floor(frame.clientWidth);
                const height = Math.floor(frame.clientHeight);
                if (width > 0 && height > 0 && (chart.width !== width || chart.height !== height)) {
                    chart.resize(width, height);
                }
            };

            if (!allocationChart) {
                allocationChart = new Chart(allocationCanvas, {
                    type: "doughnut",
                    data: {
                        labels: chartData.allocationLabels,
                        datasets: [{ data: chartData.allocations, backgroundColor: colors.slice(0, chartData.allocations.length), borderColor: dark ? "#0f172b" : "#ffffff", borderWidth: 3, hoverOffset: 5 }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        radius: "86%",
                        cutout: "58%",
                        plugins: {
                            legend: { position: "bottom", labels: { color: textColor, usePointStyle: true, boxWidth: 8, padding: 14, font: { size: 11 } } },
                            tooltip: { callbacks: { label: context => `${context.label}: ${formatCurrency(context.raw)}` } }
                        }
                    }
                });
            } else {
                allocationChart.data.labels = chartData.allocationLabels;
                allocationChart.data.datasets[0].data = chartData.allocations;
                allocationChart.data.datasets[0].backgroundColor = colors.slice(0, chartData.allocations.length);
                allocationChart.data.datasets[0].borderColor = dark ? "#0f172b" : "#ffffff";
                allocationChart.options.plugins.legend.labels.color = textColor;
                allocationChart.update();
            }

            if (!utilizationChart) {
                utilizationChart = new Chart(utilizationCanvas, {
                    type: "bar",
                    data: {
                        labels: chartData.utilization.map(item => item.label),
                        datasets: [
                            { label: budgetLabel, data: chartData.utilization.map(item => item.budget), backgroundColor: "#4a5d8c", borderRadius: 4, barThickness: 16 },
                            { label: "Obligated", data: chartData.utilization.map(item => item.obligated), backgroundColor: "#009f6c", borderRadius: 4, barThickness: 16 }
                        ]
                    },
                    options: {
                        indexAxis: "y",
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: { position: "bottom", labels: { color: textColor, usePointStyle: true, boxWidth: 8, padding: 16, font: { size: 11 } } },
                            tooltip: { callbacks: { label: context => {
                                const budget = Number(context.chart.data.datasets[0].data[context.dataIndex]) || 0;
                                const percent = context.dataset.label === "Obligated" && budget > 0
                                    ? ` (${((context.raw / budget) * 100).toFixed(1)}%)`
                                    : "";
                                return `${context.dataset.label}: ${formatCurrency(context.raw)}${percent}`;
                            } } }
                        },
                        scales: {
                            x: { beginAtZero: true, ticks: { color: textColor, callback: value => formatCurrency(value) }, grid: { color: gridColor } },
                            y: { ticks: { color: textColor }, grid: { display: false } }
                        }
                    }
                });
            } else {
                utilizationChart.data.labels = chartData.utilization.map(item => item.label);
                utilizationChart.data.datasets[0].label = budgetLabel;
                utilizationChart.data.datasets[0].data = chartData.utilization.map(item => item.budget);
                utilizationChart.data.datasets[1].data = chartData.utilization.map(item => item.obligated);
                utilizationChart.options.plugins.legend.labels.color = textColor;
                utilizationChart.options.scales.x.ticks.color = textColor;
                utilizationChart.options.scales.x.grid.color = gridColor;
                utilizationChart.options.scales.y.ticks.color = textColor;
                utilizationChart.update();
            }

            if (chartData.mode === "budget") {
                const specialPurposeCanvas = document.getElementById("specialPurposeChart");
                if (!specialPurposeChart) {
                    specialPurposeChart = new Chart(specialPurposeCanvas, {
                        type: "bar",
                        data: {
                            labels: chartData.specialPurposeFunds.map(fund => fund.label),
                            datasets: [{
                                label: "Annual Budget",
                                data: chartData.specialPurposeAllocations,
                                backgroundColor: ["#4a5d8c", "#dd9314", "#009f6c", "#0ea5a4"],
                                borderRadius: 4,
                                barThickness: 22
                            }]
                        },
                        options: {
                            indexAxis: "y",
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: { display: false },
                                tooltip: { callbacks: { label: context => `Annual Budget: ${formatCurrency(context.raw)}` } }
                            },
                            scales: {
                                x: { beginAtZero: true, ticks: { color: textColor, callback: value => formatCurrency(value) }, grid: { color: gridColor } },
                                y: { ticks: { color: textColor }, grid: { display: false } }
                            }
                        }
                    });
                } else {
                    specialPurposeChart.data.labels = chartData.specialPurposeFunds.map(fund => fund.label);
                    specialPurposeChart.data.datasets[0].data = chartData.specialPurposeAllocations;
                    specialPurposeChart.options.scales.x.ticks.color = textColor;
                    specialPurposeChart.options.scales.x.grid.color = gridColor;
                    specialPurposeChart.options.scales.y.ticks.color = textColor;
                    specialPurposeChart.update();
                    syncChartSize(specialPurposeChart);
                }

                const utilizationFunds = chartData.specialPurposeUtilizationFunds;
                const annualMode = dashboardSpaUtilizationPeriod === "annual";
                const utilizationColors = ["#009f6c", "#4a5d8c", "#dd9314"];
                const utilizationDatasets = annualMode
                    ? [{
                        label: "Annual Utilization",
                        data: utilizationFunds.map(fund => fund.annualUtilization),
                        backgroundColor: utilizationColors,
                        borderRadius: 4,
                        maxBarThickness: 36
                    }]
                    : utilizationFunds.map((fund, index) => ({
                        label: fund.label,
                        data: fund.quarterlyCumulativeUtilization,
                        backgroundColor: utilizationColors[index],
                        borderRadius: 4,
                        maxBarThickness: 28
                    }));
                const utilizationLabels = annualMode
                    ? utilizationFunds.map(fund => fund.label)
                    : QUARTERS;
                const utilizationDescription = annualMode
                    ? `Annual utilization is full-year obligations divided by the Annual Budget for FY ${selectedFiscalYear}.`
                    : `Quarterly utilization is cumulative obligations through each quarter divided by the Annual Budget for FY ${selectedFiscalYear}.`;
                document.getElementById("specialPurposeUtilizationDescription").textContent = utilizationDescription;
                document.getElementById("specialPurposeUtilizationChart").setAttribute(
                    "aria-label",
                    annualMode
                        ? "Annual utilization percentage for GAD, 20% Development Fund, and LDRRMF"
                        : "Cumulative quarterly utilization percentage for GAD, 20% Development Fund, and LDRRMF"
                );
                const utilizationCanvas = document.getElementById("specialPurposeUtilizationChart");
                const utilizationTooltipLabel = context => {
                    const fund = annualMode
                        ? utilizationFunds[context.dataIndex]
                        : utilizationFunds[context.datasetIndex];
                    if (!fund) return "";
                    const obligated = annualMode
                        ? fund.annualObligated
                        : fund.quarterlyCumulativeObligated[context.dataIndex];
                    const percentage = annualMode
                        ? fund.annualUtilization
                        : fund.quarterlyCumulativeUtilization[context.dataIndex];
                    if (!(fund.annualBudget > 0)) {
                        return `${formatCurrency(obligated)} obligated; Annual Budget not set`;
                    }
                    return `${percentage.toFixed(1)}% utilized · ${formatCurrency(obligated)} of ${formatCurrency(fund.annualBudget)} Annual Budget`;
                };
                if (!specialPurposeUtilizationChart) {
                    specialPurposeUtilizationChart = new Chart(utilizationCanvas, {
                        type: "bar",
                        data: {
                            labels: utilizationLabels,
                            datasets: utilizationDatasets
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: {
                                    display: !annualMode,
                                    position: "bottom",
                                    labels: { color: textColor, usePointStyle: true, boxWidth: 8, padding: 16, font: { size: 11 } }
                                },
                                tooltip: { callbacks: { label: utilizationTooltipLabel } }
                            },
                            scales: {
                                x: { ticks: { color: textColor }, grid: { display: false } },
                                y: { beginAtZero: true, ticks: { color: textColor, callback: value => `${value}%` }, grid: { color: gridColor } }
                            }
                        }
                    });
                } else {
                    specialPurposeUtilizationChart.data.labels = utilizationLabels;
                    specialPurposeUtilizationChart.data.datasets = utilizationDatasets;
                    specialPurposeUtilizationChart.options.plugins.legend.display = !annualMode;
                    specialPurposeUtilizationChart.options.plugins.legend.labels.color = textColor;
                    specialPurposeUtilizationChart.options.plugins.tooltip.callbacks.label = utilizationTooltipLabel;
                    specialPurposeUtilizationChart.options.scales.x.ticks.color = textColor;
                    specialPurposeUtilizationChart.options.scales.y.ticks.color = textColor;
                    specialPurposeUtilizationChart.options.scales.y.grid.color = gridColor;
                    specialPurposeUtilizationChart.update();
                    syncChartSize(specialPurposeUtilizationChart);
                }
            }
        }

        function openFormModal(id = null) {
            if (id === "") id = null;
            const modal = document.getElementById("formModal");
            const form = document.getElementById("aipForm");
            const modalTitle = document.getElementById("modalTitle");
            const errBox = document.getElementById("formValidationError");

            if (id === null && (!can("aip.create") || fiscalYearLocked({ fiscalYears, activeFiscalYear }, selectedFiscalYear))) return;
            const existingEntry = id ? aipEntries.find(entry => entry.id === id) : null;
            if (id !== null && (!existingEntry || !canEditAipEntry(existingEntry))) return;
            errBox.classList.add("hidden");
            form.reset();
            closeOfficeDepartmentOptions();
            document.getElementById("formSection3").classList.toggle("hidden", !can("aip.climate"));
            clearPinnedEditor();

            if (id) {
                const entry = existingEntry;
                if (entry) {
                    pinEditorEntry(entry);
                    document.getElementById("entryId").value = entry.id;
                    document.getElementById("aipRefCode").value = entry.aipRefCode;
                    document.getElementById("ppaDescription").value = entry.ppaDescription;
                    document.getElementById("officeDepartment").value = entry.officeDepartment;
                    document.getElementById("startDate").value = entry.startDate;
                    document.getElementById("completionDate").value = entry.completionDate;
                    document.getElementById("expectedOutputs").value = entry.expectedOutputs;
                    document.getElementById("majorFinalOutput").value = entry.majorFinalOutput || "";
                    document.getElementById("performanceIndicators").value = entry.performanceIndicators || "";
                    document.getElementById("outputUnit").value = entry.outputUnit || "";
                    const fundingSource = document.getElementById("fundingSource");
                    if (![...fundingSource.options].some(option => option.value === entry.fundingSource)) {
                        fundingSource.add(new Option(entry.fundingSource, entry.fundingSource));
                    }
                    fundingSource.value = entry.fundingSource;
                    for (const field of ["psAmount", "mooeAmount", "feAmount", "coAmount", "ccAdaptation", "ccMitigation"]) {
                        document.getElementById(field).value = Number(entry[field]) || "";
                    }
                    document.getElementById("ccTypologyCode").value = entry.ccTypologyCode;

                    modalTitle.textContent = `Edit AIP Entry (${entry.aipRefCode})`;
                }
            } else {
                document.getElementById("entryId").value = "";
                modalTitle.textContent = "New AIP Project Entry";
            }

            renderFieldErrors([]);
            // The review thread and the comment box belong to an existing entry; a new one has no
            // history to show yet. The thread is loaded lazily so opening the form stays instant.
            const section4 = document.getElementById("formSection4");
            const thread = document.getElementById("reviewThread");
            const threadEmpty = document.getElementById("reviewThreadEmpty");
            const commentBox = document.getElementById("reviewCommentBox");
            if (id) {
                section4.classList.remove("hidden");
                commentBox.classList.toggle("hidden", !can("review.comment"));
                thread.textContent = "Loading review thread\u2026";
                threadEmpty.classList.add("hidden");
                loadReviewHistory(id, true).then(() => renderReviewThreadInto("reviewThread", id));
            } else {
                section4.classList.add("hidden");
                thread.textContent = "";
            }
            setDraftStatus("Drafts are kept in this browser.");
            restoreFormDraft();
            if (currentRole === "ENCODER") {
                const assignedOffice = aipEntryOfficeOptions(offices, currentRole, userOfficeCode())[0];
                document.getElementById("officeDepartment").value = assignedOffice ? assignedOffice.name : "";
            }
            syncOfficeDepartmentSearch();
            calculateTotal();
            updateFormProgress();
            modal.classList.remove("hidden");
        }

        function closeFormModal() {
            document.getElementById("formModal").classList.add("hidden");
            closeOfficeDepartmentOptions();
            clearPinnedEditor();
        }

        async function handleFormSubmit(e) {
            e.preventDefault();

            const id = document.getElementById("entryId").value;
            // Field-level validation lives in review.js, so the form and its tests agree.
            // Reference codes are unique within the selected fiscal year, not across all years.
            const fields = collectFormFields();
            if (currentRole === "ENCODER") {
                const officeCode = userOfficeCode();
                const assignedOffice = aipEntryOfficeOptions(offices, currentRole, officeCode)[0];
                if (!assignedOffice) {
                    setInlineError("formValidationError", "No department is assigned to this encoder account. Contact an administrator.");
                    return;
                }
                fields.officeDepartment = assignedOffice.name;
                document.getElementById("officeDepartment").value = assignedOffice.name;
            }
            const otherRefCodes = aipEntries
                .filter(item => item.id !== id)
                .map(item => String(item.aipRefCode || "").trim().toUpperCase());
            const errors = validateAipFormFields(fields, { otherRefCodes });
            if (errors.length > 0) {
                renderFieldErrors(errors);
                return;
            }
            renderFieldErrors([]);
            const refCode = fields.aipRefCode;
            const dept = fields.officeDepartment;

            // Exactly one entry is ever written: the one this form owns.
            let candidate;
            let auditAction;
            let auditDetails;
            if (id) {
                // Update Existing — built from the row this editor loaded, not from a live refresh.
                const loaded = (editorLoadedEntry && editorLoadedEntry.id === id) ? editorLoadedEntry : aipEntries.find(item => item.id === id);
                if (!loaded) return;
                candidate = { ...loaded, ...fields };
                auditAction = "UPDATE_ENTRY";
                auditDetails = `Updated details for ${refCode}`;
            } else {
                // New Entry
                candidate = {
                    id: "aip-" + Date.now(),
                    ...fields,
                    status: "DRAFT",
                    createdBy: getRoleUserName(),
                    approvedBy: null
                };
                auditAction = "CREATE_ENTRY";
                auditDetails = `Created new AIP Draft entry for ${dept}`;
            }

            // The change, the render and the audit log all wait for the server to accept the save.
            const submitButton = e.submitter || document.querySelector("#aipForm button[type='submit']");
            const finish = async savedEntry => {
                populateFilterDropdowns();
                renderLedgerTable();
                renderMetrics();
                discardFormDraft();
                closeFormModal();
                await logAuditAction(auditAction, savedEntry.aipRefCode || refCode, auditDetails);
            };
            document.getElementById("formValidationError").classList.add("hidden");
            if (submitButton) submitButton.disabled = true;
            try {
                await performEntryWrite({
                    mine: candidate,
                    baseRevision: editorBaseRevision,
                    attempt: baseRevision => saveEntry(candidate, baseRevision),
                    applied: finish,
                    rebase: () => { if (id) openFormModal(id); },
                    report: (error) => {
                        setInlineError("formValidationError", error.message);
                        renderLedgerTable();
                    }
                });
            } finally {
                if (submitButton) submitButton.disabled = false;
            }
        }

        function editEntry(id) {
            openFormModal(id);
        }

        function editReviewEntry(id) {
            closeReviewThreadModal();
            openFormModal(id);
        }

        async function submitForApproval(id) {
            const entry = aipEntries.find(e => e.id === id);
            if (!entry) return;
            await performEntryWrite({
                mine: { ...entry, status: "PENDING" },
                attempt: baseRevision => changeEntryStatus(id, "PENDING", baseRevision),
                applied: async () => {
                    renderLedgerTable();
                    await logAuditAction("SUBMIT_APPROVAL", entry.aipRefCode, `Submitted ${entry.aipRefCode} to CPDC for review.`);
                },
                rebase: () => renderLedgerTable(),
                report: error => { alert(error.message); renderLedgerTable(); }
            });
        }

        async function approveEntry(id) {
            const entry = aipEntries.find(e => e.id === id);
            if (!entry) return;
            await performEntryWrite({
                mine: { ...entry, status: "POSTED", approvedBy: getRoleUserName() },
                attempt: baseRevision => changeEntryStatus(id, "POSTED", baseRevision, { approvedBy: getRoleUserName() }),
                applied: async () => {
                    renderLedgerTable();
                    await logAuditAction("APPROVE_POST", entry.aipRefCode, `Approved and posted ${entry.aipRefCode} to active ledger.`);
                },
                rebase: () => renderLedgerTable(),
                report: error => { alert(error.message); renderLedgerTable(); }
            });
        }

        // Requirement: a rejection carries a reason, so it is recorded through the review decision
        // path (which stamps the message into the immutable thread) rather than a bare status write.
        async function rejectEntry(id) {
            const entry = aipEntries.find(e => e.id === id);
            if (!entry) return;
            const reason = window.prompt(`Reason for rejecting ${entry.aipRefCode}:`) ?? "";
            if (!reason.trim()) return;
            await sendReviewDecision(id, "reject", reason);
        }

        async function deleteEntry(id) {
            if (!can("aip.delete.entry")) return;
            const entry = aipEntries.find(e => e.id === id);
            if (!entry || !confirm(`Permanently delete AIP Ref Code ${entry.aipRefCode} and its linked Executive Budget entries, ObR requests, and approval/review history?`)) return;
            await performEntryWrite({
                mine: entry,
                attempt: baseRevision => removeEntry(id, baseRevision),
                applied: async (result) => {
                    await refreshLedgerFromServer({ force: true });
                    populateFilterDropdowns();
                    renderLedgerTable();
                    renderMetrics();
                    notify(`Deleted AIP ${entry.aipRefCode} and ${result.deletedBudgetEntries} linked budget entr${result.deletedBudgetEntries === 1 ? "y" : "ies"}, ${result.deletedObligationRequests} ObR request(s), and ${result.deletedApprovalRequests} approval request(s).`, "success");
                    await logAuditAction("DELETE_ENTRY", entry.aipRefCode, `Deleted entry ${entry.aipRefCode} from database.`);
                },
                rebase: () => { populateFilterDropdowns(); renderLedgerTable(); },
                report: error => { alert(error.message); populateFilterDropdowns(); renderLedgerTable(); }
            });
        }

        async function clearActiveAips() {
            if (!can("aip.delete") || activeFiscalYear === null || selectedFiscalYear !== activeFiscalYear) return;
            const confirmation = window.prompt(
                `This permanently deletes every AIP in active FY ${activeFiscalYear}, along with linked budgets, obligation requests, approval requests, and review history.\n\nType CLEAR ${activeFiscalYear} to continue.`
            );
            if (confirmation !== `CLEAR ${activeFiscalYear}`) return;
            try {
                const result = await apiRequest("clear-active-aips", {
                    method: "POST",
                    body: JSON.stringify({ fiscalYear: activeFiscalYear })
                });
                await refreshLedgerFromServer({ force: true });
                alert(
                    `Cleared FY ${result.fiscalYear}: ${result.deletedAips} AIPs, `
                    + `${result.deletedBudgets} linked budgets, `
                    + `${result.deletedObligationRequests} obligation requests, and `
                    + `${result.deletedApprovalRequests} approval requests.`
                );
            } catch (error) {
                alert(error.message);
            }
        }

        function exportToCSV(format = "csv") {
            const dataToExport = getFilteredData();
            if (dataToExport.length === 0) {
                alert("No entries available to export.");
                return;
            }

            let csvContent = "";
            const aipHeaders = ["Status", "AIP Reference Code (1)", "Programs Projects and Activities (2)", "Implementing Office Department (3)", "Start Date (4)", "Completion Date (5)", "Expected Outputs (6)", "Funding Source (7)", "Personal Services PS (8)", "MOOE (9)", "Financial Expenses FE (10)", "Capital Outlay CO (11)", "Total Amount (12)", "CC Adaptation (13)", "CC Mitigation (14)", "CC Typology Code (15)"];
            const performanceFields = ["Budget Released", "Budget Obligated", "Budget Disbursed", "Accomplishment (%)", "Remarks", "Proof of Payment"];
            const budgetPlanFields = [
                { key: "psAmount", label: "Personal Services (PS)" },
                { key: "mooeAmount", label: "MOOE" },
                { key: "feAmount", label: "Financial Expenses" },
                { key: "coAmount", label: "Capital Outlay" }
            ];
            const quarters = ["Q1", "Q2", "Q3", "Q4"];
            const budgetHeaders = [
                "AIP Reference Code",
                "Project Title",
                "Implementing Office",
                "Funding Source",
                "Major Final Output",
                "Performance Indicators",
                "Physical Output Unit",
                "Obligation Request",
                ...quarters.flatMap(quarter => [`${quarter} Physical Target`, `${quarter} Physical Actual`]),
                "Annual Physical Target",
                "Annual Physical Actual",
                "Physical Variance",
                "Physical Accomplishment (%)",
                "Annual Physical Remarks",
                ...quarters.flatMap(quarter => budgetPlanFields.map(field => `${quarter} Planned ${field.label}`)),
                ...budgetPlanFields.map(field => `Annual ${field.label}`),
                ...quarters.flatMap(quarter => [...performanceFields, "Financial Variance", "Absorptive Capacity (%)", "Check Number"].map(field => `${quarter} ${field}`)),
                "Annual Budget Released",
                "Annual Budget Obligated",
                "Annual Budget Disbursed",
                "Annual Absorptive Capacity (%)",
                "Annual Remarks",
                "Annual Proof of Payment Check Numbers"
            ];
            const isAipExport = isAipOnlyExport();
            const isBudgetSheet = isBudgetExport();
            const headers = isAipExport ? aipHeaders : isBudgetSheet ? budgetHeaders : [
                ...aipHeaders,
                ...budgetHeaders.slice(2)
            ];
            csvContent += headers.join(",") + "\n";

            dataToExport.forEach(item => {
                const total = (parseFloat(item.psAmount) || 0) + 
                              (parseFloat(item.mooeAmount) || 0) + 
                              (parseFloat(item.feAmount) || 0) + 
                              (parseFloat(item.coAmount) || 0);
                const performance = getBudgetPerformance(item);
                const budgetPlan = getBudgetPlan(item);
                const physical = getPhysicalPerformance(item);
                const physicalMetadata = getPhysicalPerformanceMetadata(item);
                const physicalIndicators = getPhysicalPerformanceIndicators(item);
                const annualPhysicalTargetValues = physicalIndicators.flatMap(indicator =>
                    quarters.map(quarter => indicator[quarter].target));
                const annualPhysicalActualValues = physicalIndicators.flatMap(indicator =>
                    quarters.map(quarter => indicator[quarter].actual));
                const annualPhysicalTarget = aggregatePhysicalValues(annualPhysicalTargetValues);
                const annualPhysicalActual = aggregatePhysicalValues(annualPhysicalActualValues);
                const numericAnnualPhysicalTarget = sumPhysicalValues(annualPhysicalTargetValues);
                const numericAnnualPhysicalActual = sumPhysicalValues(annualPhysicalActualValues);
                const annualReleased = Object.values(performance).reduce((sum, quarter) => sum + quarter.released, 0);
                const annualObligated = Object.values(performance).reduce((sum, quarter) => sum + quarter.obligated, 0);
                const annualDisbursed = Object.values(performance).reduce((sum, quarter) => sum + quarter.disbursed, 0);
                const annualAbsorptiveCapacity = annualReleased > 0 ? annualObligated / annualReleased * 100 : "";
                const annualRemarks = Object.entries(performance).map(([quarter, values]) => values.remarks.trim() ? `${quarter}: ${values.remarks.trim()}` : "").filter(Boolean).join(" | ");
                const aipRow = [
                    `"${item.status}"`,
                    `"${item.aipRefCode}"`,
                    `"${item.ppaDescription.replace(/"/g, '""')}"`,
                    `"${item.officeDepartment.replace(/"/g, '""')}"`,
                    `"${item.startDate}"`,
                    `"${item.completionDate}"`,
                    `"${item.expectedOutputs.replace(/"/g, '""')}"`,
                    `"${item.fundingSource}"`,
                    item.psAmount || 0,
                    item.mooeAmount || 0,
                    item.feAmount || 0,
                    item.coAmount || 0,
                    total,
                    item.ccAdaptation || 0,
                    item.ccMitigation || 0,
                    `"${item.ccTypologyCode || ''}"`
                ];
                const budgetRow = [
                    `"${item.aipRefCode}"`,
                    `"${item.ppaDescription.replace(/"/g, '""')}"`,
                    `"${String(item.officeDepartment || "").replace(/"/g, '""')}"`,
                    `"${String(item.fundingSource || "").replace(/"/g, '""')}"`,
                    `"${String(item.majorFinalOutput || "").replace(/"/g, '""')}"`,
                    `"${String(item.performanceIndicators || physicalIndicators.map(indicator => indicator.label).filter(Boolean).join("; ")).replace(/"/g, '""')}"`,
                    `"${String(item.outputUnit || "").replace(/"/g, '""')}"`,
                    `"${formatCpdoRegister(item).replace(/"/g, '""')}"`
                ];
                for (const quarter of quarters) budgetRow.push(physical[quarter].target, physical[quarter].actual);
                budgetRow.push(annualPhysicalTarget, annualPhysicalActual,
                    numericAnnualPhysicalTarget !== null && numericAnnualPhysicalActual !== null
                        ? numericAnnualPhysicalTarget - numericAnnualPhysicalActual : "",
                    numericAnnualPhysicalTarget > 0 && numericAnnualPhysicalActual !== null
                        ? numericAnnualPhysicalActual / numericAnnualPhysicalTarget * 100 : "",
                    `"${physicalMetadata.remarks.replace(/"/g, '""')}"`);
                for (const quarter of quarters) {
                    for (const field of budgetPlanFields) budgetRow.push(budgetPlan[quarter][field.key]);
                }
                for (const field of budgetPlanFields) budgetRow.push(Number(item[field.key]) || 0);
                for (const quarter of Object.values(performance)) {
                    const variance = quarter.released - quarter.obligated;
                    const absorption = quarter.released > 0 ? quarter.obligated / quarter.released * 100 : "";
                    budgetRow.push(quarter.released, quarter.obligated, quarter.disbursed, quarter.accomplishment, `"${quarter.remarks.replace(/"/g, '""')}"`, quarter.proofOfPayment ? "Yes" : "No", variance, absorption, `"${quarter.checkNumber.replace(/"/g, '""')}"`);
                }
                const annualCheckNumbers = Object.entries(performance).map(([quarter, values]) => values.checkNumber.trim() ? `${quarter}: ${values.checkNumber.trim()}` : "").filter(Boolean).join(" | ");
                budgetRow.push(annualReleased, annualObligated, annualDisbursed, annualAbsorptiveCapacity, `"${annualRemarks.replace(/"/g, '""')}"`, `"${annualCheckNumbers.replace(/"/g, '""')}"`);

                const row = isAipExport ? aipRow : isBudgetSheet ? budgetRow : [...aipRow, ...budgetRow.slice(2)];
                csvContent += row.join(",") + "\n";
            });

            const exportType = isAipExport ? "AIP-only" : isBudgetSheet ? "budget performance" : "AIP and budget";
            const exportName = isAipExport ? "LGU_AIP_Matrix" : isBudgetSheet ? "LGU_Budget_Performance" : "LGU_AIP_and_Budget";
            if (format === "xlsx") {
                return downloadCsvAsXlsx(
                    csvContent,
                    isAipExport ? "AIP Matrix" : isBudgetSheet ? "Budget Performance" : "AIP and Budget",
                    `${exportName}_FY${selectedFiscalYear}_${new Date().toISOString().slice(0, 10)}.xlsx`,
                    `FY${selectedFiscalYear}`,
                    `Exported ${dataToExport.length} filtered projects to ${exportType} Excel format.`,
                    { title: `OCPDC PPA Tracker — ${exportType}`, description: `FY ${selectedFiscalYear} · ${dataToExport.length} filtered project(s)` }
                );
            }

            // encodeURI leaves "#" raw, and a raw "#" in a data: URI starts the fragment, so the
            // file was silently truncated at the first one. Encode the body, keep the prefix literal.
            const encodedUri = `data:text/csv;charset=utf-8,${encodeURIComponent(csvContent)}`;
            const link = document.createElement("a");
            link.setAttribute("href", encodedUri);
            link.setAttribute("download", `${exportName}_${new Date().toISOString().slice(0,10)}.csv`);
            document.body.appendChild(link);
            link.click();
            document.body.removeChild(link);

            logAuditAction("EXPORT_CSV", "ALL", `Exported ${dataToExport.length} filtered projects to ${exportType} CSV format.`);
        }

        function exportToXlsx() {
            return exportToCSV("xlsx");
        }

        function loadXlsxLibrary() {
            if (window.XLSX) return Promise.resolve(window.XLSX);
            if (xlsxLoadPromise) return xlsxLoadPromise;
            xlsxLoadPromise = new Promise((resolve, reject) => {
                const script = document.createElement("script");
                script.src = "https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js";
                script.async = true;
                script.onload = () => {
                    if (window.XLSX) resolve(window.XLSX);
                    else {
                        xlsxLoadPromise = null;
                        reject(new Error("The spreadsheet library loaded without its export API."));
                    }
                };
                script.onerror = () => {
                    xlsxLoadPromise = null;
                    reject(new Error("The spreadsheet library could not be loaded. Check the network connection and try again."));
                };
                document.head.appendChild(script);
            });
            return xlsxLoadPromise;
        }

        function xlsxCellValue(value, header) {
            if (value === null || value === undefined || value === "") return "";
            const label = String(header || "").toLowerCase();
            const numericField = /amount|budget|appropriation|released|obligated|disbursed|unobligated|expenses|services|outlay|variance|requested|allotment|plan|total|target|actual|progress|capacity|accomplishment|utilization|fiscal year|^year$|^q[1-4]$/.test(label);
            if (!numericField || /reference|account code|typology|check number|obre number|ob r number|^status$/.test(label)) return value;
            if (typeof value === "number") return value;
            const number = Number(String(value).replace(/[₱$,%\s,]/g, ""));
            return Number.isFinite(number) ? number : value;
        }

        async function downloadXlsxMatrix(matrix, sheetName, filename, auditReference, auditDescription, metadata = {}) {
            if (!Array.isArray(matrix) || matrix.length === 0 || !Array.isArray(matrix[0])) {
                notify("There are no records to export for the selected fiscal year.", "error");
                return;
            }
            const notes = Array.isArray(metadata.notes) ? metadata.notes : [];
            if (matrix.length < 2 && notes.length === 0) {
                notify("There are no records to export for the selected fiscal year.", "error");
                return;
            }
            try {
                const XLSX = await loadXlsxLibrary();
                const workbook = XLSX.utils.book_new();
                workbook.Props = {
                    Title: metadata.title || sheetName,
                    Subject: metadata.description || `Fiscal year ${selectedFiscalYear}`,
                    Author: "OCPDC PPA Tracker",
                    CreatedDate: new Date()
                };
                const title = metadata.title || sheetName;
                const description = metadata.description || `Fiscal year ${selectedFiscalYear}`;
                const header = matrix[0].map(String);
                const dataRows = matrix.slice(1).map(row =>
                    header.map((column, index) => xlsxCellValue(row[index], column)));
                const rows = [
                    [title],
                    [description],
                    [],
                    header,
                    ...dataRows,
                    ...notes.map(note => [`Note: ${note}`])
                ];
                const worksheet = XLSX.utils.aoa_to_sheet(rows);
                const headerRow = 4;
                const lastColumn = XLSX.utils.encode_col(Math.max(0, header.length - 1));
                worksheet["!autofilter"] = { ref: `A${headerRow}:${lastColumn}${headerRow + dataRows.length}` };
                worksheet["!cols"] = header.map((column, index) => {
                    const longest = Math.max(
                        String(column).length,
                        ...dataRows.slice(0, 100).map(row => String(row[index] ?? "").length)
                    );
                    return { wch: Math.min(Math.max(longest + 2, 12), 42) };
                });
                for (let rowIndex = 0; rowIndex < dataRows.length; rowIndex++) {
                    for (let columnIndex = 0; columnIndex < header.length; columnIndex++) {
                        const address = XLSX.utils.encode_cell({ r: headerRow + rowIndex, c: columnIndex });
                        const cell = worksheet[address];
                        if (!cell || typeof cell.v !== "number") continue;
                        const label = header[columnIndex].toLowerCase();
                        cell.z = /%|percent|capacity|progress|accomplishment|utilization/.test(label)
                            ? '0.00"%"'
                            : /amount|budget|appropriation|released|obligated|disbursed|unobligated|expenses|services|outlay|requested|allotment|total/.test(label)
                                ? '#,##0.00;[Red]-#,##0.00;-'
                                : '#,##0.##;[Red]-#,##0.##;-';
                    }
                }
                XLSX.utils.book_append_sheet(workbook, worksheet, sheetName);
                XLSX.writeFile(workbook, filename);
                await logAuditAction("EXPORT_XLSX", auditReference, auditDescription);
                notify(`${sheetName} exported to Excel.`, "success");
            } catch (error) {
                notify(error.message || "The Excel workbook could not be created.", "error");
            }
        }

        function downloadXlsx(data, sheetName, filename, auditReference, auditDescription, metadata = {}) {
            if (!Array.isArray(data) || data.length === 0) {
                notify("There are no records to export for the selected fiscal year.", "error");
                return;
            }
            const headers = Object.keys(data[0]);
            const matrix = [headers, ...data.map(row => headers.map(header => row[header] ?? ""))];
            return downloadXlsxMatrix(matrix, sheetName, filename, auditReference, auditDescription, metadata);
        }

        function downloadCsvAsXlsx(csv, sheetName, filename, auditReference, auditDescription, metadata = {}) {
            const matrix = parseCsv(csv);
            return downloadXlsxMatrix(matrix, sheetName, filename, auditReference, auditDescription, metadata);
        }

        function exportAipXlsx() {
            const rows = aipEntries.map(entry => ({
                "Fiscal Year": selectedFiscalYear,
                Status: entry.status,
                "AIP Reference Code": entry.aipRefCode,
                "Project / Activity": entry.ppaDescription,
                "Implementing Office": entry.officeDepartment,
                Sector: entry.sector,
                "Start Date": entry.startDate,
                "Completion Date": entry.completionDate,
                "Expected Outputs": entry.expectedOutputs,
                "Funding Source": entry.fundingSource,
                "Personal Services": Number(entry.psAmount) || 0,
                MOOE: Number(entry.mooeAmount) || 0,
                "Financial Expenses": Number(entry.feAmount) || 0,
                "Capital Outlay": Number(entry.coAmount) || 0,
                Total: ["psAmount", "mooeAmount", "feAmount", "coAmount"].reduce((sum, field) => sum + (Number(entry[field]) || 0), 0),
                "Climate Adaptation": Number(entry.ccAdaptation) || 0,
                "Climate Mitigation": Number(entry.ccMitigation) || 0,
                "Climate Typology": entry.ccTypologyCode
            }));
            return downloadXlsx(
                rows,
                "AIP Matrix",
                `Laoag_LGU_AIP_FY${selectedFiscalYear}.xlsx`,
                `FY${selectedFiscalYear}`,
                `Exported ${rows.length} AIP records to Excel for FY ${selectedFiscalYear}.`,
                { title: "OCPDC PPA Tracker — Annual Investment Program", description: `AIP Matrix · Fiscal Year ${selectedFiscalYear}` }
            );
        }

        function exportObrXlsx() {
            const rows = obligationRequests.map(request => ({
                "Fiscal Year": request.fiscalYear,
                "ObR Reference No.": request.obrNo,
                Date: request.requestDate,
                Office: request.officeName,
                Payee: request.payee,
                Particulars: request.particulars,
                "Budget Basis": request.budgetReference || (request.aipRefCode ? "AIP " + request.aipRefCode : "Office budget"),
                "Budget Detail": request.aipProject || "",
                "Object of Expenditure": request.accountCode === aipCategoryObrAccountCode && request.accountExpense === aipCategoryObrAccountExpense
                    ? "AIP fund category"
                    : request.accountExpense,
                "Account Code": request.accountCode === aipCategoryObrAccountCode ? "" : request.accountCode,
                "Annual Budget": Number(request.annualBudget) || 0,
                "Type of Expenditure": obrExpenseLines.find(line => line.code === request.expenseLine)?.label || request.expenseLine,
                "Requested Amount": Number(request.amount) || 0,
                Status: request.status,
                "Requested By": request.requestedBy,
                "Reviewed By": request.reviewedBy,
                "Review Remarks": request.reviewRemarks
            }));
            return downloadXlsx(
                rows,
                "ObR Requests",
                `Laoag_LGU_ObR_FY${selectedFiscalYear}.xlsx`,
                `FY${selectedFiscalYear}`,
                `Exported ${rows.length} ObR requests to Excel for FY ${selectedFiscalYear}.`,
                { title: "OCPDC PPA Tracker — Obligation Requests", description: `ObR Requests · Fiscal Year ${selectedFiscalYear}` }
            );
        }

        function exportObrCSV() {
            if (obligationRequests.length === 0) {
                notify("There are no ObR requests to export for the selected fiscal year.", "error");
                return;
            }
            const rows = obligationRequests.map(request => ({
                "Fiscal Year": request.fiscalYear,
                "ObR Reference No.": request.obrNo,
                Date: request.requestDate,
                Office: request.officeName,
                Payee: request.payee,
                Particulars: request.particulars,
                "Budget Basis": request.budgetReference || (request.aipRefCode ? "AIP " + request.aipRefCode : "Office budget"),
                "Budget Detail": request.aipProject || "",
                "Object of Expenditure": request.accountCode === aipCategoryObrAccountCode && request.accountExpense === aipCategoryObrAccountExpense
                    ? "AIP fund category"
                    : request.accountExpense,
                "Account Code": request.accountCode === aipCategoryObrAccountCode ? "" : request.accountCode,
                "Annual Budget": Number(request.annualBudget) || 0,
                "Type of Expenditure": obrExpenseLines.find(line => line.code === request.expenseLine)?.label || request.expenseLine,
                "Requested Amount": Number(request.amount) || 0,
                Status: request.status,
                "Requested By": request.requestedBy,
                "Reviewed By": request.reviewedBy,
                "Review Remarks": request.reviewRemarks
            }));
            const headers = Object.keys(rows[0]);
            downloadCSV(buildCsv([headers, ...rows.map(row => headers.map(header => row[header] ?? ""))]),
                `OCPDC_ObR_FY${selectedFiscalYear}_${new Date().toISOString().slice(0, 10)}.csv`);
            logAuditAction("EXPORT_CSV", `FY${selectedFiscalYear}`, `Exported ${rows.length} ObR requests to CSV.`);
        }

        function exportRoleDashboardCSV() {
            if (can("view.budget") && roleDashboardMode !== "monitoring") {
                exportExecutiveBudgetToCSV();
                return;
            }
            exportPpaMonitoringCSV();
        }

        function exportRoleDashboardXlsx() {
            if (can("view.budget") && roleDashboardMode !== "monitoring") {
                exportExecutiveBudgetXlsx();
                return;
            }
            exportPpaMonitoringXlsx();
        }

        function exportPpaMonitoringCSV(format = "csv") {
            const rows = getFilteredProjectMonitoringEntries(getFilteredData());
            if (rows.length === 0) {
                alert("No PPA monitoring records available to export.");
                return;
            }
            const headers = [
                "AIP Reference Code", "Project / Activity", "Implementing Office", "Funding Source",
                "Expected Outputs", "Major Final Output", "Performance Indicators", "Physical Output Unit",
                `AIP Amount FY ${selectedFiscalYear} — PS`, `AIP Amount FY ${selectedFiscalYear} — MOOE`, `AIP Amount FY ${selectedFiscalYear} — FE`,
                `AIP Amount FY ${selectedFiscalYear} — CO`, `AIP Amount FY ${selectedFiscalYear} — Total`, "Obligation Request",
                "Account Code", "Object of Expenditure",
                ...["Q1", "Q2", "Q3", "Q4"].map(quarter => `${quarter} Account Plan`),
                "Obligation Date", "ObR Number", "Obligation Description", "Obligation Amount",
                "Q1 Target", "Q1 Actual", "Q2 Target", "Q2 Actual", "Q3 Target", "Q3 Actual", "Q4 Target", "Q4 Actual",
                "Annual Target", "Annual Actual", "Physical Variance", "Physical Accomplishment (%)", "Physical Remarks",
                ...["Q1", "Q2", "Q3", "Q4"].flatMap(quarter => [`${quarter} Allotment Released`, `${quarter} Obligations`, `${quarter} Disbursed`, `${quarter} Accomplishment (%)`, `${quarter} Financial Variance`, `${quarter} Absorptive Capacity (%)`, `${quarter} Remarks`, `${quarter} Proof of Payment`, `${quarter} Check Number`]),
                "Annual Allotment Released", "Annual Obligations", "Annual Financial Variance", "Annual Absorptive Capacity (%)"
            ];
            const data = rows.flatMap(entry => {
                const physical = getPhysicalPerformance(entry);
                const physicalMeta = getPhysicalPerformanceMetadata(entry);
                const performance = getBudgetPerformance(entry);
                const quarters = ["Q1", "Q2", "Q3", "Q4"];
                const physicalIndicators = getPhysicalPerformanceIndicators(entry);
                const annualTargetValues = physicalIndicators.flatMap(indicator =>
                    quarters.map(quarter => indicator[quarter].target));
                const annualActualValues = physicalIndicators.flatMap(indicator =>
                    quarters.map(quarter => indicator[quarter].actual));
                const annualTarget = aggregatePhysicalValues(annualTargetValues);
                const annualActual = aggregatePhysicalValues(annualActualValues);
                const numericAnnualTarget = sumPhysicalValues(annualTargetValues);
                const numericAnnualActual = sumPhysicalValues(annualActualValues);
                const annualReleased = quarters.reduce((sum, quarter) => sum + performance[quarter].released, 0);
                const annualObligated = quarters.reduce((sum, quarter) => sum + performance[quarter].obligated, 0);
                const aipAmounts = budgetPlanCategories.map(category => Number(entry[category.key]) || 0);
                const values = [
                    entry.aipRefCode, entry.ppaDescription, entry.officeDepartment, entry.fundingSource,
                    entry.expectedOutputs, entry.majorFinalOutput,
                    entry.performanceIndicators || physicalIndicators.map(indicator => indicator.label).filter(Boolean).join("; "),
                    entry.outputUnit,
                    ...aipAmounts, aipAmounts.reduce((sum, amount) => sum + amount, 0),
                    formatCpdoRegister(entry)
                ];
                const indexes = Array.isArray(entry.cpdoRegister?.indexes) ? entry.cpdoRegister.indexes : [];
                const accountRows = indexes.flatMap(index => {
                    const obligations = Array.isArray(index.obligations) && index.obligations.length > 0 ? index.obligations : [null];
                    return obligations.map(obligation => [
                        index.accountCode || "",
                        index.expense || "",
                        ...quarters.map(quarter => index.quarterlyPlan?.[quarter] ?? ""),
                        obligation?.date || "",
                        obligation?.obreNumber || "",
                        obligation?.description || "",
                        obligation?.amount ?? ""
                    ]);
                });
                if (accountRows.length === 0) accountRows.push(["", "", "", "", "", "", "", "", "", ""]);
                return accountRows.map(accountRow => {
                    const output = [...values, ...accountRow];
                    for (const quarter of quarters) output.push(physical[quarter].target, physical[quarter].actual);
                    output.push(annualTarget, annualActual,
                        numericAnnualTarget !== null && numericAnnualActual !== null
                            ? numericAnnualTarget - numericAnnualActual : "",
                        numericAnnualTarget > 0 && numericAnnualActual !== null
                            ? (numericAnnualActual / numericAnnualTarget * 100).toFixed(2) : "",
                        physicalMeta.remarks);
                    for (const quarter of quarters) {
                        const record = performance[quarter];
                        output.push(record.released, record.obligated, record.disbursed, record.accomplishment,
                            record.released - record.obligated,
                            record.released > 0 ? (record.obligated / record.released * 100).toFixed(2) : "",
                            record.remarks, record.proofOfPayment ? "Yes" : "No", record.checkNumber);
                    }
                    output.push(annualReleased, annualObligated, annualReleased - annualObligated,
                        annualReleased > 0 ? (annualObligated / annualReleased * 100).toFixed(2) : "");
                    return output.map(csvEscape).join(",");
                });
            });
            const csv = [headers.map(csvEscape).join(","), ...data].join("\r\n");
            if (format === "xlsx") {
                return downloadCsvAsXlsx(
                    csv,
                    "PPA Monitoring",
                    `OCPDC_PPA_Monitoring_FY${selectedFiscalYear}_${new Date().toISOString().slice(0, 10)}.xlsx`,
                    `FY${selectedFiscalYear}`,
                    `Exported ${rows.length} PPA monitoring entries to Excel.`,
                    { title: "OCPDC PPA Tracker — PPA Monitoring", description: `Physical and financial monitoring · FY ${selectedFiscalYear} · ${rows.length} project(s)` }
                );
            }
            downloadCSV(csv, `OCPDC_PPA_Monitoring_FY${selectedFiscalYear}_${new Date().toISOString().slice(0, 10)}.csv`);
            logAuditAction("EXPORT_CSV", "ALL", `Exported ${rows.length} PPA monitoring entries.`);
        }

        function exportPpaMonitoringXlsx() {
            return exportPpaMonitoringCSV("xlsx");
        }

        function exportExecutiveBudgetToCSV(format = "csv") {
            const filteredEntries = getFilteredExecutiveBudgetEntries();
            const filteredObligations = getFilteredExecutiveBudgetObligationTotals(filteredEntries);
            const annualEntries = getAssignedAipAnnualRecapEntries();
            const officeRows = summarizeExecutiveBudgetByOffice(filteredEntries, filteredObligations, annualEntries);
            if (officeRows.length === 0) {
                alert("No Executive Budget or obligation totals match the current filters.");
                return;
            }
            const funds = [
                { label: "Personal Services — General Fund", sources: ["General Fund"], line: "PS" },
                { label: "MOOE — General Fund", sources: ["General Fund"], line: "MOOE" },
                { label: "Capital Outlay — General Fund", sources: ["General Fund"], line: "CO" },
                { label: "Financial Expenses — General Fund", sources: ["General Fund"], line: "FE" },
                { label: "20% Development Fund", sources: ["20% Development Fund"] },
                { label: "LDRRMF", sources: ["LDRRMF (5% Calamity)"] },
                { label: "GAD", sources: ["GAD Fund"] },
                { label: "Other SPAs", sources: ["Other Special Purpose Appropriation"] },
                { label: "Special Purpose Appropriations Total", sources: ["20% Development Fund", "LDRRMF (5% Calamity)", "GAD Fund", "Other Special Purpose Appropriation"] },
                { label: "SEF", sources: ["SEF (Special Education Fund)"] },
                { label: "National Subsidy / Grant", sources: ["National Subsidy / Grant"] },
                { label: "External Borrowings", sources: ["External Borrowings"] },
                { label: "Budget Augmentation", sources: ["Budget Augmentation"] },
                { label: "Unclassified", sources: ["Unclassified"] }
            ];
            const headers = [
                "Implementing Office",
                ...funds.map(fund => `FY ${selectedFiscalYear} ${fund.label} — Annual Budget`),
                `FY ${selectedFiscalYear} ObR Total (Objects of Expenditure: pending, approved, disbursed)`,
                `FY ${selectedFiscalYear} Original Annual Budget`
            ];
            const rows = officeRows.map(row => [
                row.office,
                ...funds.map(fund => {
                    const values = executiveBudgetRecapMetrics([row], fund.sources, fund.line || "");
                    return values.annualBudget;
                }),
                executiveBudgetRecapObligationTotal([row]),
                row.proposedBudget
            ]);
            rows.push([
                "Totals",
                ...funds.map(fund => {
                    const values = executiveBudgetRecapMetrics(officeRows, fund.sources, fund.line || "");
                    return values.annualBudget;
                }),
                executiveBudgetObligationTotal(filteredObligations),
                officeRows.reduce((total, row) => total + row.proposedBudget, 0)
            ]);
            const csv = [headers, ...rows]
                .map(row => row.map(csvEscape).join(","))
                .join("\r\n");
            if (format === "xlsx") {
                return downloadCsvAsXlsx(
                    csv,
                    "Executive Budget",
                    `OCPDC_Executive_Budget_FY${selectedFiscalYear}_${new Date().toISOString().slice(0, 10)}.xlsx`,
                    `FY${selectedFiscalYear}`,
                    `Exported Executive Budget and obligation recap for ${officeRows.length} offices to Excel.`,
                    { title: "OCPDC PPA Tracker — Executive Budget Recapitulation", description: `FY ${selectedFiscalYear} Proposed Budget · ${officeRows.length} offices` }
                );
            }
            downloadCSV(csv, `LGU_Executive_Budget_FY${selectedFiscalYear}_${new Date().toISOString().slice(0, 10)}.csv`);
            logAuditAction("EXPORT_CSV", `FY${selectedFiscalYear}`, `Exported Executive Budget and obligation recap for ${officeRows.length} offices.`);
        }

        function exportExecutiveBudgetXlsx() {
            return exportExecutiveBudgetToCSV("xlsx");
        }

        async function openAuditModal() {
            try {
                const state = await apiRequest("audit");
                auditLogs = state.auditLogs;
                auditHasMore = state.hasMore === true;
                renderAuditTrail();
            } catch (error) {
                alert(error.message);
                return;
            }
            document.getElementById("auditModal").classList.remove("hidden");
        }

        function closeAuditModal() {
            document.getElementById("auditModal").classList.add("hidden");
        }

        async function openUsersModal() {
            document.getElementById("usersModal").classList.remove("hidden");
            const list = document.getElementById("userList");
            list.textContent = "Loading accounts...";
            try {
                const result = await apiRequest("users");
                if (result.roleLabels) roleLabels = result.roleLabels;
                if (Array.isArray(result.offices) && result.offices.length) {
                    offices = [...result.offices].sort((left, right) => compareOfficeNames(left.name, right.name));
                }
                const roleSelect = document.getElementById("createUserRole");
                if (roleSelect) {
                    const previous = roleSelect.value;
                    roleSelect.replaceChildren();
                    for (const role of result.roles || []) roleSelect.add(new Option(roleLabels[role] || role, role));
                    if (previous) roleSelect.value = previous;
                    roleSelect.removeEventListener("change", updateCreateUserRoleDetails);
                    roleSelect.addEventListener("change", updateCreateUserRoleDetails);
                }
                populateOfficeOptions();
                list.textContent = "";
                renderUserAccounts(result.users);
            } catch (error) {
                list.textContent = error.message;
            }
        }

        function closeUsersModal() {
            document.getElementById("usersModal").classList.add("hidden");
        }

        document.getElementById("budgetPerformanceForm").addEventListener("submit", saveBudgetPerformance);
        document.getElementById("adminRemarkForm").addEventListener("submit", saveAdminRemark);
        document.getElementById("executiveBudgetForm").addEventListener("submit", saveExecutiveBudgetEntry);
        document.querySelectorAll(".executive-budget-amount").forEach(input =>
            input.addEventListener("input", updateExecutiveBudgetEntryTotal));
        document.getElementById("executiveBudgetFundingSource").addEventListener("change", () => {
            syncExecutiveBudgetAllocationFields();
            updateExecutiveBudgetEntryTotal();
        });
        document.getElementById("executiveBudgetSpecialPurposeAmount").addEventListener("input", updateExecutiveBudgetEntryTotal);

        document.getElementById("createUserForm").addEventListener("submit", async function(event) {
            event.preventDefault();
            const form = event.currentTarget;
            const error = document.getElementById("createUserError");
            error.classList.add("hidden");
            try {
                await apiRequest("users", {
                    method: "POST",
                    body: JSON.stringify({
                        name: form.elements.name.value.trim(),
                        username: form.elements.username.value.trim(),
                        password: form.elements.password.value,
                        role: form.elements.role.value,
                        officeCode: form.elements.officeCode.value
                    })
                });
                form.reset();
                updateCreateUserRoleDetails();
                await openUsersModal();
            } catch (exception) {
                error.textContent = exception.message;
                error.classList.remove("hidden");
            }
        });

        async function logout() {
            try {
                await apiRequest("logout", { method: "POST", body: "{}" });
            } finally {
                window.location.replace("login.php");
            }
        }

        function renderAuditTrail() {
            const tbody = document.getElementById("auditTableBody");
            const actionSelect = document.getElementById("auditFilterAction");
            const selectedAction = actionSelect.value;
            const actions = [...new Set(auditLogs.map(log => String(log.action || "")).filter(Boolean))]
                .sort((left, right) => left.localeCompare(right));
            actionSelect.replaceChildren(new Option("All actions", ""));
            actions.forEach(action => actionSelect.add(new Option(action, action)));
            if (actions.includes(selectedAction)) actionSelect.value = selectedAction;

            const filteredLogs = filterAuditLogs(auditLogs, {
                from: document.getElementById("auditFilterFrom").value,
                to: document.getElementById("auditFilterTo").value,
                action: actionSelect.value,
                query: document.getElementById("auditFilterSearch").value
            });
            document.getElementById("auditResultsSummary").textContent =
                `Showing ${filteredLogs.length} of ${auditLogs.length} loaded entries${auditHasMore ? " (more available)" : " (all entries loaded)"}.`;
            const loadOlderButton = document.querySelector("#auditModal [data-action='loadOlderAuditLogs']");
            loadOlderButton.disabled = !auditHasMore || auditLoadingOlder;
            loadOlderButton.classList.toggle("hidden", !auditHasMore);
            tbody.innerHTML = "";

            if (filteredLogs.length === 0) {
                const row = document.createElement("tr");
                row.innerHTML = '<td colspan="5" class="p-6 text-center text-slate-500">No audit entries match these filters.</td>';
                tbody.appendChild(row);
                return;
            }

            filteredLogs.forEach(log => {
                const tr = document.createElement("tr");
                tr.className = "hover:bg-slate-50";

                const dateStr = formatTimestamp(log.timestamp);

                tr.innerHTML = `
                    <td class="p-2 font-mono text-slate-500 whitespace-nowrap">${escapeHTML(dateStr)}</td>
                    <td class="p-2 font-medium text-slate-800">${escapeHTML(log.user)} <span class="text-[10px] text-slate-400">(${escapeHTML(log.role)})</span></td>
                    <td class="p-2 font-bold font-mono text-slate-700">${escapeHTML(log.action)}</td>
                    <td class="p-2 font-mono text-emerald-800 font-bold">${escapeHTML(log.refCode)}</td>
                    <td class="p-2 text-slate-600">${escapeHTML(log.details)}</td>
                `;
                tbody.appendChild(tr);
            });
        }

        function resetAuditFilters() {
            document.getElementById("auditFilterFrom").value = "";
            document.getElementById("auditFilterTo").value = "";
            document.getElementById("auditFilterAction").value = "";
            document.getElementById("auditFilterSearch").value = "";
            renderAuditTrail();
        }

        async function loadOlderAuditLogs() {
            if (!auditHasMore || auditLoadingOlder || auditLogs.length === 0) return;
            auditLoadingOlder = true;
            renderAuditTrail();
            try {
                const before = String(auditLogs[auditLogs.length - 1].id);
                const state = await apiRequest("audit", { query: { before } });
                auditLogs = auditLogs.concat(state.auditLogs);
                auditHasMore = state.hasMore === true;
            } catch (error) {
                alert(error.message);
            } finally {
                auditLoadingOlder = false;
                renderAuditTrail();
            }
        }

        // The reset control is gone from the interface on purpose. The endpoint it called is
        // still guarded server-side, but the button was one misplaced click away from an empty
        // ledger, which is not a risk worth carrying for a feature nobody needs in production.

        // === AIP_FEATURES_START ===
        // Added in the completion pass: incremental live updates, analytics, bulk import,
        // account management and self-service password change. Kept in this module because
        // they share the app's state (aipEntries, currentRole, apiRequest, ...).

        // ---- Incremental live updates ----------------------------------------------------
        // The server already writes every change to ledger_events. Instead of downloading the
        // whole ledger every five seconds, the client asks only for what happened since its
        // cursor, then fetches the entries that moved. A full reload still runs on a slow tick,
        // on focus, and whenever the cursor would skip events.
        function startLiveUpdates() {
            if (!can("view.ledger")) return;
            window.setInterval(pollLedgerEvents, 4000);
            window.setInterval(() => refreshLedgerFromServer({ force: true }), 60000);
            window.addEventListener("focus", () => refreshLedgerFromServer({ force: true }));
        }

        async function pollLedgerEvents() {
            if (document.hidden || ledgerSaveRequests > 0) return;
            try {
                const result = await apiRequest("events", { query: { since: lastEventId } });
                const events = Array.isArray(result.events) ? result.events : [];
                if (result.truncated) {
                    await refreshLedgerFromServer({ force: true });
                    return;
                }
                if (events.length === 0) {
                    if (Number.isInteger(result.lastEventId) && result.lastEventId > lastEventId) lastEventId = result.lastEventId;
                    return;
                }
                await applyLedgerEvents(events, result.lastEventId);
            } catch (error) {
                console.error("Live update poll failed:", error);
            }
        }

        async function applyLedgerEvents(events, nextCursor) {
            let budgetChanged = false;
            let resetSeen = false;
            const changedIds = new Set();
            for (const event of events) {
                if (event.type === "reset") { resetSeen = true; continue; }
                if (event.type === "budget") { budgetChanged = true; continue; }
                if (event.entryId) changedIds.add(event.entryId);
            }
            if (resetSeen) {
                await refreshLedgerFromServer({ force: true });
                return;
            }
            if (changedIds.size > 0) {
                const result = await apiRequest("entries", { query: { ids: [...changedIds].join(",") } });
                const found = new Set();
                for (const entry of result.entries || []) { replaceEntry(entry); found.add(entry.id); }
                for (const id of changedIds) {
                    if (!found.has(id)) aipEntries = aipEntries.filter(item => item.id !== id);
                }
                populateFilterDropdowns();
                renderLedgerTable();
                renderMetrics();
                renderCpdoDashboard();
                if (can("view.budget")) renderExecutiveBudget();
            }
            if (budgetChanged && can("view.budget.objects")) {
                try {
                    const state = await apiRequest("budgets");
                    executiveBudgetEntries = state.entries;
                    officeExpenditureObjects = Array.isArray(state.officeObjects) ? state.officeObjects : officeExpenditureObjects;
                    executiveBudgetObligationTotals = Array.isArray(state.obligationTotals)
                        ? state.obligationTotals
                        : [];
                    renderMetrics();
                    renderCpdoDashboard();
                    renderExecutiveBudget();
                } catch (error) {
                    console.error("Budget refresh failed:", error);
                }
            }
            if (budgetChanged && can("view.ppa.budget")) {
                try {
                    const state = await apiRequest("ppa-budget-totals", { query: fiscalYearQuery() });
                    ppaBudgetTotals = state.entries || {};
                    renderMonitoringDashboard();
                } catch (error) {
                    console.error("PPA budget totals refresh failed:", error);
                }
            }
            if (budgetChanged && can("view.obligations")) {
                try {
                    const state = await apiRequest("obligation-requests", { query: fiscalYearQuery() });
                    obligationRequests = Array.isArray(state.requests) ? state.requests : [];
                    obligationOfficeBudgets = Array.isArray(state.officeBudgets) ? state.officeBudgets : [];
                    renderMetrics();
                    renderObligationRequests();
                } catch (error) {
                    console.error("ObR budget refresh failed:", error);
                }
            }
            if (Number.isInteger(nextCursor) && nextCursor > lastEventId) lastEventId = nextCursor;
        }

        // ---- Analytics and exceptions ----------------------------------------------------
        let analyticsReport = null;

        /**
         * Draws the office control from the scope the server actually applied.
         *
         * A city-wide reader gets the picker; an office administrator or encoder gets a fixed
         * label instead, because the server confines its answer to one department however it is
         * asked. Deriving the control from the answer -- rather than from the capability map
         * alone -- is what keeps the picker from offering a scope the server would refuse.
         */
        function applyAnalyticsScope(scope) {
            const wrap = document.getElementById("analyticsOfficeFilterWrap");
            const select = document.getElementById("analyticsOfficeFilter");
            const badge = document.getElementById("analyticsScopeBadge");
            const note = document.getElementById("analyticsScopeNote");
            if (!scope) return;
            const office = scope.officeCode ? officeNameFor(scope.officeCode) : "";
            if (scope.cityWide) {
                wrap.classList.remove("hidden");
                badge.classList.add("hidden");
                badge.classList.remove("flex");
                select.replaceChildren(new Option("All offices", "ALL"));
                for (const item of offices) select.add(new Option(item.name, item.code));
                select.value = scope.officeCode || "ALL";
                note.textContent = office
                    ? `Over-obligation, idle funds, financial/physical gaps and spending without progress for ${office}.`
                    : "Over-obligation, idle funds, financial/physical gaps and spending without progress for every posted AIP.";
                return;
            }
            wrap.classList.add("hidden");
            badge.classList.remove("hidden");
            badge.classList.add("flex");
            badge.title = office ? `Read-only: this view is limited to ${office}.` : "Read-only: this account has no office assigned.";
            document.getElementById("analyticsScopeText").textContent = office || "No office assigned";
            note.textContent = office
                ? `Your role reads the exceptions of one department only: ${office}.`
                : "No office is assigned to this account, so no department exceptions can be shown. An administrator sets the office on the Users screen.";
        }

        async function renderAnalytics() {
            if (!can("view.analytics")) return;
            const kpis = document.getElementById("analyticsKpis");
            const rows = document.getElementById("analyticsRows");
            const empty = document.getElementById("analyticsEmpty");
            const select = document.getElementById("analyticsOfficeFilter");
            kpis.innerHTML = '<p class="col-span-full text-xs text-slate-500">Loading analytics…</p>';
            rows.textContent = "";
            empty.classList.add("hidden");
            // Only a city-wide reader may name an office. A confined reader asks for nothing and
            // is answered with its own department, which is the scope the server holds it to.
            const query = { ...(fiscalYearQuery() || {}) };
            if (can("view.analytics.all") && select && select.value && select.value !== "ALL") query.office = select.value;
            try {
                analyticsReport = await apiRequest("analytics", { query: Object.keys(query).length ? query : undefined });
            } catch (error) {
                kpis.textContent = "";
                empty.textContent = error.message;
                empty.classList.remove("hidden");
                return;
            }
            const summary = analyticsReport.kpis;
            kpis.textContent = "";
            const cards = [
                ["Posted projects", Number(summary.projects).toLocaleString(), "text-slate-900"],
                ["Annual AIP", formatCurrency(summary.appropriation), "text-emerald-800"],
                ["Obligated", formatCurrency(summary.obligated), "text-amber-800"],
                ["Flagged PPAs", Number(summary.flagged).toLocaleString(), summary.flagged ? "text-red-700" : "text-slate-900"],
                ["Annual budget", formatCurrency(summary.released), "text-blue-800"],
                ["Unobligated balance", formatCurrency(summary.unobligated), "text-slate-800"],
                ["Financial utilization", summary.utilization === null ? "—" : summary.utilization.toFixed(1) + "%", "text-blue-800"],
                ["Physical progress", summary.progress === null ? "—" : summary.progress.toFixed(1) + "%", "text-teal-700"]
            ];
            for (const [label, value, tone] of cards) {
                const card = document.createElement("article");
                card.className = "rounded-xl border border-slate-200 bg-white p-4 shadow-sm";
                card.innerHTML = `<p class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">${escapeHTML(label)}</p><p class="mt-1 text-lg font-bold ${tone}">${escapeHTML(value)}</p>`;
                kpis.appendChild(card);
            }
            const kindLabels = analyticsReport.kinds || {};
            for (const row of analyticsReport.rows) {
                const tr = document.createElement("tr");
                tr.className = "hover:bg-slate-50";
                const chips = row.kinds.map(kind => {
                    const meta = kindLabels[kind] || { label: kind, severity: "warning" };
                    const tone = meta.severity === "danger" ? "bg-red-100 text-red-800 border-red-200" : "bg-amber-100 text-amber-800 border-amber-200";
                    return `<span class="mr-1 inline-block rounded-full border ${tone} px-2 py-0.5 text-[10px] font-semibold">${escapeHTML(meta.label)}</span>`;
                }).join("") || '<span class="inline-block rounded-full border border-slate-200 bg-slate-100 px-2 py-0.5 text-[10px] font-semibold text-slate-600">Not flagged</span>';
                const obligationSource = row.obligationSource === "OoE"
                    ? `Matched OoE obligation by office and AIP reference: ${formatCurrency(row.obligated)}`
                    : `${row.obligationSource || "AIP Performance"} obligations: ${formatCurrency(row.obligated)}`;
                tr.innerHTML = `
                    <td class="border-r border-slate-100 p-2.5"><div class="font-mono text-[10px] font-bold text-brand-700">${escapeHTML(row.aipRefCode)}</div><div class="font-medium text-slate-800">${escapeHTML(row.name)}</div></td>
                    <td class="border-r border-slate-100 p-2.5 text-slate-600">${escapeHTML(row.office)}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(row.appropriation)}</td>
                    <td title="Annual budget uses the office and AIP-linked budget; it falls back to the Annual AIP amount when no linked budget is recorded." class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(row.released)}</td>
                    <td title="${escapeHTML(obligationSource)}" class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(row.obligated)}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${row.utilization === null ? "—" : row.utilization.toFixed(1) + "%"}</td>
                    <td class="p-2.5">${chips || "—"}</td>
                `;
                rows.appendChild(tr);
            }
            document.getElementById("analyticsCount").textContent =
                `${Number(summary.projects).toLocaleString()} PPAs · ${Number(summary.flagged).toLocaleString()} flagged`;
            document.getElementById("analyticsUpdated").textContent = `Updated ${new Date().toLocaleTimeString([], { hour: "numeric", minute: "2-digit" })}`;
            applyAnalyticsScope(analyticsReport.scope);
            const scoped = analyticsReport.scope && !analyticsReport.scope.cityWide;
            empty.textContent = scoped && !analyticsReport.scope.officeCode
                ? "No office is assigned to this account, so no department exceptions can be shown."
                : "No posted PPAs found for the selected scope.";
            empty.classList.toggle("hidden", analyticsReport.rows.length > 0);
        }

        function exportAnalyticsCSV(format = "csv") {
            if (!analyticsReport || !Array.isArray(analyticsReport.rows) || analyticsReport.rows.length === 0) {
                alert("No posted PPA analytics data is available to export.");
                return;
            }
            const kindLabels = analyticsReport.kinds || {};
            // The export is the rows the caller was allowed to see, so the file and the audit
            // entry both name the department it covers -- a city-wide export says so instead.
            const scope = analyticsReport.scope || {};
            const scopeLabel = scope.officeCode ? officeNameFor(scope.officeCode) : "all offices";
            const header = ["AIP Reference Code", "Project", "Office", "Funding Source", "Annual AIP", "Annual Budget", "Obligated", "Unobligated", "Utilization (%)", "Physical Target", "Physical Actual", "Physical Progress (%)", "Exceptions"];
            const data = analyticsReport.rows.map(row => [
                row.aipRefCode, row.name, row.office, row.fundingSource, row.appropriation, row.released, row.obligated, row.unobligated,
                row.utilization === null ? "" : row.utilization.toFixed(2),
                row.target, row.actual,
                row.progress === null ? "" : row.progress.toFixed(2),
                row.kinds.map(kind => (kindLabels[kind] && kindLabels[kind].label) || kind).join("; ") || "Not flagged"
            ]);
            const csv = buildCsv([header, ...data]);
            if (format === "xlsx") {
                return downloadCsvAsXlsx(
                    csv,
                    "PPA Analytics",
                    `OCPDC_PPA_Analytics_${scope.officeCode ? scope.officeCode + "_" : ""}${new Date().toISOString().slice(0, 10)}.xlsx`,
                    "ANALYTICS",
                    `Exported ${analyticsReport.rows.length} PPA analytics rows to Excel (${scopeLabel}).`,
                    { title: "OCPDC PPA Tracker — Analytics & Exceptions", description: `Scope: ${scopeLabel} · Generated ${new Date().toLocaleDateString()}` }
                );
            }
            downloadCSV(csv, `OCPDC_PPA_Analytics_${scope.officeCode ? scope.officeCode + "_" : ""}${new Date().toISOString().slice(0, 10)}.csv`);
            logAuditAction("EXPORT_CSV", "ANALYTICS", `Exported ${analyticsReport.rows.length} PPA analytics rows (${scopeLabel}).`);
        }

        function exportAnalyticsXlsx() {
            return exportAnalyticsCSV("xlsx");
        }

        // ---- Bulk import ----------------------------------------------------------------
        let importCsvText = "";
        let importPreviewResult = null;
        let importPreviewAlreadyApproved = false;
        let importRowFilter = "issues";
        const IMPORT_HELP = {
            aip: "Columns: AIP Ref Code, Programs Projects and Activities, Implementing Office, Start Date, Completion Date, Expected Outputs, Funding Source, PS, MOOE, FE, CO, CC Adaptation, CC Mitigation, CC Typology Code (optional: MFO, Performance Indicators, Output Unit, Status). Blank Program and Office cells inherit the previous nonblank values. Re-importing exact codes fills only those blank fields on existing posted AIPs; all other existing data stays unchanged. New office names are created on commit, so verify spelling in the preview.",
            budget: "CSV columns: AIP Ref Code, Description, Funding Source, PS, MOOE, FE, CO (optional: Remarks and Special Purpose Amount). The FY 2026 executive workbook is scanned across its tabs: exact-reference rows from “2026 proposed LDRRM Plan” become AIP-linked Object of Expenditure details; identifiable 2026 office object-expenditure schedules become standalone General Fund entries; and official SPA amounts, including LDRRMF and 20% Development Fund, are imported into a separate fund amount that is not assigned to PS, MOOE, FE, or CO. AIP-linked entries remain available as expenditure details but are excluded from Executive Budget Recapitulation totals. GAD and other dedicated schedules use the same separate SPA amount. CPDO worksheets with an office/year header, account code, expenditure name, appropriation, and dated ObRe transactions are automatically routed to existing Objects of Expenditure by office, account code, and normalized name. The expenditure category is inherited from the matched object's assigned budget category; the account code is used only to resolve an object with multiple categories. Unmatched or ambiguous worksheets are skipped with a preview warning; no parent object or Annual Budget is created or changed. CPDO index source sheets and rows are retained for traceability, and repeated imports update matching transactions without duplicates. Standard CPDO register imports linked to posted AIPs remain supported. The alternate “FY 2026 LDRRM updated” sheet is not imported to avoid possible double-counting. Recap/history and unsupported tabs are not import sources.",
            monitoring: "Upload CSV UTF-8 or an Excel .xlsx workbook. CSV rows need AIP Ref Code and Implementing Office/Department. The official PPA Monitoring workbook is also supported: office/department tabs are detected automatically, matching POSTED PPA summary rows are imported, and unmatched or account-detail rows are ignored. Optional CSV columns include Q1-Q4 Target/Actual, Released, Obligated, Disbursed, Accomplishment, Remarks, Check Number, Proof of Payment, and Physical Remarks. Account-code rows must include Account Code and Object of Expenditure to match an existing linked register line; Q1-Q4 Plan and dated obligation fields are optional. Blank cells preserve stored values. Legacy .xls files should be saved as .xlsx first."
        };

        function openImportModal() {
            if (!can("import.aip") && !can("import.budget") && !can("import.monitoring")) return;
            importCsvText = "";
            importPreviewResult = null;
            importPreviewAlreadyApproved = false;
            document.getElementById("importModalTitle").textContent = "Bulk import";
            document.getElementById("importModalSubtitle").textContent =
                "Preview an AIP/PPA, budget, or PPA monitoring import. Nothing is written until you commit.";
            const importKind = document.getElementById("importKind");
            importKind.querySelector('[value="aip"]').hidden = !can("import.aip");
            importKind.querySelector('[value="budget"]').hidden = !can("import.budget");
            importKind.querySelector('[value="monitoring"]').hidden = !can("import.monitoring");
            importKind.value = can("import.aip") ? "aip" : can("import.budget") ? "budget" : "monitoring";
            document.getElementById("importAlreadyApproved").checked = false;
            updateImportApprovalOption();
            document.getElementById("importFile").value = "";
            document.getElementById("importPreview").classList.add("hidden");
            document.getElementById("importError").classList.add("hidden");
            document.getElementById("importCommit").disabled = true;
            document.getElementById("importCommit").textContent = "Commit import";
            document.getElementById("importRows").textContent = "";
            document.getElementById("importSummary").textContent = "";
            document.getElementById("importRowFilter").value = "issues";
            importRowFilter = "issues";
            document.getElementById("importHelp").textContent = IMPORT_HELP[document.getElementById("importKind").value];
            updateImportFileType();
            const modal = document.getElementById("importModal");
            modal.classList.remove("hidden");
            modal.classList.add("flex");
        }

        function openCpdoIndexImport() {
            const entry = executiveBudgetEntries.find(item => item.id === activeExecutiveBudgetIndexEntryId);
            const officeObject = officeExpenditureObjects.find(item =>
                String(item.id) === String(activeOfficeExpenditureObjectId));
            const fiscalYear = entry?.fiscalYear ?? officeObject?.fiscalYear;
            if ((!entry && !officeObject)
                || !can("import.budget")
                || fiscalYearLocked({ fiscalYears, activeFiscalYear }, fiscalYear)) return;
            openImportModal();
            const kind = document.getElementById("importKind");
            kind.value = "budget";
            onImportKindChange();
            document.getElementById("importModalTitle").textContent = "Import Index of Expenditure Workbook";
            document.getElementById("importModalSubtitle").textContent =
                "Worksheets are automatically routed to matching imported and office-level Objects of Expenditure.";
            document.getElementById("importHelp").textContent =
                "Choose the Index of Expenditure .xlsx workbook. The system routes each worksheet to an existing imported or office-level Object of Expenditure using fiscal year, office, account code, normalized expenditure name, and expenditure category. The preview shows each destination. No parent object or Annual Budget is created or changed. Unmatched or ambiguous worksheets are skipped with a reason; re-imports do not duplicate matching obligation records.";
        }

        function closeImportModal() {
            const modal = document.getElementById("importModal");
            modal.classList.add("hidden");
            modal.classList.remove("flex");
        }

        function onImportKindChange() {
            importPreviewResult = null;
            importCsvText = "";
            importPreviewAlreadyApproved = false;
            document.getElementById("importAlreadyApproved").checked = false;
            updateImportApprovalOption();
            document.getElementById("importPreview").classList.add("hidden");
            document.getElementById("importCommit").disabled = true;
            document.getElementById("importHelp").textContent = IMPORT_HELP[document.getElementById("importKind").value];
            updateImportFileType();
        }

        function updateImportFileType() {
            const monitoring = document.getElementById("importKind").value === "monitoring";
            document.getElementById("importFileLabel").textContent = monitoring ? "CSV or Excel .xlsx file" : "CSV or Excel file";
            document.getElementById("importFile").accept = ".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
        }

        function updateImportApprovalOption() {
            const option = document.getElementById("importApprovalOption");
            const available = document.getElementById("importKind").value === "aip" && can("aip.review") && can("import.aip");
            option.classList.toggle("hidden", !available);
            document.getElementById("importCommit").textContent =
                available && document.getElementById("importAlreadyApproved").checked
                    ? "Import as approved"
                    : "Commit import";
        }

        function onImportApprovalChange() {
            updateImportApprovalOption();
            importPreviewResult = null;
            document.getElementById("importPreview").classList.add("hidden");
            document.getElementById("importCommit").disabled = true;
        }

        function onImportFileChange() {
            importPreviewResult = null;
            importCsvText = "";
            document.getElementById("importPreview").classList.add("hidden");
            document.getElementById("importCommit").disabled = true;
        }

        function showImportError(message) {
            const box = document.getElementById("importError");
            box.textContent = message;
            box.classList.remove("hidden");
        }

        async function previewImport() {
            const file = document.getElementById("importFile").files[0];
            if (!file) {
                showImportError("Choose a CSV or Excel .xlsx workbook first.");
                return;
            }
            document.getElementById("importError").classList.add("hidden");
            const kind = document.getElementById("importKind").value;
            try {
                const bytes = new Uint8Array(await file.arrayBuffer());
                if (bytes[0] === 0x50 && bytes[1] === 0x4b) {
                    if (bytes.length > 5 * 1024 * 1024) {
                        throw new Error("Choose an Excel workbook no larger than 5 MB.");
                    }
                    let binary = "";
                    for (let offset = 0; offset < bytes.length; offset += 0x8000) {
                        binary += String.fromCharCode(...bytes.subarray(offset, offset + 0x8000));
                    }
                    importCsvText = `xlsx-base64:${btoa(binary)}`;
                } else {
                    if (bytes.length >= 4 && bytes[0] === 0xd0 && bytes[1] === 0xcf && bytes[2] === 0x11 && bytes[3] === 0xe0) {
                        throw new Error("Legacy .xls workbooks are not supported. Open the file in Excel and save it as .xlsx.");
                    }
                    importCsvText = new TextDecoder("utf-8").decode(bytes);
                }
                const alreadyApproved = kind === "aip"
                    && can("aip.review")
                    && can("import.aip")
                    && document.getElementById("importAlreadyApproved").checked;
                const result = await apiRequest("import-validate", { method: "POST", body: JSON.stringify({
                    kind,
                    csv: importCsvText,
                    alreadyApproved,
                    fiscalYear: ["budget", "monitoring"].includes(kind) ? selectedFiscalYear : undefined
                }) });
                importCsvText = result.normalizedCsv;
                importPreviewResult = result;
                importPreviewAlreadyApproved = alreadyApproved;
                renderImportPreview(result);
            } catch (error) {
                importPreviewResult = null;
                showImportError(error.message);
            }
        }

        function renderImportPreview(result) {
            const summaryBox = document.getElementById("importSummary");
            summaryBox.textContent = "";
            const summaryCards = [["Rows", result.summary.rows], ["Ready", result.summary.rows - result.summary.error - result.summary.skip], ["Duplicates", result.summary.duplicate || 0], ["Skipped", result.summary.skip], ["Warnings", result.summary.warn], ["Errors", result.summary.error]];
            if (result.kind === "budget" && result.summary.office) {
                summaryCards.splice(2, 0, ["Office-level appropriations", result.summary.office]);
            }
            if (result.kind === "budget" && result.summary.index) {
                summaryCards.splice(2, 0, ["Index worksheets", result.summary.index]);
            }
            for (const [label, value] of summaryCards) {
                const card = document.createElement("div");
                card.className = "rounded-lg border border-slate-200 bg-slate-50 p-3";
                const tone = label === "Errors" && value > 0 ? "text-red-700" : "text-slate-800";
                card.innerHTML = `<p class="text-[10px] uppercase tracking-wide text-slate-500">${escapeHTML(label)}</p><p class="mt-1 text-lg font-bold ${tone}">${Number(value).toLocaleString()}</p>`;
                summaryBox.appendChild(card);
            }
            renderImportRows(result);
            document.getElementById("importPreview").classList.remove("hidden");
            document.getElementById("importCommit").disabled = result.summary.error > 0 || result.summary.rows === 0 || result.summary.rows === result.summary.skip;
        }

        function renderImportRows(result) {
            const body = document.getElementById("importRows");
            body.textContent = "";
            const visibleRows = result.rows.filter(row => {
                if (importRowFilter === "issues") return row.status === "warn" || row.status === "error";
                if (importRowFilter === "warnings") return row.status === "warn";
                if (importRowFilter === "errors") return row.status === "error";
                return true;
            });
            for (const row of visibleRows) {
                const tr = document.createElement("tr");
                const tone = row.status === "error" ? "text-red-700" : row.status === "warn" ? "text-amber-700" : "text-emerald-700";
                const notes = [...row.errors, ...row.warnings].join(" ") || "—";
                const duplicate = result.kind === "aip" && !!row.duplicate;
                const sourceLocation = row.sourceSheet
                    ? `${row.sourceSheet} · Row ${row.sourceRow || row.line}`
                    : String(row.sourceRow || row.line);
                const actions = [];
                if (duplicate) {
                    actions.push(`<div class="mb-1 flex min-w-56 items-center gap-1"><input type="text" maxlength="80" aria-label="New AIP reference code for row ${escapeHTML(row.sourceRow || row.line)}" data-import-ref-input="${row.line}" value="${escapeHTML(row.aipRefCode)}" class="min-w-0 flex-1 rounded border border-slate-300 px-2 py-1 font-mono text-[10px] uppercase"><button type="button" data-action="editImportReference" data-import-line="${row.line}" class="rounded border border-brand-300 px-2 py-1 text-[10px] font-semibold text-brand-700 hover:bg-brand-50">Apply</button></div>`);
                }
                if (row.officeCorrectionRequired) {
                    const options = [...(result.offices || [])]
                        .sort((left, right) => compareOfficeNames(left.name, right.name))
                        .map(office =>
                        `<option value="${escapeHTML(office.name)}">${escapeHTML(office.name)}</option>`
                    ).join("");
                    actions.push(`<div class="flex min-w-56 items-center gap-1"><select aria-label="Office for row ${escapeHTML(row.sourceRow || row.line)}" data-import-office-select="${row.line}" class="min-w-0 flex-1 rounded border border-slate-300 px-2 py-1 text-[10px]"><option value="" selected>Choose the correct office</option>${options}</select><button type="button" data-action="editImportOffice" data-import-line="${row.line}" class="rounded border border-brand-300 px-2 py-1 text-[10px] font-semibold text-brand-700 hover:bg-brand-50">Apply</button></div>`);
                } else if (row.newOfficeName) {
                    actions.push(`<span class="text-xs text-slate-600">Will be created when you import: ${escapeHTML(row.newOfficeName)}</span>`);
                }
                const destination = row.budgetEntryDestination;
                const destinationCategory = {
                    psAmount: "PS",
                    mooeAmount: "MOOE",
                    feAmount: "FE",
                    coAmount: "CO"
                }[destination?.category] || "";
                const destinationLabel = destination
                    ? [
                        destination.objectType === "OFFICE" ? "Office-level object" : "Executive Budget object",
                        destination.office,
                        destination.accountCode,
                        destination.description,
                        destinationCategory
                    ]
                        .filter(Boolean)
                        .map(value => escapeHTML(value))
                        .join(" · ")
                    : "";
                const action = actions.length
                    ? actions.join("")
                    : row.action === "index" ? destinationLabel
                        ? `Index to ${destinationLabel}`
                        : "Index of Expenditure"
                        : row.action === "skip" ? "Skipped"
                            : "—";
                tr.innerHTML = `<td class="p-2 font-mono">${escapeHTML(sourceLocation)}</td><td class="p-2 font-semibold ${tone}">${escapeHTML(row.status.toUpperCase())}</td><td class="p-2 text-slate-600">${escapeHTML(notes)}</td><td class="p-2">${action}</td>`;
                body.appendChild(tr);
            }
            if (visibleRows.length === 0) {
                const empty = document.createElement("tr");
                empty.innerHTML = `<td colspan="4" class="p-4 text-center text-slate-500">No ${escapeHTML(importRowFilter === "issues" ? "warnings or errors" : importRowFilter)} found.</td>`;
                body.appendChild(empty);
            }
        }

        function filterImportRows(element) {
            importRowFilter = element.value;
            if (importPreviewResult) renderImportRows(importPreviewResult);
        }

        async function editImportReference(element) {
            if (!importPreviewResult || !importCsvText) return;
            const rowLine = Number(element.dataset.importLine);
            const row = importPreviewResult.rows.find(item => item.line === rowLine);
            const column = importPreviewResult.headerMap.aipRefCode;
            if (!row || !Number.isInteger(column)) {
                showImportError("Could not locate the AIP reference code in that import row. Preview the file again.");
                return;
            }
            const input = document.querySelector(`[data-import-ref-input="${rowLine}"]`);
            if (!input) return;
            const cells = parseCsv(importCsvText);
            const csvRowIndex = rowLine - 1;
            if (!cells[csvRowIndex]) {
                showImportError("Could not locate that row in the import file. Preview the file again.");
                return;
            }
            while (cells[csvRowIndex].length <= column) cells[csvRowIndex].push("");
            cells[csvRowIndex][column] = input.value.trim();
            importCsvText = buildCsv(cells);
            document.getElementById("importError").classList.add("hidden");
            element.disabled = true;
            try {
                const result = await apiRequest("import-validate", {
                    method: "POST",
                    body: JSON.stringify({
                        kind: importPreviewResult.kind,
                        csv: importCsvText,
                        alreadyApproved: importPreviewAlreadyApproved,
                        fiscalYear: importPreviewResult.kind === "monitoring" ? selectedFiscalYear : undefined
                    })
                });
                importCsvText = result.normalizedCsv;
                importPreviewResult = result;
                renderImportPreview(result);
            } catch (error) {
                showImportError(error.message);
                element.disabled = false;
            }
        }

        async function editImportOffice(element) {
            if (!importPreviewResult || !importCsvText) return;
            const rowLine = Number(element.dataset.importLine);
            const row = importPreviewResult.rows.find(item => item.line === rowLine);
            const column = importPreviewResult.headerMap[importPreviewResult.kind === "aip" ? "officeDepartment" : "office"];
            const select = document.querySelector(`[data-import-office-select="${rowLine}"]`);
            if (!row || !Number.isInteger(column) || !select) {
                showImportError("Could not locate the office in that import row. Preview the file again.");
                return;
            }
            if (!select.value) {
                showImportError("Choose the correct office before importing this row.");
                return;
            }
            const cells = parseCsv(importCsvText);
            const csvRowIndex = rowLine - 1;
            if (!cells[csvRowIndex]) {
                showImportError("Could not locate that row in the import file. Preview the file again.");
                return;
            }
            while (cells[csvRowIndex].length <= column) cells[csvRowIndex].push("");
            cells[csvRowIndex][column] = select.value;
            importCsvText = buildCsv(cells);
            document.getElementById("importError").classList.add("hidden");
            element.disabled = true;
            try {
                const result = await apiRequest("import-validate", {
                    method: "POST",
                    body: JSON.stringify({
                        kind: importPreviewResult.kind,
                        csv: importCsvText,
                        alreadyApproved: importPreviewAlreadyApproved,
                        fiscalYear: importPreviewResult.kind === "monitoring" ? selectedFiscalYear : undefined
                    })
                });
                importCsvText = result.normalizedCsv;
                importPreviewResult = result;
                renderImportPreview(result);
            } catch (error) {
                showImportError(error.message);
                element.disabled = false;
            }
        }

        async function commitImport() {
            if (!importPreviewResult || !importCsvText) return;
            if (importPreviewAlreadyApproved && !window.confirm("Import these new AIP entries as already approved and POSTED? This records you as the approver and does not require a quarterly budget plan.")) return;
            const kind = document.getElementById("importKind").value;
            const button = document.getElementById("importCommit");
            button.disabled = true;
            try {
                const result = await apiRequest("import-commit", {
                    method: "POST",
                    body: JSON.stringify({
                        kind,
                        csv: importCsvText,
                        hash: importPreviewResult.hash,
                        alreadyApproved: importPreviewAlreadyApproved,
                        fiscalYear: ["budget", "monitoring"].includes(kind) ? selectedFiscalYear : undefined
                    })
                });
                closeImportModal();
                if (Array.isArray(result.offices) && result.offices.length) {
                    offices = [...result.offices].sort((left, right) => compareOfficeNames(left.name, right.name));
                    populateOfficeOptions();
                    populateFilterDropdowns();
                }
                await refreshLedgerFromServer({ force: true });
                if (activeExecutiveBudgetIndexEntryId && isModalOpen("executiveBudgetIndexModal")) {
                    viewExecutiveBudgetObjectIndex(activeExecutiveBudgetIndexEntryId);
                } else if (activeOfficeExpenditureObjectId && isModalOpen("executiveBudgetIndexModal")) {
                    viewOfficeExpenditureObjectIndex(activeOfficeExpenditureObjectId);
                }
                alert(kind === "monitoring"
                    ? `PPA monitoring import complete: ${result.updated} PPA(s) updated, ${result.skipped || 0} skipped. Existing dated obligations were preserved unless an imported transaction matched them.`
                    : `Import complete: ${result.created} created, ${result.updated} updated, ${result.officeBudgetEntries || 0} office-level appropriation lines imported, ${result.registerEntries || 0} CPDO register lines imported, ${result.indexEntries || 0} Index of Expenditure worksheets imported, ${result.skipped || 0} skipped.`);
            } catch (error) {
                showImportError(error.message);
                button.disabled = false;
            }
        }

        // ---- Account management ----------------------------------------------------------
        function renderUserAccounts(users) {
            const list = document.getElementById("userList");
            list.textContent = "";
            const roleOptions = Object.keys(roleLabels);
            for (const account of users) {
                const row = document.createElement("div");
                row.className = "flex flex-wrap items-center justify-between gap-2 py-2.5";
                const name = document.createElement("span");
                name.className = "min-w-[10rem] flex-1 font-medium text-slate-800";
                name.textContent = `${account.name} (@${account.username})`;
                name.title = account.officeName ? `${account.roleLabel} · ${account.officeName}` : `${account.roleLabel} · no office assigned`;
                const role = document.createElement("select");
                role.className = "rounded border border-slate-300 p-1.5 text-xs";
                role.setAttribute("aria-label", `Role for ${account.name}`);
                for (const option of roleOptions) {
                    role.add(new Option(roleLabels[option] || option, option, false, option === account.role));
                }
                role.addEventListener("change", () => updateUserAccount(account.id, { role: role.value }));
                // The office assignment is what scopes an encoder to its department, so it is
                // edited here beside the role rather than hidden in the database.
                const office = document.createElement("select");
                office.className = "max-w-[15rem] rounded border border-slate-300 p-1.5 text-xs";
                office.setAttribute("aria-label", `Office for ${account.name}`);
                office.add(new Option("Not assigned", "", false, !account.officeCode));
                for (const option of offices) office.add(new Option(option.name, option.code, false, option.code === account.officeCode));
                office.addEventListener("change", () => updateUserAccount(account.id, { officeCode: office.value }));
                const active = document.createElement("button");
                active.type = "button";
                active.className = "rounded border px-2 py-1 text-[10px] font-semibold " + (account.isActive ? "border-amber-200 text-amber-800 hover:bg-amber-50" : "border-emerald-200 text-emerald-800 hover:bg-emerald-50");
                active.textContent = account.isActive ? "Deactivate" : "Activate";
                active.addEventListener("click", () => updateUserAccount(account.id, { isActive: !account.isActive }));
                const reset = document.createElement("button");
                reset.type = "button";
                reset.className = "rounded border border-blue-200 px-2 py-1 text-[10px] font-semibold text-blue-800 hover:bg-blue-50";
                reset.textContent = "Reset password";
                reset.addEventListener("click", () => resetUserPassword(account));
                const remove = document.createElement("button");
                remove.type = "button";
                remove.className = "rounded border border-red-200 px-2 py-1 text-[10px] font-semibold text-red-800 hover:bg-red-50";
                remove.textContent = "Delete";
                remove.disabled = Number(account.id) === Number(currentUser.id);
                remove.title = remove.disabled ? "You cannot delete your own account." : "Permanently delete this account";
                remove.addEventListener("click", () => deleteUserAccount(account));
                row.append(name, role, office, active, reset, remove);
                list.appendChild(row);
            }
        }

        async function deleteUserAccount(account) {
            const confirmed = window.confirm(
                `Permanently delete ${account.name} (@${account.username})?\n\nThis cannot be undone. Existing ledger and audit records will remain.`
            );
            if (!confirmed) return;
            try {
                await apiRequest("user-delete", {
                    method: "POST",
                    body: JSON.stringify({ id: account.id })
                });
                await openUsersModal();
            } catch (error) {
                alert(error.message);
            }
        }

        async function updateUserAccount(id, changes) {
            try {
                const result = await apiRequest("user-update", { method: "POST", body: JSON.stringify({ id, ...changes }) });
                // An administrator editing its own account -- setting the office that scopes its
                // AIP authority, most importantly -- changes what the shell may draw, so the
                // server answers with the refreshed session and it is applied here.
                if (result && result.session) {
                    applySession(result.session);
                    updateRoleUI();
                }
            } catch (error) {
                alert(error.message);
            }
            await openUsersModal();
        }

        async function resetUserPassword(account) {
            const password = window.prompt(`Temporary password for ${account.name} (12+ characters, upper case, lower case, a number and a symbol):`);
            if (!password) return;
            await updateUserAccount(account.id, { newPassword: password });
        }

        // ---- Self-service password change ------------------------------------------------
        /**
         * Reveals a password field as plain text, or hides it again.
         *
         * A temporary password comes from someone else and is easy to mistype, so every field of
         * the change dialog can be checked while it is typed. The control names the field it owns
         * with data-arg, and the mode is mirrored onto the button so the label and icon agree with
         * what the field is showing.
         */
        function togglePasswordVisibility(id) {
            const input = document.getElementById(id);
            if (!input) return;
            setPasswordVisibility(id, input.type === "password");
        }

        /** Shows or hides one password field and its toggle in step. */
        function setPasswordVisibility(id, show) {
            const input = document.getElementById(id);
            if (!input) return;
            input.type = show ? "text" : "password";
            const button = input.parentElement ? input.parentElement.querySelector("[data-action]") : null;
            if (!button) return;
            button.setAttribute("aria-label", (show ? "Hide" : "Show") + " password");
            button.setAttribute("aria-pressed", show ? "true" : "false");
            const icon = button.querySelector("i");
            if (icon) icon.className = show ? "fa-regular fa-eye-slash" : "fa-regular fa-eye";
        }

        /** Puts every field of the dialog back to hidden, its toggle back to "Show". */
        function resetPasswordVisibility() {
            for (const id of ["changePasswordCurrent", "changePasswordNew", "changePasswordConfirm"]) {
                setPasswordVisibility(id, false);
            }
        }

        /**
         * Paints the new password's standing against the server's policy, one row per requirement.
         *
         * The rules come from password.js, which mirrors `validate_password_policy()` in
         * ledger_store.php, so this previews the server's answer rather than stating a second,
         * weaker policy: a row shown unmet is a password the server would still refuse. A row
         * carries its answer in data-met, so the state is readable without reading a colour.
         */
        function renderPasswordPolicy() {
            const list = document.getElementById("changePasswordPolicy");
            if (!list) return;
            const field = document.getElementById("changePasswordNew");
            const checks = passwordPolicyChecks(field ? field.value : "", currentUser ? currentUser.username : "");
            // The rules do not change between keystrokes, so the rows are built once and then
            // only their state is rewritten.
            if (list.children.length !== checks.length) {
                list.replaceChildren();
                for (const check of checks) {
                    const item = document.createElement("li");
                    item.dataset.rule = check.key;
                    const icon = document.createElement("i");
                    icon.setAttribute("aria-hidden", "true");
                    item.append(icon, document.createElement("span"));
                    list.appendChild(item);
                }
            }
            checks.forEach((check, index) => {
                const item = list.children[index];
                item.dataset.met = check.met ? "true" : "false";
                item.className = "flex items-center gap-1.5 " + (check.met ? "text-emerald-700" : "text-slate-500");
                item.setAttribute("aria-label", check.label + (check.met ? ": met" : ": not met"));
                const icon = item.querySelector("i");
                if (icon) icon.className = (check.met ? "fa-solid fa-circle-check" : "fa-regular fa-circle") + " text-[10px]";
                const label = item.querySelector("span");
                if (label) label.textContent = check.label;
            });
        }

        document.getElementById("changePasswordNew").addEventListener("input", renderPasswordPolicy);

        function openChangePasswordModal(force = false) {
            // The wording and the requirement follow the account, not the control that opened the
            // dialog: the header's own button passes `false`, but an account still holding a
            // temporary password is here to replace it either way.
            const mustChange = force === true || (currentUser && currentUser.mustChangePassword === true);
            document.getElementById("changePasswordForm").reset();
            resetPasswordVisibility();
            renderPasswordPolicy();
            document.getElementById("changePasswordError").classList.add("hidden");
            document.getElementById("changePasswordHint").textContent = mustChange
                ? "Your password must be changed before you continue. Use 12+ characters with upper case, lower case, a number and a symbol."
                : "Use 12+ characters with upper case, lower case, a number and a symbol.";
            openModal("changePasswordModal");
            const current = document.getElementById("changePasswordCurrent");
            if (current) current.focus();
        }

        /**
         * Dismisses the dialog.
         *
         * Closing it never dismisses the requirement itself -- the server still refuses every
         * other action while a temporary password stands -- so a voluntary cancel is honest and a
         * forced one simply says why the app is still waiting.
         */
        function closeChangePasswordModal() {
            closeModal("changePasswordModal");
            if (currentUser && currentUser.mustChangePassword) {
                reportLoadProblem("Your temporary password must be changed before you can use the app. Open Change password from the account menu when you are ready.");
            }
        }

        // Escape and a click on the backdrop dismiss the dialog like every other overlay.
        document.getElementById("changePasswordModal").addEventListener("click", event => {
            if (event.target === event.currentTarget) closeChangePasswordModal();
        });
        document.addEventListener("keydown", event => {
            if (event.key === "Escape" && isModalOpen("changePasswordModal")) closeChangePasswordModal();
        });

        document.getElementById("changePasswordForm").addEventListener("submit", async event => {
            event.preventDefault();
            const error = document.getElementById("changePasswordError");
            error.classList.add("hidden");
            const currentPassword = document.getElementById("changePasswordCurrent").value;
            const newPassword = document.getElementById("changePasswordNew").value;
            if (newPassword !== document.getElementById("changePasswordConfirm").value) {
                error.textContent = "The new passwords do not match.";
                error.classList.remove("hidden");
                return;
            }
            try {
                await apiRequest("change-password", { method: "POST", body: JSON.stringify({ currentPassword, newPassword }) });
                if (currentUser) currentUser.mustChangePassword = false;
                closeChangePasswordModal();
                // A forced change happens before the ledger is loaded; resume initialization now
                // that the server will accept reads again.
                if (!applicationDataLoaded) await loadApplicationData();
            } catch (exception) {
                error.textContent = exception.message;
                error.classList.remove("hidden");
            }
        });
        // === AIP_FEATURES_END ===

        // === Review inbox and reports ==========================================================
        function updateReviewInboxBadge() {
            const pending = aipEntries.filter(item => item.status === "PENDING").length;
            const inboxBadge = document.getElementById("reviewInboxBadge");
            if (inboxBadge) {
                inboxBadge.textContent = pending ? String(pending) : "";
                inboxBadge.classList.toggle("hidden", pending === 0);
            }
        }

        // ---- Review thread and decisions --------------------------------------------------
        async function loadReviewHistory(entryId, force = false) {
            if (!force && reviewHistoryCache[entryId]) return reviewHistoryCache[entryId];
            try {
                const result = await apiRequest("review-history", { query: { id: entryId } });
                reviewHistoryCache[entryId] = Array.isArray(result.events) ? result.events : [];
            } catch (error) {
                reviewHistoryCache[entryId] = [];
            }
            return reviewHistoryCache[entryId];
        }

        function renderReviewThreadInto(containerId, entryId) {
            const container = document.getElementById(containerId);
            if (!container) return;
            const events = reviewHistoryCache[entryId] || [];
            if (events.length === 0) {
                container.textContent = "No review events recorded yet.";
                return;
            }
            container.textContent = "";
            for (const event of events) {
                const line = document.createElement("div");
                line.className = "rounded border border-slate-100 bg-slate-50 p-2";
                line.innerHTML = '<p class="font-semibold text-slate-700">' + escapeHTML(describeReviewEvent(event)) + '</p>'
                    + '<p class="text-[10px] text-slate-400">' + escapeHTML(formatTimestamp(event.createdAt)) + ' \u00b7 ' + escapeHTML(String(event.actor || "")) + '</p>'
                    + (event.message ? '<p class="mt-1 text-slate-600">' + escapeHTML(event.message) + '</p>' : "");
                container.appendChild(line);
            }
        }

        function buildReviewCard(entry, mayDecide) {
            const card = document.createElement("article");
            card.className = "rounded-xl border border-slate-200 bg-white shadow-sm";
            const header = document.createElement("div");
            header.className = "flex flex-col gap-2 border-b border-slate-200 bg-slate-50 px-4 py-3 sm:flex-row sm:items-start sm:justify-between";
            header.innerHTML = '<div><p class="font-mono text-[10px] font-bold text-brand-700">' + escapeHTML(entry.aipRefCode) + '</p>'
                + '<p class="text-sm font-bold text-slate-800">' + escapeHTML(entry.ppaDescription) + '</p>'
                + '<p class="text-[11px] text-slate-500">' + escapeHTML(entry.officeDepartment) + ' \u00b7 ' + formatCurrency(entryTotal(entry)) + ' \u00b7 ' + escapeHTML(entry.fundingSource) + '</p></div>'
                + '<span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold ' + statusTone(entry.status) + '">' + escapeHTML(statusLabel(entry.status)) + '</span>';
            card.appendChild(header);
            const body = document.createElement("div");
            body.className = "flex flex-wrap items-center justify-between gap-3 p-4";
            const safeId = escapeHTML(entry.id);
            body.innerHTML = '<p class="text-xs text-slate-600">Open the submitted AIP in matrix layout to review its allocation, schedule, outputs, and climate tagging.</p>'
                + '<button type="button" data-entry-id="' + safeId + '" data-arg-from="entryId" data-action="openReviewThread" class="rounded-lg bg-violet-700 px-3 py-2 text-xs font-semibold text-white hover:bg-violet-800"><i class="fa-solid fa-table-list mr-1.5"></i>'
                + (mayDecide ? "Review AIP Matrix" : "View AIP Matrix")
                + '</button>';
            card.appendChild(body);
            if (mayDecide) {
                const actions = document.createElement("div");
                actions.className = "grid gap-3 border-t border-slate-200 p-4";
                actions.innerHTML = '<label class="block text-[11px] font-semibold text-slate-700">Review remarks'
                    + '<textarea id="reviewInboxRemarks-' + safeId + '" rows="2" maxlength="4000" class="mt-1 w-full rounded border border-slate-300 p-2 text-xs font-normal" placeholder="Optional for approval; required to request an update or deny."></textarea>'
                    + '</label><div class="flex flex-wrap justify-end gap-2">'
                    + '<button type="button" data-action="decideReviewEntry" data-review-id="' + safeId + '" data-decision="approve" data-message-from="reviewInboxRemarks-' + safeId + '" class="rounded border border-emerald-200 px-3 py-1.5 text-[11px] font-semibold text-emerald-800 hover:bg-emerald-50">Approve</button>'
                    + '<button type="button" data-action="decideReviewEntry" data-review-id="' + safeId + '" data-decision="request_changes" data-message-from="reviewInboxRemarks-' + safeId + '" class="rounded border border-orange-200 px-3 py-1.5 text-[11px] font-semibold text-orange-800 hover:bg-orange-50">Request update</button>'
                    + '<button type="button" data-action="decideReviewEntry" data-review-id="' + safeId + '" data-decision="reject" data-message-from="reviewInboxRemarks-' + safeId + '" class="rounded border border-red-200 px-3 py-1.5 text-[11px] font-semibold text-red-800 hover:bg-red-50">Deny</button>'
                    + '<button type="button" data-action="submitReviewInboxComment" data-entry-id="' + safeId + '" data-arg-from="entryId" class="rounded border border-slate-300 px-3 py-1.5 text-[11px] font-semibold text-slate-700 hover:bg-slate-100">Add remarks</button>'
                    + '</div>';
                card.appendChild(actions);
            }
            return card;
        }

        async function renderReviewInbox() {
            const container = document.getElementById("reviewInboxRows");
            if (!container) return;
            const pending = aipEntries.filter(item => item.status === "PENDING");
            const mayDecide = can("aip.review");
            updateReviewInboxBadge();
            document.getElementById("reviewInboxSubtitle").textContent = mayDecide
                ? "Submitted projects awaiting a decision, with the full review thread."
                : "Submissions and their review thread. CPDC administrators decide.";
            container.textContent = "";
            document.getElementById("reviewInboxEmpty").classList.toggle("hidden", pending.length > 0);
            for (const entry of pending) {
                const yearLocked = fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
                container.appendChild(buildReviewCard(entry, mayDecide && !yearLocked));
            }
        }

        function renderAipReviewMatrix(entry) {
            const body = document.getElementById("reviewAipMatrixRow");
            const planStatus = document.getElementById("reviewAipPlanStatus");
            if (!body || !planStatus) return;
            const planValid = Boolean(entry.budgetPlan)
                && Object.keys(entry.budgetPlan).length > 0
                && validateBudgetPlan(entry, getBudgetPlan(entry));
            const values = [
                `<span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold ${statusTone(entry.status)}">${escapeHTML(statusLabel(entry.status))}</span>`,
                escapeHTML(entry.aipRefCode || "—"),
                escapeHTML(entry.ppaDescription || "—"),
                escapeHTML(entry.officeDepartment || "—"),
                escapeHTML(entry.startDate || "—"),
                escapeHTML(entry.completionDate || "—"),
                escapeHTML(entry.expectedOutputs || "—"),
                escapeHTML(displayFundingSource(entry.fundingSource) || "—"),
                formatCurrency(entry.psAmount),
                formatCurrency(entry.mooeAmount),
                formatCurrency(entry.feAmount),
                formatCurrency(entry.coAmount),
                formatCurrency(entryTotal(entry)),
                formatCurrency(entry.ccAdaptation),
                formatCurrency(entry.ccMitigation),
                escapeHTML(entry.ccTypologyCode || "—")
            ];
            body.innerHTML = `<tr>${values.map((value, index) =>
                `<td class="border-r border-slate-100 p-2 align-top ${index >= 8 && index <= 14 ? "text-right font-mono" : ""}">${value}</td>`
            ).join("")}</tr>`;
            planStatus.textContent = planValid
                ? "Quarterly budget plan is complete."
                : "Budget will complete the quarterly plan after CPDC approves this AIP.";
            planStatus.className = `text-[11px] font-semibold ${planValid ? "text-emerald-700" : "text-slate-600"}`;
        }

        async function openReviewThread(entryId) {
            const entry = aipEntries.find(e => e.id === entryId);
            if (!entry) return;
            document.getElementById("reviewThreadModalTitle").textContent = can("aip.review") && entry.status === "PENDING"
                ? "Review AIP Submission"
                : "AIP Review History";
            document.getElementById("reviewThreadModalSubtitle").textContent = entry.ppaDescription + " \u00b7 " + statusLabel(entry.status);
            renderAipReviewMatrix(entry);
            const decideBox = document.getElementById("reviewThreadModalDecide");
            const editButton = document.getElementById("reviewThreadModalEdit");
            const editLock = document.getElementById("reviewThreadModalEditLock");
            const canEdit = canEditAipEntry(entry);
            editButton.classList.toggle("hidden", !canEdit);
            if (canEdit) {
                editButton.dataset.entryId = entryId;
            } else {
                delete editButton.dataset.entryId;
            }
            editLock.classList.toggle("hidden", entry.status !== "POSTED");
            const buttons = decideBox.querySelectorAll("[data-decision]");
            document.getElementById("reviewAipDecisionError").classList.add("hidden");
            const canDecide = can("aip.review")
                && entry.status === "PENDING"
                && !fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear);
            if (canDecide) {
                decideBox.classList.remove("hidden");
                document.getElementById("reviewThreadModalMessage").value = "";
                for (const button of buttons) {
                    button.dataset.reviewId = entryId;
                    button.disabled = false;
                    button.classList.remove("cursor-not-allowed", "opacity-50");
                    button.title = "";
                }
            } else {
                decideBox.classList.add("hidden");
                for (const button of buttons) {
                    delete button.dataset.reviewId;
                    button.disabled = false;
                    button.classList.remove("cursor-not-allowed", "opacity-50");
                    button.title = "";
                }
            }
            openModal("reviewThreadModal");
            const eventsEl = document.getElementById("reviewThreadModalEvents");
            eventsEl.textContent = "Loading\u2026";
            await loadReviewHistory(entryId, true);
            renderReviewThreadInto("reviewThreadModalEvents", entryId);
        }

        function closeReviewThreadModal() {
            closeModal("reviewThreadModal");
        }

        /** Sends one review decision and refreshes everything it touches. */
        async function sendReviewDecision(id, decision, message) {
            const entry = aipEntries.find(e => e.id === id);
            try {
                const result = adoptEvent(await apiRequest("review-decide", {
                    method: "POST",
                    body: JSON.stringify(buildReviewDecisionPayload(id, decision, message, entryRevision(entry)))
                }));
                replaceEntry(entry && decision === "comment" ? { ...entry, ...result.entry } : result.entry);
                delete reviewHistoryCache[id];
                populateFilterDropdowns();
                renderLedgerTable();
                renderMetrics();
                renderCpdoDashboard();
                if (dashboardView === "review") await renderReviewInbox();
                await logAuditAction("REVIEW_" + String(decision).toUpperCase(), entry ? entry.aipRefCode : id, "Recorded a review decision: " + decision + ".");
                if (decision === "approve") notify("The AIP was approved and posted.");
            } catch (error) {
                if (error.status === 409 && error.current) {
                    replaceEntry(error.current);
                    renderLedgerTable();
                }
                notify(error.message);
            }
        }

        async function decideReviewEntry(element) {
            const id = element.dataset.reviewId;
            const decision = element.dataset.decision;
            if (!id || !decision) return;
            const entry = aipEntries.find(e => e.id === id);
            if (!entry || !can("aip.review")) return;
            if (fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear)) {
                notify("Old fiscal years are view-only; review decisions cannot be saved.");
                return;
            }
            const messageEl = element.dataset.messageFrom
                ? document.getElementById(element.dataset.messageFrom)
                : document.getElementById("reviewMessage-" + id);
            const message = messageEl ? messageEl.value : "";
            if (requiresReviewMessage(decision) && !message.trim()) {
                notify("A reason is required when requesting changes or rejecting an AIP.");
                return;
            }
            if (requiresReviewMessage(decision) && !window.confirm("Record this decision? The encoder is told the reason you gave.")) return;
            await sendReviewDecision(id, decision, message);
            if (isModalOpen("reviewThreadModal")) closeReviewThreadModal();
        }

        async function decideAipMatrixEntry(element) {
            const id = element.dataset.reviewId;
            const decision = element.dataset.decision;
            if (!id || !["approve", "reject"].includes(decision)) return;
            const entry = aipEntries.find(item => item.id === id);
            if (!entry || entry.status !== "PENDING" || !can("aip.review")) return;
            if (fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear)) {
                notify("Old fiscal years are view-only; review decisions cannot be saved.");
                return;
            }
            let message = "";
            if (decision === "reject") {
                message = window.prompt(`Reason for denying ${entry.aipRefCode}:`) ?? "";
                if (!message.trim()) {
                    notify("A reason is required when denying an AIP.");
                    return;
                }
                if (!window.confirm("Record this denial? The encoder is told the reason you gave.")) return;
            }
            await sendReviewDecision(id, decision, message);
        }

        async function submitReviewInboxComment(entryId) {
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry || !can("review.comment")) return;
            if (fiscalYearLocked({ fiscalYears, activeFiscalYear }, entry.fiscalYear || selectedFiscalYear)) {
                notify("Old fiscal years are view-only; review remarks cannot be saved.");
                return;
            }
            const remarks = document.getElementById("reviewInboxRemarks-" + entryId);
            const message = remarks ? remarks.value.trim() : "";
            if (!message) {
                notify("Write a remark before adding it to the review thread.");
                return;
            }
            await sendReviewDecision(entryId, "comment", message);
        }

        async function requestChangesEntry(id) {
            const reason = window.prompt("What changes are required for this AIP?") ?? "";
            if (!reason.trim()) return;
            await sendReviewDecision(id, "request_changes", reason);
        }

        async function submitReviewComment(element) {
            const id = document.getElementById("entryId").value;
            const box = document.getElementById("reviewCommentText");
            const message = box ? box.value.trim() : "";
            if (!id || !message) {
                notify("Write a comment before posting it.");
                return;
            }
            const entry = aipEntries.find(e => e.id === id);
            try {
                await apiRequest("review-decide", {
                    method: "POST",
                    body: JSON.stringify(buildReviewDecisionPayload(id, "comment", message, entryRevision(entry)))
                });
                if (box) box.value = "";
                delete reviewHistoryCache[id];
                await loadReviewHistory(id, true);
                renderReviewThreadInto("reviewThread", id);
            } catch (error) {
                notify(error.message);
            }
        }

        // ---- Reports hub -----------------------------------------------------------------
        function selectedReportOffice() {
            const select = document.getElementById("reportOfficeFilter");
            if (!can("view.analytics.all") || !select) return "ALL";
            return select.value || "ALL";
        }

        /** The comparison's other year, as chosen on screen; null when none is offered. */
        function selectedCompareYear() {
            const select = document.getElementById("reportCompareYear");
            const year = select ? Number(select.value) : NaN;
            return Number.isInteger(year) && year > 0 ? year : null;
        }

        /** The grouping the comparison reads by; office unless the planner picks otherwise. */
        function selectedReportGroup() {
            const select = document.getElementById("reportGroup");
            const group = select && select.value ? select.value : currentReportGroup;
            return REPORT_GROUPS.some(item => item.group === group) ? group : REPORT_GROUPS[0].group;
        }

        /** The extra query the comparison needs; every other report carries neither field. */
        function reportQueryOptions() {
            if (!reportNeedsCompareYear(currentReportType)) return undefined;
            return { compareYear: selectedCompareYear(), group: selectedReportGroup() };
        }

        /**
         * Shows the two controls the comparison alone uses and fills them from the session's years.
         *
         * The year already on screen is never offered as the year to compare with, so the pair can
         * never be the same year; when the ledger holds only one year at all there is nothing to
         * compare against and the controls say so rather than letting the server refuse the read.
         */
        function renderReportScopeControls() {
            const compareWrap = document.getElementById("reportCompareWrap");
            const compareSelect = document.getElementById("reportCompareYear");
            const groupWrap = document.getElementById("reportGroupWrap");
            const groupSelect = document.getElementById("reportGroup");
            if (!compareWrap || !compareSelect || !groupWrap || !groupSelect) return;
            const comparison = reportNeedsCompareYear(currentReportType);
            compareWrap.classList.toggle("hidden", !comparison);
            groupWrap.classList.toggle("hidden", !comparison);
            if (!comparison) return;
            const previous = selectedCompareYear();
            const others = fiscalYears.filter(item => item.year !== selectedFiscalYear);
            compareSelect.replaceChildren();
            for (const item of others) compareSelect.add(new Option(item.label, String(item.year)));
            const wanted = others.some(item => item.year === previous) ? previous : defaultCompareYear(fiscalYears, selectedFiscalYear);
            if (wanted !== null) compareSelect.value = String(wanted);
            compareSelect.disabled = others.length === 0;
            if (groupSelect.options.length === 0) {
                for (const item of REPORT_GROUPS) groupSelect.add(new Option(item.label, item.group));
            }
            currentReportGroup = selectedReportGroup();
            groupSelect.value = currentReportGroup;
        }

        function renderReportsHub() {
            const cards = document.getElementById("reportCards");
            if (!cards) return;
            cards.textContent = "";
            for (const meta of REPORT_TYPES) {
                const card = document.createElement("button");
                card.type = "button";
                card.dataset.action = "selectReport";
                card.dataset.arg = meta.type;
                card.dataset.reportCardType = meta.type;
                card.setAttribute("aria-pressed", String(currentReportType === meta.type));
                card.className = "text-left rounded-xl border p-4 shadow-sm transition " + (currentReportType === meta.type ? "border-brand-500 bg-brand-50" : "border-slate-200 bg-white hover:border-brand-300 hover:bg-slate-50");
                card.innerHTML = '<p class="flex items-center gap-2 text-sm font-bold text-slate-800"><i class="fa-solid ' + meta.icon + ' text-brand-600"></i>' + escapeHTML(meta.label) + '</p><p class="mt-1 text-[11px] text-slate-500">' + escapeHTML(meta.description) + '</p><p data-report-card-status class="mt-2 text-[10px] font-semibold text-brand-700">' + (currentReportType === meta.type ? "Loading report data..." : "Select to view report") + '</p>';
                cards.appendChild(card);
            }
            const wrap = document.getElementById("reportOfficeFilterWrap");
            const select = document.getElementById("reportOfficeFilter");
            if (wrap && select) {
                const cityWide = can("view.analytics.all");
                wrap.classList.toggle("hidden", !cityWide);
                if (cityWide) {
                    const previous = select.value || "ALL";
                    select.replaceChildren(new Option("All offices", "ALL"));
                    for (const office of [...offices].sort((left, right) => compareOfficeNames(left.name, right.name))) {
                        select.add(new Option(office.name, office.code));
                    }
                    if ([...select.options].some(option => option.value === previous)) select.value = previous;
                }
            }
            renderReportScopeControls();
            if (currentReportType) renderReport();
        }

        function selectReport(type) {
            currentReportType = reportTypeMeta(type) ? type : "";
            renderReportsHub();
            if (currentReportType) {
                document.getElementById("reportOutput")?.scrollIntoView({ behavior: "smooth", block: "start" });
            }
        }

        function setReportCardStatus(type, status) {
            const card = [...document.querySelectorAll("#reportCards [data-report-card-type]")]
                .find(item => item.dataset.reportCardType === type);
            const label = card?.querySelector("[data-report-card-status]");
            if (label) label.textContent = status;
        }

        function renderFinancialSourceTable(rowsId, countId, emptyId, sources) {
            const body = document.getElementById(rowsId);
            const count = document.getElementById(countId);
            const empty = document.getElementById(emptyId);
            const rows = Array.isArray(sources) ? sources : [];
            const fields = [
                ["source", "text"],
                ["fiscalYear", "text"],
                ["office", "text"],
                ["aipRefCode", "text"],
                ["fundingSource", "text"],
                ["description", "text"],
                ["accountCode", "text"],
                ["appropriation", "currency"],
                ["obligated", "currency"],
                ["available", "currency"]
            ];
            body.textContent = "";
            count.textContent = `${rows.length.toLocaleString()} linked financial records`;
            empty.classList.toggle("hidden", rows.length > 0);
            for (const row of rows) {
                const tr = document.createElement("tr");
                tr.className = "hover:bg-slate-50";
                for (const [key, format] of fields) {
                    const td = document.createElement("td");
                    td.className = "border-r border-slate-100 p-2.5 " + (format === "currency" ? "text-right font-mono" : "text-slate-600");
                    td.textContent = format === "currency"
                        ? formatCurrency(Number(row[key]) || 0)
                        : String(row[key] || "");
                    tr.appendChild(td);
                }
                body.appendChild(tr);
            }
        }

        function renderReportPageRows() {
            if (!currentReport) return;
            const body = document.getElementById("reportRows");
            const pagination = document.getElementById("reportPagination");
            const pageInfo = document.getElementById("reportPageInfo");
            const [previousButton, nextButton] = pagination.querySelectorAll("button");
            const rows = currentReport.rows;
            const pageCount = Math.max(1, Math.ceil(rows.length / reportPageSize));
            reportPage = Math.min(Math.max(0, reportPage), pageCount - 1);
            const start = reportPage * reportPageSize;
            const visibleRows = rows.slice(start, start + reportPageSize);
            body.textContent = "";
            for (const row of visibleRows) {
                const tr = document.createElement("tr");
                tr.className = "hover:bg-slate-50";
                for (const column of currentReport.columns) {
                    const td = document.createElement("td");
                    td.className = "border-r border-slate-100 p-2.5 " + (column.align === "right" ? "text-right font-mono" : column.align === "center" ? "text-center font-mono" : "text-slate-600");
                    td.textContent = formatReportValue(row[column.key], column.format);
                    tr.appendChild(td);
                }
                body.appendChild(tr);
            }
            const hasMorePages = rows.length > reportPageSize;
            pagination.classList.toggle("hidden", !hasMorePages);
            pagination.classList.toggle("flex", hasMorePages);
            pageInfo.textContent = `Showing ${start + 1}-${Math.min(start + visibleRows.length, rows.length)} of ${rows.length.toLocaleString()} records`;
            previousButton.disabled = reportPage === 0;
            nextButton.disabled = reportPage >= pageCount - 1;
        }

        function changeReportPage(direction) {
            if (!currentReport || !Number.isInteger(direction) || direction === 0) return;
            reportPage += direction;
            renderReportPageRows();
            document.getElementById("reportOutput")?.scrollIntoView({ behavior: "smooth", block: "start" });
        }

        async function renderReport() {
            if (!currentReportType) return;
            const reportType = currentReportType;
            const requestVersion = ++reportRequestVersion;
            const head = document.getElementById("reportHead");
            const body = document.getElementById("reportRows");
            const foot = document.getElementById("reportTotals");
            const empty = document.getElementById("reportEmpty");
            const pagination = document.getElementById("reportPagination");
            const financialSources = document.getElementById("reportFinancialSources");
            document.getElementById("reportTableScroll").scrollTop = 0;
            reportPage = 0;
            head.textContent = "";
            body.textContent = "";
            foot.textContent = "";
            document.getElementById("reportFinancialSourcesRows").textContent = "";
            financialSources.classList.add("hidden");
            pagination.classList.add("hidden");
            pagination.classList.remove("flex");
            empty.classList.add("hidden");
            document.getElementById("reportTitle").textContent = "Loading\u2026";
            setReportCardStatus(reportType, "Loading report data...");
            document.getElementById("btnReportPrint").disabled = true;
            document.getElementById("btnReportCsv").disabled = true;
            document.getElementById("btnReportXlsx").disabled = true;
            if (reportNeedsCompareYear(reportType)) {
                renderReportScopeControls();
                if (selectedCompareYear() === null) {
                    currentReport = null;
                    document.getElementById("reportTitle").textContent = "Fiscal Year Comparison";
                    document.getElementById("reportMeta").textContent = "";
                    empty.textContent = selectedFiscalYear + " is the only fiscal year the ledger holds, so there is nothing to compare it with yet.";
                    empty.classList.remove("hidden");
                    setReportCardStatus(reportType, "No comparison year available");
                    return;
                }
            }
            const query = buildReportQuery(reportType, selectedFiscalYear, selectedReportOffice(), reportQueryOptions());
            try {
                const report = await apiRequest("report-data", { query });
                if (requestVersion !== reportRequestVersion || reportType !== currentReportType) return;
                currentReport = report;
            } catch (error) {
                if (requestVersion !== reportRequestVersion || reportType !== currentReportType) return;
                currentReport = null;
                financialSources.classList.add("hidden");
                document.getElementById("reportTitle").textContent = "Report unavailable";
                document.getElementById("reportMeta").textContent = "";
                empty.textContent = error.message;
                empty.classList.remove("hidden");
                setReportCardStatus(reportType, "Report data unavailable");
                return;
            }
            document.getElementById("reportTitle").textContent = currentReport.title + " \u00b7 " + (currentReport.comparisonLabel || currentReport.fiscalYearLabel);
            document.getElementById("reportMeta").textContent = (currentReport.groupLabel ? currentReport.groupLabel + " \u00b7 " : "") + currentReport.officeScope.label + " \u00b7 generated " + formatTimestamp(currentReport.generatedAt);
            renderFinancialSourceTable(
                "reportFinancialSourcesRows",
                "reportFinancialSourcesCount",
                "reportFinancialSourcesEmpty",
                currentReport.financialSources
            );
            financialSources.classList.remove("hidden");
            const headRow = document.createElement("tr");
            for (const column of currentReport.columns) {
                const th = document.createElement("th");
                th.className = "border-r border-slate-200 p-2.5 " + (column.align === "right" ? "text-right" : column.align === "center" ? "text-center" : "text-left");
                th.textContent = column.label;
                headRow.appendChild(th);
            }
            head.appendChild(headRow);
            renderReportPageRows();
            if (currentReport.rows.length > 0) {
                const tr = document.createElement("tr");
                currentReport.columns.forEach((column, index) => {
                    const td = document.createElement("td");
                    td.className = "border-r border-slate-200 p-2.5 " + (column.align === "right" ? "text-right font-mono" : "");
                    if (index === 0) td.textContent = "TOTAL";
                    else if (Object.prototype.hasOwnProperty.call(currentReport.totals, column.key)) td.textContent = formatReportValue(currentReport.totals[column.key], column.format);
                    tr.appendChild(td);
                });
                foot.appendChild(tr);
            }
            empty.textContent = currentReport.empty ? (currentReport.notes[0] || "No posted records match this fiscal year and office scope.") : "";
            empty.classList.toggle("hidden", !currentReport.empty);
            const sourceCount = Array.isArray(currentReport.financialSources) ? currentReport.financialSources.length : 0;
            setReportCardStatus(reportType, currentReport.rows.length
                ? `${currentReport.rows.length.toLocaleString()} report rows · ${sourceCount.toLocaleString()} financial records`
                : sourceCount
                    ? `No report rows · ${sourceCount.toLocaleString()} financial records`
                    : "No matching records");
            document.getElementById("btnReportPrint").disabled = false;
            document.getElementById("btnReportCsv").disabled = false;
            document.getElementById("btnReportXlsx").disabled = false;
        }

        function printReport() {
            if (!currentReportType) return;
            if (reportNeedsCompareYear(currentReportType) && selectedCompareYear() === null) return;
            window.open(reportPrintHref(currentReportType, selectedFiscalYear, selectedReportOffice(), reportQueryOptions()), "_blank", "noopener");
        }

        function exportReportCSV() {
            if (!currentReportType) return;
            if (reportNeedsCompareYear(currentReportType) && selectedCompareYear() === null) return;
            window.location.assign(reportCsvHref(currentReportType, selectedFiscalYear, selectedReportOffice(), reportQueryOptions()));
        }

        function exportReportXlsx() {
            if (!currentReport || !currentReportType) return;
            const headers = currentReport.columns.map(column => column.label);
            const rows = currentReport.rows.map(row => currentReport.columns.map(column => row[column.key] ?? ""));
            if (currentReport.rows.length && Object.keys(currentReport.totals || {}).length) {
                rows.push(currentReport.columns.map((column, index) =>
                    index === 0 && !Object.prototype.hasOwnProperty.call(currentReport.totals, column.key)
                        ? "TOTAL"
                        : currentReport.totals[column.key] ?? ""));
            }
            if (Array.isArray(currentReport.financialSources) && currentReport.financialSources.length) {
                rows.push([]);
                rows.push(["Linked AIP, Executive Budget, OoE & PPA Monitoring Data"]);
                rows.push(["Source", "Fiscal Year", "Office", "AIP Reference", "Funding Source", "Object / PPA", "Account Code", "Annual Budget", "Obligated", "Available"]);
                for (const source of currentReport.financialSources) {
                    rows.push([
                        source.source || "",
                        Number(source.fiscalYear) || "",
                        source.office || "",
                        source.aipRefCode || "",
                        source.fundingSource || "",
                        source.description || "",
                        source.accountCode || "",
                        Number(source.appropriation) || 0,
                        Number(source.obligated) || 0,
                        Number(source.available) || 0
                    ]);
                }
            }
            const period = currentReport.comparisonLabel || currentReport.fiscalYearLabel;
            const scope = currentReport.officeScope?.label || "All offices";
            const sheetName = (reportTypeMeta(currentReportType)?.label || currentReportType).replace(/[\\/?*:\[\]]/g, " ").slice(0, 31);
            return downloadXlsxMatrix(
                [headers, ...rows],
                sheetName,
                `OCPDC_PPA_${currentReportType}_${String(period).replace(/[^A-Za-z0-9_-]+/g, "_")}_${new Date().toISOString().slice(0, 10)}.xlsx`,
                `${currentReportType}_FY${selectedFiscalYear}`,
                `Exported ${currentReport.rows.length} ${currentReportType} report rows for ${period} (${scope}).`,
                {
                    title: `OCPDC PPA Tracker — ${currentReport.title}`,
                    description: `${period} · ${scope}${currentReport.groupLabel ? ` · ${currentReport.groupLabel}` : ""}`,
                    notes: currentReport.notes || []
                }
            );
        }

        function refreshReport() {
            if (currentReportType) renderReport();
        }

        // ---- Guided form: progress, drafts, field errors, pre-submission summary ----------
        function collectFormFields() {
            const value = id => document.getElementById(id).value;
            const existingEntry = aipEntries.find(entry => entry.id === document.getElementById("entryId").value);
            const climateFields = can("aip.climate")
                ? {
                    ccAdaptation: value("ccAdaptation"),
                    ccMitigation: value("ccMitigation"),
                    ccTypologyCode: value("ccTypologyCode")
                }
                : {
                    ccAdaptation: existingEntry?.ccAdaptation ?? 0,
                    ccMitigation: existingEntry?.ccMitigation ?? 0,
                    ccTypologyCode: existingEntry?.ccTypologyCode ?? "N/A"
                };
            return buildAipEntryFields({
                aipRefCode: value("aipRefCode"),
                ppaDescription: value("ppaDescription"),
                officeDepartment: value("officeDepartment"),
                startDate: value("startDate"),
                completionDate: value("completionDate"),
                expectedOutputs: value("expectedOutputs"),
                majorFinalOutput: value("majorFinalOutput"),
                performanceIndicators: value("performanceIndicators"),
                outputUnit: value("outputUnit"),
                fundingSource: value("fundingSource"),
                psAmount: value("psAmount"),
                mooeAmount: value("mooeAmount"),
                feAmount: value("feAmount"),
                coAmount: value("coAmount"),
                ...climateFields
            });
        }

        // The pre-submission summary only earns its place once every required field is filled, and
        // it stays collapsed from the moment the encoder collapses it rather than re-expanding on
        // the next keystroke.
        function renderFormReviewSummary(complete) {
            const container = document.getElementById("formReviewSummary");
            const body = document.getElementById("formReviewSummaryBody");
            if (!body || !container) return;
            if (!complete) {
                container.classList.add("hidden");
                return;
            }
            if (container.classList.contains("hidden")) {
                body.classList.remove("hidden");
                setReviewSummaryToggle(true);
            }
            container.classList.remove("hidden");
            const sections = buildReviewSummary(collectFormFields());
            body.textContent = "";
            for (const section of sections) {
                const box = document.createElement("div");
                box.className = "rounded border border-brand-100 bg-white p-3";
                const title = document.createElement("p");
                title.className = "text-[10px] font-bold uppercase tracking-wide text-brand-800";
                title.textContent = section.title;
                box.appendChild(title);
                for (const pair of section.pairs) {
                    const line = document.createElement("p");
                    line.className = "mt-1 flex justify-between gap-3 text-[11px]";
                    line.innerHTML = '<span class="text-slate-500">' + escapeHTML(pair[0]) + '</span><span class="text-right font-medium text-slate-800">' + escapeHTML(pair[1]) + '</span>';
                    box.appendChild(line);
                }
                body.appendChild(box);
            }
        }

        function updateFormProgress() {
            const fields = collectFormFields();
            const checklist = [fields.ppaDescription, fields.officeDepartment, fields.startDate, fields.completionDate, fields.expectedOutputs, fields.fundingSource];
            const pct = formProgress([{ fields: checklist }]);
            const bar = document.getElementById("formProgressBar");
            const label = document.getElementById("formProgressLabel");
            if (bar) bar.style.width = pct + "%";
            if (label) label.textContent = pct + "% complete";
            renderFormReviewSummary(pct === 100);
        }

        function formDraftKey() {
            const id = document.getElementById("entryId").value || "new";
            return draftKey(selectedFiscalYear || "x", id);
        }

        function setDraftStatus(text) {
            const element = document.getElementById("formDraftStatus");
            if (element) element.textContent = text;
        }

        function saveFormDraft() {
            try {
                localStorage.setItem(formDraftKey(), JSON.stringify(collectFormFields()));
                setDraftStatus("Draft saved in this browser at " + new Date().toLocaleTimeString([], { hour: "numeric", minute: "2-digit" }) + ".");
            } catch (error) {
                setDraftStatus("Drafts are unavailable in this browser.");
            }
        }

        function discardFormDraft() {
            try {
                localStorage.removeItem(formDraftKey());
                setDraftStatus("Draft discarded.");
            } catch (error) {
                setDraftStatus("Drafts are unavailable in this browser.");
            }
        }

        /** Fills the form from a saved draft, if one exists for this entry and year. */
        function restoreFormDraft() {
            try {
                const raw = localStorage.getItem(formDraftKey());
                if (!raw) return false;
                const draft = JSON.parse(raw);
                const mapping = ["aipRefCode", "ppaDescription", "officeDepartment", "startDate", "completionDate", "expectedOutputs", "majorFinalOutput", "performanceIndicators", "outputUnit", "fundingSource", "psAmount", "mooeAmount", "feAmount", "coAmount", "ccAdaptation", "ccMitigation", "ccTypologyCode"];
                const amountFields = ["psAmount", "mooeAmount", "feAmount", "coAmount", "ccAdaptation", "ccMitigation"];
                for (const key of mapping) {
                    const element = document.getElementById(key);
                    if (element && draft[key] !== undefined && draft[key] !== null) {
                        element.value = amountFields.includes(key) && Number(draft[key]) === 0 ? "" : draft[key];
                    }
                }
                setDraftStatus("Restored a draft saved in this browser.");
                return true;
            } catch (error) {
                return false;
            }
        }

        function renderFieldErrors(errors) {
            const list = document.getElementById("formFieldErrors");
            const box = document.getElementById("formValidationError");
            if (list) {
                list.textContent = "";
                for (const error of errors) {
                    const item = document.createElement("li");
                    item.textContent = error.message;
                    list.appendChild(item);
                }
                list.classList.toggle("hidden", errors.length === 0);
            }
            if (box) {
                if (errors.length > 0) {
                    box.textContent = "Please correct " + errors.length + " field" + (errors.length === 1 ? "" : "s") + " before saving.";
                    box.classList.remove("hidden");
                } else {
                    box.classList.add("hidden");
                }
            }
        }

        function setReviewSummaryToggle(expanded) {
            const button = document.querySelector("#formReviewSummary [data-action='toggleReviewSummary']");
            if (button) button.textContent = expanded ? "Hide" : "Show";
        }

        function toggleReviewSummary() {
            const body = document.getElementById("formReviewSummaryBody");
            if (!body) return;
            const collapsed = body.classList.toggle("hidden");
            setReviewSummaryToggle(!collapsed);
        }

        // === Action dispatch =================================================================
        // Inline event attributes are gone: they were the one thing that forced script
        // 'unsafe-inline' in the Content-Security-Policy. Every control carries data-action
        // (click), data-input, data-change or data-submit instead, and these delegated
        // listeners route them to the function of the same name.
        const AIP_ACTIONS = {
            setDashboardView,
            setDashboardOverviewMode,
            setDashboardSpaUtilizationPeriod,
            toggleRoleDashboardMode,
            setProjectMonitoringTab,
            filterProjectMonitoring,
            applyFilters,
            calculateTotal,
            renderExecutiveBudget,
            viewExecutiveBudgetOfficeObjects,
            closeExecutiveBudgetOfficeObjects,
            saveCpdoRegister,
            renderCpdoDashboard,
            openCpdoRegister,
            openExecutiveBudgetForm,
            editExecutiveBudgetEntryInObjectForm,
            adoptExecutiveBudgetEntry,
            openExecutiveBudgetRecapForm,
            closeExecutiveBudgetRecapForm,
            openPhysicalPerformanceAddModal,
            updatePhysicalPerformanceAddProjects,
            updatePhysicalPerformanceAddSelection,
            closePhysicalPerformanceAddModal,
            addPhysicalPerformanceForSelectedProject,
            updateExecutiveBudgetRecapMode,
            filterExecutiveBudgetRecapAips,
            updateExecutiveBudgetRecapTotal,
            viewExecutiveBudgetObjectIndex,
            viewOfficeExpenditureObjectIndex,
            editOfficeExpenditureObject,
            deleteOfficeExpenditureObject,
            adoptOfficeExpenditureObject,
            updateBudgetAugmentationForm,
            filterBudgetAugmentationDonors,
            selectBudgetAugmentationDonor,
            submitBudgetAugmentation,
            decideBudgetAugmentation,
            refreshBudgetAdminInbox,
            filterBudgetAdminInbox,
            openBudgetInboxItem,
            closeExecutiveBudgetIndex,
            openCpdoIndexImport,
            editExecutiveBudgetIndexObrRecord,
            editExecutiveBudgetAugmentationRecord,
            openBudgetPerformance,
            closeFormModal,
            closeExecutiveBudgetForm,
            closeBudgetPerformanceModal,
            closeAuditModal,
            resetAuditFilters,
            loadOlderAuditLogs,
            closeAdminRemarkModal,
            changeLedgerPage,
            toggleTheme,
            syncExecutiveBudgetAip,
            filterExecutiveBudgetAips,
            submitForApproval,
            rejectEntry,
            submitReviewInboxComment,
            openUsersModal,
            openFormModal,
            openAuditModal,
            renderAuditTrail,
            openAdminRemark,
            logout,
            handleFormSubmit,
            exportToCSV,
            exportToXlsx,
            exportAipXlsx,
            exportObrXlsx,
            exportObrCSV,
            exportRoleDashboardCSV,
            exportRoleDashboardXlsx,
            exportExecutiveBudgetToCSV,
            exportExecutiveBudgetXlsx,
            editEntry,
            editReviewEntry,
            deleteExecutiveBudgetEntry,
            deleteEntry,
            clearActiveAips,
            clearActiveBudgets,
            conflictSaveMine,
            conflictReloadTheirs,
            closeUsersModal,
            closeCpdoRegister,
            openCpdoRegister,
            closeConflictModal,
            approveEntry,
            renderAnalytics,
            exportAnalyticsCSV,
            exportAnalyticsXlsx,
            exportReportXlsx,
            openImportModal,
            closeImportModal,
            previewImport,
            commitImport,
            editImportReference,
            editImportOffice,
            onImportKindChange,
            onImportFileChange,
            onImportApprovalChange,
            filterOfficeDepartmentOptions,
            filterImportRows,
            openChangePasswordModal,
            closeChangePasswordModal,
            togglePasswordVisibility,
            changeFiscalYear,
            setActiveFiscalYear,
            openFiscalYear,
            closeFiscalYearConfirmation,
            confirmOpenFiscalYear,
            toggleFiscalYearStatus,
            openCarryForwardModal,
            closeCarryForwardModal,
            commitCarryForward,
            openFiscalYearModal,
            closeFiscalYearModal,
            toggleHeaderMenu,
            renderReviewInbox,
            openReviewThread,
            closeReviewThreadModal,
            decideReviewEntry,
            decideAipMatrixEntry,
            requestChangesEntry,
            submitReviewComment,
            createOfficeExpenditureObject,
            openObligationRequestForm,
            closeObligationObjectPicker,
            updateOfficeExpenditureObjectForm,
            renderObligationRequests,
            selectReport,
            renderReport,
            changeReportPage,
            printReport,
            exportReportCSV,
            saveFormDraft,
            discardFormDraft,
            toggleReviewSummary,
            saveExecutiveBudgetRecap,
        };

        function parseActionArg(value) {
            if (value === "true") return true;
            if (value === "false") return false;
            if (/^-?\d+(\.\d+)?$/.test(value)) return Number(value);
            return value;
        }

        function dispatchAction(element, event, kind) {
            const handler = AIP_ACTIONS[element.dataset[kind]];
            if (typeof handler !== "function") {
                console.warn("Unhandled action:", element.dataset[kind]);
                return;
            }
            if (element.dataset.argFrom) return handler(element.dataset[element.dataset.argFrom], element, event);
            if (element.dataset.arg !== undefined) return handler(parseActionArg(element.dataset.arg), element, event);
            return kind === "submit" ? handler(event, element) : handler(element, event);
        }

        document.addEventListener("click", event => {
            const element = event.target instanceof Element ? event.target.closest("[data-action]") : null;
            if (element) dispatchAction(element, event, "action");
        });
        document.addEventListener("input", event => {
            const element = event.target instanceof Element ? event.target.closest("[data-input]") : null;
            if (element) dispatchAction(element, event, "input");
        });
        document.addEventListener("change", event => {
            const element = event.target instanceof Element ? event.target.closest("[data-change]") : null;
            if (element) dispatchAction(element, event, "change");
        });
        document.addEventListener("submit", event => {
            const element = event.target instanceof Element ? event.target.closest("[data-submit]") : null;
            if (element) {
                event.preventDefault();
                dispatchAction(element, event, "submit");
            }
        });
        document.addEventListener("focusin", event => {
            const wrap = document.getElementById("officeDepartmentSearchWrap");
            if (event.target instanceof Element && event.target.id === "officeDepartmentSearch") {
                openOfficeDepartmentOptions();
                event.target.select();
            } else if (event.target instanceof Element && event.target.id === "executiveBudgetAugmentationSearch") {
                openBudgetAugmentationDonors();
            } else if (wrap && event.target instanceof Node && !wrap.contains(event.target)) {
                closeOfficeDepartmentOptions();
            }
        });
        document.addEventListener("click", event => {
            const wrap = document.getElementById("officeDepartmentSearchWrap");
            if (wrap && event.target instanceof Node && !wrap.contains(event.target)) {
                closeOfficeDepartmentOptions();
            }
            const donorPicker = document.getElementById("executiveBudgetAugmentationDonorPicker");
            if (donorPicker && event.target instanceof Node && !donorPicker.contains(event.target)) {
                closeBudgetAugmentationDonors();
            }
        });
        document.addEventListener("keydown", event => {
            if (event.target instanceof Element && event.target.id === "officeDepartmentSearch") {
                handleOfficeDepartmentSearchKeydown(event);
            } else if (event.target instanceof Element && event.target.id === "executiveBudgetAugmentationSearch") {
                handleBudgetAugmentationSearchKeydown(event);
            }
        });
        window.AIP_ACTIONS = AIP_ACTIONS;

        // The guided form recalculates its progress and its pre-submission summary as the encoder
        // types, so the form never needs a separate "validate" button to be useful.
        const aipFormElement = document.getElementById("aipForm");
        if (aipFormElement) aipFormElement.addEventListener("input", () => updateFormProgress());
