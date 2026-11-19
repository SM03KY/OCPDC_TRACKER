import { escapeHTML, formatCurrency, formatTimestamp } from "./format.js";
import { filterAuditLogs } from "./audit.js";
import { csvEscape, buildCsv, parseCsv, downloadCSV } from "./csv.js";
import { createApiClient } from "./api.js";
import { capabilityAllows, officeOwnsRow, aipEntryOfficeOptions, sessionSummary, orderedFiscalYears, fiscalYearLocked } from "./session.js";
import {
    QUARTERS,
    budgetPlanCategories,
    emptyBudgetPerformance,
    getBudgetPerformance,
    emptyPhysicalPerformance,
    getPhysicalPerformance,
    getPhysicalPerformanceMetadata,
    getBudgetPlan,
    getLinkedPpaBudgetSummary,
    validateBudgetPlan,
    getCpdoAdjustedAppropriation,
    getCpdoObligationTotal,
    buildExecutiveBudgetEntryActions
} from "./budget.js";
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
import { entryTotal, displayFundingSource, matchesLedgerFilters, compareOfficeNames, compareAipEntriesByOffice, buildAipEntryFields, draftKey } from "./ledger.js?v=17";
import { headerNavigation, navItemIsCurrent, navItemReadOnly, navLabel } from "./navigation.js?v=17";
import { REPORT_TYPES, REPORT_GROUPS, reportTypeMeta, reportNeedsCompareYear, defaultCompareYear, buildReportQuery, reportPrintHref, reportCsvHref, formatReportValue } from "./reports.js?v=17";
import { openModal, closeModal, isModalOpen, notify, setInlineError } from "./ui.js";
import { passwordPolicyChecks } from "./password.js";

// GovPlan Tracker application entry point. Extracted from the former single-file
// aip_role_based_ledger_system.html; the inline <style> and <script> now live in assets/.

        // Global State
        let aipEntries = [];
        let monitoringYearEntries = {};
        let executiveBudgetEntries = [];
        let ppaBudgetTotals = {};
        let cpdoLinkedAipIds = [];
        let obligationRequests = [];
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
        let pendingApprovals = 0;
        let csrfToken = "";
        // Fiscal-year state. `activeFiscalYear` is the server's one open year; `selectedFiscalYear`
        // is the year the user is viewing, which defaults to the active one.
        let fiscalYears = [];
        let activeFiscalYear = null;
        let selectedFiscalYear = null;
        let reviewHistoryCache = {};
        let currentReport = null;
        let xlsxLoadPromise = null;
        let currentReportType = "";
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
        let statusChart = null;
        const executiveBudget2026Columns = [
            { key: "ps", label: "Personal Services — General Fund" },
            { key: "mooe", label: "MOOE — General Fund" },
            { key: "co", label: "Capital Outlays — General Fund" },
            { key: "fe", label: "Financial Expenses — system category" },
            { key: "development", label: "20% DF" },
            { key: "ldrrm", label: "5% LDRRM" },
            { key: "gad", label: "GAD" },
            { key: "otherSpa", label: "Other SPAs" },
            { key: "spaTotal", label: "Special Purpose Appropriations" },
            { key: "otherFunds", label: "Other Funds" },
            { key: "total", label: "Proposed Budget FY 2026" }
        ];
        const executiveBudget2025Columns = [
            "Personal Services",
            "PS Adjustments (Monetization)",
            "PS Adjustments (Medical Allowance)",
            "PS As Adjusted",
            "Maintenance and Other Operating Expenses",
            "Capital Outlays",
            "20% DF",
            "5% LDRRM",
            "GAD",
            "Other SPAs",
            "Special Purpose Appropriations",
            "Total FY 2025"
        ];
        const executiveBudgetChangeColumns = [
            "Personal Services",
            "Maintenance and Other Operating Expenses",
            "Capital Outlays",
            "20% DF",
            "5% LDRRM",
            "GAD",
            "Other SPAs",
            "Special Purpose Appropriations",
            "Total Change",
            "% Change"
        ];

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
            if (can("view.budget")) {
                try {
                    const budgetState = await apiRequest("budgets", { query: fiscalYearQuery() });
                    executiveBudgetEntries = budgetState.entries;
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
                    warnings.push("linked PPA annual budget amounts could not be read: " + loadErrorMessage(error));
                }
            }
            if (can("view.obligations")) {
                try {
                    const registerState = await apiRequest("cpdo-registers", { query: fiscalYearQuery() });
                    cpdoLinkedAipIds = registerState.aipEntryIds;
                    const requestState = await apiRequest("obligation-requests", { query: fiscalYearQuery() });
                    obligationRequests = Array.isArray(requestState.requests) ? requestState.requests : [];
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
            if (allocationChart && statusChart) updateDashboardCharts();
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
                adoptEvent(await apiRequest("entry-delete", {
                    method: "POST",
                    body: JSON.stringify({ id, baseRevision })
                }));
                aipEntries = aipEntries.filter(item => item.id !== id);
                return id;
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
                // A role whose writes are approved gets a queued receipt instead of a row.
                if (!result.queued) replaceEntry(result.entry);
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
                const budgetState = can("view.budget") ? await apiRequest("budgets", { query: fiscalYearQuery() }) : null;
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
                const nextPpaBudgetTotals = ppaBudgetState && ppaBudgetState.entries ? ppaBudgetState.entries : ppaBudgetTotals;
                const nextCpdoLinkedAipIds = registerState && Array.isArray(registerState.aipEntryIds) ? registerState.aipEntryIds : cpdoLinkedAipIds;
                const nextObligationRequests = requestState && Array.isArray(requestState.requests) ? requestState.requests : obligationRequests;
                const requestsChanged = JSON.stringify(nextObligationRequests) !== JSON.stringify(obligationRequests);
                const linkedAipsChanged = JSON.stringify([...nextCpdoLinkedAipIds].sort()) !== JSON.stringify([...cpdoLinkedAipIds].sort());
                const budgetsChanged = JSON.stringify([...nextBudgetEntries].sort((a, b) => String(a.id).localeCompare(String(b.id)))) !==
                    JSON.stringify([...executiveBudgetEntries].sort((a, b) => String(a.id).localeCompare(String(b.id))));
                const ppaBudgetTotalsChanged = JSON.stringify(nextPpaBudgetTotals) !== JSON.stringify(ppaBudgetTotals);
                ppaBudgetTotals = nextPpaBudgetTotals;
                cpdoLinkedAipIds = nextCpdoLinkedAipIds;
                obligationRequests = nextObligationRequests;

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
                    renderExecutiveBudget();
                }
                if (linkedAipsChanged) renderCpdoDashboard();
                if (requestsChanged) renderObligationRequests();
                if (ppaBudgetTotalsChanged) renderMonitoringDashboard();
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
            offices = Array.isArray(session.offices) && session.offices.length ? session.offices : offices;
            roleLabels = session.roleLabels || roleLabels;
            pendingApprovals = Number.isInteger(session.pendingApprovals) ? session.pendingApprovals : pendingApprovals;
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
            const closed = fiscalYearLocked({ fiscalYears }, selectedFiscalYear);
            const closedTag = document.getElementById("fiscalYearClosedTag");
            if (closedTag) closedTag.classList.toggle("hidden", !closed);
            const mayManage = can("fiscal.manage");
            const setActive = document.getElementById("btnSetActiveYear");
            if (setActive) {
                const show = mayManage && selectedFiscalYear !== null && selectedFiscalYear !== activeFiscalYear;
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
                const mayChange = mayManage && selectedFiscalYear !== null && (closed || selectedFiscalYear !== activeFiscalYear);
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
            if (!can("fiscal.manage") || !selectedFiscalYear) return;
            const closing = !fiscalYearLocked({ fiscalYears }, selectedFiscalYear);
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
            if (!can("fiscal.manage") || !selectedFiscalYear) return;
            if (!window.confirm(`Make ${selectedFiscalYear} the active fiscal year? New entries default to it.`)) return;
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
                notify("Enter a four-digit fiscal year to open, for example 2027.");
                return;
            }
            const label = "FY " + year;
            if (fiscalYears.some(item => item.year === year)) {
                notify(label + " already exists. Choose it in the picker instead.");
                return;
            }
            if (!window.confirm(`Open ${label} and make it the active fiscal year?`)) return;
            try {
                const result = await apiRequest("fiscal-year-set", { method: "POST", body: JSON.stringify({ year }) });
                if (Array.isArray(result.years)) fiscalYears = result.years;
                if (Number.isInteger(result.activeYear)) activeFiscalYear = result.activeYear;
                selectedFiscalYear = activeFiscalYear;
                if (input) input.value = "";
                renderFiscalYearSelector();
                await loadApplicationData();
                await refreshYearScopedViews();
                // The dialog has done its job: the year it created is now the one on screen, so it
                // closes rather than staying open over the register the person came to fill in.
                closeModal("fiscalYearModal");
            } catch (error) {
                notify(error.message);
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
            if (!entry || !can(capability)) return false;
            return officeOwnsRow(userOfficeCode(), entry.officeCode, currentRole);
        }

        /** Fills the office pickers from the canonical list the server sent with the session. */
        function populateOfficeOptions() {
            const entryOffice = document.getElementById("officeDepartment");
            if (entryOffice) {
                const previous = entryOffice.value;
                const encoder = currentRole === "ENCODER";
                const availableOffices = aipEntryOfficeOptions(offices, currentRole, userOfficeCode());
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
            }
            const createOffice = document.getElementById("createUserOffice");
            if (createOffice) {
                const previous = createOffice.value;
                createOffice.replaceChildren(new Option("Not assigned", ""));
                for (const office of offices) createOffice.add(new Option(office.name, office.code));
                if (previous && [...createOffice.options].some(option => option.value === previous)) createOffice.value = previous;
                updateCreateUserRoleDetails();
            }
        }

        const roleDescriptions = {
            ENCODER: "Create and submit AIP projects and ObR requests for the assigned office. Cannot approve requests.",
            CPDC_ADMIN: "City-wide AIP planning and review; may review ObR requests and maintain official allocations.",
            BUDGET_ADMIN: "Maintain budget allocations and review/approve or reject ObR requests.",
            MONITORING: "City-wide read-only oversight; record performance updates and review the audit trail.",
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

        function updateApprovalsBadge() {
            const badge = document.getElementById("approvalsBadge");
            if (!badge) return;
            const count = Number(pendingApprovals) || 0;
            badge.textContent = count > 0 ? String(count) : "";
            badge.classList.toggle("hidden", count === 0);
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
            const heading = document.createElement("p");
            heading.className = "app-menu-note";
            heading.textContent = group.label;
            section.append(heading, ...group.items.map(item => paintNavItem(item)).filter(Boolean));
            return section;
        }

        /**
         * Places every permitted control in the layout the current width calls for.
         *
         * Wide: the sections are dropdown menus in the header row. Narrow: the same items are
         * stacked in the drawer the hamburger opens. They are the same nodes either way, one per
         * item and never a copy, so the ids the shell, the keyboard and the gates address do not
         * depend on the viewport -- and a control the account may not use is left hidden in the
         * pool rather than shown disabled.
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
            updateApprovalsBadge();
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
            const banner = document.getElementById("roleBanner");
            const title = document.getElementById("roleBannerTitle");
            const desc = document.getElementById("roleBannerDesc");
            const badge = document.getElementById("roleBadge");
            const icon = document.getElementById("roleBannerIcon");
            const btnAddNew = document.getElementById("btnAddNew");
            // The export sheet follows what the role can read, so the file a role downloads holds
            // the columns it is allowed to see.
            document.getElementById("exportCsvLabel").textContent = isAipOnlyExport()
                ? "Export AIP CSV"
                : isBudgetExport()
                    ? "Export Budget CSV"
                    : "Export AIP & Budget CSV";
            // One banner per role. Written as a table so adding a role means adding a row, not
            // another branch in a chain that already had five.
            const banners = {
                ENCODER: { cls: "bg-amber-50 border-l-4 border-amber-500 p-4 rounded-r-lg shadow-sm flex items-center justify-between", title: "Encoder", desc: "Create and submit draft AIP projects and obligation requests for the assigned office.", badge: "bg-amber-100 text-amber-800 border-amber-200", icon: "fa-solid fa-pen-ruler text-amber-600 text-xl" },
                CPDC_ADMIN: { cls: "bg-violet-50 border-l-4 border-violet-500 p-4 rounded-r-lg shadow-sm flex items-center justify-between", title: "CPDC Administrator", desc: "Manage city-wide AIP planning, review submissions, and maintain program allocations.", badge: "bg-violet-100 text-violet-800 border-violet-200", icon: "fa-solid fa-building-user text-violet-600 text-xl" },
                BUDGET_ADMIN: { cls: "bg-emerald-50 border-l-4 border-emerald-500 p-4 rounded-r-lg shadow-sm flex items-center justify-between", title: "Budget Administrator", desc: "Maintain the Executive Budget, review requests, and manage quarterly plans.", badge: "bg-emerald-100 text-emerald-800 border-emerald-200", icon: "fa-solid fa-stamp text-emerald-600 text-xl" },
                MONITORING: { cls: "bg-teal-50 border-l-4 border-teal-500 p-4 rounded-r-lg shadow-sm flex items-center justify-between", title: "Monitoring & Evaluation", desc: "Track city-wide physical and financial performance and review posted programs.", badge: "bg-teal-100 text-teal-800 border-teal-200", icon: "fa-solid fa-chart-line text-teal-600 text-xl" },
                IT_ADMIN: { cls: "bg-blue-50 border-l-4 border-blue-500 p-4 rounded-r-lg shadow-sm flex items-center justify-between", title: "IT / System Administrator", desc: "Manage accounts, system configuration, reviews, and the full audit trail.", badge: "bg-blue-100 text-blue-800 border-blue-200", icon: "fa-solid fa-user-gear text-blue-600 text-xl" }
            };
            const style = banners[currentRole] || banners.IT_ADMIN;
            banner.className = style.cls;
            title.textContent = style.title;
            badge.textContent = currentRole;
            badge.className = "shrink-0 rounded-md border px-2.5 py-1 text-xs font-bold " + style.badge;
            icon.className = style.icon;
            // Only the office-scoped roles are told about their office, and an account without one
            // is told plainly that it cannot edit any AIP rather than being left to discover it.
            if (currentRole === "ENCODER") {
                const office = userOfficeCode();
                desc.textContent = style.desc + (office
                    ? " Assigned office: " + officeNameFor(office) + "."
                    : " No office is assigned to this account, so no AIP entry can be edited.");
            } else {
                desc.textContent = style.desc;
            }
            btnAddNew.style.display = can("aip.create") ? "flex" : "none";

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
            const canAddBudget = can("budget.write");
            document.getElementById("btnAddExecutiveBudget").classList.toggle("hidden", !canAddBudget);
            document.getElementById("btnAddExecutiveBudget").classList.toggle("flex", canAddBudget);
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
            const canAnalytics = can("view.analytics");
            const mayReview = can("aip.review") || can("review.comment");
            // Navigation is capability-driven: a view a role cannot use is not offered, and a
            // request for one falls back to the register rather than drawing an empty page.
            const allowed = {
                ledger: can("view.ledger"),
                review: mayReview,
                reports: can("view.reports"),
                analytics: canAnalytics,
                obligation: can("view.obligations"),
                role: hasRoleDashboard,
                // An account that administers accounts and reads the audit trail, and nothing else,
                // lands on its own panel rather than being shown a program it cannot read.
                admin: !can("view.ledger") && !mayReview && !can("view.reports") && !canAnalytics && !can("view.obligations") && !hasRoleDashboard
            };
            const firstAllowed = Object.keys(allowed).find(key => allowed[key]) || "admin";
            dashboardView = allowed[view] ? view : firstAllowed;
            document.getElementById("adminLandingView").classList.toggle("hidden", dashboardView !== "admin");
            document.getElementById("roleDashboardView").classList.toggle("hidden", dashboardView !== "role");
            document.getElementById("cpdoDashboardView").classList.toggle("hidden", dashboardView !== "obligation");
            document.getElementById("ledgerDashboardView").classList.toggle("hidden", dashboardView !== "ledger");
            document.getElementById("analyticsView").classList.toggle("hidden", dashboardView !== "analytics");
            document.getElementById("reviewInboxView").classList.toggle("hidden", dashboardView !== "review");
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
            document.getElementById("cpdoDashboardDescription").textContent = can("obligation.write")
                ? "Track appropriation indexes, obligations, and remaining balances for each linked AIP."
                : "View appropriation indexes, obligations, and remaining balances for each linked AIP. This role has read-only access.";
            // The section on screen is marked from the catalogue (the item, and the menu holding it)
            // instead of by remembering one background class per button.
            updateNavActiveState();
            if (dashboardView === "obligation") renderCpdoDashboard();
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

            const departments = [...new Set(aipEntries.map(e => String(e.officeDepartment || "").trim()).filter(Boolean))]
                .sort(compareOfficeNames);
            const funds = [...new Set(aipEntries.map(e => displayFundingSource(e.fundingSource)).filter(Boolean))]
                .sort((a, b) => a.localeCompare(b));

            deptSelect.innerHTML = '<option value="ALL">All Departments</option>';
            departments.forEach(d => {
                const option = document.createElement("option");
                option.value = d;
                option.textContent = d;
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

                if (can("aip.review") && item.status === "PENDING") {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="approveEntry" data-arg-from="entryId" title="Approve & Post" class="p-1 text-emerald-600 hover:text-emerald-800 font-bold"><i class="fa-solid fa-circle-check"></i></button>`;
                    actionBtns += `<button data-entry-id="${safeId}" data-action="requestChangesEntry" data-arg-from="entryId" title="Request changes" class="p-1 text-orange-600 hover:text-orange-800"><i class="fa-solid fa-rotate-left"></i></button>`;
                    actionBtns += `<button data-entry-id="${safeId}" data-action="rejectEntry" data-arg-from="entryId" title="Reject" class="p-1 text-red-600 hover:text-red-800"><i class="fa-solid fa-circle-xmark"></i></button>`;
                }

                if (can("view.ledger")) {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="openReviewThread" data-arg-from="entryId" title="Review thread" class="p-1 text-slate-400 hover:text-violet-700"><i class="fa-solid fa-comments"></i></button>`;
                }

                if (can("aip.delete.entry")) {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="deleteEntry" data-arg-from="entryId" title="Delete" class="p-1 text-slate-400 hover:text-red-600"><i class="fa-solid fa-trash-can"></i></button>`;
                }

                if (can("aip.remarks") || String(item.adminRemarks || "").trim() !== "") {
                    const hasAdminRemark = String(item.adminRemarks || "").trim() !== "";
                    const remarkStyle = hasAdminRemark ? "text-amber-600 hover:text-amber-800" : "text-slate-400 hover:text-blue-600";
                    const remarkTitle = can("aip.remarks") ? "Add or edit the office remark" : "View the office remark";
                    actionBtns += `<button data-entry-id="${safeId}" data-action="openAdminRemark" data-arg-from="entryId" title="${remarkTitle}" aria-label="${remarkTitle}" class="p-1 ${remarkStyle}"><i class="fa-solid fa-comment-dots"></i></button>`;
                }

                if (["POSTED", "PENDING"].includes(item.status) && can("aip.performance")) {
                    actionBtns += `<button data-entry-id="${safeId}" data-action="openBudgetPerformance" data-arg-from="entryId" title="View or plan quarterly budget" class="p-1 text-teal-600 hover:text-teal-800"><i class="fa-solid fa-chart-column"></i></button>`;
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

        function renderMonitoringDashboard() {
            const rows = document.getElementById("budgetDashboardRows");
            if (!rows) return;
            const entries = getFilteredData();
            let annualBudgetTotal = 0;
            let linkedBudgetTotal = 0;
            let linkedBudgetEntryCount = 0;
            let firstSemesterTotal = 0;
            let secondSemesterTotal = 0;

            document.getElementById("budgetDashboardProjectCount").textContent = entries.length.toLocaleString();

            for (const entry of entries) {
                const annualBudget = budgetPlanCategories.reduce((sum, category) =>
                    sum + (Number(entry[category.key]) || 0), 0);
                const linkedBudget = getLinkedPpaBudgetSummary(ppaBudgetTotals, entry.id);
                const performance = getBudgetPerformance(entry);
                const plan = getBudgetPlan(entry);
                annualBudgetTotal += annualBudget;
                if (linkedBudget) {
                    linkedBudgetTotal += linkedBudget.totalAmount;
                    linkedBudgetEntryCount++;
                }
                firstSemesterTotal += performance.Q1.obligated + performance.Q2.obligated;
                secondSemesterTotal += ["Q3", "Q4"].reduce((sum, quarter) =>
                    sum + budgetPlanCategories.reduce((quarterTotal, category) => quarterTotal + plan[quarter][category.key], 0), 0);
            }

            document.getElementById("budgetDashboardAnnual").textContent = formatCurrency(annualBudgetTotal);
            document.getElementById("budgetDashboardLinkedAnnual").textContent = linkedBudgetEntryCount
                ? formatCurrency(linkedBudgetTotal)
                : "—";
            document.getElementById("budgetDashboardLinkedAnnualNote").textContent =
                `${linkedBudgetEntryCount.toLocaleString()} of ${entries.length.toLocaleString()} projects have a linked Executive Budget entry`;
            document.getElementById("budgetDashboardFirstSemester").textContent = formatCurrency(firstSemesterTotal);
            document.getElementById("budgetDashboardSecondSemester").textContent = formatCurrency(secondSemesterTotal);
            document.getElementById("budgetDashboardLinkedAnnualTitle").textContent = `Linked Annual Budget Amount FY ${selectedFiscalYear}`;
            document.getElementById("budgetDashboardFirstSemesterTitle").textContent = `First Semester Actual FY ${selectedFiscalYear}`;
            document.getElementById("budgetDashboardSecondSemesterTitle").textContent = `Second Semester Estimate FY ${selectedFiscalYear}`;
            renderProjectMonitoringTable(entries);
            renderMonitoringComparisonTable(entries);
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
            const officeSelect = document.getElementById("projectMonitoringOffice");
            const selectedOffice = officeSelect.value || "ALL";
            const offices = [...new Set(entries.map(entry => String(entry.officeDepartment || "").trim()).filter(Boolean))]
                .sort(compareOfficeNames);
            officeSelect.replaceChildren(new Option("All Offices", "ALL"));
            for (const office of offices) officeSelect.add(new Option(office, office));
            officeSelect.value = offices.includes(selectedOffice) ? selectedOffice : "ALL";
            const projectHeader = `<th rowspan="2" class="sticky left-0 z-20 border-r border-slate-200 bg-slate-100 p-2.5 text-left">AIP Ref / Project / Office</th>`;
            physicalHead.innerHTML = `
                <tr>
                    ${projectHeader}
                    ${quarters.map(quarter => `<th colspan="2" class="border-r border-slate-200 p-2 text-center">${quarter}</th>`).join("")}
                </tr>
                <tr>
                    ${quarters.map(() => `
                        <th class="border-r border-slate-200 p-2 text-right">Physical Target</th>
                        <th class="border-r border-slate-200 p-2 text-right">Physical Actual</th>`).join("")}
                </tr>`;
            financialHead.innerHTML = `
                <tr>
                    ${projectHeader}
                    ${quarters.map(quarter => `<th colspan="4" class="border-r border-slate-200 p-2 text-center">${quarter}</th>`).join("")}
                </tr>
                <tr>
                    ${quarters.map(() => `
                        <th class="border-r border-slate-200 p-2 text-right">Budget Released</th>
                        <th class="border-r border-slate-200 p-2 text-right">Obligations Reported</th>
                        <th class="border-r border-slate-200 p-2 text-right">Disbursed</th>
                        <th class="border-r border-slate-200 p-2 text-right">Accomplishment</th>`).join("")}
                </tr>`;
            physicalBody.textContent = "";
            financialBody.textContent = "";
            const renderValue = value => Number.isFinite(Number(value)) ? Number(value).toLocaleString(undefined, {
                minimumFractionDigits: 0,
                maximumFractionDigits: 2
            }) : "—";
            const createProjectRow = (body, entry) => {
                const row = document.createElement("tr");
                row.className = "align-top hover:bg-slate-50";
                row.innerHTML = `
                    <td class="sticky left-0 z-10 min-w-[300px] border-r border-slate-200 bg-white p-2.5">
                        <div class="font-mono text-[10px] font-semibold text-brand-700">${escapeHTML(entry.aipRefCode || "No AIP reference")}</div>
                        <div class="mt-1 font-semibold text-slate-800">${escapeHTML(entry.ppaDescription || "Untitled project")}</div>
                        <div class="mt-1 text-[10px] text-slate-500">${escapeHTML(entry.officeDepartment || "Office unavailable")}</div>
                    </td>`;
                body.appendChild(row);
                return row;
            };
            const filteredEntries = getFilteredProjectMonitoringEntries(entries).sort(compareAipEntriesByOffice);
            const physicalEntries = filteredEntries.filter(entry => entry && entry.physicalPerformance);
            for (const entry of physicalEntries) {
                const physical = getPhysicalPerformance(entry);
                const row = createProjectRow(physicalBody, entry);
                for (const quarter of quarters) {
                    row.insertAdjacentHTML("beforeend", `
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${renderValue(physical[quarter].target)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${renderValue(physical[quarter].actual)}</td>`);
                }
            }
            const financialEntries = filteredEntries.filter(entry => entry && entry.budgetPerformance);
            for (const entry of financialEntries) {
                const financial = getBudgetPerformance(entry);
                const row = createProjectRow(financialBody, entry);
                for (const quarter of quarters) {
                    row.insertAdjacentHTML("beforeend", `
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(financial[quarter].released)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(financial[quarter].obligated)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${formatCurrency(financial[quarter].disbursed)}</td>
                        <td class="border-r border-slate-100 p-2 text-right font-mono">${renderValue(financial[quarter].accomplishment)}%</td>`);
                }
            }
            physicalEmpty.classList.toggle("hidden", physicalEntries.length > 0);
            financialEmpty.classList.toggle("hidden", financialEntries.length > 0);
            document.getElementById("projectMonitoringDescription").textContent =
                `Physical data: ${physicalEntries.length.toLocaleString()} project(s) · Financial data: ${financialEntries.length.toLocaleString()} project(s) · FY ${selectedFiscalYear}. Showing ${filteredEntries.length.toLocaleString()} project(s) matching these filters.`;
            setProjectMonitoringTab(projectMonitoringTab);
        }

        function getFilteredProjectMonitoringEntries(entries) {
            const search = document.getElementById("projectMonitoringSearch").value.trim().toLocaleLowerCase();
            const office = document.getElementById("projectMonitoringOffice").value || "ALL";
            return entries.filter(entry => {
                if (!entry || (office !== "ALL" && String(entry.officeDepartment || "") !== office)) return false;
                if (!search) return true;
                return [entry.aipRefCode, entry.ppaDescription, entry.officeDepartment]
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
            for (const year of years) {
                const yearEntries = year === selectedFiscalYear
                    ? currentEntries
                    : (monitoringYearEntries[year] || []).filter(entry => matchesLedgerFilters(entry, filters));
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
                const details = current && ["POSTED", "PENDING"].includes(current.status)
                    ? `<button data-entry-id="${escapeHTML(current.id)}" data-action="openBudgetPerformance" data-arg-from="entryId" class="mt-1 rounded border border-teal-200 px-2 py-1 text-[10px] font-semibold text-teal-800 transition hover:bg-teal-50">${can("aip.plan") ? "Plan / Review" : "Record / View"}</button>`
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
            const offices = [...new Set(executiveBudgetEntries.map(entry => String(entry.office || "").trim()).filter(Boolean))]
                .sort(compareOfficeNames);
            const fundingSources = [...new Set(executiveBudgetEntries.map(entry => displayFundingSource(entry.fundingSource)).filter(Boolean))]
                .sort((a, b) => a.localeCompare(b));

            officeFilter.replaceChildren(new Option("All Offices", "ALL"));
            for (const office of offices) officeFilter.add(new Option(office, office));
            officeFilter.value = offices.includes(previousOffice) ? previousOffice : "ALL";

            fundingFilter.replaceChildren(new Option("All Funding Sources", "ALL"));
            for (const source of fundingSources) fundingFilter.add(new Option(source, source));
            fundingFilter.value = fundingSources.includes(previousFunding) ? previousFunding : "ALL";
        }

        function getFilteredExecutiveBudgetEntries() {
            const search = document.getElementById("executiveBudgetSearch").value.trim().toLocaleLowerCase();
            const office = document.getElementById("executiveBudgetOfficeFilter").value;
            const fundingSource = document.getElementById("executiveBudgetFundingFilter").value;
            return executiveBudgetEntries.filter(entry => {
                const matchesSearch = !search || [entry.aipRefCode, entry.office, entry.description, entry.remarks]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search));
                return matchesSearch &&
                    (office === "ALL" || entry.office === office) &&
                    (fundingSource === "ALL" || displayFundingSource(entry.fundingSource) === fundingSource);
            });
        }

        function renderExecutiveBudget() {
            const body = document.getElementById("executiveBudgetRows");
            const footer = document.getElementById("executiveBudgetTotals");
            const entryBody = document.getElementById("executiveBudgetEntryRows");
            if (!body || !footer || !entryBody) return;
            const clearActiveBudgetsButton = document.getElementById("clearActiveBudgets");
            if (clearActiveBudgetsButton) {
                clearActiveBudgetsButton.classList.toggle(
                    "hidden",
                    !can("budget.delete.bulk") || selectedFiscalYear !== activeFiscalYear
                );
            }
            const canBudgetAip = getBudgetableAipEntries().length > 0;
            document.getElementById("btnAddExecutiveBudget").disabled = false;
            document.getElementById("btnAddExecutiveBudget").title = "";
            document.getElementById("executiveBudgetAipRequiredNotice").classList.add("hidden");
            populateExecutiveBudgetFilters();
            const filteredEntries = getFilteredExecutiveBudgetEntries();
            const offices = new Map();
            const totalKeys = ["ps", "mooe", "fe", "co", "development", "ldrrm", "gad", "otherSpa", "spaTotal", "otherFunds", "total"];
            const totals = Object.fromEntries(totalKeys.map(key => [key, 0]));

            for (const entry of filteredEntries) {
                const officeName = String(entry.office || "Unassigned office").trim() || "Unassigned office";
                if (!offices.has(officeName)) {
                    offices.set(officeName, Object.fromEntries(totalKeys.map(key => [key, 0])));
                }
                const office = offices.get(officeName);
                const source = String(entry.fundingSource || "").toLowerCase();
                const categories = {
                    ps: Number(entry.psAmount) || 0,
                    mooe: Number(entry.mooeAmount) || 0,
                    fe: Number(entry.feAmount) || 0,
                    co: Number(entry.coAmount) || 0
                };
                const projectTotal = Object.values(categories).reduce((sum, amount) => sum + amount, 0);
                if (source === "general fund") {
                    office.ps += categories.ps;
                    office.mooe += categories.mooe;
                    office.fe += categories.fe;
                    office.co += categories.co;
                } else if (source.includes("20%") || source.includes("development fund")) {
                    office.development += projectTotal;
                } else if (source.includes("ldrrm") || source.includes("calamity")) {
                    office.ldrrm += projectTotal;
                } else if (source.includes("gad")) {
                    office.gad += projectTotal;
                } else if (source.includes("special education") || source.includes("special purpose")) {
                    office.otherSpa += projectTotal;
                } else {
                    office.otherFunds += projectTotal;
                }
                office.spaTotal = office.development + office.ldrrm + office.gad + office.otherSpa;
                office.total += projectTotal;
            }

            body.textContent = "";
            entryBody.textContent = "";
            footer.textContent = "";
            const formatCell = value => `<td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(value)}</td>`;
            const unavailableCells = (count, borderClass = "border-slate-100") =>
                Array.from({ length: count }, () => `<td class="border-r ${borderClass} p-2.5 text-right text-slate-400">—</td>`).join("");
            for (const [officeName, office] of [...offices.entries()].sort(([a], [b]) => a.localeCompare(b))) {
                const row = document.createElement("tr");
                row.innerHTML = `
                    <th class="border-r border-slate-100 p-2.5 text-left font-semibold text-slate-800">${escapeHTML(officeName)}</th>
                    ${executiveBudget2026Columns.map(column => formatCell(office[column.key])).join("")}
                    ${unavailableCells(executiveBudget2025Columns.length + executiveBudgetChangeColumns.length)}
                `;
                body.appendChild(row);
                for (const key of totalKeys) totals[key] += office[key];
            }

            if (filteredEntries.length > 0) {
                const totalRow = document.createElement("tr");
                totalRow.innerHTML = `
                    <th class="border-r border-slate-200 p-2.5 text-left">Total Proposed Budget</th>
                    ${executiveBudget2026Columns.map(column => `<td class="border-r border-slate-200 p-2.5 text-right font-mono font-bold">${formatCurrency(totals[column.key])}</td>`).join("")}
                    ${unavailableCells(executiveBudget2025Columns.length + executiveBudgetChangeColumns.length, "border-slate-200")}
                `;
                footer.appendChild(totalRow);
            }

            const sourceLabels = new Map([
                ["General Fund", "General Fund"],
                ["20% Development Fund", "20% Development Fund"],
                ["LDRRMF (5% Calamity)", "5% LDRRM Fund"],
                ["GAD Fund", "GAD Fund"],
                ["SEF (Special Education Fund)", "Other Special Purpose Appropriation"],
                ["Other Special Purpose Appropriation", "Other Special Purpose Appropriation"],
                ["National Subsidy / Grant", "Other Funds"],
                ["External Borrowings", "Other Funds"]
            ]);
            for (const entry of filteredEntries) {
                const amountValues = [entry.psAmount, entry.mooeAmount, entry.feAmount, entry.coAmount].map(value => Number(value) || 0);
                const row = document.createElement("tr");
                const actions = buildExecutiveBudgetEntryActions({
                    canWrite: can("budget.write"),
                    entry: {
                        id: entry.id,
                        aipEntryId: entry.aipEntryId || ""
                    }
                });
                row.innerHTML = `
                    <td class="border-r border-slate-100 p-2.5"><div class="font-mono text-[10px] font-semibold text-brand-700">${escapeHTML(entry.aipRefCode || (entry.aipEntryId ? "Needs AIP link" : "Office-level appropriation"))}</div><div class="mt-0.5 font-semibold text-slate-800">${escapeHTML(entry.office)}</div><div class="mt-0.5 text-[10px] text-slate-500">${escapeHTML(entry.description)}</div>${entry.remarks ? `<div class="mt-1 text-[10px] text-slate-400">${escapeHTML(entry.remarks)}</div>` : ""}</td>
                    <td class="border-r border-slate-100 p-2.5">${escapeHTML(sourceLabels.get(displayFundingSource(entry.fundingSource)) || displayFundingSource(entry.fundingSource) || "Not specified")}</td>
                    ${amountValues.map(amount => `<td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(amount)}</td>`).join("")}
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono font-semibold">${formatCurrency(amountValues.reduce((sum, amount) => sum + amount, 0))}</td>
                    <td class="p-2.5 text-center">${actions}</td>
                `;
                entryBody.appendChild(row);
            }
            document.getElementById("executiveBudgetOfficeCount").textContent = `${offices.size.toLocaleString()} offices`;
            document.getElementById("executiveBudgetEntryCount").textContent = `${filteredEntries.length.toLocaleString()} of ${executiveBudgetEntries.length.toLocaleString()} entries`;
            document.getElementById("executiveBudgetEmpty").classList.toggle("hidden", offices.size > 0);
            document.getElementById("executiveBudgetEntriesEmpty").classList.toggle("hidden", filteredEntries.length > 0);
            renderCpdoDashboard();
        }

        function updateExecutiveBudgetEntryTotal() {
            const total = ["executiveBudgetPs", "executiveBudgetMooe", "executiveBudgetFe", "executiveBudgetCo"]
                .reduce((sum, id) => sum + (Number(document.getElementById(id).value) || 0), 0);
            document.getElementById("executiveBudgetEntryTotal").textContent = formatCurrency(total);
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
            select.replaceChildren(new Option("Select approved AIP or leave blank for office-level entry", ""));
            for (const entry of entriesToShow) {
                const shortDescription = truncateText(entry.ppaDescription || "Untitled project", 52);
                const shortOffice = truncateText(entry.officeDepartment || "Unassigned office", 28);
                const outsideSearch = entry.id === selectedAipEntryId && !matchingEntries.some(item => item.id === entry.id);
                const label = `${entry.aipRefCode || "AIP"} • ${shortDescription} • ${shortOffice}${outsideSearch ? " • current selection" : ""}`;
                select.add(new Option(label, entry.id));
            }
            const shouldSelect = selectedEntry ? selectedAipEntryId : "";
            select.value = shouldSelect;
            document.getElementById("btnAddExecutiveBudget").disabled = false;
            document.getElementById("btnAddExecutiveBudget").title = "";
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
        }

        function openExecutiveBudgetForm(entryId = "") {
            if (!can("budget.write")) return;
            budgetEditorRevision = null;
            const form = document.getElementById("executiveBudgetForm");
            form.reset();
            populateExecutiveBudgetAipOptions();
            document.getElementById("executiveBudgetEntryId").value = "";
            document.getElementById("executiveBudgetPs").value = "0";
            document.getElementById("executiveBudgetMooe").value = "0";
            document.getElementById("executiveBudgetFe").value = "0";
            document.getElementById("executiveBudgetCo").value = "0";
            document.getElementById("executiveBudgetFundingSource").disabled = false;
            document.getElementById("executiveBudgetOffice").readOnly = false;
            document.getElementById("executiveBudgetFormError").classList.add("hidden");
            syncExecutiveBudgetAip();
            const entry = executiveBudgetEntries.find(item => item.id === entryId);
            if (entry) {
                // The dashboard refreshes on its own, so remember the row version this form opened on.
                budgetEditorRevision = entryRevision(entry);
                document.getElementById("executiveBudgetEntryId").value = entry.id;
                populateExecutiveBudgetAipOptions(entry.aipEntryId || "");
                syncExecutiveBudgetAip();
                if (entry.description && entry.description !== aipEntries.find(item => item.id === entry.aipEntryId)?.ppaDescription) {
                    document.getElementById("executiveBudgetDescription").value = entry.description;
                }
                document.getElementById("executiveBudgetPs").value = Number(entry.psAmount) || 0;
                document.getElementById("executiveBudgetMooe").value = Number(entry.mooeAmount) || 0;
                document.getElementById("executiveBudgetFe").value = Number(entry.feAmount) || 0;
                document.getElementById("executiveBudgetCo").value = Number(entry.coAmount) || 0;
                document.getElementById("executiveBudgetRemarks").value = entry.remarks || "";
                document.getElementById("executiveBudgetModalTitle").textContent = "Edit Executive Budget Entry";
                document.getElementById("saveExecutiveBudgetEntry").textContent = "Update Budget Entry";
            } else {
                document.getElementById("executiveBudgetAip").value = "";
                document.getElementById("executiveBudgetModalTitle").textContent = "Add Executive Budget Entry";
                document.getElementById("saveExecutiveBudgetEntry").textContent = "Save Budget Entry";
            }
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
            const result = await apiRequest("budgets");
            executiveBudgetEntries = result.entries;
            renderExecutiveBudget();
        }

        async function saveExecutiveBudgetEntry(event) {
            event.preventDefault();
            if (!can("budget.write")) return;
            const button = document.getElementById("saveExecutiveBudgetEntry");
            const error = document.getElementById("executiveBudgetFormError");
            const office = document.getElementById("executiveBudgetOffice").value.trim();
            const fundingSource = document.getElementById("executiveBudgetFundingSource").value;
            const aipEntryId = document.getElementById("executiveBudgetAip").value.trim();
            const amounts = {
                psAmount: Number(document.getElementById("executiveBudgetPs").value),
                mooeAmount: Number(document.getElementById("executiveBudgetMooe").value),
                feAmount: Number(document.getElementById("executiveBudgetFe").value),
                coAmount: Number(document.getElementById("executiveBudgetCo").value)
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
            error.classList.add("hidden");
            const budgetId = document.getElementById("executiveBudgetEntryId").value;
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
                            ...amounts,
                            remarks: document.getElementById("executiveBudgetRemarks").value.trim()
                        },
                        baseRevision
                    })
                });
                closeExecutiveBudgetForm();
                if (result.queued) {
                    await handleQueuedWrite(result);
                    return;
                }
                await reloadExecutiveBudgetEntries();
                await refreshLedgerFromServer();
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
            if (!can("budget.write")) return;
            const entry = executiveBudgetEntries.find(item => item.id === entryId);
            if (!entry || !confirm(`Delete budget entry "${entry.description}" for ${entry.office}?`)) return;
            try {
                const result = await apiRequest("budget-delete", {
                    method: "POST",
                    body: JSON.stringify({ id: entryId, baseRevision: entryRevision(entry) })
                });
                if (result.queued) {
                    await handleQueuedWrite(result);
                    return;
                }
                await reloadExecutiveBudgetEntries();
                await refreshLedgerFromServer();
            } catch (error) {
                if (error.status === 409) await reloadExecutiveBudgetEntries().catch(() => {});
                alert(error.message);
            }
        }

        async function clearActiveBudgets() {
            if (!can("budget.delete.bulk") || activeFiscalYear === null || selectedFiscalYear !== activeFiscalYear) return;
            const confirmation = window.prompt(
                `This permanently deletes every Executive Budget entry in active FY ${activeFiscalYear}, along with related approval requests.\n\nType CLEAR BUDGET ${activeFiscalYear} to continue.`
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
                    `Cleared FY ${result.fiscalYear}: ${result.deletedBudgets} budget entries and `
                    + `${result.deletedApprovalRequests} related approval requests.`
                );
            } catch (error) {
                alert(error.message);
            }
        }

        function updateBudgetPlanBalances(entry) {
            const plan = readBudgetPlanForm();
            for (const category of budgetPlanCategories) {
                const annual = Number(entry[category.key]) || 0;
                const planned = ["Q1", "Q2", "Q3", "Q4"].reduce((total, quarter) => total + plan[quarter][category.key], 0);
                const balance = document.getElementById(`budgetPlanBalance-${category.key}`);
                if (!balance) continue;
                balance.textContent = formatCurrency(annual - planned);
                balance.classList.toggle("text-red-700", Math.round((annual - planned) * 100) !== 0);
                balance.classList.toggle("text-emerald-800", Math.round((annual - planned) * 100) === 0);
            }
        }

        function renderBudgetPlan(entry, canEdit) {
            const plan = getBudgetPlan(entry);
            const body = document.getElementById("budgetPlanRows");
            body.textContent = "";

            for (const category of budgetPlanCategories) {
                const row = document.createElement("tr");
                const label = document.createElement("th");
                label.className = "p-2 border border-slate-200 text-left";
                label.textContent = category.label;
                row.appendChild(label);

                for (const quarter of ["Q1", "Q2", "Q3", "Q4"]) {
                    const cell = document.createElement("td");
                    cell.className = "p-1 border border-slate-200";
                    const input = document.createElement("input");
                    input.type = "number";
                    input.min = "0";
                    input.step = "0.01";
                    input.value = plan[quarter][category.key];
                    input.dataset.budgetPlanQuarter = quarter;
                    input.dataset.budgetPlanCategory = category.key;
                    input.disabled = !canEdit;
                    input.className = "w-full min-w-24 rounded border border-slate-300 p-1.5 text-right font-mono disabled:bg-slate-100 disabled:text-slate-500";
                    input.addEventListener("input", () => updateBudgetPlanBalances(entry));
                    cell.appendChild(input);
                    row.appendChild(cell);
                }

                const annual = document.createElement("td");
                annual.className = "p-2 border border-slate-200 text-right font-mono font-semibold";
                annual.textContent = formatCurrency(entry[category.key]);
                row.appendChild(annual);

                const balance = document.createElement("td");
                balance.id = `budgetPlanBalance-${category.key}`;
                balance.className = "p-2 border border-slate-200 text-right font-mono";
                row.appendChild(balance);
                body.appendChild(row);
            }
            updateBudgetPlanBalances(entry);
        }

        function readBudgetPlanForm() {
            const plan = Object.fromEntries(["Q1", "Q2", "Q3", "Q4"].map(quarter => [
                quarter,
                Object.fromEntries(budgetPlanCategories.map(category => [category.key, 0]))
            ]));
            for (const input of document.querySelectorAll("[data-budget-plan-quarter][data-budget-plan-category]")) {
                plan[input.dataset.budgetPlanQuarter][input.dataset.budgetPlanCategory] = Number(input.value) || 0;
            }
            return plan;
        }

        function getCpdoRegister(entry) {
            return entry.cpdoRegister && Array.isArray(entry.cpdoRegister.indexes)
                ? entry.cpdoRegister
                : { indexes: [] };
        }

        function getCpdoLinkedAips() {
            const linkedAips = new Map();
            const linkedIds = can("view.budget")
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

        function populateObrAipSelect() {
            const select = document.getElementById("obrAipSelect");
            if (!select) return;
            const selected = select.value;
            const ownOffice = String(currentUser?.officeCode || "");
            const eligible = aipEntries.filter(entry =>
                entry.status === "POSTED" &&
                Array.isArray(entry.cpdoRegister?.indexes) && entry.cpdoRegister.indexes.length > 0 &&
                (currentRole !== "ENCODER" || String(entry.officeCode || "") === ownOffice))
                .sort(compareAipEntriesByOffice);
            select.replaceChildren(new Option(eligible.length ? "Choose an AIP project" : "No AIPs with saved appropriation indexes", ""));
            for (const entry of eligible) {
                const shortCode = entry.aipRefCode || "AIP";
                const shortDescription = truncateText(entry.ppaDescription || "Untitled project", 58);
                const officeText = truncateText(entry.officeDepartment || "Unassigned office", 26);
                const title = `${shortCode} • ${shortDescription} • ${officeText}`;
                select.add(new Option(title, entry.id));
            }
            if ([...select.options].some(option => option.value === selected)) select.value = selected;
            const selectedEntry = aipEntries.find(entry => entry.id === select.value);
            const indexes = document.getElementById("obrRegisterIndex");
            if (!indexes) return;
            const previousIndex = indexes.value;
            const registerIndexes = selectedEntry?.cpdoRegister?.indexes || [];
            const placeholder = selectedEntry && registerIndexes.length === 0
                ? "No appropriation indexes configured for this AIP"
                : "Choose an account index";
            indexes.replaceChildren(new Option(placeholder, ""));
            for (const [position, index] of registerIndexes.entries()) {
                const line = obrExpenseLines.find(item => item.field === index.category);
                if (!line) continue;
                const balance = getObrAllocation(selectedEntry.id, index);
                const label = `${index.accountCode} • ${index.expense} • ${line.label} • ${formatCurrency(balance.remaining)} available`;
                indexes.add(new Option(label, String(position)));
            }
            if ([...indexes.options].some(option => option.value === previousIndex)) indexes.value = previousIndex;
        }

        function getSelectedObrRegisterIndex() {
            const entry = aipEntries.find(item => item.id === document.getElementById("obrAipSelect")?.value);
            const position = Number(document.getElementById("obrRegisterIndex")?.value);
            return entry && Number.isInteger(position) && position >= 0 ? entry.cpdoRegister?.indexes?.[position] || null : null;
        }

        function getObrAllocation(aipId, index) {
            const entry = aipEntries.find(item => item.id === aipId);
            const line = obrExpenseLines.find(item => item.field === index?.category);
            if (!entry || !line || !index) return { allocation: 0, obligated: 0, reserved: 0, remaining: 0 };
            const allocation = getCpdoAdjustedAppropriation(index);
            const obligated = getCpdoObligationTotal(index);
            const reserved = obligationRequests
                .filter(request => request.aipEntryId === aipId && request.expenseLine === line.code && request.accountCode === index.accountCode && request.accountExpense === index.expense && request.status === "PENDING")
                .reduce((sum, request) => sum + (Number(request.amount) || 0), 0);
            return { allocation, obligated, reserved, remaining: Math.max(0, allocation - obligated - reserved) };
        }

        function updateObligationRequestAip() {
            const indexes = document.getElementById("obrRegisterIndex");
            if (indexes) indexes.value = "";
            populateObrAipSelect();
            updateObligationRequestBalance();
        }

        function updateObligationRequestBalance() {
            const aipId = document.getElementById("obrAipSelect")?.value || "";
            const index = getSelectedObrRegisterIndex();
            const summary = document.getElementById("obrBalanceSummary");
            const amountInput = document.getElementById("obrAmount");
            const submit = document.querySelector("#obrCreatePanel [data-action='createObligationRequest']");
            const amount = Number(amountInput?.value || 0);
            if (!aipId || !index) {
                if (summary) summary.textContent = "Select an AIP and appropriation index to view its remaining balance.";
                if (submit) submit.disabled = true;
                return;
            }
            const balance = getObrAllocation(aipId, index);
            if (summary) summary.textContent = `Adjusted appropriation: ${formatCurrency(balance.allocation)} · Already obligated: ${formatCurrency(balance.obligated)} · Pending requests: ${formatCurrency(balance.reserved)} · Available: ${formatCurrency(balance.remaining)}`;
            const payee = String(document.getElementById("obrPayee")?.value || "").trim();
            const particulars = String(document.getElementById("obrParticulars")?.value || "").trim();
            if (submit) submit.disabled = balance.remaining <= 0 || amount <= 0 || amount > balance.remaining || !payee || !particulars;
        }

        async function createObligationRequest(button) {
            if (!can("obligation.request.create")) return;
            const submit = button instanceof Element ? button : document.querySelector("#obrCreatePanel [data-action='createObligationRequest']");
            if (submit) submit.disabled = true;
            try {
                const index = getSelectedObrRegisterIndex();
                const line = obrExpenseLines.find(item => item.field === index?.category);
                const result = await apiRequest("obligation-request", {
                    method: "POST",
                    body: JSON.stringify({
                        fiscalYear: selectedFiscalYear,
                        aipEntryId: document.getElementById("obrAipSelect")?.value || "",
                        expenseLine: line?.code || "",
                        accountCode: index?.accountCode || "",
                        accountExpense: index?.expense || "",
                        payee: document.getElementById("obrPayee")?.value || "",
                        particulars: document.getElementById("obrParticulars")?.value || "",
                        amount: document.getElementById("obrAmount")?.value || ""
                    })
                });
                document.getElementById("obrAipSelect").value = "";
                document.getElementById("obrRegisterIndex").value = "";
                document.getElementById("obrPayee").value = "";
                document.getElementById("obrParticulars").value = "";
                document.getElementById("obrAmount").value = "";
                populateObrAipSelect();
                await refreshLedgerFromServer({ force: true });
                notify(`ObR request ${result.request.obrNo} submitted for review.`, "success");
            } catch (error) {
                notify(error.message || "The ObR request could not be submitted.", "error");
            } finally {
                updateObligationRequestBalance();
            }
        }

        function renderObligationRequests() {
            const body = document.getElementById("obrRequestsBody");
            if (!body) return;
            const createPanel = document.getElementById("obrCreatePanel");
            if (createPanel) createPanel.classList.toggle("hidden", !can("obligation.request.create"));
            populateObrAipSelect();
            const search = String(document.getElementById("obrSearch")?.value || "").trim().toLocaleLowerCase();
            const statusFilter = String(document.getElementById("obrStatusFilter")?.value || "ALL");
            const visible = obligationRequests.filter(request => {
                const matchesStatus = statusFilter === "ALL" || request.status === statusFilter;
                const haystack = [request.obrNo, request.officeName, request.payee, request.particulars, request.aipRefCode, request.aipProject]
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
                const canWithdraw = can("obligation.request.delete") && request.status === "PENDING" &&
                    (currentRole === "IT_ADMIN" || Number(request.requestedById) === Number(currentUser?.id));
                const actions = [];
                if (can("obligation.request.decide") && request.status === "PENDING") {
                    actions.push(`<button type="button" data-action="decideObligationRequest" data-request-id="${escapeHTML(request.id)}" data-status="APPROVED" class="rounded bg-emerald-700 px-2.5 py-1.5 text-[10px] font-semibold text-white transition hover:bg-emerald-800">Approve</button>`);
                    actions.push(`<button type="button" data-action="decideObligationRequest" data-request-id="${escapeHTML(request.id)}" data-status="REJECTED" class="rounded bg-rose-700 px-2.5 py-1.5 text-[10px] font-semibold text-white transition hover:bg-rose-800">Reject</button>`);
                } else if (can("obligation.request.decide") && request.status === "APPROVED") {
                    actions.push(`<button type="button" data-action="decideObligationRequest" data-request-id="${escapeHTML(request.id)}" data-status="DISBURSED" class="rounded bg-blue-700 px-2.5 py-1.5 text-[10px] font-semibold text-white transition hover:bg-blue-800">Mark disbursed</button>`);
                }
                if (canWithdraw) actions.push(`<button type="button" data-action="withdrawObligationRequest" data-request-id="${escapeHTML(request.id)}" class="rounded border border-slate-300 px-2.5 py-1.5 text-[10px] font-semibold text-slate-600 transition hover:bg-slate-50">Withdraw</button>`);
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
                        <div class="font-mono text-[11px] font-semibold text-slate-800">${escapeHTML(request.aipRefCode || "")}</div>
                        <div class="mt-1 text-slate-600">${escapeHTML(request.aipProject || "")}</div>
                        <div class="mt-1 text-[10px] text-slate-500">${escapeHTML(request.accountCode || "")} · ${escapeHTML(request.accountExpense || request.expenseLine || "No account index")}</div>
                    </td>
                    <td class="border-b border-slate-100 p-3 text-right font-mono text-[11px] font-bold text-slate-800">${formatCurrency(request.amount)}</td>
                    <td class="border-b border-slate-100 p-3">
                        <span class="inline-flex rounded-full px-2.5 py-1 text-[10px] font-bold ${statusTone}">${escapeHTML(request.status)}</span>
                        ${request.reviewRemarks ? `<div class="mt-2 max-w-[12rem] text-[10px] text-slate-500" title="${escapeHTML(request.reviewRemarks)}">${escapeHTML(request.reviewRemarks)}</div>` : ""}
                    </td>
                    <td class="border-b border-slate-100 p-3">
                        <div class="flex flex-wrap justify-end gap-1.5">${actions.join("") || '<span class="text-[10px] text-slate-400">View only</span>'}</div>
                    </td>
                </tr>`;
            }).join("");
            document.getElementById("obrRequestsEmpty")?.classList.toggle("hidden", visible.length > 0);
            updateObligationRequestBalance();
        }

        async function decideObligationRequest(element) {
            if (!element?.dataset?.requestId || !element.dataset.status) return;
            const status = element.dataset.status;
            const remarks = status === "REJECTED" ? window.prompt("Reason for rejection (required):", "") : "";
            if (status === "REJECTED" && !String(remarks || "").trim()) return;
            element.disabled = true;
            try {
                await apiRequest("obligation-request-status", {
                    method: "POST",
                    body: JSON.stringify({ id: element.dataset.requestId, status, remarks: remarks || "" })
                });
                await refreshLedgerFromServer({ force: true });
                notify(`ObR request ${status.toLowerCase()}.`, "success");
            } catch (error) {
                notify(error.message || "The ObR request could not be updated.", "error");
                element.disabled = false;
            }
        }

        async function withdrawObligationRequest(element) {
            if (!element?.dataset?.requestId || !window.confirm("Withdraw this pending ObR request?")) return;
            element.disabled = true;
            try {
                await apiRequest("obligation-request-delete", {
                    method: "POST",
                    body: JSON.stringify({ id: element.dataset.requestId })
                });
                await refreshLedgerFromServer({ force: true });
                notify("ObR request withdrawn.", "success");
            } catch (error) {
                notify(error.message || "The ObR request could not be withdrawn.", "error");
                element.disabled = false;
            }
        }

        function renderCpdoDashboard() {
            const cards = document.getElementById("cpdoProjectCards");
            if (!cards) return;
            renderObligationRequests();
            const linkedAips = getCpdoLinkedAips();
            const isEncoder = currentRole === "ENCODER";
            const search = isEncoder ? "" : (document.getElementById("cpdoDashboardSearch")?.value || "").trim().toLocaleLowerCase();
            const officeFilter = document.getElementById("cpdoDashboardOfficeFilter");
            const filterLabel = document.getElementById("cpdoDashboardOfficeFilterLabel");
            const searchLabel = document.getElementById("cpdoDashboardSearchLabel");
            const description = document.getElementById("cpdoDashboardFilterDescription");
            const selectedFilter = officeFilter.value || "ALL";
            const offices = [...new Set(linkedAips.map(entry => String(entry.officeDepartment || "").trim()).filter(Boolean))]
                .sort(compareOfficeNames);
            if (isEncoder) {
                officeFilter.replaceChildren(new Option("All AIPs in your office", "ALL"));
                for (const entry of linkedAips) {
                    const aipCode = truncateText(entry.aipRefCode || "AIP", 22);
                    const projectName = truncateText(entry.ppaDescription || "Untitled project", 34);
                    officeFilter.add(new Option(`${aipCode} • ${projectName}`, entry.id));
                }
                officeFilter.value = linkedAips.some(entry => entry.id === selectedFilter) ? selectedFilter : "ALL";
                if (filterLabel) filterLabel.firstChild.textContent = "AIP Project";
                if (filterLabel) filterLabel.classList.add("sm:col-span-2");
                if (searchLabel) searchLabel.classList.add("hidden");
                if (description) description.textContent = "Choose an AIP by its code and project name to open its obligation register.";
            } else {
                officeFilter.replaceChildren(new Option("All Offices", "ALL"));
                for (const office of offices) officeFilter.add(new Option(office, office));
                officeFilter.value = offices.includes(selectedFilter) ? selectedFilter : "ALL";
                if (filterLabel) filterLabel.firstChild.textContent = "Implementing Office";
                if (filterLabel) filterLabel.classList.remove("sm:col-span-2");
                if (searchLabel) searchLabel.classList.remove("hidden");
                if (description) description.textContent = "Filter by implementing office to view only that office’s AIP registers.";
            }

            const filteredAips = linkedAips.filter(entry => {
                const office = String(entry.officeDepartment || "").trim();
                const matchesOffice = officeFilter.value === "ALL" || (isEncoder ? entry.id === officeFilter.value : office === officeFilter.value);
                const matchesSearch = [entry.aipRefCode, entry.ppaDescription]
                    .some(value => String(value || "").toLocaleLowerCase().includes(search));
                return matchesOffice && matchesSearch;
            });
            cards.textContent = "";
            const createAipCard = entry => {
                const indexes = getCpdoRegister(entry).indexes;
                const appropriation = indexes.reduce((sum, index) => sum + getCpdoAdjustedAppropriation(index), 0);
                const obligated = indexes.reduce((sum, index) => sum + getCpdoObligationTotal(index), 0);
                const card = document.createElement("article");
                card.className = "flex flex-col rounded-xl border border-slate-200 bg-white p-4 shadow-sm transition hover:-translate-y-0.5 hover:border-emerald-300 hover:shadow-md";
                card.innerHTML = `
                    <div class="flex items-start justify-between gap-3">
                        <div class="min-w-0">
                            <p class="font-mono text-[11px] font-bold text-emerald-800">${escapeHTML(entry.aipRefCode || "AIP Reference unavailable")}</p>
                            <h4 class="mt-1 line-clamp-2 text-sm font-bold text-slate-900">${escapeHTML(entry.ppaDescription || "Untitled project")}</h4>
                        </div>
                        <span class="shrink-0 rounded-full ${indexes.length ? "bg-emerald-100 text-emerald-800" : "bg-slate-100 text-slate-600"} px-2.5 py-1 text-[10px] font-semibold">${indexes.length ? `${indexes.length} index${indexes.length === 1 ? "" : "es"}` : "Not started"}</span>
                    </div>
                    <div class="mt-4 grid grid-cols-2 gap-3 rounded-lg bg-slate-50 p-3">
                        <div><p class="text-[10px] uppercase tracking-wide text-slate-500">Adjusted appropriation</p><p class="mt-1 font-mono text-xs font-semibold text-slate-800">${formatCurrency(appropriation)}</p></div>
                        <div><p class="text-[10px] uppercase tracking-wide text-slate-500">Obligated</p><p class="mt-1 font-mono text-xs font-semibold text-amber-800">${formatCurrency(obligated)}</p></div>
                    </div>
                    <button type="button" data-aip-entry-id="${escapeHTML(entry.id)}" class="mt-4 w-full rounded-lg bg-brand-600 px-3 py-2 text-xs font-semibold text-white transition hover:bg-brand-700">
                        <i class="fa-solid ${can("obligation.write") ? "fa-arrow-right-to-bracket" : "fa-eye"} mr-1.5"></i>${can("obligation.write") ? (indexes.length ? "Open register" : "Set up register") : "View register"}
                    </button>`;
                card.querySelector("button").addEventListener("click", event =>
                    openCpdoRegister(event.currentTarget.dataset.aipEntryId));
                return card;
            };
            if (isEncoder) {
                const aipCards = document.createElement("div");
                aipCards.className = "grid gap-4 rounded-xl border border-slate-200 bg-slate-50/60 p-4 sm:grid-cols-2 xl:grid-cols-3";
                for (const entry of filteredAips) aipCards.appendChild(createAipCard(entry));
                cards.appendChild(aipCards);
                document.getElementById("cpdoDashboardEmpty").classList.toggle("hidden", filteredAips.length > 0);
                return;
            }
            const aipOfficeGroups = new Map();
            for (const entry of filteredAips) {
                const office = String(entry.officeDepartment || "Office not specified").trim() || "Office not specified";
                if (!aipOfficeGroups.has(office)) aipOfficeGroups.set(office, []);
                aipOfficeGroups.get(office).push(entry);
            }
            for (const [office, officeAips] of [...aipOfficeGroups.entries()].sort(([left], [right]) => compareOfficeNames(left, right))) {
                const group = document.createElement("section");
                group.className = "overflow-hidden rounded-xl border border-slate-200";
                const header = document.createElement("div");
                header.className = "flex items-center justify-between gap-3 bg-slate-100 px-4 py-3";
                header.innerHTML = `<div class="flex items-center gap-2"><i class="fa-solid fa-building text-emerald-700"></i><h3 class="text-sm font-bold text-slate-800">${escapeHTML(office)}</h3></div><span class="rounded-full bg-white px-2.5 py-1 text-[10px] font-semibold text-slate-600">${officeAips.length} AIP${officeAips.length === 1 ? "" : "s"}</span>`;
                const officeCards = document.createElement("div");
                officeCards.className = "grid gap-4 bg-slate-50/60 p-4 md:grid-cols-2 xl:grid-cols-3";
                for (const entry of officeAips) {
                    officeCards.appendChild(createAipCard(entry));
                }
                group.append(header, officeCards);
                cards.appendChild(group);
            }
            document.getElementById("cpdoDashboardEmpty").classList.toggle("hidden", filteredAips.length > 0);
        }

        function formatCpdoRegister(entry) {
            return getCpdoRegister(entry).indexes.map(index => {
                const adjustments = (index.adjustments || []).map(item => `${item.direction} ${item.date} ${item.description}: ${formatCurrency(item.amount)}`).join(" | ");
                const obligations = (index.obligations || []).map(item => `${item.date}${item.obreNumber ? ` ObRe ${item.obreNumber}` : ""} ${item.description}: ${formatCurrency(item.amount)}`).join(" | ");
                return `${index.accountCode} ${index.expense} (${index.category}): Appropriation ${formatCurrency(index.appropriation)}${adjustments ? `; Adjustments ${adjustments}` : ""}${obligations ? `; Obligations ${obligations}` : ""}`;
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
            const canEdit = can("obligation.write");
            const disabled = canEdit ? "" : "disabled";
            const canEditQuarterlyPlan = can("budget.write");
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
                        <div><h4 class="text-sm font-bold text-slate-800">Appropriation Index</h4><p class="text-[11px] text-slate-500">${card.cpdoAdjustments.length} existing adjustment(s) retained in calculations${card.cpdoSource ? " · Imported from Executive Budget workbook" : ""}</p></div>
                    </div>
                    <button type="button" data-cpdo-remove-index class="${canEdit ? "" : "hidden"} rounded-lg border border-red-200 px-3 py-1.5 text-xs font-medium text-red-700 transition hover:bg-red-50" aria-label="Remove appropriation index"><i class="fa-solid fa-trash-can mr-1"></i>Remove</button>
                </div>
                <div class="grid gap-3 p-4 sm:grid-cols-2 xl:grid-cols-4">
                    <label class="text-xs font-semibold text-slate-600">Account Code${cpdoInput("accountCode", index.accountCode, "text", `maxlength="80" required placeholder="Account code" ${disabled}`)}</label>
                    <label class="text-xs font-semibold text-slate-600">Expense Name${cpdoInput("expense", index.expense, "text", `maxlength="240" required placeholder="Expense name" ${disabled}`)}</label>
                    <label class="text-xs font-semibold text-slate-600">AIP Fund Category<select data-cpdo-field="category" ${disabled} class="w-full rounded border border-slate-300 p-2 text-xs">${categories}</select></label>
                    <label class="text-xs font-semibold text-slate-600">Base Appropriation${cpdoInput("appropriation", index.appropriation, "number", `min="0" step="0.01" required placeholder="0.00" ${disabled}`)}</label>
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
            for (const category of budgetPlanCategories) {
                const approved = Number(cpdoActiveEntry?.[category.key]) || 0;
                const amount = categoryTotals[category.key];
                const remaining = approved - amount;
                const panel = document.createElement("div");
                panel.className = `rounded border p-2 ${remaining < -0.005 ? "border-red-300 bg-red-50" : "border-slate-200 bg-slate-50"}`;
                panel.textContent = `${category.label}: ${formatCurrency(amount)} appropriated · ${formatCurrency(remaining)} available of AIP`;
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
            validation.textContent = invalid ? "An index has obligations beyond its adjusted appropriation, a negative adjusted balance, or base appropriations above the AIP category amount." : "";
            validation.classList.toggle("hidden", !invalid);
            document.getElementById("cpdoRegisterEmpty").classList.toggle("hidden", indexes.length > 0);
        }

        let cpdoActiveEntry = null;

        function addCpdoIndex() {
            if (!can("obligation.write")) return;
            createCpdoIndex({ category: budgetPlanCategories[0].key, adjustments: [], obligations: [] });
        }

        function openCpdoRegister(entryId) {
            if (!can("view.obligations")) return;
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry || entry.status !== "POSTED") {
                alert("The CPDO obligation register is available only for an approved, posted AIP.");
                return;
            }
            const canEdit = can("obligation.write");
            cpdoActiveEntry = pinEditorEntry(entry);
            document.getElementById("cpdoRegisterProject").textContent = `${entry.aipRefCode} — ${entry.ppaDescription}`;
            document.getElementById("cpdoReadOnlyBadge").classList.toggle("hidden", canEdit);
            document.getElementById("saveCpdoRegister").classList.toggle("hidden", !canEdit);
            document.getElementById("saveCpdoRegisterFooter").classList.toggle("hidden", !canEdit);
            document.getElementById("addCpdoIndex").classList.toggle("hidden", !canEdit);
            document.getElementById("cpdoRegisterHelp").textContent = canEdit
                ? "Add account indexes and dated obligation entries. Budget administrators can also assign optional quarterly plans; actuals are calculated from obligation dates. Existing Add/Less adjustments remain included in appropriation and balance calculations."
                : "Read-only view of account indexes, quarterly plans, dated obligations, and calculated balances. Request entries cannot be changed in Monitoring.";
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
            if (!can("obligation.write")) return;
            const entry = cpdoActiveEntry;
            if (!entry) {
                alert("The selected AIP is no longer available. Refresh the dashboard and try again.");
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
                validation.textContent = invalid ? "Complete each index and every entered adjustment or obligation with valid dates and amounts." : "Quarterly plans and obligations must fit within adjusted appropriations, and base appropriations cannot exceed the approved AIP category amount.";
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
                        if (result && result.queued) await handleQueuedWrite(result);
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

        function readPhysicalPerformanceForm() {
            const physical = emptyPhysicalPerformance();
            for (const input of document.querySelectorAll("[data-physical-quarter][data-physical-field]")) {
                physical[input.dataset.physicalQuarter][input.dataset.physicalField] = Number(input.value) || 0;
            }
            physical.varianceAsOf = document.getElementById("physicalPerformanceAsOf").value;
            physical.remarks = document.getElementById("physicalPerformanceRemarks").value.trim();
            return physical;
        }

        function updatePhysicalPerformanceSummary(physical, unit, metadata) {
            const quarters = ["Q1", "Q2", "Q3", "Q4"];
            const target = quarters.reduce((total, quarter) => total + physical[quarter].target, 0);
            const actual = quarters.reduce((total, quarter) => total + physical[quarter].actual, 0);
            document.getElementById("annualPhysicalTarget").textContent = `${target.toLocaleString()} ${unit}`.trim();
            document.getElementById("annualPhysicalActual").textContent = `${actual.toLocaleString()} ${unit}`.trim();
            document.getElementById("annualPhysicalVariance").textContent = `${(target - actual).toLocaleString()} ${unit}`.trim();
            document.getElementById("annualPhysicalAccomplishment").textContent = target > 0
                ? `${(actual / target * 100).toFixed(2)}%`
                : "—";
            document.getElementById("annualPhysicalRemarks").textContent = metadata.remarks || "—";
        }

        function updateAnnualBudgetPerformance(performance) {
            const quarters = Object.values(performance);
            const released = quarters.reduce((total, quarter) => total + quarter.released, 0);
            const obligated = quarters.reduce((total, quarter) => total + quarter.obligated, 0);
            document.getElementById("annualReleasedTotal").textContent = formatCurrency(released);
            document.getElementById("annualObligatedTotal").textContent = formatCurrency(obligated);
            document.getElementById("annualFinancialVariance").textContent = formatCurrency(released - obligated);
            document.getElementById("annualAbsorptiveCapacity").textContent = released > 0
                ? `${(obligated / released * 100).toFixed(2)}%`
                : "—";
            const remarks = quarters.map((quarter, index) => quarter.remarks.trim() ? `Q${index + 1}: ${quarter.remarks.trim()}` : "").filter(Boolean);
            document.getElementById("annualRemarks").textContent = remarks.join(" | ") || "-";
            const checks = quarters.map((quarter, index) => quarter.checkNumber.trim() ? `Q${index + 1}: ${quarter.checkNumber.trim()}` : "").filter(Boolean);
            document.getElementById("annualProofOfPayment").textContent = checks.join(" | ") || (quarters.some(quarter => quarter.proofOfPayment) ? "Proof marked available" : "—");

            for (const quarter of ["Q1", "Q2", "Q3", "Q4"]) {
                const releasedAmount = performance[quarter].released;
                const obligatedAmount = performance[quarter].obligated;
                const varianceCell = document.querySelector(`[data-financial-variance="${quarter}"]`);
                const absorptionCell = document.querySelector(`[data-financial-absorption="${quarter}"]`);
                if (varianceCell) varianceCell.textContent = formatCurrency(releasedAmount - obligatedAmount);
                if (absorptionCell) absorptionCell.textContent = releasedAmount > 0
                    ? `${(obligatedAmount / releasedAmount * 100).toFixed(2)}%`
                    : "—";
            }
        }

        function readBudgetPerformanceForm() {
            const entryId = document.getElementById("budgetPerformanceModal").dataset.entryId;
            const entry = aipEntries.find(item => item.id === entryId);
            const performance = entry ? getBudgetPerformance(entry) : emptyBudgetPerformance();
            for (const input of document.querySelectorAll("[data-budget-quarter][data-budget-field]")) {
                const quarter = input.dataset.budgetQuarter;
                const field = input.dataset.budgetField;
                performance[quarter][field] = input.type === "checkbox" ? input.checked :
                    (input.type === "number" ? Number(input.value) || 0 : input.value.trim());
            }
            return performance;
        }

        function openBudgetPerformance(entryId) {
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry) return;
            pinEditorEntry(entry);

            const performance = getBudgetPerformance(entry);
            const physical = getPhysicalPerformance(entry);
            const physicalMetadata = getPhysicalPerformanceMetadata(entry);
            // Planning and performance updates are separate capabilities in the role matrix.
            const canEditPlan = can("aip.plan");
            const canEditActuals = can("aip.performance") && entry.status === "POSTED";
            const body = document.getElementById("budgetPerformanceRows");
            const physicalBody = document.getElementById("physicalPerformanceRows");
            body.textContent = "";
            physicalBody.textContent = "";
            document.getElementById("budgetPerformanceTitle").textContent = `PPA Monitoring Form — FY ${entry.fiscalYear || selectedFiscalYear}`;
            document.getElementById("monitoringBudgetBasisTitle").textContent = `Annual Budget Amounts — FY ${entry.fiscalYear || selectedFiscalYear}`;
            document.getElementById("monitoringAipBasisLabel").textContent = `AIP Amount FY ${entry.fiscalYear || selectedFiscalYear}`;
            document.getElementById("monitoringBudgetBasisLabel").textContent = `Annual Budget Amount FY ${entry.fiscalYear || selectedFiscalYear}`;
            document.getElementById("budgetPerformanceProject").textContent = `${entry.aipRefCode} — ${entry.ppaDescription}`;
            document.getElementById("budgetPerformanceAccess").textContent = canEditPlan
                ? (canEditActuals
                    ? "Plan quarterly fund allocations and record physical outputs and released/obligated financial performance after posting."
                    : "Plan quarterly fund allocations. Monitoring or IT records physical and financial performance after posting.")
                : canEditActuals
                    ? "Record actual physical outputs and released/obligated financial performance. Quarterly planning stays with planning administrators."
                    : "Read-only view of planned allocations and actual quarterly financial performance.";
            document.getElementById("budgetPerformanceMfo").textContent = `Major Final Output: ${entry.majorFinalOutput || "Not recorded"}`;
            document.getElementById("budgetPerformanceIndicators").textContent = `Performance Indicators: ${entry.performanceIndicators || "Not recorded"}`;
            document.getElementById("physicalPerformanceUnit").textContent = `Quarterly output target and actual (${entry.outputUnit || "unit not specified"}). Totals, variance, and accomplishment are calculated.`;
            const aipAmountTotal = budgetPlanCategories.reduce((sum, category) =>
                sum + (Number(entry[category.key]) || 0), 0);
            for (const [field, suffix] of [["psAmount", "Ps"], ["mooeAmount", "Mooe"], ["feAmount", "Fe"], ["coAmount", "Co"]]) {
                document.getElementById(`monitoringAip${suffix}`).textContent = formatCurrency(entry[field]);
            }
            document.getElementById("monitoringAipTotal").textContent = formatCurrency(aipAmountTotal);
            const linkedBudget = getLinkedPpaBudgetSummary(ppaBudgetTotals, entry.id);
            for (const [field, suffix] of [["psAmount", "Ps"], ["mooeAmount", "Mooe"], ["feAmount", "Fe"], ["coAmount", "Co"]]) {
                document.getElementById(`monitoringBudget${suffix}`).textContent = linkedBudget
                    ? formatCurrency(linkedBudget[field])
                    : "Not recorded";
            }
            document.getElementById("monitoringBudgetTotal").textContent = linkedBudget
                ? formatCurrency(linkedBudget.totalAmount)
                : "Not recorded";
            document.getElementById("physicalPerformanceAsOf").value = physicalMetadata.varianceAsOf;
            document.getElementById("physicalPerformanceAsOf").disabled = !canEditActuals;
            document.getElementById("physicalPerformanceRemarks").value = physicalMetadata.remarks;
            document.getElementById("physicalPerformanceRemarks").disabled = !canEditActuals;
            document.getElementById("physicalPerformanceAsOf").classList.toggle("bg-slate-100", !canEditActuals);
            document.getElementById("physicalPerformanceRemarks").classList.toggle("bg-slate-100", !canEditActuals);
            renderBudgetPlan(entry, canEditPlan);

            const physicalRow = document.createElement("tr");
            physicalRow.className = "align-top";
            const outputLabel = document.createElement("th");
            outputLabel.className = "p-2 border border-slate-200 text-left";
            outputLabel.textContent = `Quarterly output (${entry.outputUnit || "unit not specified"})`;
            physicalRow.appendChild(outputLabel);
            for (const field of ["target", "actual"]) {
                for (const quarter of ["Q1", "Q2", "Q3", "Q4"]) {
                    const cell = document.createElement("td");
                    cell.className = "p-2 border border-slate-200";
                    const input = document.createElement("input");
                    input.type = "number";
                    input.min = "0";
                    input.step = "0.01";
                    input.value = physical[quarter][field];
                    input.dataset.physicalQuarter = quarter;
                    input.dataset.physicalField = field;
                    input.disabled = !canEditActuals;
                    input.setAttribute("aria-label", `${quarter} ${field} physical output`);
                    input.className = "w-full min-w-24 rounded border border-slate-300 p-1.5 text-right font-mono disabled:bg-slate-100 disabled:text-slate-500";
                    cell.appendChild(input);
                    physicalRow.appendChild(cell);
                }
                physicalRow.appendChild(document.createElement("td"));
            }
            physicalRow.append(document.createElement("td"), document.createElement("td"));
            physicalBody.appendChild(physicalRow);

            const performanceMeasures = [
                { label: "Allotment Released", field: "released", annualId: "annualReleasedTotal" },
                { label: "Actual Obligations Incurred", field: "obligated", annualId: "annualObligatedTotal" },
                { label: "Variance", field: "variance", annualId: "annualFinancialVariance" },
                { label: "Absorptive Capacity", field: "absorption", annualId: "annualAbsorptiveCapacity" },
                { label: "Remarks", field: "remarks", annualId: "annualRemarks" },
                { label: "Proof of Payment / Check No.", field: "proof", annualId: "annualProofOfPayment" }
            ];
            for (const measure of performanceMeasures) {
                const row = document.createElement("tr");
                row.className = "align-top";
                const measureCell = document.createElement("th");
                measureCell.className = "p-2 border border-slate-200 text-left";
                measureCell.textContent = measure.label;
                row.appendChild(measureCell);
                for (const quarter of ["Q1", "Q2", "Q3", "Q4"]) {
                    const values = performance[quarter];
                    const cell = document.createElement("td");
                    cell.className = "p-2 border border-slate-200";
                    if (measure.field === "released" || measure.field === "obligated") {
                        const input = document.createElement("input");
                        input.type = "number";
                        input.min = "0";
                        input.step = "0.01";
                        input.value = values[measure.field];
                        input.dataset.budgetQuarter = quarter;
                        input.dataset.budgetField = measure.field;
                        input.disabled = !canEditActuals;
                        input.className = "w-full min-w-24 rounded border border-slate-300 p-1.5 text-right font-mono disabled:bg-slate-100 disabled:text-slate-500";
                        cell.appendChild(input);
                    } else if (measure.field === "variance" || measure.field === "absorption") {
                        cell.classList.add("text-right", "font-mono");
                        cell.dataset[measure.field === "variance" ? "financialVariance" : "financialAbsorption"] = quarter;
                    } else if (measure.field === "remarks") {
                        const remarks = document.createElement("textarea");
                        remarks.rows = 2;
                        remarks.maxLength = 1000;
                        remarks.dataset.budgetQuarter = quarter;
                        remarks.dataset.budgetField = "remarks";
                        remarks.value = values.remarks;
                        remarks.disabled = !canEditActuals;
                        remarks.className = "w-full min-w-40 rounded border border-slate-300 p-1.5 text-left disabled:bg-slate-100 disabled:text-slate-500";
                        cell.appendChild(remarks);
                    } else {
                        const proofWrap = document.createElement("div");
                        proofWrap.className = "flex min-w-40 flex-col gap-1";
                        const proof = document.createElement("input");
                        proof.type = "checkbox";
                        proof.dataset.budgetQuarter = quarter;
                        proof.dataset.budgetField = "proofOfPayment";
                        proof.checked = values.proofOfPayment;
                        proof.disabled = !canEditActuals;
                        proof.setAttribute("aria-label", `${quarter} proof of payment available`);
                        const proofLabel = document.createElement("label");
                        proofLabel.className = "flex items-center gap-1 text-[10px] text-slate-600";
                        proofLabel.append(proof, document.createTextNode("Proof attached"));
                        const checkNumber = document.createElement("input");
                        checkNumber.type = "text";
                        checkNumber.maxLength = 80;
                        checkNumber.placeholder = "Check no. (if applicable)";
                        checkNumber.dataset.budgetQuarter = quarter;
                        checkNumber.dataset.budgetField = "checkNumber";
                        checkNumber.value = values.checkNumber;
                        checkNumber.disabled = !canEditActuals;
                        checkNumber.className = "w-full rounded border border-slate-300 p-1.5 text-xs disabled:bg-slate-100 disabled:text-slate-500";
                        proofWrap.append(proofLabel, checkNumber);
                        cell.appendChild(proofWrap);
                    }
                    row.appendChild(cell);
                }
                const annualCell = document.createElement("td");
                annualCell.id = measure.annualId;
                annualCell.className = "border border-slate-200 bg-emerald-50 p-2 text-right font-mono font-semibold text-emerald-950";
                row.appendChild(annualCell);
                body.appendChild(row);
            }

            updateAnnualBudgetPerformance(performance);
            updatePhysicalPerformanceSummary(physical, entry.outputUnit || "", physicalMetadata);
            body.oninput = () => updateAnnualBudgetPerformance(readBudgetPerformanceForm());
            body.onchange = () => updateAnnualBudgetPerformance(readBudgetPerformanceForm());
            const updatePhysicalSummary = () => {
                const values = readPhysicalPerformanceForm();
                updatePhysicalPerformanceSummary(values, entry.outputUnit || "", values);
            };
            physicalBody.oninput = updatePhysicalSummary;
            physicalBody.onchange = updatePhysicalSummary;
            document.getElementById("physicalPerformanceAsOf").onchange = updatePhysicalSummary;
            document.getElementById("physicalPerformanceRemarks").oninput = updatePhysicalSummary;
            document.getElementById("budgetPlanValidation").classList.add("hidden");
            document.getElementById("saveBudgetPerformance").classList.toggle("hidden", !canEditPlan && !canEditActuals);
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

            const canEdit = can("aip.remarks");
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
            if (!entry || !can("aip.remarks")) return;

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
            const performance = readBudgetPerformanceForm();
            const budgetPlan = readBudgetPlanForm();
            const physicalPerformance = readPhysicalPerformanceForm();
            const entry = aipEntries.find(item => item.id === entryId);
            if (!entry) return;
            const loaded = editorLoadedEntry || entry;
            const validation = document.getElementById("budgetPlanValidation");
            // Monitoring records performance only, so it neither sees nor has to satisfy the
            // quarterly plan rule; the plan is simply sent back unchanged with the rest of the row.
            if (can("aip.plan") && !validateBudgetPlan(loaded, budgetPlan)) {
                validation.textContent = "Allocate the full annual amount for every category. The unallocated balance for each category must be ₱0.00.";
                validation.classList.remove("hidden");
                return;
            }
            validation.classList.add("hidden");
            const candidate = { ...loaded };
            if (can("aip.plan")) candidate.budgetPlan = budgetPlan;
            if (loaded.status === "POSTED" && (can("aip.plan") || can("aip.performance"))) {
                candidate.budgetPerformance = performance;
                candidate.physicalPerformance = physicalPerformance;
            }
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

        // Metrics Summary Computation
        function renderMetrics() {
            // Aggregate metrics based ONLY on POSTED/Approved entries for official budget accuracy
            const postedEntries = aipEntries.filter(e => e.status === "POSTED");

            let grandTotal = 0;
            let totalPS = 0;
            let totalMOOE = 0;
            let totalFE = 0;
            let totalCO = 0;
            let totalAdaptation = 0;
            let totalMitigation = 0;

            postedEntries.forEach(item => {
                const ps = parseFloat(item.psAmount) || 0;
                const mooe = parseFloat(item.mooeAmount) || 0;
                const fe = parseFloat(item.feAmount) || 0;
                const co = parseFloat(item.coAmount) || 0;
                const adapt = parseFloat(item.ccAdaptation) || 0;
                const mitig = parseFloat(item.ccMitigation) || 0;

                totalPS += ps;
                totalMOOE += mooe;
                totalFE += fe;
                totalCO += co;
                grandTotal += (ps + mooe + fe + co);

                totalAdaptation += adapt;
                totalMitigation += mitig;
            });

            const totalClimateExpenditure = totalAdaptation + totalMitigation;
            const ccPercentage = grandTotal > 0 ? ((totalClimateExpenditure / grandTotal) * 100).toFixed(1) : 0;

            document.getElementById("metricTotalBudget").textContent = formatCurrency(grandTotal);
            document.getElementById("metricPostedCount").textContent = postedEntries.length;

            document.getElementById("metricPS").textContent = formatCurrency(totalPS);
            document.getElementById("metricMOOE").textContent = formatCurrency(totalMOOE);
            document.getElementById("metricFE").textContent = formatCurrency(totalFE);
            document.getElementById("metricCO").textContent = formatCurrency(totalCO);

            document.getElementById("metricCCTotal").textContent = formatCurrency(totalClimateExpenditure);
            document.getElementById("metricCCAdapt").textContent = formatCurrency(totalAdaptation);
            document.getElementById("metricCCMitig").textContent = formatCurrency(totalMitigation);

            document.getElementById("metricCCPercent").textContent = `${ccPercentage}%`;
            document.getElementById("metricProgressBar").style.width = `${Math.min(ccPercentage, 100)}%`;
            updateDashboardCharts();
        }

        function updateDashboardCharts() {
            if (typeof Chart === "undefined") return;
            const dark = document.documentElement.dataset.theme === "dark";
            const textColor = dark ? "#c9d5e6" : "#475569";
            const gridColor = dark ? "#24304a" : "#e2e8f0";
            const posted = aipEntries.filter(entry => entry.status === "POSTED");
            const allocations = ["psAmount", "mooeAmount", "feAmount", "coAmount"].map(key => posted.reduce((sum, entry) => sum + (parseFloat(entry[key]) || 0), 0));
            const statuses = ["POSTED", "PENDING", "DRAFT", "REJECTED"];
            const statusCounts = statuses.map(status => aipEntries.filter(entry => entry.status === status).length);
            const allocationCanvas = document.getElementById("allocationChart");
            const statusCanvas = document.getElementById("statusChart");

            if (!allocationChart) {
                allocationChart = new Chart(allocationCanvas, {
                    type: "doughnut",
                    data: {
                        labels: ["Personal Services", "MOOE", "Financial Expenses", "Capital Outlay"],
                        datasets: [{ data: allocations, backgroundColor: ["#1c2a4a", "#4a5d8c", "#dd9314", "#009f6c"], borderColor: dark ? "#0f172b" : "#ffffff", borderWidth: 3, hoverOffset: 5 }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        cutout: "58%",
                        plugins: {
                            legend: { position: "bottom", labels: { color: textColor, usePointStyle: true, boxWidth: 8, padding: 16, font: { size: 11 } } },
                            tooltip: { callbacks: { label: context => `${context.label}: ${formatCurrency(context.raw)}` } }
                        }
                    }
                });
            } else {
                allocationChart.data.datasets[0].data = allocations;
                allocationChart.data.datasets[0].borderColor = dark ? "#0f172b" : "#ffffff";
                allocationChart.options.plugins.legend.labels.color = textColor;
                allocationChart.update();
            }

            if (!statusChart) {
                statusChart = new Chart(statusCanvas, {
                    type: "bar",
                    data: {
                        labels: ["Posted", "Pending review", "Draft", "Rejected"],
                        datasets: [{ data: statusCounts, backgroundColor: ["#009f6c", "#4c82b8", "#dd9314", "#e13156"], borderRadius: 4, barThickness: 24 }]
                    },
                    options: {
                        indexAxis: "y",
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: { legend: { display: false }, tooltip: { callbacks: { label: context => `${context.raw.toLocaleString()} projects` } } },
                        scales: {
                            x: { beginAtZero: true, ticks: { precision: 0, color: textColor }, grid: { color: gridColor } },
                            y: { ticks: { color: textColor }, grid: { display: false } }
                        }
                    }
                });
            } else {
                statusChart.data.datasets[0].data = statusCounts;
                statusChart.options.scales.x.ticks.color = textColor;
                statusChart.options.scales.x.grid.color = gridColor;
                statusChart.options.scales.y.ticks.color = textColor;
                statusChart.update();
            }
        }

        function openFormModal(id = null) {
            const modal = document.getElementById("formModal");
            const form = document.getElementById("aipForm");
            const modalTitle = document.getElementById("modalTitle");
            const errBox = document.getElementById("formValidationError");

            errBox.classList.add("hidden");
            form.reset();
            clearPinnedEditor();

            if (id) {
                const entry = aipEntries.find(e => e.id === id);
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
                    document.getElementById("psAmount").value = entry.psAmount;
                    document.getElementById("mooeAmount").value = entry.mooeAmount;
                    document.getElementById("feAmount").value = entry.feAmount;
                    document.getElementById("coAmount").value = entry.coAmount;
                    document.getElementById("ccAdaptation").value = entry.ccAdaptation;
                    document.getElementById("ccMitigation").value = entry.ccMitigation;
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
            calculateTotal();
            updateFormProgress();
            modal.classList.remove("hidden");
        }

        function closeFormModal() {
            document.getElementById("formModal").classList.add("hidden");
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
            if (can("aip.plan") && !validateBudgetPlan(entry, getBudgetPlan(entry))) {
                openBudgetPerformance(id);
                const validation = document.getElementById("budgetPlanValidation");
                validation.textContent = "Complete the quarterly budget plan so each fund category matches its annual AIP amount before approving.";
                validation.classList.remove("hidden");
                return;
            }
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
            if (!entry || !confirm(`Are you sure you want to permanently delete AIP Ref Code: ${entry.aipRefCode}?`)) return;
            await performEntryWrite({
                mine: entry,
                attempt: baseRevision => removeEntry(id, baseRevision),
                applied: async () => {
                    populateFilterDropdowns();
                    renderLedgerTable();
                    renderMetrics();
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
                "Physical Variance As Of",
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
                const annualPhysicalTarget = Object.values(physical).reduce((sum, quarter) => sum + quarter.target, 0);
                const annualPhysicalActual = Object.values(physical).reduce((sum, quarter) => sum + quarter.actual, 0);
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
                    `"${String(item.performanceIndicators || "").replace(/"/g, '""')}"`,
                    `"${String(item.outputUnit || "").replace(/"/g, '""')}"`,
                    `"${formatCpdoRegister(item).replace(/"/g, '""')}"`
                ];
                for (const quarter of quarters) budgetRow.push(physical[quarter].target, physical[quarter].actual);
                budgetRow.push(annualPhysicalTarget, annualPhysicalActual, annualPhysicalTarget - annualPhysicalActual,
                    annualPhysicalTarget > 0 ? annualPhysicalActual / annualPhysicalTarget * 100 : "",
                    `"${physicalMetadata.varianceAsOf}"`,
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
                "AIP Reference Code": request.aipRefCode,
                "AIP Project": request.aipProject,
                "Expense Line": request.expenseLine,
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
                "AIP Reference Code": request.aipRefCode,
                "AIP Project": request.aipProject,
                "Expense Line": request.expenseLine,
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
                `AIP Amount FY ${selectedFiscalYear} — CO`, `AIP Amount FY ${selectedFiscalYear} — Total`,
                `Annual Budget Amount FY ${selectedFiscalYear} — PS`, `Annual Budget Amount FY ${selectedFiscalYear} — MOOE`,
                `Annual Budget Amount FY ${selectedFiscalYear} — FE`, `Annual Budget Amount FY ${selectedFiscalYear} — CO`,
                `Annual Budget Amount FY ${selectedFiscalYear} — Total`, "Obligation Request",
                "Account Code", "Object of Expenditure",
                ...["Q1", "Q2", "Q3", "Q4"].map(quarter => `${quarter} Account Plan`),
                "Obligation Date", "ObR Number", "Obligation Description", "Obligation Amount",
                "Q1 Target", "Q1 Actual", "Q2 Target", "Q2 Actual", "Q3 Target", "Q3 Actual", "Q4 Target", "Q4 Actual",
                "Annual Target", "Annual Actual", "Physical Variance", "Physical Accomplishment (%)", "Variance As Of", "Physical Remarks",
                ...["Q1", "Q2", "Q3", "Q4"].flatMap(quarter => [`${quarter} Allotment Released`, `${quarter} Obligations`, `${quarter} Disbursed`, `${quarter} Accomplishment (%)`, `${quarter} Financial Variance`, `${quarter} Absorptive Capacity (%)`, `${quarter} Remarks`, `${quarter} Proof of Payment`, `${quarter} Check Number`]),
                "Annual Allotment Released", "Annual Obligations", "Annual Financial Variance", "Annual Absorptive Capacity (%)"
            ];
            const data = rows.flatMap(entry => {
                const physical = getPhysicalPerformance(entry);
                const physicalMeta = getPhysicalPerformanceMetadata(entry);
                const performance = getBudgetPerformance(entry);
                const quarters = ["Q1", "Q2", "Q3", "Q4"];
                const annualTarget = quarters.reduce((sum, quarter) => sum + physical[quarter].target, 0);
                const annualActual = quarters.reduce((sum, quarter) => sum + physical[quarter].actual, 0);
                const annualReleased = quarters.reduce((sum, quarter) => sum + performance[quarter].released, 0);
                const annualObligated = quarters.reduce((sum, quarter) => sum + performance[quarter].obligated, 0);
                const aipAmounts = budgetPlanCategories.map(category => Number(entry[category.key]) || 0);
                const linkedBudget = getLinkedPpaBudgetSummary(ppaBudgetTotals, entry.id);
                const values = [
                    entry.aipRefCode, entry.ppaDescription, entry.officeDepartment, entry.fundingSource,
                    entry.expectedOutputs, entry.majorFinalOutput, entry.performanceIndicators, entry.outputUnit,
                    ...aipAmounts, aipAmounts.reduce((sum, amount) => sum + amount, 0),
                    ...(linkedBudget
                        ? [linkedBudget.psAmount, linkedBudget.mooeAmount, linkedBudget.feAmount, linkedBudget.coAmount, linkedBudget.totalAmount]
                        : ["Unavailable", "Unavailable", "Unavailable", "Unavailable", "Unavailable"]),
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
                    output.push(annualTarget, annualActual, annualTarget - annualActual,
                        annualTarget > 0 ? (annualActual / annualTarget * 100).toFixed(2) : "",
                        physicalMeta.varianceAsOf, physicalMeta.remarks);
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
            if (filteredEntries.length === 0) {
                alert("No executive budget entries match the current filters.");
                return;
            }
            const headers = [
                "Implementing Office",
                ...executiveBudget2026Columns.map(column => `FY 2026 Proposed — ${column.label}`),
                ...executiveBudget2025Columns.map(label => `CY 2025 — ${label}`),
                ...executiveBudgetChangeColumns.map(label => `Changes FY 2026 vs 2025 — ${label}`)
            ];
            const rows = [...document.querySelectorAll("#executiveBudgetRows tr")].map(row =>
                [...row.querySelectorAll("th, td")].map(cell => cell.textContent.trim()));
            const totals = [...document.querySelectorAll("#executiveBudgetTotals tr:last-child th, #executiveBudgetTotals tr:last-child td")].map(cell =>
                cell.textContent.trim());
            const csv = [headers, ...rows, ...(totals.length ? [totals] : [])]
                .map(row => row.map(csvEscape).join(","))
                .join("\r\n");
            if (format === "xlsx") {
                return downloadCsvAsXlsx(
                    csv,
                    "Executive Budget",
                    `OCPDC_Executive_Budget_FY2026_${new Date().toISOString().slice(0, 10)}.xlsx`,
                    "FY2026",
                    `Exported Executive Budget recap for ${filteredEntries.length} filtered entries to Excel.`,
                    { title: "OCPDC PPA Tracker — Executive Budget Recapitulation", description: `FY 2026 Proposed Budget · ${document.getElementById("executiveBudgetOfficeCount").textContent}` }
                );
            }
            downloadCSV(csv, `LGU_Executive_Budget_FY2026_${new Date().toISOString().slice(0, 10)}.csv`);
            logAuditAction("EXPORT_CSV", "ALL", `Exported Executive Budget recap for ${filteredEntries.length} filtered entries across ${document.getElementById("executiveBudgetOfficeCount").textContent}.`);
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
                if (Array.isArray(result.offices) && result.offices.length) offices = result.offices;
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
            }
            if (budgetChanged && can("view.budget")) {
                try {
                    const state = await apiRequest("budgets");
                    executiveBudgetEntries = state.entries;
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
                ["Appropriation", formatCurrency(summary.appropriation), "text-emerald-800"],
                ["Obligated", formatCurrency(summary.obligated), "text-amber-800"],
                ["Flagged PPAs", Number(summary.flagged).toLocaleString(), summary.flagged ? "text-red-700" : "text-slate-900"],
                ["Allotment released", formatCurrency(summary.released), "text-blue-800"],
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
                }).join("");
                tr.innerHTML = `
                    <td class="border-r border-slate-100 p-2.5"><div class="font-mono text-[10px] font-bold text-brand-700">${escapeHTML(row.aipRefCode)}</div><div class="font-medium text-slate-800">${escapeHTML(row.name)}</div></td>
                    <td class="border-r border-slate-100 p-2.5 text-slate-600">${escapeHTML(row.office)}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(row.appropriation)}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(row.released)}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${formatCurrency(row.obligated)}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${row.utilization === null ? "—" : row.utilization.toFixed(1) + "%"}</td>
                    <td class="border-r border-slate-100 p-2.5 text-right font-mono">${row.progress === null ? "—" : row.progress.toFixed(1) + "%"}</td>
                    <td class="p-2.5">${chips || "—"}</td>
                `;
                rows.appendChild(tr);
            }
            document.getElementById("analyticsCount").textContent = `${summary.flagged.toLocaleString()} flagged`;
            document.getElementById("analyticsUpdated").textContent = `Updated ${new Date().toLocaleTimeString([], { hour: "numeric", minute: "2-digit" })}`;
            applyAnalyticsScope(analyticsReport.scope);
            const scoped = analyticsReport.scope && !analyticsReport.scope.cityWide;
            empty.textContent = scoped && !analyticsReport.scope.officeCode
                ? "No office is assigned to this account, so no department exceptions can be shown."
                : "No exceptions found for the posted AIPs.";
            empty.classList.toggle("hidden", analyticsReport.rows.length > 0);
        }

        function exportAnalyticsCSV(format = "csv") {
            if (!analyticsReport || !Array.isArray(analyticsReport.rows) || analyticsReport.rows.length === 0) {
                alert("No analytics exceptions are available to export.");
                return;
            }
            const kindLabels = analyticsReport.kinds || {};
            // The export is the rows the caller was allowed to see, so the file and the audit
            // entry both name the department it covers -- a city-wide export says so instead.
            const scope = analyticsReport.scope || {};
            const scopeLabel = scope.officeCode ? officeNameFor(scope.officeCode) : "all offices";
            const header = ["AIP Reference Code", "Project", "Office", "Funding Source", "Appropriation", "Released", "Obligated", "Unobligated", "Utilization (%)", "Physical Target", "Physical Actual", "Physical Progress (%)", "Exceptions"];
            const data = analyticsReport.rows.map(row => [
                row.aipRefCode, row.name, row.office, row.fundingSource, row.appropriation, row.released, row.obligated, row.unobligated,
                row.utilization === null ? "" : row.utilization.toFixed(2),
                row.target, row.actual,
                row.progress === null ? "" : row.progress.toFixed(2),
                row.kinds.map(kind => (kindLabels[kind] && kindLabels[kind].label) || kind).join("; ")
            ]);
            const csv = buildCsv([header, ...data]);
            if (format === "xlsx") {
                return downloadCsvAsXlsx(
                    csv,
                    "Analytics Exceptions",
                    `OCPDC_Analytics_Exceptions_${scope.officeCode ? scope.officeCode + "_" : ""}${new Date().toISOString().slice(0, 10)}.xlsx`,
                    "ANALYTICS",
                    `Exported ${analyticsReport.rows.length} analytics exception rows to Excel (${scopeLabel}).`,
                    { title: "OCPDC PPA Tracker — Analytics & Exceptions", description: `Scope: ${scopeLabel} · Generated ${new Date().toLocaleDateString()}` }
                );
            }
            downloadCSV(csv, `OCPDC_Analytics_Exceptions_${scope.officeCode ? scope.officeCode + "_" : ""}${new Date().toISOString().slice(0, 10)}.csv`);
            logAuditAction("EXPORT_CSV", "ANALYTICS", `Exported ${analyticsReport.rows.length} analytics exception rows (${scopeLabel}).`);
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
            aip: "Columns: AIP Ref Code, Programs Projects and Activities, Implementing Office, Start Date, Completion Date, Expected Outputs, Funding Source, PS, MOOE, FE, CO, CC Adaptation, CC Mitigation, CC Typology Code (optional: MFO, Performance Indicators, Output Unit, Status). CSV dates use YYYY-MM-DD; official AIP Excel schedules are converted automatically.",
            budget: "CSV columns: AIP Ref Code, Description, Funding Source, PS, MOOE, FE, CO (optional: Remarks). The FY 2026 executive workbook is scanned across its tabs: exact-reference rows from “2026 proposed LDRRM Plan” become AIP-linked budget entries; identifiable 2026 office object-expenditure schedules become standalone office-level entries in Executive Budget Entries; and the GAD and 20% Development Fund project schedules are imported as standalone entries with their total mapped to MOOE. Office names not recognized by the system are kept under “Unassigned office” instead of skipped, with the original name saved in the entry remarks. The alternate “FY 2026 LDRRM updated” sheet is skipped to avoid possible double-counting. Recap/history and unsupported tabs are skipped and listed in the preview. Office amounts are appropriations, not obligations; unspecified funding sources stay blank.",
            monitoring: "Upload CSV UTF-8 or an Excel .xlsx workbook. CSV rows need AIP Ref Code and Implementing Office/Department. The official PPA Monitoring workbook is also supported: office/department tabs are detected automatically, matching POSTED PPA summary rows are imported, and unmatched or account-detail rows are ignored. Optional CSV columns include Q1-Q4 Target/Actual, Released, Obligated, Disbursed, Accomplishment, Remarks, Check Number, Proof of Payment, Variance As Of, and Physical Remarks. Account-code rows must include Account Code and Object of Expenditure to match an existing linked register line; Q1-Q4 Plan and dated obligation fields are optional. Blank cells preserve stored values. Legacy .xls files should be saved as .xlsx first."
        };

        function openImportModal() {
            if (!can("import.aip") && !can("import.budget") && !can("import.monitoring")) return;
            importCsvText = "";
            importPreviewResult = null;
            importPreviewAlreadyApproved = false;
            const importKind = document.getElementById("importKind");
            importKind.querySelector('[value="aip"]').hidden = !can("import.aip");
            importKind.querySelector('[value="budget"]').hidden = !can("import.budget");
            importKind.querySelector('[value="monitoring"]').hidden = !can("import.monitoring");
            importKind.value = can("import.aip") ? "aip" : can("import.budget") ? "budget" : "monitoring";
            document.getElementById("importAlreadyApproved").checked = false;
            document.getElementById("importDuplicateMode").value = "skip";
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
            document.getElementById("importDuplicateMode").value = "skip";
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
            const available = document.getElementById("importKind").value === "aip" && can("aip.review");
            option.classList.toggle("hidden", !available);
            const duplicateOption = document.getElementById("importDuplicateOption");
            const duplicateChoice = document.getElementById("importKind").value === "aip" && can("aip.duplicate.override");
            duplicateOption.classList.toggle("hidden", !duplicateChoice);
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

        function onImportDuplicateModeChange() {
            // The mode is part of the preview hash, so a changed choice makes the preview stale.
            importPreviewResult = null;
            document.getElementById("importPreview").classList.add("hidden");
            document.getElementById("importCommit").disabled = true;
        }

        /** The duplicate policy this account may choose, or undefined when it may not choose one. */
        function importDuplicateModeOption() {
            if (!can("aip.duplicate.override")) return undefined;
            const field = document.getElementById("importDuplicateMode");
            return field && field.value ? field.value : "skip";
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
                const alreadyApproved = kind === "aip" && can("aip.review") && document.getElementById("importAlreadyApproved").checked;
                const result = await apiRequest("import-validate", { method: "POST", body: JSON.stringify({
                    kind,
                    csv: importCsvText,
                    alreadyApproved,
                    duplicateMode: importDuplicateModeOption(),
                    fiscalYear: kind === "monitoring" ? selectedFiscalYear : undefined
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
                const duplicate = result.kind === "aip" && row.errors.some(error => error.includes("Duplicate AIP reference code"));
                const action = duplicate
                    ? `<div class="flex min-w-56 items-center gap-1"><input type="text" maxlength="80" aria-label="New AIP reference code for row ${escapeHTML(row.sourceRow || row.line)}" data-import-ref-input="${row.line}" value="${escapeHTML(row.aipRefCode)}" class="min-w-0 flex-1 rounded border border-slate-300 px-2 py-1 font-mono text-[10px] uppercase"><button type="button" data-action="editImportReference" data-import-line="${row.line}" class="rounded border border-brand-300 px-2 py-1 text-[10px] font-semibold text-brand-700 hover:bg-brand-50">Apply</button></div>`
                    : "—";
                tr.innerHTML = `<td class="p-2 font-mono">${escapeHTML(row.sourceRow || row.line)}</td><td class="p-2 font-semibold ${tone}">${escapeHTML(row.status.toUpperCase())}</td><td class="p-2 text-slate-600">${escapeHTML(notes)}</td><td class="p-2">${action}</td>`;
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
                        duplicateMode: importDuplicateModeOption(),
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
                        duplicateMode: importDuplicateModeOption(),
                        fiscalYear: kind === "monitoring" ? selectedFiscalYear : undefined
                    })
                });
                closeImportModal();
                await refreshLedgerFromServer({ force: true });
                const duplicateNote = Array.isArray(result.duplicates) && result.duplicates.length
                    ? ` Duplicate reference codes skipped: ${result.duplicates.map(row => row.code).join(", ")}.`
                    : "";
                alert(kind === "monitoring"
                    ? `PPA monitoring import complete: ${result.updated} PPA(s) updated, ${result.skipped || 0} skipped. Existing dated obligations were preserved unless an imported transaction matched them.`
                    : `Import complete: ${result.created} created, ${result.updated} updated, ${result.officeBudgetEntries || 0} office-level appropriation lines imported, ${result.registerEntries || 0} CPDO register lines imported, ${result.skipped || 0} skipped.${duplicateNote}`);
            } catch (error) {
                showImportError(error.message);
                button.disabled = false;
            }
        }

        // ---- The approval queue -----------------------------------------------------------
        /**
         * The authorized administrators' inbox.
         *
         * A role whose writes need approval lands here instead of in the ledger. Approving applies
         * the stored change under the decider's name; rejecting
         * leaves every record untouched. Both decisions are audited.
         */
        async function openApprovalsModal() {
            const modal = document.getElementById("approvalsModal");
            if (!modal) return;
            document.getElementById("approvalsError").classList.add("hidden");
            modal.classList.remove("hidden");
            modal.classList.add("flex");
            await refreshApprovals();
        }

        function closeApprovalsModal() {
            const modal = document.getElementById("approvalsModal");
            modal.classList.add("hidden");
            modal.classList.remove("flex");
        }

        function shortStamp(value) {
            if (!value) return "—";
            const date = new Date(String(value).replace(" ", "T"));
            return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleString("en-PH", { dateStyle: "short", timeStyle: "short" });
        }

        async function refreshApprovals() {
            const body = document.getElementById("approvalRows");
            const empty = document.getElementById("approvalsEmpty");
            const error = document.getElementById("approvalsError");
            body.innerHTML = '<tr><td colspan="5" class="p-4 text-center text-slate-500">Loading…</td></tr>';
            let result;
            try {
                result = await apiRequest("approvals");
            } catch (exception) {
                body.textContent = "";
                empty.classList.add("hidden");
                error.textContent = exception.message;
                error.classList.remove("hidden");
                return;
            }
            const mayDecide = result.canDecide === true;
            pendingApprovals = Number.isInteger(result.pending) ? result.pending : pendingApprovals;
            updateApprovalsBadge();
            document.getElementById("approvalsHint").textContent = mayDecide
                ? "Approve to apply a queued change, or reject it with a reason."
                : "Changes queued by this account, and their outcome, appear here.";
            document.getElementById("approvalsFooter").textContent = mayDecide
                ? `${pendingApprovals} awaiting a decision. A request cannot be decided by the person who raised it.`
                : "Only an authorized CPDC, Budget, or IT administrator can approve or reject a queued change.";
            const rows = Array.isArray(result.approvals) ? result.approvals : [];
            body.textContent = "";
            for (const request of rows) {
                const row = document.createElement("tr");
                row.className = "hover:bg-slate-50";
                const statusTone = request.status === "PENDING"
                    ? "bg-amber-100 text-amber-800 border-amber-200"
                    : request.status === "APPROVED"
                        ? "bg-emerald-100 text-emerald-800 border-emerald-200"
                        : "bg-slate-100 text-slate-600 border-slate-200";
                const decision = request.status === "PENDING" && mayDecide
                    ? `<div class="flex justify-center gap-1.5"><button type="button" data-approval-id="${escapeHTML(request.id)}" data-decision="approve" data-action="decideApproval" class="rounded border border-emerald-200 px-2 py-1 text-[10px] font-semibold text-emerald-800 hover:bg-emerald-50">Approve</button><button type="button" data-approval-id="${escapeHTML(request.id)}" data-decision="reject" data-action="decideApproval" class="rounded border border-red-200 px-2 py-1 text-[10px] font-semibold text-red-800 hover:bg-red-50">Reject</button></div>`
                    : `<span class="text-[10px] text-slate-400">${escapeHTML(request.status === "PENDING" ? "Awaiting an authorized reviewer" : String(request.decidedBy || "—"))}</span>`;
                row.innerHTML = `
                    <td class="p-2 align-top"><div class="font-mono text-[10px] text-slate-500">${escapeHTML(shortStamp(request.requestedAt))}</div><div class="text-[10px] text-slate-400">${escapeHTML(request.id)}</div></td>
                    <td class="p-2 align-top"><div class="font-medium text-slate-800">${escapeHTML(request.summary || request.typeLabel || "")}</div><div class="text-[10px] text-slate-500">${escapeHTML(request.typeLabel || request.type)} · ${escapeHTML(request.action)}${request.target ? " · " + escapeHTML(request.target) : ""}</div>${request.status !== "PENDING" && request.decidedAt ? `<div class="mt-1 text-[10px] text-slate-400">Decided ${escapeHTML(shortStamp(request.decidedAt))}${request.remarks ? " — " + escapeHTML(request.remarks) : ""}</div>` : ""}</td>
                    <td class="p-2 align-top text-slate-600">${escapeHTML(request.requestedBy || "—")}</td>
                    <td class="p-2 align-top"><span class="rounded-full border px-2 py-0.5 text-[10px] font-semibold ${statusTone}">${escapeHTML(request.status)}</span></td>
                    <td class="p-2 align-top text-center">${decision}</td>
                `;
                body.appendChild(row);
            }
            empty.classList.toggle("hidden", rows.length > 0);
        }

        /** Element-driven so the delegated dispatcher can route both buttons to one handler. */
        async function decideApproval(element) {
            const id = element.dataset.approvalId;
            const decision = element.dataset.decision;
            if (!id || !decision) return;
            const remarks = decision === "reject" ? (window.prompt("Reason for rejecting this request (optional):") ?? "") : "";
            element.disabled = true;
            const error = document.getElementById("approvalsError");
            error.classList.add("hidden");
            try {
                await apiRequest("approval-decide", { method: "POST", body: JSON.stringify({ id, decision, remarks }) });
                await refreshApprovals();
                await refreshLedgerFromServer({ force: true });
            } catch (exception) {
                error.textContent = exception.message;
                error.classList.remove("hidden");
            } finally {
                element.disabled = false;
            }
        }

        /**
         * The answer a role whose writes are approved gets instead of a saved row. Saying so is the
         * point: a silent no-op would look exactly like a save.
         */
        async function handleQueuedWrite(result) {
            const summary = result && result.request && result.request.summary ? result.request.summary : "Your change";
            alert(`${summary}\n\nQueued for an authorized administrator's approval. Nothing is applied until it is approved.`);
            if (!document.getElementById("approvalsModal").classList.contains("hidden")) {
                await refreshApprovals();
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
                    + '<p class="text-[10px] text-slate-400">' + escapeHTML(shortStamp(event.createdAt)) + ' \u00b7 ' + escapeHTML(String(event.actor || "")) + '</p>'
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
            body.className = "space-y-3 p-4";
            const safeId = escapeHTML(entry.id);
            const decisionHtml = mayDecide
                ? '<div class="rounded-lg border border-slate-200 bg-slate-50 p-3"><label class="block text-[11px] font-semibold text-slate-700">Decision message (required to request changes or reject)<textarea id="reviewMessage-' + safeId + '" rows="2" maxlength="4000" class="mt-1 w-full rounded border border-slate-300 p-2 text-xs font-normal" placeholder="Explain the decision..."></textarea></label>'
                    + '<div class="mt-2 flex flex-wrap gap-2">'
                    + '<button type="button" data-review-id="' + safeId + '" data-decision="approve" data-action="decideReviewEntry" class="rounded border border-emerald-200 px-3 py-1.5 text-[11px] font-semibold text-emerald-800 hover:bg-emerald-50">Approve &amp; Post</button>'
                    + '<button type="button" data-review-id="' + safeId + '" data-decision="request_changes" data-action="decideReviewEntry" class="rounded border border-orange-200 px-3 py-1.5 text-[11px] font-semibold text-orange-800 hover:bg-orange-50">Request changes</button>'
                    + '<button type="button" data-review-id="' + safeId + '" data-decision="reject" data-action="decideReviewEntry" class="rounded border border-red-200 px-3 py-1.5 text-[11px] font-semibold text-red-800 hover:bg-red-50">Reject</button>'
                    + '</div></div>'
                : '<p class="text-[11px] text-slate-400">Only CPDC or IT administrators can decide this submission.</p>';
            body.innerHTML = '<div id="reviewThread-' + safeId + '" class="space-y-2 text-[11px] text-slate-500">Loading review thread\u2026</div>' + decisionHtml;
            card.appendChild(body);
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
                : "Submissions and their review thread. CPDC or IT administrators decide.";
            container.textContent = "";
            document.getElementById("reviewInboxEmpty").classList.toggle("hidden", pending.length > 0);
            for (const entry of pending) container.appendChild(buildReviewCard(entry, mayDecide));
            for (const entry of pending) {
                await loadReviewHistory(entry.id, true);
                renderReviewThreadInto("reviewThread-" + entry.id, entry.id);
            }
        }

        async function openReviewThread(entryId) {
            const entry = aipEntries.find(e => e.id === entryId);
            if (!entry) return;
            document.getElementById("reviewThreadModalTitle").textContent = entry.aipRefCode;
            document.getElementById("reviewThreadModalSubtitle").textContent = entry.ppaDescription + " \u00b7 " + statusLabel(entry.status);
            const decideBox = document.getElementById("reviewThreadModalDecide");
            const buttons = decideBox.querySelectorAll("[data-decision]");
            if (can("aip.review") && entry.status === "PENDING") {
                decideBox.classList.remove("hidden");
                document.getElementById("reviewThreadModalMessage").value = "";
                for (const button of buttons) button.dataset.reviewId = entryId;
            } else {
                decideBox.classList.add("hidden");
                for (const button of buttons) delete button.dataset.reviewId;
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
                replaceEntry(result.entry);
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
            const messageEl = element.dataset.messageFrom
                ? document.getElementById(element.dataset.messageFrom)
                : document.getElementById("reviewMessage-" + id);
            const message = messageEl ? messageEl.value : "";
            if (requiresReviewMessage(decision) && !message.trim()) {
                notify("A reason is required when requesting changes or rejecting an AIP.");
                return;
            }
            if (requiresReviewMessage(decision) && !window.confirm("Record this decision? The encoder is told the reason you gave.")) return;
            const entry = aipEntries.find(e => e.id === id);
            if (decision === "approve" && entry && can("aip.plan") && !validateBudgetPlan(entry, getBudgetPlan(entry))) {
                notify("Complete the quarterly budget plan so each fund category matches its annual AIP amount before approving.");
                openBudgetPerformance(id);
                return;
            }
            await sendReviewDecision(id, decision, message);
            if (isModalOpen("reviewThreadModal")) closeReviewThreadModal();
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
                card.className = "text-left rounded-xl border p-4 shadow-sm transition " + (currentReportType === meta.type ? "border-brand-500 bg-brand-50" : "border-slate-200 bg-white hover:border-brand-300 hover:bg-slate-50");
                card.innerHTML = '<p class="flex items-center gap-2 text-sm font-bold text-slate-800"><i class="fa-solid ' + meta.icon + ' text-brand-600"></i>' + escapeHTML(meta.label) + '</p><p class="mt-1 text-[11px] text-slate-500">' + escapeHTML(meta.description) + '</p>';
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
                    for (const office of offices) select.add(new Option(office.name, office.code));
                    if ([...select.options].some(option => option.value === previous)) select.value = previous;
                }
            }
            renderReportScopeControls();
            if (currentReportType) renderReport();
        }

        function selectReport(type) {
            currentReportType = reportTypeMeta(type) ? type : "";
            renderReportsHub();
        }

        async function renderReport() {
            if (!currentReportType) return;
            const head = document.getElementById("reportHead");
            const body = document.getElementById("reportRows");
            const foot = document.getElementById("reportTotals");
            const empty = document.getElementById("reportEmpty");
            head.textContent = "";
            body.textContent = "";
            foot.textContent = "";
            empty.classList.add("hidden");
            document.getElementById("reportTitle").textContent = "Loading\u2026";
            document.getElementById("btnReportPrint").disabled = true;
            document.getElementById("btnReportCsv").disabled = true;
            document.getElementById("btnReportXlsx").disabled = true;
            if (reportNeedsCompareYear(currentReportType)) {
                renderReportScopeControls();
                if (selectedCompareYear() === null) {
                    currentReport = null;
                    document.getElementById("reportTitle").textContent = "Fiscal Year Comparison";
                    document.getElementById("reportMeta").textContent = "";
                    empty.textContent = selectedFiscalYear + " is the only fiscal year the ledger holds, so there is nothing to compare it with yet.";
                    empty.classList.remove("hidden");
                    return;
                }
            }
            try {
                currentReport = await apiRequest("report-data", { query: buildReportQuery(currentReportType, selectedFiscalYear, selectedReportOffice(), reportQueryOptions()) });
            } catch (error) {
                currentReport = null;
                document.getElementById("reportTitle").textContent = "Report unavailable";
                document.getElementById("reportMeta").textContent = "";
                empty.textContent = error.message;
                empty.classList.remove("hidden");
                return;
            }
            document.getElementById("reportTitle").textContent = currentReport.title + " \u00b7 " + (currentReport.comparisonLabel || currentReport.fiscalYearLabel);
            document.getElementById("reportMeta").textContent = (currentReport.groupLabel ? currentReport.groupLabel + " \u00b7 " : "") + currentReport.officeScope.label + " \u00b7 generated " + shortStamp(currentReport.generatedAt);
            const alignClass = column => column.align === "right" ? "text-right font-mono" : column.align === "center" ? "text-center font-mono" : "text-slate-600";
            const headRow = document.createElement("tr");
            for (const column of currentReport.columns) {
                const th = document.createElement("th");
                th.className = "border-r border-slate-200 p-2.5 " + (column.align === "right" ? "text-right" : column.align === "center" ? "text-center" : "text-left");
                th.textContent = column.label;
                headRow.appendChild(th);
            }
            head.appendChild(headRow);
            for (const row of currentReport.rows) {
                const tr = document.createElement("tr");
                tr.className = "hover:bg-slate-50";
                for (const column of currentReport.columns) {
                    const td = document.createElement("td");
                    td.className = "border-r border-slate-100 p-2.5 " + alignClass(column);
                    td.textContent = formatReportValue(row[column.key], column.format);
                    tr.appendChild(td);
                }
                body.appendChild(tr);
            }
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
                ccAdaptation: value("ccAdaptation"),
                ccMitigation: value("ccMitigation"),
                ccTypologyCode: value("ccTypologyCode")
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
                for (const key of mapping) {
                    const element = document.getElementById(key);
                    if (element && draft[key] !== undefined && draft[key] !== null) element.value = draft[key];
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
            toggleRoleDashboardMode,
            setProjectMonitoringTab,
            filterProjectMonitoring,
            applyFilters,
            calculateTotal,
            renderExecutiveBudget,
            saveCpdoRegister,
            renderCpdoDashboard,
            openCpdoRegister,
            openExecutiveBudgetForm,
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
            openApprovalsModal,
            closeApprovalsModal,
            decideApproval,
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
            addCpdoIndex,
            renderAnalytics,
            exportAnalyticsCSV,
            exportAnalyticsXlsx,
            exportReportXlsx,
            openImportModal,
            closeImportModal,
            previewImport,
            commitImport,
            editImportReference,
            onImportKindChange,
            onImportFileChange,
            onImportApprovalChange,
            onImportDuplicateModeChange,
            filterImportRows,
            openChangePasswordModal,
            closeChangePasswordModal,
            togglePasswordVisibility,
            changeFiscalYear,
            setActiveFiscalYear,
            openFiscalYear,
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
            requestChangesEntry,
            submitReviewComment,
            createObligationRequest,
            decideObligationRequest,
            withdrawObligationRequest,
            updateObligationRequestAip,
            updateObligationRequestBalance,
            renderObligationRequests,
            selectReport,
            renderReport,
            printReport,
            exportReportCSV,
            saveFormDraft,
            discardFormDraft,
            toggleReviewSummary,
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
        window.AIP_ACTIONS = AIP_ACTIONS;

        // The guided form recalculates its progress and its pre-submission summary as the encoder
        // types, so the form never needs a separate "validate" button to be useful.
        const aipFormElement = document.getElementById("aipForm");
        if (aipFormElement) aipFormElement.addEventListener("input", () => updateFormProgress());
