# Implementation Plan 2 — Remaining Work

**Written:** 19 November 2026 · **Revision 2** — the owner's answers to the old §13 are built in (changes: D1, D5, D6, D9, D12, Phase B, Phase D, §8, §13)
**Baseline:** `CURRENT_STATE_3605e8.md` (snapshot 19 Nov 2026, workspace `/home/tyler/Desktop/AIP`)
**Supersedes:** `IMPLEMENTATION_PLAN.md` and `IMPLEMENTATION_PLAN_ADDENDUM_1.md`. This file is self-contained; do not merge the older ones in. Where the code already does what those files asked, this plan says so and moves on.
**Reference sheet:** an office's Executive Budget form ("Object of Expenditure … Budget Year 2026 (Proposed)"), rules in §7.

Items marked **VERIFY** must be confirmed in the code before changing it. The planner has read the current-state description and the sheet image, not the source.

---

## 0. Ground rules (every phase)

1. **There is no git repository.** Phase A creates a safety net first. Nothing else starts before it.
2. **One capability change = four edits:** `permissions.php`, the frozen per-role map in `tests/js/navigation.test.mjs`, the contracts in `tests/js/action-wiring.test.mjs`, and `navigation.js` if the header is affected. A red suite after changing the matrix means a file was missed; never loosen the test.
3. **Every new write path** needs `aip_require()`, `assert_fiscal_year_open()`, a `ledger_events` row **in the same transaction**, and an `audit_logs` entry.
4. **Every new `data-action` / `data-change` / `data-input` / `data-submit` is registered in `AIP_ACTIONS`** (`main.js`, around line 5,817). No inline handlers (CSP).
5. **Labels vs identifiers.** User-facing text can be renamed; table names, ENUM values, report `type` keys (`cpdo_obligation_register`, `aip_register`), request types (`obligation_register`), JSON keys (`cpdoRegister`), DOM ids and action names cannot.
6. **`ledger_entries.ledger_entry_data` is LONGTEXT, not JSON, on this install.** Do not use MySQL JSON functions or `CHECK json_valid`. Filter on the real columns (`office_code`, `fiscal_year`) or in PHP.
7. **Closed fiscal years freeze writes, not reads.** Applies to every new feature, including bulk actions.
8. **No new dependencies**: no npm, no bundler. Charts are self-drawn SVG (§9). The app may run on a LAN host without internet, so do not add a CDN dependency.
9. **Cache-busting:** `main.js` is loaded as `main.js?v=17`. Bump it on every phase that changes JS. **VERIFY** whether the other ES modules (`ledger.js`, `budget.js`, …) are fetched without a version and can therefore go stale; if so, version their imports too.
10. **Gates after every phase** (§11). Report numbers against the Phase A baseline. A phase is not done while a failure it caused remains.
11. **Snapshot after every phase** (commit, or the Phase A fallback).

---

## 1. Where things stand

| # | Owner's note | Status in the 19 Nov code |
|---|---|---|
| 1 | IT Admin manages users + audit only | **DONE.** IT_ADMIN holds `manage.users`, `view.users`, `view.audit`; `adminLandingView` exists; reset is CLI-only; bulk clears moved to CPDC / BUDGET. Residual: stale messages (§4, Phase A) |
| 2 | Rename AIP register / Obligation register | **DONE** as labels ("Annual Investment Program", "Obligation Request"). `docs/rename-inventory.md` exists |
| 3 | Ordered AIP reference code incl. office | **LARGELY DONE:** `aip_ref_counters`, `allocate_aip_ref_code()`, `tests/ref_codes.php` 7/7. **VERIFY** the produced format is `AIP-{OFFICE}-{NNNN}` and that the form previews it |
| 4 | Duplicates: bypass for CPDC | **Implemented, now SUPERSEDED.** Current behaviour is "skip by default, CPDC chooses via `aip.duplicate.override`". The owner now wants duplicates to be **errors** with a code editor → **Phase C reverts it** |
| 5 | "Open AIP ledger" → "Open AIP matrix"; ledger → matrix | **VERIFY / likely open** (not mentioned in the state file) |
| 6 | Link ObR to the AIP reference | **OPEN.** `obligation_requests` still links only by `aip_entry_identifier`, with `expense_line` ENUM |
| 7 | Executive Budget columns | **OPEN.** Table still has four amount columns |
| 8 | Monitor AIP reference | **OPEN** |
| 9 | Analytics "AIP obligated" | **OPEN.** `analytics.php` still four exception rules, "obligated" still read from several places |
| 10 | "AIP to budget — all" | **OPEN** (interpreted as bulk-populate, lowest priority) |
| 11 | Matrix filters by office + AIP ref code | **OPEN** |
| 12 | "Project by status" → utilization | **OPEN**, now specified as a **bar graph of utilization per office budget** |
| N1 | Executive Budget + ObR columns = **AIP Ref Code / Object of Expenditure / Annual Budget** | **OPEN** (Phase D) |
| N2 | **Office filter is wrong: CPD ≠ OCPDC ≠ OCPDO** | **OPEN, cause identified:** the resolver alias table maps **both** `cpd` and `ocpdc` to `CPDO` (CURRENT_STATE §6). See Phase B |
| — | `tests/smoke.sh` and `tests/browser.mjs` cannot run (retired seven-role vocabulary) | **OPEN**, largest infrastructure item (Phases A and G) |
| — | App not served by Apache; `it_admin` never signed in | **Owner/ops steps**, not agent work (§12) |

Data reality: `ledger_entries`, `executive_budget_entries`, `obligation_requests`, `approval_requests`, `ledger_events`, `review_events`, `aip_ref_counters` are all **empty**. Schema changes are as cheap now as they will ever be. Still write migrations that are safe on real data.

---

## 2. Decisions (final)

| # | Decision |
|---|---|
| D1 | **Office identity is the `office_code` column and nothing else.** Every filter compares `office_code` by exact equality. Free-text office names are used only to *resolve* a code at entry/import time. **CPD, OCPDC and OCPDO are three real, distinct offices (different departments)**; none is an alias of another. |
| D2 | **AIP reference code** `AIP-{OFFICECODE}-{NNNN}`, per-office sequence, no year (carry-forward keeps codes). Legacy and workbook codes stay valid. Already largely built; only verify. |
| D3 | **A duplicate AIP reference in an import is a blocking ERROR.** The preview row has an inline editor to change that row's code, with a **Suggest** button for the next free code. No skip mode, no override capability. Nothing is silently dropped. |
| D4 | **Object of Expenditure** = the line item exactly as written on the sheet (e.g. *Training Expenses*, *OMOE - Laoag City Master Plan*), trimmed and whitespace-collapsed, plus an **`expense_class`** (`PS`/`MOOE`/`FE`/`CO`) for AIP-category checks. Unique on a case- and space-insensitive key. No catalogue-admin screen; suggest existing labels. |
| D5 | **Budget tables show exactly three columns: AIP Ref Code · Object of Expenditure · Annual Budget** (plus row actions) on the Executive Budget screen and in the ObR budget-line picker. **Budget lines follow the sheet:** a line belongs to an **office** and an object of expenditure; its **AIP link is optional**. General lines (*Training Expenses*, *Office Supplies Expenses*, equipment) are *office-level* lines with a blank AIP Ref Code; PPA lines (*OMOE - Laoag City Master Plan*) link to their AIP. Obligated/remaining go in helper text and analytics, not extra columns. |
| D6 | **An ObR must carry an AIP reference code** (obligations are made against a PPA — the owner: "the AIP code should be followed") **and an object of expenditure** chosen from its office's budget lines. It draws on the line for (AIP, object) if one exists, otherwise on the office-level line for (office, object); neither → 422. `office_code` is derived from the AIP and must equal the line's office. The ObR stores **references** (AIP id, budget-line id), never a copy of the code, so it always shows the AIP's current code. |
| D7 | **"Obligated" has one source: ObRs in `APPROVED` + `DISBURSED`.** `PENDING` is shown as *reserved*. `budgetPerformance.obligated` (M&E-entered) remains the *reported* figure; a mismatch becomes an analytics exception. |
| D8 | **Utilization = obligated ÷ annual budget.** Blank (not 0%, not ∞) when the budget is 0. |
| D9 | **Utilization is a bar graph per office.** An ENCODER sees their own office broken down **per object of expenditure**, as on the sheet (a single bar is useless, and many budget lines have no AIP). The Bar/Line/Pie switch is dropped. |
| D10 | **MONITORING keeps `view.audit`** alongside IT_ADMIN. |
| D11 | **"AIP to budget — all"** = preview-then-commit bulk action creating one budget row per posted AIP × non-zero category, object of expenditure = class name. Skips any AIP that already has a budget line. Lowest priority. |
| D12 | **An AIP code follows its office.** If a row's office is corrected (Phase B repair), its `aipRefCode` is **regenerated** under the new office by the allocator in the same transaction. The old code is appended to a server-only `previousRefCodes` list on the record and written to the audit entry (old → new). **Retired codes count as taken** for duplicate checks in that fiscal year, so they cannot be reissued or imported onto another AIP. Budget lines and ObRs follow automatically because they reference the AIP by identifier. (`previousRefCodes` must be stripped from client payloads like `officeCode`, and added to the field-authority map as server-only.) |

---

## 3. Phase order

```
A  Safety net + housekeeping + make gates runnable
B  Office identity            (D1)      ← foundation: codes, filters, imports, chart all depend on it
C  Import duplicates → errors + code editor (D3)   [reverts the skip/override work]
D  Budget model, ObR link, sheet import (D4–D6, D11)
E  One "obligated" source, analytics, monitoring (D7, D8)
F  Matrix rename + filters, utilization bar chart (D9)
G  Rebuild the HTTP + browser gates for the five-role model
H  Docs and closeout
```

B → C (the Suggest button and the office column need resolved offices) → D (budget import reuses C's inline-fix pattern) → E (needs D's budget rows) → F (needs B, D, E). G finishes what A started, after behaviour has settled.

---

## 4. Phase A — Safety net, housekeeping, runnable gates

1. **Version control.** `git init`; add a `.gitignore` covering `config.local.php`, `~$*`, `*.log`, `.freebuff/`; commit the current tree as the baseline. If git is unavailable, make a timestamped `cp -a` of the project plus a `mysqldump` of `annual_investment_program_ledger`, and repeat at the end of each phase. **Do not delete** the `~$AIP-2026.1 (1).csv` lock file; ignore it and list it in the PR.
2. **Baseline numbers** (record them): 26/26 lint, `tests/run.php` 111/111 (986 assertions), `node --test` 74/74, `tests/ref_codes.php` 7/7.
3. **Stale messages (cheap, do now).** Update the user-facing copy to match the matrix:
   - `api.php:268` "…CPDC, Budget, and IT administrators" → CPDC and Budget administrators.
   - `api.php:495` "Only IT administrators can clear AIP ledger entries" → CPDC administrators.
   - `api.php:506` and `ledger_store.php:984` "Only IT administrators can clear all Executive Budget entries" → Budget administrators.
   Add a small test that fails if any guard message names a role that does not hold the capability it guards (grep-based is fine).
4. **Make the gates runnable (harness only).** Serve with `php -S 127.0.0.1:8080 -t /home/tyler/Desktop/AIP`. In `tests/smoke.sh` (lines ~201–209) and `tests/browser.mjs`, stop inserting retired roles and create five-role accounts instead. Do **not** patch assertions yet: run once, and write the failures to `docs/gate-triage.md` grouped by area with a verdict per group (*stale role* / *stale behaviour* / *real regression*). Phase G does the rewrite; each of B–F fixes the assertions its own change invalidates.
   - Old → new role mapping (decide per assertion from the capability required, using `aip_capability_matrix()` as the oracle): `ADMIN` → split across `CPDC_ADMIN` (review, fiscal, delete, AIP import), `BUDGET_ADMIN` (budget, approvals, budget clear) and `IT_ADMIN` (users, audit); `OFFICE_ENCODER` → `ENCODER` with an `office_code`; `OFFICE_ADMIN` / `APPROVER` → `CPDC_ADMIN` or `BUDGET_ADMIN` by the action tested; `MONITOR` → `MONITORING`; `AUDITOR` → `MONITORING` or `IT_ADMIN` (both hold `view.audit`).
5. **Confirm the residual renames (item 5):** grep the shell for "Open AIP Ledger", "AIP ledger", "ledger" in user-facing text of the AIP screen. List what remains; Phase F changes it. Do not rename the product title ("AIP Role-Based Ledger") without the owner.

**Done when:** a baseline commit/snapshot exists; stale messages fixed with a test; both gates *start* and produce a triage file; baseline numbers recorded.

---

## 5. Phase B — Office identity (CPD ≠ OCPDC ≠ OCPDO)

### The problem, with evidence
CURRENT_STATE §6 lists the alias step as `cpd`/`ocpdc` → **`CPDO`**. So an office entered or imported as "OCPDC" or "CPD" is silently coded as CPDO, and anything filtered by that code returns the wrong group. The sheet header reads "Office of the City Planning and Development Coordinator" (truncated in the image). Because `office_code` also grants editing rights and is embedded in every new AIP reference, this is a correctness and authorisation issue, not just a display one.

### Step 1 — Diagnose (read-only; write `docs/office-audit.md`)
1. Dump the 29 canonical offices (code, title, sector) and the **full alias table** from `offices.php`. State which of CPD / OCPDC / OCPDO are canonical codes, which are aliases of what, and which exist nowhere.
2. Extract **every distinct office string** from all workbooks/CSV fixtures in the repo (the AIP, budget and monitoring imports) and tabulate the resolver's outcome and **which step matched** (code / alias / title / split / containment). This is the best evidence of how the owner's data names these offices.
3. Write read-only `tools/office_audit.php` that does the same for stored `ledger_entries` rows (stored `office_code` vs re-derived) and checks every account's `users.office_code`. It will report nothing today (empty tables) but stays as a regression tool.
4. Grep every place an office is compared or filtered and classify **by code** (good) or **by text** (bad): `ledger.js` filters, office `<select>`s in `main.js`, the `office` parameter of `report-data` / `report-csv` / `analytics`, `fiscal_comparison group=office`, `aip_assigned_office_scope()`, the CPDO register ids.

### Step 2 — Fix (rules)
- **Remove the `cpd` and `ocpdc` aliases to CPDO.** Aliases must be one-to-one and explicit; none may merge two offices the owner treats as distinct. Aliases apply only when *resolving* typed/imported text, never when filtering.
- **All three of CPD, OCPDC and OCPDO are real, separate offices (owner-confirmed). Any that is missing from the 29 is added** in every place the list is seeded (`offices.php`, the `schema.php` seed, `offices` rows via an idempotent migration, and any test asserting "29 offices" — update that number deliberately). Take each office's **title and sector from the workbooks**; OCPDC's title is "Office of the City Planning and Development Coordinator" (the sheet header). **Never guess a title:** if one cannot be found, add the office with its code as a provisional title and list it in the PR for the owner. **VERIFY** whether `sector` is nullable before choosing a value.
- **Each of the three resolves only to itself.** Exact code match wins (so typed `CPD` → `CPD`, `OCPDC` → `OCPDC`, `OCPDO` → `OCPDO`). Do not keep any alias that sends one of them to another.
- **Filters compare `office_code` by exact equality**, client and server. Dropdown `value` = code, label = official name. No `includes`, no `LIKE '%…%'`, no prefix matching.
- **The containment fallback (≥ 8 chars) must never choose between near-identical names**; ambiguity stays `null` (already the rule — keep it and test it with these names).
- **Resolver fixtures to add:** the sheet's exact header text; `OCPDC`; `CPD`; `OCPDO`; `CPDO`; each resolves to **its own office** (all three are canonical now), never to a neighbour.
- **Pairwise isolation test:** for every pair of canonical offices, filtering by one never returns the other's rows (matrix, reports, analytics, the new chart).
- **Repair path, only if the audit finds mis-coded rows:** extend CPDC's existing unassigned-row repair so it can also *correct* a wrong code, requiring a reason, honouring the revision lock and the closed-year guard, updating both `office_code` and the canonical title in the JSON, with audit + `ledger_events`. Per **D12** it also **regenerates `aipRefCode` under the corrected office**, retiring the old code. Ordinary edits still refuse reassignment.
- **Existing counters:** `aip_ref_counters` is keyed by `office_code` and empty; adding an office needs no migration beyond the seed.

**Done when:** `docs/office-audit.md` exists; the three names no longer collapse; filtering by each returns exactly that office; the pairwise test passes; the existing 7 ref-code tests still pass.

---

## 6. Phase C — Import duplicates are errors, with a code editor

**Revert first** (this removes work already done): the `aip.duplicate.override` capability (matrix goes 35 → 34 and its four-edit mirrors), the `duplicateMode` parameter in `api.php` and the import-commit logic in `ledger_store.php`, the mode selector and its `AIP_ACTIONS` handlers in `app.html` / `main.js`, and the duplicate-skip tests in `tests/run.php` (rewrite them as error tests below).

### Behaviour (`kind = aip`)
- A row whose `aipRefCode` already exists **in that fiscal year** (case-insensitive, existing rule) **or** repeats earlier in the file gets a row-level **ERROR**: `Duplicate AIP reference "X" (already in FY 2026 / also on row N)`. Flag every in-file occurrence **after the first**. Blank codes are not duplicates (they get the next ordered code).
- The preview shows, on each such row, an **inline editor**: a text field for the new code and a **Suggest** button that fills the next free ordered code for that row's office, **without consuming** it (the real number is allocated at commit, in the commit transaction).
- One **"Apply changes and re-check"** button re-validates the file with the edits applied (not per keystroke). Commit stays disabled while any ERROR remains.
- The preview also shows, per row, **"CODE — Name (matched by: exact | alias | split | containment)"** for the office. Non-exact is a warning; unresolved/ambiguous is an error (fix is in the file). This stops silent misassignment at the source (Phase B).
- `kind = budget` and `kind = monitoring` follow the same "error, never skip" rule for duplicates (budget details in Phase D). **VERIFY** current monitoring behaviour and make it consistent.

### Mechanics
- Client sends `codeOverrides: { "<sourceRowNumber>": "NEW-CODE" }`, keyed by **source row number**, never by the old code.
- Server applies overrides to the normalised rows **before** validation. An override must be non-blank, upper-cased, pass the existing `aipRefCode` charset/length rule (**VERIFY** and reuse), and be unique against the database, the rest of the file and the other overrides; otherwise that row stays an ERROR with a specific message.
- **SHA-256 guard:** the preview hash covers the normalised rows **after** overrides. `import-commit` re-sends file + `codeOverrides` + hash; the server recomputes and answers **409** on mismatch. Changing an override invalidates the preview (same pattern as the "already approved" checkbox).
- **Authority:** unchanged. `import.aip` is CPDC-only, so only CPDC can edit codes. No new capability.
- **Audit:** the import entry records rows written, number of code changes, and old → new pairs (capped, with "+N more").

**Done when:** a file with a duplicate cannot be committed as-is; editing or suggesting a code and re-checking turns the row green and the commit stores the new code; a colliding override is rejected; changing an override after preview invalidates the hash; the capability and every `duplicateMode` reference are gone (grep clean); a non-CPDC role gets 403.

---

## 7. Phase D — Budget model, ObR link, and the reference sheet

### 7.1 Target shape (D4, D5)
Executive Budget screen **and** the budget-line list on the Obligation Request screen show exactly:

| AIP Ref Code | Object of Expenditure | Annual Budget |
|---|---|---|

Filters above: fiscal year (existing), **office** (by code, Phase B), AIP ref code search.

Storage: one row per budget line with `fiscal_year`, **`office_code` (required, FK)**, **`aip_entry_identifier` (now nullable)**, `object_of_expenditure` VARCHAR(200), `object_key` (normalised), `expense_class` ENUM(PS, MOOE, FE, CO), `annual_budget` DECIMAL(15,2) ≥ 0, and a `line_key` (hash of year | office | AIP-or-empty | object_key) with a **UNIQUE** index — a plain unique index on the columns would not stop duplicate office-level lines because MySQL allows repeated NULLs. Keep `revision` and the RESTRICT FK. When an AIP is linked: same fiscal year as the AIP **and** `office_code` equals the AIP's office. **VERIFY** the table's existing office column and reuse it.

Form: **Office** (fixed for roles that are office-bound; otherwise a select by code), **AIP Ref Code** (*optional* picker of posted AIPs of that office/year; blank = office-level line), **Object of Expenditure** (text with suggestions), **Class** (select), **Annual Budget**.

**Display, like the sheet:** when rows are grouped by office, show an office header (the sheet's `Office/Department:` line) and **computed** Sub-total rows per class group plus a Total Appropriations row. These are calculated for the screen and CSV only — never stored, never imported. The table columns stay exactly three.

### 7.2 Migration (idempotent, `schema.php`)
1. Detect the old shape (four amount columns present, `object_of_expenditure` absent). Make `aip_entry_identifier` nullable and add `line_key`.
2. **Refuse to run while pending `budget_entry` approvals exist** (payload shape changes; replay would fail). Message: decide or reject the queue first.
3. Unpivot old rows into up to four new rows, skipping zero amounts; `object_of_expenditure` = the class name (`Personal Services (PS)`, `Maintenance and Other Operating Expenses (MOOE)`, `Financial Expenses (FE)`, `Capital Outlay (CO)`).
4. Add nullable `obligation_requests.budget_entry_identifier` (FK). Backfill: link each existing ObR to the migrated row with the same AIP and class when exactly one exists; otherwise leave `NULL` (legacy).
5. Keep the old amount columns until the new path is verified; drop them in a later migration.
6. Safe to run twice and on empty tables. **Test it on seeded old-shape data**, because the live tables are empty and would prove nothing.

### 7.3 Everything that touches the old shape (VERIFY by grepping the four amount column names)
`budget-save` / `budget-delete`; `budget.js`; approval submit / dry-run / replay for `request_type = budget_entry`; `import.php` budget kind and `import_xlsx_to_budget_csv`; reports `exec_budget_recap` (+ CSV) and `fiscal_comparison` "appropriation"; `ppa-budget-totals`; the Executive Budget markup/form in `app.html` (grouped Proposed/Actual/Changes today); `clear-active-budgets`; `tools/reset.php` (it refuses while budgets are linked); and the PHP, JS, smoke and browser tests.

### 7.4 ObR link (D6)
- **Form flow:** pick the **AIP Ref Code** (posted AIPs of the caller's office; city-wide roles see all) → pick the **Object of Expenditure** from that AIP's office's budget lines (a list of the three columns: AIP Ref Code — blank for office-level lines — Object of Expenditure, Annual Budget). Helper text: `Available = annual budget − reserved − obligated` for the line it will draw on.
- **Which line is drawn on:** the AIP-linked line for (AIP, object) if it exists, else the office-level line for (office, object). Neither → 422 "No budget for <object> under <AIP/office>". The ObR records the chosen line in `budget_entry_identifier`.
- **Server rules:** derive `office_code` from the AIP; require the line's office to match; reject a fiscal-year mismatch; require **both** an AIP and a budget line for new ObRs (legacy rows with `NULL` stay readable and still count toward obligated per AIP/class).
- **Guard:** reserved + obligated + requested for ObRs on that line ≤ the line's `annual_budget`, else 422 with the figures. Several AIPs may share one office-level line; the cap applies to the line, not the AIP. **VERIFY** the existing guard against the AIP's own category amount and keep the stricter.
- **The AIP code is followed, not copied.** ObR lists, exports, reports and print views read the code from the AIP at display time. **VERIFY** nothing stores a snapshot of `aipRefCode` on the ObR or in approval payloads; if something does, switch it to the identifier. After a D12 regeneration every ObR for that AIP shows the new code; the AIP detail lists retired codes so an old printed reference can still be traced.
- The AIP detail lists its budget lines and ObRs with totals. `approval_requests.request_type = obligation_register` payloads (CPDO register) are unaffected; confirm.

### 7.5 Budget import — reading the reference sheet
See §8. Duplicate budget lines — same (office, AIP-or-none, object key), in the file or already in the database — are **ERRORS** (the Phase C rule; never skipped). The inline fix is choosing a different AIP (or "No AIP") or correcting the file. The commit hash covers the rows **after** AIP/class choices.

### 7.6 "AIP to budget — all" (D11, last)
Action `budget-populate`, capability `budget.write`, deciders only. Preview first; commit creates one row per posted AIP × non-zero category (`annual_budget` = category amount, object = class name), skips existing keys (a second run adds zero), honours the closed-year guard, one audit entry, one `budget` event per row, one transaction. Defer without penalty if time is short.

**Done when:** migration round-trips on seeded old-shape data including a backfilled ObR; both screens show exactly the three columns; the sheet imports with total/blank rows skipped, PPA lines linked to their AIP and general lines imported as office-level lines, and ambiguous matches surfaced as errors with an inline picker; an ObR over its line is refused; no UI, report or test reads the four old amount columns.

---

## 8. Reference-sheet rules (budget import)

The image is an office's Executive Budget form. **Confirm against the real `.xlsx` in the repo before coding**; the image is a crop.

| Sheet element | Rule |
|---|---|
| `Office/Department:` line | Resolve via Phase B. Exact = fine; alias/containment = warning; unresolved/ambiguous = ERROR. Applies to every row below |
| Header `Object of Expenditure` … `Budget Year 2026 (Proposed)` column "(7)" | **Annual Budget** is this column only. The header year must equal the fiscal year being imported, else ERROR |
| Past Year Actual (3), 1st Sem Actual (4), 2nd Sem Estimate (5), Total (6) | **Ignored.** Not stored |
| Data row | Label in column A **and** a numeric amount > 0 in the Budget Year column |
| Label but no Budget Year amount (e.g. *Conduct of Executive-Legislative Agenda 2025*, *Team for Social Projects & Research*) | Skipped, listed as informational ("no budget amount") |
| Indented detail lines (*1 unit High End Scanner*, *with 24" Monitor*) | Description only → skipped as above |
| `Sub-total`, `Total Appropriations`, any label starting "Total" | **Never imported.** Used only for a reconciliation warning |
| Printed totals | In the image the visible Budget-Year lines add to **7,097,464.00** but the printed sub-total is **7,347,464.00**, and the grand total (22,735,799.13) includes sections not shown. **Never trust printed totals**; compute from lines; warn when a printed sub-total differs from its lines |
| Pink shading, the red `50,000.00` | Formatting only. Infer nothing |
| `OMOE - …` lines | Imported as ordinary lines, label verbatim. For AIP matching only, compare with the `OMOE - ` prefix stripped |

**AIP reference per row** (the sheet has no AIP code column, and the owner confirmed budget lines follow the sheet):
- The AIP link is **optional**. Auto-match the label (with `OMOE - ` stripped) to a posted AIP of that office/year by normalised `ppaDescription`. Exactly one match → linked, shown in the preview. **No match → imported as an office-level line** (blank AIP Ref Code); this is informational, never an error. Several matches → ERROR "Choose the AIP reference" with an inline picker that also offers **"No AIP (office-level)"**.
- **Office** comes from the `Office/Department:` header and applies to every row below it.
- **Class** per row: infer from the section (lines before the first `Sub-total` form the MOOE group; the *Office Equipment / ICT Equipment* group is `CO`) or a small keyword map (Equipment → `CO`); undeterminable → ERROR with an inline select.
- A budget line pushing a class total above the linked AIP's category amount is a **warning** on import (AIP-linked lines only); manual entry keeps the stricter guard.
- **VERIFY against the real workbook** whether the `OMOE - …` rows are siblings of the `Other Maintenance and Operating Expenses` row or a breakdown of it. In the image the `OMOE` figures exceed the parent's, which points to siblings; if the workbook proves otherwise, import only leaf lines so nothing is counted twice.

---

## 9. Phase E and F

### Phase E — One "obligated" source, analytics, monitoring (D7, D8)
- **First, VERIFY and document** every place "obligated" is computed today (`analytics.php`, `reports.php`, `ledger_store.php`, `main.js`) and which of the three sources it uses (`budgetPerformance.obligated`, `cpdoRegister` obligations, `obligation_requests`).
- Implement D7 as one pure function used by analytics, reports and the chart.
- **Analytics "AIP obligated":** per posted AIP, show annual budget (its **AIP-linked** lines only; office-level lines are not attributed to any AIP and appear in a separate "office-level" row per office), obligated, reserved, balance, utilization. Same scoping as today (encoder confined to own office; naming another → 403).
- Rework `over_obligation` / `idle_funds` onto D7. Do **not** silently change exception semantics: document any change.
- **New exception `obligation_mismatch`:** reported figure differs from the ObR-derived figure beyond a 1-centavo tolerance.
- **Monitoring by AIP reference (item 8):** AIP Reference becomes the leading column and a search filter on the Monitoring Dashboard and the `project_monitoring` report (+ CSV). **VERIFY** the monitoring import matches by `aipRefCode`, not by title.

**Done when:** one function owns "obligated"; the AIP-obligated table matches a hand-computed sample; the mismatch exception fires on a seeded case; scope rules hold.

### Phase F — Matrix rename + filters, and the utilization bar graph
**Matrix (items 5, 11)**
- Rename the remaining user-facing "ledger" wording on the AIP screen and the "Open AIP Ledger" button to **Matrix** (labels only, rule 5). Keep the product title unless the owner says otherwise.
- Add two filters in the pure `ledger.js` rules (unit-tested): **Office** select (value = code; fixed and disabled for ENCODER) and **AIP Ref Code** (case-insensitive contains). They combine with existing filters, reset to page 1 on change, and survive live-update refreshes.

**Utilization bar graph (item 12, D8–D9)**
- Replace "Project by status" on `roleDashboardView` (**VERIFY** which dashboards render it). Remove its rendering and any data plumbing nothing else uses.
- **Chart library check:** the state file lists Chart.js as a CDN dependency. **VERIFY**, in a browser under the real CSP, whether it actually loads. Either way build the new chart as **self-drawn SVG** in a new pure `assets/js/charts.js`, and remove the Chart.js tag and import if the status chart was its only user.
- **Data:** new pure function (e.g. `utilizationByOffice()` in `analytics.php`) and read-only `GET api.php?action=utilization&year=…`: per office `officeCode`, `officeName`, `budget` (sum of that year's `annual_budget`), `reserved` (PENDING), `obligated` (APPROVED + DISBURSED), `utilization` (null when budget is 0). Capability `view.analytics`; the optional `office` filter needs `view.analytics.all`. **ENCODER** gets their own office broken down per **object of expenditure**; naming another office → 403.
- **Chart:** horizontal bars (readable with ~29 offices); label = office **code**, full name in the `<title>`/tooltip; `obligated / budget` in tooltip and accessible text; sort by utilization descending, tie-break on code. Axis at least 0–100%; a bar over 100% is drawn to value with a distinct "over budget" style. Offices with no budget are not drawn; show "N offices have no budget for FY 2026". Empty state, never NaN/∞. Follows the selected year and scope; refreshes on live updates.

**Done when:** filters isolate by exact code and ref code; the status chart is gone; the dashboard matches a hand-computed utilization sample; an encoder sees only their own AIPs; `charts.js` has unit tests for empty / zero-budget / over-100 / many offices.

---

## 10. Phase G and H

### Phase G — Rebuild the HTTP and browser gates
- Start from `docs/gate-triage.md` (Phase A). Rewrite `tests/smoke.sh` and `tests/browser.mjs` for the five roles. Prefer a **generated allow/deny matrix**: export `aip_capability_matrix()` as JSON for the harness and assert, for each (role, action), that the response is allowed or 403 as the matrix says, instead of hand-maintaining expectations.
- Required negative cases: IT_ADMIN is refused every program action and `fiscal-years`; ENCODER cannot touch another office; MONITORING writes only performance blocks; only CPDC reviews/deletes/manages years; only BUDGET clears budgets.
- Required positive cases for this plan: ordered code allocation; duplicate import error → fix → commit; three-column budget CRUD and sheet import; ObR over-budget refusal; utilization endpoint scope; office filter isolation (CPD / OCPDC / OCPDO).
- Both gates create **and delete** their own throwaway accounts and rows; neither may leave residue in `users` or `audit_logs`.
- The four probe `audit_logs` rows already present (`it_probe`, `cdc_probe`, `enc_probe`, `bud_probe`) are not app data; do not rely on them, and do not delete them without the owner.

### Phase H — Docs and closeout
Update `README.md` and `docs/hardening.md` for the five-role model, the IT_ADMIN scope, CPDC-only `fiscal.manage`, the ref-code format, the budget shape and import rules, and the corrected office model; refresh `CURRENT_STATE.md` (matrix is now 34 capabilities, tables, API list, test counts); correct the "Seven roles" and `reset` rows in the drift table. List housekeeping items (lock file, legacy tables, `users.office`) in the PR; do not delete them unasked.

---

## 11. Verification gates (after every phase)

```bash
cd /home/tyler/Desktop/AIP
for f in *.php tests/*.php tools/*.php; do /opt/lampp/bin/php -l "$f"; done
/opt/lampp/bin/php tests/run.php
/opt/lampp/bin/php tests/ref_codes.php          # needs MySQL; rolls back
node --test "tests/js/*.test.mjs"
# after Phase A, with `php -S 127.0.0.1:8080 -t .` running:
AIP_BASE=http://127.0.0.1:8080 bash tests/smoke.sh
node tests/browser.mjs                          # needs Firefox
```

### Tests to add, by phase
| Phase | Tests |
|---|---|
| A | stale-message check; gates start without enum errors |
| B | resolver fixtures (CPD, OCPDC, OCPDO, CPDO, sheet header); alias table one-to-one; pairwise office filter isolation; `office_audit` flags a seeded mismatch; repair path (if built) audited, revision-locked, **regenerates the code, retires the old one, and the ObR shows the new code**; retired code rejected as a duplicate |
| C | duplicate vs DB → error; in-file repeat flags later rows only; blank not a duplicate; override applied; colliding override rejected; hash changes with overrides; stale hash → 409; non-CPDC → 403; audit lists changes; capability and `duplicateMode` gone |
| D | migration round-trip + refusal with pending approvals; unique key; three-column render; sheet parser (header year, skip rules, sub-total warning, `OMOE -` stripping, class inference, no AIP match → office-level line, several matches → error); ObR budget guard (AIP-linked line first, else office-level line, else 422); ObR without an AIP rejected; office-level line unique key; legacy `NULL` ObR still counted; populate idempotency |
| E | single obligated function; AIP-obligated table; mismatch exception; scope rules |
| F | office + ref filters (pure); `utilizationByOffice` arithmetic (zero budget → null, over 100%, reserved excluded); encoder scope and 403; `charts.js` cases |
| G | generated allow/deny matrix; the positive cases above |

---

## 12. Not agent work (tell the owner)
- **Serving under Apache:** `sudo ln -s /home/tyler/Desktop/AIP /opt/lampp/htdocs/AIP` needs admin rights. Until then use `php -S`.
- **First sign-in:** `it_admin` / `admin12345` must change its password; then create real accounts (ENCODER accounts get an office).
- Rotating the default seed password and removing the empty-password `root` config before any real deployment.

## 13. Owner decisions (resolved) and what remains

| Question | Owner's answer | Effect |
|---|---|---|
| Which of CPD / OCPDC / OCPDO are real? | **All real, different departments** | D1, Phase B: all three canonical and distinct; no alias between them |
| General budget lines with no PPA | **Follow the screenshot** (no forced AIP) | D5, §7.1, §8: office-level lines with optional AIP link |
| Reassigned rows keep their AIP code? | **No.** For obligation requests, the AIP code must be followed | D12 (code regenerates with the office; retired codes tracked) and D6 (ObR must carry the AIP and follows its current code) |
| Product title contains "Ledger" | **Leave it** | Do not rename the product title |

**Remaining questions (use the default and flag it in the PR):**
1. If a workbook does not give the full title or sector of CPD, OCPDC or OCPDO, what are they? Default: take them from the workbooks; OCPDC's title from the sheet header; otherwise add with the code as a provisional title and list it.
2. May several AIPs of one office draw on the same office-level budget line? Default: yes, capped by the line's annual budget.

## 14. Out of scope
Importing the Past-Year / Current-Year columns; forcing an AIP onto office-level budget lines; a managed catalogue of objects of expenditure; editing an existing AIP's code outside the import preview; "import anyway" or "skip" for duplicates; Line/Pie chart modes; TLS, MFA/SSO and CSP changes; deleting legacy tables/columns.

## 15. Flag in the PR description
1. Anything in §1 marked VERIFY that contradicted this plan, and what was done instead.
2. Any exception semantics changed in Phase E.
3. Whether Chart.js was loading under the CSP, and whether it was removed.
4. Gate failures classed *real regression* in `docs/gate-triage.md`, if any.
5. Which of the remaining questions (§13) were resolved by default, and any office added with a provisional title.
