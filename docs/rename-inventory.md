# Rename inventory and VERIFY findings (P0)

Produced for `IMPLEMENTATION_PLAN.md` Phase 0. It records **what is a label** (safe to rename) and
what is an **identifier** (must not change), so Phase 2 can be applied without touching storage or
wiring. Line numbers are from the P0 baseline commit.

---

## 1. Label / identifier inventory

Legend: **L** = user-facing label → rename in Phase 2. **I** = identifier (DOM id, `data-action`,
JSON key, table/column, report `type`) → leave alone.

### 1.1 "Ledger"

| Site | Text | Class | Action |
|---|---|---|---|
| `app.html:75` | `id="btnAipLedger"` nav control | I | keep the id; the **label** comes from `navigation.js` |
| `app.html:779` | `<!-- AIP Standard Master Ledger Table -->` | I (comment) | leave |
| `assets/js/main.js:3856` | export filename `LGU_AIP_Ledger` | L | rename to `LGU_AIP_Matrix` |
| `assets/js/main.js:3860` | export sheet title `"AIP Ledger"` | L | rename to `"AIP Matrix"` |
| `assets/js/navigation.js:60` | item `label: "Annual Investment"` | L | **→ "Annual Investment Program"** |

### 1.2 "Register"

| Site | Text | Class | Action |
|---|---|---|---|
| `app.html:384` | "…open the **Obligation Register** for a linked approved AIP." | L | → "Obligation Request" |
| `app.html:562` | heading "AIP Obligation Registers" | L | → "Obligation Requests" |
| `app.html:585` | heading "Project Obligation Register" | L | → "Project Obligation Request" |
| `assets/js/main.js:2949` | "Register entries cannot be changed in Monitoring." | L | → "Request entries…" (see note) |
| `assets/js/main.js:3764` | export sheet title `"CPDO Obligation Register"` | L | → "Obligation Request" |
| `assets/js/main.js:4112` | export sheet title `"CPDO Obligation Register"` | L | → "Obligation Request" |
| `assets/js/navigation.js:49` | group label "Plans & Registers" | L | keep (a section about plans and registers is still accurate) |
| `assets/js/reports.js:12` | report label `"CPDO Obligation Register"` | L | → "Obligation Request" |
| `reports.php:47` | report catalog label `"CPDO Obligation Register"` | L | → "Obligation Request" |
| `app.html:502`, `main.js:2457–2540` | `obrRegisterIndex`, `getSelectedObrRegisterIndex` | I | leave |
| `ledger_entries.ledger_entry_data`, `cpdoRegister` JSON key | — | I | **leave** (storage) |

### 1.3 "Annual Investment" report

| Site | Text | Class | Action |
|---|---|---|---|
| `reports.php:35` | `'label' => 'Annual Investment'` | L | **→ "Annual Investment Program"** |
| `assets/js/reports.js:9` | `label: "Annual Investment"` | L | **→ "Annual Investment Program"** |
| `report.php:94,123` | page title / `h1` come from `$report['title']` | derived | follows the catalog automatically |

The report `type` key `aip_register` is an identifier: **leave it**, or every stored link, CSV name and
save-to-PDF breaks.

### 1.4 "Open AIP" / budget utilization

| Site | Text | Class | Action |
|---|---|---|---|
| — | "Open AIP Ledger" **does not exist** in this build | — | the button named by the plan was already replaced by the nav item; nothing to rename |
| `app.html` | heading "Budget utilization by expenditure type" | L | replaces "Projects by status" |
| `app.html` | `id="utilizationChart"` | I | compares posted annual budgets with obligations recorded in each AIP register |

### 1.5 Product title

`login.php:24` "Sign In | OCPDC PPA Tracker", `login.php:50` "PPA Tracker", `app.html:6`
"OCPDC PPA Tracker", `report.php:94` "· OCPDC PPA Tracker" — **left unchanged**. The plan defers the
product name to a human decision, and the browser gate asserts the current title.

---

## 2. VERIFY answers

### 2.1 Where "obligated" is computed today

Three independent sources, never reconciled:

| Source | Where | Used by |
|---|---|---|
| `budgetPerformance.Q1..Q4.obligated` (M&E-entered amounts) | `analytics.php: analytics_performance_totals()` | analytics KPIs, `project_monitoring` report, fiscal comparison "obligated" |
| `cpdoRegister.indexes[].obligations[]` (OBRE rows on the register) | `analytics.php: analytics_register_totals()` | over-obligation exception, register balances |
| `obligation_requests.amount` (standalone ObR requests) | `ledger_store.php: store_obligation_requests()`; summed in `main.js` around the ObR panel | ObR remaining-allocation maths only |

This is exactly the divergence D7 resolves; Phase 5 must pick the ObR source for "obligated" and
treat `budgetPerformance.obligated` as the *reported* figure with an `obligation_mismatch` exception.

### 2.2 Where the ObR list and the CPDO register live

Both inside the single `#cpdoDashboardView` section (`app.html:480–616`), reached from the nav item
`obligation` ("Obligation Request"):

- `app.html:562` "AIP Obligation Registers" — the per-AIP register index editor.
- `app.html:585` "Project Obligation Register" — the register detail panel.
- The standalone **ObR Requests** table sits in the same section.

So "the obligation screen" is one view with three panels; Phase 4 changes the middle one, not the
navigation.

### 2.3 Executive Budget columns and the utilization chart

The Executive Budget recap (`app.html`, `#executiveBudgetRows`) now lists **AIP Ref Code**, **Object
of Expenditure**, and **Annual Budget**, grouped by office with subtotals. Annual Budget is computed
from the stored PS, MOOE, FE, and CO amounts; office-level entries have no AIP reference code.

The **budget utilization** bar chart is in the **ledger** view's "Budget and project overview"
panel, beside the `#allocationChart` doughnut. It compares each posted expenditure category's annual
AIP budget with obligations in its CPDO register. Chart.js 4.4.7 is already loaded from
`cdn.jsdelivr.net` (`app.html:21`) and allowed by the CSP.

### 2.4 What an ObR is checked against today

`ledger_store.php: store_obligation_request_create()`:

1. the AIP must be **POSTED** and in the request's fiscal year;
2. the AIP must have a **positive annual amount** for that expense line
   (`psAmount`/`mooeAmount`/`feAmount`/`coAmount`);
3. `cpdoRegister` must validate, and the request names one of its indexes
   (`accountCode` + `accountExpense`);
4. the amount may not exceed that index's **remaining balance**
   (`appropriation + ADD adjustments − LESS adjustments − its obligations`);
5. minus the sum of **PENDING** requests for the same `(AIP, expense line, account code, account
   expense)`.

There is no Executive Budget check today — the budget row is a separate, unconsulted record. Phase 4
adds that guard and keeps the stricter of the two, as the plan requires.

---

## 3. Baseline (for the PR description)

| Gate | Before P0 | Notes |
|---|---|---|
| `php -l` (23 files) | clean | |
| `php tests/run.php` | 107/108 | `import.monitoring` without IT_ADMIN — resolved by P1 per D1 |
| `node --test tests/js/*.test.mjs` | 68/73 | 4 stale fixtures + the dead hook |
| `tests/browser.mjs` | **could not run** | created an account with the retired `ADMIN` role; then 3 pre-existing failures once it could start |
| `tests/smoke.sh` | **could not run** | creates `ADMIN`, `OFFICE_ENCODER`, `OFFICE_ADMIN`, `APPROVER`, `MONITOR`, `AUDITOR` — roles that do not exist in the five-role model. **Left unfixed**: repairing 301 assertions written against a different role model is a separate task, and patching them blindly would weaken the gate. |

Two product bugs found by getting the browser gate running (fixed in P0):

1. `store_save_entry()` / `store_entry_status()` answered **without `officeCode`**, so after any write
   the row lost its office hint and its Edit/Resubmit buttons disappeared until a full reload.
2. `logAuditAction()` refreshed the audit trail for roles that cannot read it, logging a 403 as a
   console error on every CSV/XLSX export by CPDC, BUDGET and ENCODER accounts.
