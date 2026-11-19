# Current State — OCPDC PPA Tracker (AIP Role-Based Ledger)

**Snapshot taken:** 19 November 2026 (supersedes the 18 November snapshot)
**Workspace:** `/home/tyler/Desktop/AIP` — **not** a git repository (there is no `.git`; see §17)
**Stack on this machine:** XAMPP at `/opt/lampp` — Apache + MySQL running, PHP 8.2.12 at
`/opt/lampp/bin/php`, MySQL db `annual_investment_program_ledger`
**Purpose of this file:** hand a new reader or a new AI agent the complete working model of the
system *as the code behaves today*, the exact live state of the machine it runs on, what has
changed recently, and every defect or trap that will otherwise be rediscovered the hard way.

> Where this file and `README.md` / `docs/hardening.md` disagree, **this file follows the code.**
> Those two documents are partly stale; the drift is itemised in §16.

---

## 0. Start here (the 60-second orientation)

1. The app is a **no-build PHP 8 + MySQL** backend with a **static HTML + plain ES-module** front
   end. No framework, no npm, no `package.json`, no bundler. Do not introduce one.
2. All authority is decided in **one** place: `permissions.php: aip_capability_matrix()` — a map of
   **35 capabilities → roles** — combined with a per-row **office code**. The server re-checks every
   request; the browser's copy of the matrix only decides what to render.
3. The **AIP record itself is JSON** stored in `ledger_entries.ledger_entry_data`; its office and
   fiscal year are *also* real columns, always derived server-side, never trusted from the client.
4. **The code is currently healthy:** all 26 PHP files lint clean, `tests/run.php` is
   **111/111** (986 assertions), `tests/js/*.test.mjs` is **74/74**, `tests/ref_codes.php` is
   **7/7**. There are **no known failing tests**. (The previous snapshot recorded 5–6 failures;
   those were fixed on 18 Nov — see §15.)
5. **The app is still not served by Apache.** `/home/tyler/Desktop/AIP` is outside
   `/opt/lampp/htdocs`, so `http://localhost/AIP/` is a **404**. It *does* run correctly under
   PHP's built-in server — verified again today (§2).
6. The database has a **current schema, 29 offices, FY 2026 OPEN and active, and exactly one
   account**: `it_admin` / `admin12345`, flagged `must_change_password = 1`, **never signed in**.
7. Two test gates (`tests/smoke.sh`, `tests/browser.mjs`) are **structurally broken**: they insert
   accounts with roles that no longer exist (`ADMIN`, `OFFICE_ENCODER`, `OFFICE_ADMIN`,
   `APPROVER`, `MONITOR`, `AUDITOR`) into a five-value ENUM. They cannot run as written. This is
   the single largest outstanding piece of work (§16A).

---

## 1. What the system is

An **Annual Investment Program (AIP) ledger** for the City Government of Laoag, used by the City
Planning and Development Office (CPDO/OCPDC). It records Programs, Projects and Activities (PPAs)
for a fiscal year, routes them through a review workflow with an immutable audit trail, tracks
Executive Budget lines, CPDO appropriation indexes and standalone Obligation Requests, and reports
on the result.

| Layer | Choice |
|---|---|
| Server | PHP 8.1+ (`pdo_mysql`, `json`, `simplexml`; `zip`/`phar`+`zlib` for `.xlsx` import) |
| Database | MySQL 5.7+ / MariaDB 10.4+, InnoDB, `utf8mb4` |
| Front end | Static HTML + ES modules, Tailwind **Play CDN**, Chart.js + FontAwesome + Google Fonts from CDNs |
| Hosting target | Apache on an LGU LAN host (XAMPP is the reference stack) |

`app.html` is markup only. Behaviour lives in `assets/js/*.js`. PHP renders nothing except
`login.php`, `setup.php`, `report.php`, and `app.php` (which streams `app.html` after adding
security headers and checking the session).

---

## 2. Runtime state right now (re-verified 19 Nov 2026, ~10:31 local)

| Check | Result |
|---|---|
| XAMPP Apache | **Running** — 7 `httpd` workers (`/opt/lampp/bin/httpd -k start -DSSL -DPHP`), listening `*:80` and `*:443` |
| XAMPP MySQL | **Running** — `mysqld_safe` + `mysqld`, listening `*:3306`, accepts `root` with an **empty password** |
| Unrelated listeners seen | PostgreSQL on `127.0.0.1:5432`, CUPS `:631`, a `freebuff`/`bun` dev process on `127.0.0.1:3xxxx`, Viber `:45112` — none of them is this app |
| PHP CLI | `/opt/lampp/bin/php` → `php-8.2.12`. **Use the absolute path**; `php` is not reliably on `PATH` |
| Node | v26.13.0 (only needed for the JS tests and the browser gate) |
| Web root | `/opt/lampp/htdocs` — contains only XAMPP's own `dashboard/`, `img/`, `webalizer/`, `applications.html`, `bitnami.css`, `favicon.ico`, `index.php` |
| `http://localhost/` | **302** → XAMPP dashboard |
| `http://localhost/AIP/`, `/AIP/index.php`, `/aip/` | **404** — nothing aliases this folder |
| `127.0.0.1:8080`, `127.0.0.1:8000` | **nothing listening** — no `php -S` running |
| App served under `php -S` (probe) | **Yes.** On `127.0.0.1:8099`: `/` → 302 → `login.php`; `/login.php` → **200**, 5,325 B sign-in page; `/app.php` → 302 (signed out); `/api.php?action=me` → **401** `{"error":"Please sign in again."}`; `/assets/js/main.js` → **200**, 364,937 B; `/setup.php` → 302 (self-closed). The probe server was **stopped afterwards**; nothing is listening on 8099. |
| Database | Exists, schema current, **14 tables** |
| `users` | **1** — `it_admin` (id 640, IT_ADMIN, no office, active, `must_change_password = 1`, `last_login_at = NULL`, created 2026-11-18 15:06:35). Table `AUTO_INCREMENT = 657`, i.e. ~16 throwaway probe accounts were created and deleted on 18 Nov. |
| `offices` | **29** canonical offices seeded |
| `fiscal_years` | **1** — `2026` / `FY 2026` / **OPEN** / `is_active = 1` |
| `ledger_entries` / `executive_budget_entries` / `ledger_events` / `review_events` / `obligation_requests` / `approval_requests` / `aip_ref_counters` | **all 0 rows** |
| `audit_logs` | **4** rows, all `LOGIN`, all from 18 Nov 15:23–15:35, actors `it_probe`, `cdc_probe`, `enc_probe`, `bud_probe` with `user_identifier = NULL` (the accounts were deleted afterwards). They are leftovers from a manual role-verification pass, not app data. |
| `login_attempts`, `dashboard_events`, `dashboard_peers` | not queried today; expected 0 (the latter two are dead legacy tables, §4) |
| PHP syntax | **26/26 files lint clean** (`php -l`) |
| PHP domain tests | **111 / 111 pass**, 986 assertions, 30.4 ms |
| PHP DB tests | `tests/ref_codes.php` **7 / 7 pass** (transaction rolled back, DB untouched) |
| JS module tests | **74 / 74 pass**, 0 failures, 542 ms |
| `tests/smoke.sh` (301 checks) | **cannot run** — inserts retired roles (§16A) and needs a served install |
| `tests/browser.mjs` (195 checks) | **cannot run** — same retired-role problem; also needs Firefox + a served install |

### In plain terms

- XAMPP is up but **serving none of this project**. This is the only thing standing between the
  current state and a usable install.
- Once served, **exactly one account exists**, and it has never logged in. It is the seeded
  `it_admin` / `admin12345` and it must change its password before the server will do anything else.
- The schema is current and clean — no missing tables, no "" doesn't exist in engine" corruption.
  Two tables are dead legacy leftovers; one column is dead legacy (`users.office`).

---

## 3. How a request flows

```
Browser (app.html + ES modules)
   │  fetch("api.php?action=…")  +  X-CSRF-Token on POST
   ▼
api.php ── bootstrap.php (config, session, 8 MiB size guard, CSRF, security headers, helpers)
   │        exceptions.php, validation.php
   ├── permissions.php  → 35-capability matrix + office rule (who may call this action)
   ├── ledger_store.php → every DB read/write, row-level authority, audit, change feed,
   │                      carry-forward, bulk clear, import commit, login/password
   ├── fiscal.php       → fiscal_years, active year, open/closed write-freeze guard
   ├── reviews.php      → review vocabulary + immutable review_events thread
   ├── approvals.php    → two-phase approval queue (submit / decide / replay / dry-run)
   └── reports.php      → the six reports, built from posted rows only (pure)
   ▼
JSON reply { … } | { error } with a domain status (401/403/409/422/413/429/500)
```

Page entry points:

| File | Role |
|---|---|
| `index.php` (12 lines) | session-aware redirect → `app.php` if signed in, else `login.php` |
| `login.php` (82 lines) | server-rendered sign-in form |
| `app.php` (24 lines) | streams `app.html` **only when signed in**, adding CSP + security headers |
| `setup.php` (228 lines) | one-time DB/schema creation + first administrator; self-closes once any user exists (verified: now 302) |
| `migrate.php` (60 lines) | CLI-only schema migration (refuses over HTTP) |
| `report.php` (190 lines) | printable report page (browser print → PDF) |

Error handling is centralised in `api.php`'s `try/catch`:

- `ValidationException` → carries its own status (422 field error, 403 permission, 404 missing, 409 frozen year)
- `ConflictException` → **409** with `current` (the row as it is now) for the optimistic-lock dialog
- any other `Throwable` → logged via `error_log`, **500** with a generic message
  (`"Unknown column"` gets a specific "schema is out of date" hint)

---

## 4. Data model (14 tables)

| Table | Holds | Notes |
|---|---|---|
| `users` | accounts | `user_identifier` INT AI PK, `username` unique, `display_name`, `role` ENUM(ENCODER,CPDC_ADMIN,BUDGET_ADMIN,MONITORING,IT_ADMIN), `office_code` (FK→offices, ON DELETE SET NULL), `is_active`, `must_change_password`, `temp_password_expires_at`, `last_login_at`, `password_hash`, **legacy `office` VARCHAR(160)** (never read) |
| `offices` | the canonical 29-office list | `office_code` PK, `office_name`, `sector` |
| `fiscal_years` | one row per year | `fiscal_year` PK, `year_label`, `status` ENUM(OPEN,CLOSED), `is_active` |
| `ledger_entries` | **the AIP records** | `ledger_entry_identifier` VARCHAR(80) PK, `owner_user_identifier`, `office_code`, `fiscal_year` INT NOT NULL DEFAULT 2026, `updated_by`, **`ledger_entry_data` LONGTEXT** (holds JSON), `revision` INT UNSIGNED DEFAULT 1, `updated_at` |
| `executive_budget_entries` | Executive Budget lines | `budget_entry_identifier`, `aip_entry_identifier` (FK, RESTRICT), `fiscal_year`, office, four amount columns, `revision` |
| `obligation_requests` | standalone ObR requests | `request_identifier`, `obr_number` unique, `fiscal_year`, AIP link, `office_code`, `expense_line` ENUM(PS,MOOE,FE,CO), `account_code`, `amount`, `status` ENUM(PENDING,APPROVED,REJECTED,DISBURSED) |
| `approval_requests` | encoder writes awaiting a decider | `request_identifier`, `request_type` ENUM(budget_entry,obligation_register), `action`, `target_identifier`, `base_revision`, `payload` JSON, `summary`, `status`, requester/decider |
| `review_events` | **immutable** review thread | entry, `fiscal_year`, `action` ENUM(SUBMIT,RESUBMIT,APPROVE,REQUEST_CHANGES,REJECT,COMMENT), `message`, `prior_status`, `new_status`, `revision`, actor |
| `audit_logs` | every recorded action | `audit_log_identifier` BIGINT AI, `user_identifier` (NULL after account deletion), `username`, `role`, `action`, `reference_code`, `details`, `created_at` |
| `ledger_events` | append-only change feed | `event_identifier` AI, entry, `event_type` ENUM(created,updated,deleted,status,register,budget,audit,reset), `revision`, actor, payload |
| `aip_ref_counters` | per-office reference-code counter | PK (`office_code`), `last_number`. **New since the 18 Nov notes** — backs `allocate_aip_ref_code()`. |
| `login_attempts` | brute-force throttling | username, IP, `succeeded`, `attempted_at` |
| `dashboard_events`, `dashboard_peers` | **legacy, unused** | leftovers from the earlier prototype; no code path touches them |

Design decisions that matter:

- **The AIP is JSON** inside `ledger_entry_data`. Note the live column is **`LONGTEXT`, not `JSON`** —
  the earlier description of a `CHECK json_valid` constraint does not apply to this installation.
  PHP does all validation (`validate_entry_payload()`).
- Office and year are *also* real columns, derived **server-side** from `officeDepartment`, and
  `entry_payload()` strips `officeCode` / `fiscalYear` / `revision` so a client can never write them
  into the JSON.
- `revision` is the optimistic-lock token. Every write must send the `baseRevision` it read; a
  mismatch is a 409 carrying the current row.
- `ledger_events` rows are written **inside the same transaction** as the data change, so the live
  feed can never disagree with the table.

---

## 5. Roles and the capability matrix — **as it is now**

Five roles (`validation.php: aip_user_roles()`):
`ENCODER`, `CPDC_ADMIN`, `BUDGET_ADMIN`, `MONITORING`, `IT_ADMIN`.

The matrix (`permissions.php: aip_capability_matrix()`) declares **35 capabilities**. It is built
from three shorthands:

```php
$program  = ['ENCODER', 'CPDC_ADMIN', 'BUDGET_ADMIN', 'MONITORING'];
$citywide = ['CPDC_ADMIN', 'BUDGET_ADMIN'];
$encoders = ['ENCODER'];
```

| Capability | ENCODER | CPDC_ADMIN | BUDGET_ADMIN | MONITORING | IT_ADMIN |
|---|:--:|:--:|:--:|:--:|:--:|
| `view.ledger` | ✓ | ✓ | ✓ | ✓ | |
| `view.audit` | | | | ✓ | ✓ |
| `view.budget` | | ✓ | ✓ | | |
| `view.ppa.budget` | | ✓ | ✓ | ✓ | |
| `view.obligations` | ✓ | ✓ | ✓ | ✓ | |
| `view.analytics` | ✓ | ✓ | ✓ | ✓ | |
| `view.analytics.all` | | ✓ | ✓ | ✓ | |
| `view.users` | | | | | ✓ |
| `view.approvals` | ✓ | ✓ | ✓ | | |
| `aip.create` * | ✓ | ✓ | | | |
| `aip.edit` * | ✓ | ✓ | | | |
| `aip.submit` * | ✓ | ✓ | | | |
| `aip.review` | | ✓ | | | |
| `aip.delete` (bulk AIP clear) | | ✓ | | | |
| `aip.delete.entry` | | ✓ | | | |
| `aip.remarks` | | ✓ | | | |
| `aip.plan` | | ✓ | ✓ | | |
| `aip.performance` | | | | ✓ | |
| `aip.duplicate.override` | | ✓ | | | |
| `review.comment` | | ✓ | | | |
| `view.reports` | | ✓ | ✓ | ✓ | |
| `fiscal.select` | ✓ | ✓ | ✓ | ✓ | |
| `fiscal.manage` | | ✓ | | | |
| `budget.write` | | ✓ | ✓ | | |
| `budget.delete.bulk` | | | ✓ | | |
| `obligation.write` | ✓ | ✓ | ✓ | | |
| `obligation.request.create` | ✓ | ✓ | ✓ | | |
| `obligation.request.decide` | | ✓ | ✓ | | |
| `obligation.request.delete` | ✓ | | | | |
| `approval.submit` | ✓ | | | | |
| `approval.decide` | | ✓ | ✓ | | |
| `import.aip` | | ✓ | | | |
| `import.budget` | | ✓ | ✓ | | |
| `import.monitoring` | | ✓ | | ✓ | |
| `manage.users` | | | | | ✓ |

`*` = also **office-scoped** (`aip_office_scoped_capabilities()`).

**This is the most important behavioural change since the previous snapshot:** `IT_ADMIN` is now
*strictly an administration role*. It holds `manage.users`, `view.users` and `view.audit` and
**nothing else** — it cannot read the ledger, budgets, obligations, reports, analytics, or even list
fiscal years (`fiscal.select` excludes it). The role's comment in `permissions.php` states this
intent explicitly. The `adminLandingView` panel in the shell exists precisely so an IT account has
a landing screen (Manage users / Open audit trail) instead of an empty program view.

Other consequences a reader must not miss:

- `CPDC_ADMIN` is the **only** role with review decisions (`aip.review`), individual and bulk
  deletion, remarks, duplicate-code override, and **fiscal-year management** (`fiscal.manage`).
  CPDC is also the role that may repair a stored row whose office cannot be resolved.
- `BUDGET_ADMIN` has no AIP authoring and no review, but owns the budget line, the quarterly plan,
  the approval queue and bulk budget clearing.
- `MONITORING` is the narrowest writer: only `budgetPerformance` / `physicalPerformance`, only on a
  **posted** AIP in an **open** year. It is also one of only two roles that can read the audit trail.
- `ENCODER` is the only office-bound role; it authors for its own office only, and is the only role
  that submits into the approval queue (`approval.submit`).
- There is **no `reset.system` capability and no web reset action** any more. Reset is a CLI tool
  (`tools/reset.php`, §11).

`login` and `me` ship the role-level matrix to the browser as `capabilities`, plus `offices`,
`roleLabels`, `fiscalYears`, `activeFiscalYear` and `pendingApprovals`. Hiding a control is
presentation only; `api.php` guards every endpoint with `aip_require()` and `ledger_store.php`
re-checks row-level rules on every write.

---

## 6. Office scoping — the second axis of authority

`office_code` is resolved from the free-text `officeDepartment` by `offices.php`:

1. exact code match, then
2. workbook alias (`ocm`→`CMO`, `ceo`→`OCE`, `cpd`/`ocpdc`→`CPDO`, `obo`→`OCBO`, `ocacct`→`OAcct`, …),
   then
3. exact normalised code, then exact normalised title, then
4. a `/`, `,`, `&`, `and` split (collaboration rows take the first recognised office), then
5. one unambiguous containment match on ≥ 8 characters.

If more than one office could match, the result is **null** — no fuzzy guessing, because the code it
resolves to is what grants editing rights. A row that cannot be resolved is refused at creation; a
row that predates the column stays unassigned and is repairable only by `CPDC_ADMIN`
(`aip_office_matches()` returns true for CPDC on a `legacy` row).

`permissions.php: aip_can()` combines role + office for `aip.create` / `aip.edit` / `aip.submit`:
the role must hold the capability **and** the account's `officeCode` must equal the row's.

Reads are scoped the same way for encoders only: `aip_assigned_office_scope()` returns the
encoder's office code (or `''`, which matches nothing) and is applied to the ledger, the change
feed, the CPDO register ids and analytics. `aip_analytics_office_scope()` returns `null` (city-wide)
for holders of `view.analytics.all`. Reassigning an existing row's implementing office is refused.

**Field-level authority** (`ledger_store.php: entry_field_capabilities()` and
`assert_entry_change_allowed()`) maps each writable field to a capability, so no role can write a
field it does not own:

| Field(s) | Capability |
|---|---|
| `aipRefCode`, `ppaDescription`, `officeDepartment`, `startDate`, `completionDate`, `expectedOutputs`, `majorFinalOutput`, `performanceIndicators`, `outputUnit`, `fundingSource`, `ps/mooe/fe/coAmount`, `ccAdaptation`, `ccMitigation`, `ccTypologyCode`, `createdBy` | `aip.edit` |
| `budgetPlan` | `aip.plan` |
| `budgetPerformance`, `physicalPerformance` | `aip.performance` |
| `adminRemarks` | `aip.remarks` |
| `approvedBy` | `aip.review` |
| (anything else) | refused — never silently writable |

---

## 7. The AIP record

`validate_entry_payload()` is the single validator for every write path (form, import, approval
replay). Stored shape inside `ledger_entry_data`:

| Group | Fields |
|---|---|
| Identity | `id`, `aipRefCode` (upper-cased; generated per office via `aip_ref_counters` when blank), `ppaDescription`, `officeDepartment`, `expectedOutputs` |
| Money | `psAmount`, `mooeAmount`, `feAmount`, `coAmount` (non-negative, ≤ 9,999,999,999,999.99) |
| Climate | `ccAdaptation`, `ccMitigation`, `ccTypologyCode` — adaptation + mitigation ≤ total investment |
| Schedule | `startDate`, `completionDate` (real calendar dates, start ≤ completion) |
| Funding | `fundingSource` — one of 8 canonical sources, or `AIP: <text>` |
| PPA/MFO | `majorFinalOutput`, `performanceIndicators`, `outputUnit` |
| Plan | `budgetPlan` = `{Q1..Q4:{psAmount,mooeAmount,feAmount,coAmount}}` — each category's quarters must sum **exactly** (cent-rounded) to the annual amount |
| Performance (financial) | `budgetPerformance` = `{Q1..Q4:{released,obligated,disbursed,accomplishment(≤100),remarks,proofOfPayment(bool),checkNumber?}}` |
| Performance (physical) | `physicalPerformance` = `{Q1..Q4:{target,actual}, varianceAsOf, remarks}` |
| Register | `cpdoRegister.indexes[]` = `{accountCode, expense, category, appropriation, adjustments[], obligations[], source?, quarterlyPlan?}` — ADD/LESS cannot drive the appropriation negative; obligations cannot exceed the adjusted appropriation nor the AIP's annual category amount |
| Review | `status`, `createdBy`, `approvedBy`, `adminRemarks` (≤ 2,000), `updatedAt` (server clock only) |

`aipRefCode` must be unique **within its fiscal year**, case-insensitively (checked in PHP, so MySQL
and MariaDB behave identically). A new entry is created as `DRAFT` unless it is an import marked
already approved (which requires `aip.review`).

---

## 8. Review lifecycle

```
        submit                approve
DRAFT ──────────► PENDING ─────────────► POSTED
                     │  ▲
        request_changes│  │resubmit
                     ▼  │
            CHANGES_REQUESTED
                     │
                 reject│resubmit
                     ▼  │
                 REJECTED
```

- `review-decide` actions: `approve`, `request_changes`, `reject`, `comment`.
- `request_changes` and `reject` **require a message** (422 without one).
- `comment` changes no status; it appends to the thread only, and needs `review.comment`
  (CPDC only), whereas the other three need `aip.review`.
- Every step appends an **immutable** `review_events` row (action, message, prior/new status,
  revision, actor) in the same transaction as the row update.
- Approval is what makes a posted AIP eligible for reports, analytics and ObR linking.
- Approval also enforces the quarterly-plan guard: the plan must exist and sum to the annual amounts.

---

## 9. Fiscal years

- Exactly one row has `is_active = 1`. Unnamed reads/writes resolve to it.
- A **named** year must exist, or the answer is 422 — never a silent fallback to the active year.
- **Closing a year is a write freeze, not a visibility change.** `assert_fiscal_year_open()` is the
  single guard called by every year-scoped write (AIP create/edit/delete, review transitions,
  budget, obligation register, import commit, reset, carry-forward target). It answers **409**
  naming the year. Reads, reports, CSVs and the audit trail keep working.
- The **active year cannot be closed** — make another year active first.
- **Carrying forward** (`fiscal-carry-forward`, `fiscal.manage` = CPDC only): every *posted* AIP of
  a source year becomes a `DRAFT` in a target year — one per row — for that office to adjust. It is
  the one write that bypasses `store_save_entry()`; authority is the capability alone, the target
  year must exist and be open, and each draft is stored against its server-derived `office_code`.
  Titles, outputs, indicators, fund source, amounts and the quarterly plan travel; the schedule is
  re-based on the new year keeping month/day; approval, remarks, actuals and the obligation
  register stay behind. A code the target already holds is skipped, so a second carry adds nothing
  and an interrupted carry can be repeated. Uncarriable rows are reported with reasons
  (`carry_forward_skip_reasons()`).

---

## 10. What the application actually does

**AIP ledger** — guided, sectioned form with field-level errors, progress meter, pre-submission
summary, browser-kept draft (save/restore/discard), climate tagging, funding source, schedule,
MFO/indicators, CSV export and `.xlsx` export. Pagination, filters, conflict dialog on revision
mismatch, and a per-entry review thread.

**Review Inbox** — pending submissions for a reviewer (CPDC; the header also offers it to a holder
of `review.comment`), with approve / request changes / reject / comment and each entry's history.

**Executive Budget** — budget lines linked to posted AIPs; four amount categories; must be
same-year as the AIP it links to. Grouped like the workbook (Proposed / Actual / Changes).

**CPDO Obligation Register** — per-AIP appropriation indexes with `ADD`/`LESS` adjustments and
`OBRE` obligations, validated against both the adjusted appropriation and the AIP's approved
budget. An encoder's changes here are **not written directly**: they are queued for approval.

**Approval queue (two-phase writes)** — `approval_requests`. `approval.submit` (encoder) and
`approval.decide` (CPDC/Budget) are separate capabilities. Submission is validated by *replaying
the real write inside a transaction and rolling it back*, so the inbox can never hold an
un-applicable request. A decision is claimed with a guarded `UPDATE` so two deciders cannot both
act; if applying then fails, the claim is released and the request stays pending. A requester
cannot decide their own.

**ObR Requests** — standalone, AIP-linked obligation requests with payee, particulars, expense
line, amount, `PENDING → APPROVED/REJECTED → DISBURSED`. Pending, approved and disbursed amounts
are reserved against the line's allocation. CPDC/Budget decide; the requester (while pending) or
CPDC may withdraw (`obligation.request.delete` = encoders only).

**Reports** — six, all built from **posted** rows only, filtered to the year and the caller's office
scope, printable via `report.php`, each with a matching CSV:

| type | Title (current label) |
|---|---|
| `aip_register` | Annual Investment **Program** |
| `project_monitoring` | Project Monitoring |
| `exec_budget_recap` | Executive Budget Recap |
| `cpdo_obligation_register` | **Obligation Request** (label renamed; the `type` key is still `cpdo_obligation_register`) |
| `analytics_exceptions` | Analytics & Exceptions |
| `fiscal_comparison` | Fiscal Year Comparison — needs `compare` (a second year) and `group` (`office` or `funding_source`) |

**Analytics** — four exception kinds per posted PPA: `over_obligation`, `idle_funds`,
`unspent_progress` (financial vs physical gap ≥ 25 points), `spending_without_progress`.
City-wide holders of `view.analytics.all` may filter to one office; an encoder is confined to its
own and naming another is a 403.

**Bulk import** — preview-then-commit. CSV, plus the official `.xlsx` workbooks normalised to the
ledger's CSV shape (`import_xlsx_to_aip_csv`, `_to_budget_csv`, `_to_monitoring_csv`). The preview
lists every row with errors/warnings; the commit re-sends the file and the SHA-256 of the
normalised content so the rows written are the rows approved. Duplicate reference codes: skip by
default, or CPDC chooses via `aip.duplicate.override`. Tabs that cannot be mapped (alternate LDRRMF
plan, recap/history) are reported as skipped.

**Live updates** — the shell polls `api.php?action=events&since=…` every 4 seconds and fetches only
changed rows via `action=entries&ids=…`.

**Accounts** — `IT_ADMIN` creates/updates/deactivates/deletes accounts, issues 48-hour temporary
passwords, sets roles (which pin or clear the office), cannot delete itself, and cannot remove the
last active administrator. Deleting an account nulls its foreign keys so history survives.

**Administration landing** — an account with only administrative capabilities lands on
`adminLandingView` (Manage users / Open audit trail) instead of a program screen it cannot read.

---

## 11. HTTP API (the real action list, from `api.php`)

All in `api.php` (748 lines). JSON in/out. Writes require `X-CSRF-Token`. Unknown action → 404.
Every action except `me` / `change-password` is refused with 403 while `mustChangePassword` is set.

| Action | Method | Guard / notes |
|---|---|---|
| `login` | POST | returns user, CSRF, capabilities, offices, labels, years, pending count |
| `logout` | POST | destroys session, audits |
| `me` | GET | same envelope as `login`; works during a forced password change |
| `change-password` | POST | policy enforced server-side |
| `fiscal-years` | GET | `fiscal.select` — **IT_ADMIN is refused** |
| `fiscal-year-set` | POST | `fiscal.manage` (CPDC) |
| `fiscal-year-status` | POST | `fiscal.manage` — `OPEN` / `CLOSED` |
| `fiscal-carry-forward` | POST | `fiscal.manage` — `fromYear` → `toYear` |
| `ledger` | GET | `view.ledger`, scoped for encoders |
| `events` | GET | `view.ledger` — `since`, `limit` |
| `entries` | GET | `view.ledger` — `ids` |
| `entry` | GET | `view.ledger` |
| `review-history` | GET | `view.ledger` — thread for one entry |
| `audit` | GET / POST | GET: `view.audit`; POST records only `EXPORT_CSV` / `EXPORT_XLSX` |
| `budgets` | GET | `view.budget` |
| `ppa-budget-totals` | GET | `view.ppa.budget` |
| `cpdo-registers` | GET | `view.obligations` |
| `obligation-requests` | GET | `view.obligations` |
| `analytics` | GET | `view.analytics` |
| `report-data`, `report-csv` | GET | `view.reports` — `type`, `year`, `office`, and for comparison `compare`, `group` |
| `approvals` | GET | `view.approvals` (deciders see all, others their own) |
| `approval-decide` | POST | `approval.decide` |
| `entry-save` | POST | `aip.create` / `aip.edit` (+ office), `baseRevision`, optional `fiscalYear` |
| `entry-status` | POST | `aip.submit` / `aip.review` per transition |
| `review-decide` | POST | `aip.review`, or `review.comment` for `comment` |
| `entry-delete` | POST | `aip.delete.entry` (CPDC) |
| `clear-active-aips` | POST | `aip.delete` (CPDC) — **message still says "Only IT administrators"**, stale copy |
| `clear-active-budgets` | POST | `budget.delete.bulk` (BUDGET_ADMIN) — same stale message |
| `cpdo-register` | POST | `obligation.write`; direct for deciders, queued for encoders |
| `obligation-request` | POST | `obligation.request.create` |
| `obligation-request-status` | POST | `obligation.request.decide` — approve / reject / disburse |
| `obligation-request-delete` | POST | `obligation.request.delete` — withdraw |
| `budget-save` / `budget-delete` | POST | `budget.write`; direct for deciders, queued for encoders |
| `import-validate` / `import-commit` | POST | `kind` = `aip` / `budget` / `monitoring`, plus `csv`, `hash`; `alreadyApproved` needs `aip.review`; `duplicateMode` needs `aip.duplicate.override` |
| `users` | GET / POST | `manage.users` |
| `user-update`, `user-delete` | POST | `manage.users` |
| `reset` | — | **removed from the web API.** See below. |

**System reset is CLI-only** (`tools/reset.php`, 2,456 B):

```bash
AIP_ALLOW_RESET=1 /opt/lampp/bin/php tools/reset.php <username> [fiscal-year]
```

It refuses without `AIP_ALLOW_RESET=1`, refuses over HTTP, is scoped to one fiscal year, is
refused while budget entries are linked to AIPs, is refused for a closed year, and records the
named operator in the audit row.

---

## 12. Front end

`app.html` — **1,777 lines / 157,751 bytes**, markup only, **seven** view sections:

| Section id | Screen |
|---|---|
| `adminLandingView` | System administration landing (users + audit), shown when the account has no program capability |
| `roleDashboardView` | Budget Dashboard / Monitoring Dashboard (role-dependent) |
| `cpdoDashboardView` | Obligation Request: registers, register detail, ObR list |
| `ledgerDashboardView` | The AIP register and form (default visible `div`) |
| `reviewInboxView` | Review Inbox |
| `reportsView` | Reports hub |
| `analyticsView` | Analytics & exceptions |

Navigation is **data** (`assets/js/navigation.js: NAV_GROUPS`, pure). Four sections — **Review
Inbox**, **Plans & Registers**, **Finance & Reports**, **Management** — each item declaring what
unlocks it (`allOf` / `anyOf` / `roles`), its `view`, icon and description.

| Section | Items | Unlocked by |
|---|---|---|
| Review Inbox (`direct`) | `reviewInbox` | `anyOf: aip.review, review.comment` |
| Plans & Registers | `ledger` → view `ledger` | `allOf: view.ledger` |
| | `obligation` → view `obligation` | `allOf: view.obligations`; shows "Read-only" without `obligation.write` |
| Finance & Reports | `budget` → view `role` | `allOf: view.budget` **or** role `MONITORING`; labelled "Monitoring Dashboard" for MONITORING |
| | `approvals` (dialog) | `allOf: view.approvals` |
| | `reports` → view `reports` | `allOf: view.reports` |
| | `analytics` → view `analytics` | `allOf: view.analytics` |
| Management | `users` (dialog) | `allOf: manage.users` |
| | `import` (dialog) | `anyOf: import.aip, import.budget, import.monitoring` |
| | `audit` (dialog) | `allOf: view.audit` |

Resulting header per role (verified by `tests/js/navigation.test.mjs`):

- **IT_ADMIN** → Management only: `users`, `audit`.
- **CPDC_ADMIN** → Review Inbox · `ledger`, `obligation` · `budget`, `approvals`, `reports`,
  `analytics` · `import`.
- **BUDGET_ADMIN** → `ledger`, `obligation` · `budget`, `approvals`, `reports`, `analytics` · `import`.
- **ENCODER** → `ledger`, `obligation` · `approvals`, `analytics` (no Management section).
- **MONITORING** → `ledger`, `obligation` · `budget` ("Monitoring Dashboard"), `reports`,
  `analytics` · `import`, `audit`.

`headerNavigation()` drops items the account lacks and drops a section whose items all vanish.
`setDashboardView()` (`main.js:1436`) computes the allowed view set from capabilities and falls back
to the first allowed one, or `admin`.

Modules (`assets/js`, 16 files):

| File | Lines | Responsibility |
|---|---:|---|
| `main.js` | 5,965 | all application behaviour, view switching, forms, dispatch (`AIP_ACTIONS` at line 5,817) |
| `navigation.js` | 211 | the header catalogue (pure) |
| `review.js` | 162 | labels, transitions, progress meter (pure) |
| `budget.js` | 132 | quarterly plan rules (pure) |
| `reports.js` | 84 | report catalogue and value formatting (pure) |
| `ledger.js` | 83 | entry fields, totals, filter rules (pure) |
| `session.js` | 61 | capability reads, `officeOwnsRow`, `aipEntryOfficeOptions`, `fiscalYearLocked`, year ordering |
| `csv.js` | 59 | CSV helpers (pure) |
| `ui.js` | 44 | modal / notification / inline-error helpers |
| `tailwind-config.js` | 36 | CDN theme |
| `password.js` | 34 | password-change view |
| `login.js` | 34 | sign-in page |
| `api.js` | 32 | fetch wrapper: CSRF, query string, 401 → `onUnauthorized` |
| `format.js` | 24 | formatting (pure) |
| `audit.js` | 21 | audit-trail filtering |
| `report.js` | 6 | report page |

Loaded as `<script type="module" src="assets/js/main.js?v=17">` (the `?v=17` cache-buster matters
when you change JS and the browser serves a stale copy).

CSS: `assets/css/app.css` (175 lines), `ui.css` (112), `report.css` (221) — **not**
`assets/js/app.css` as the old README claims.

**No inline event handlers anywhere** (the CSP forbids them, and `tests/js/action-wiring.test.mjs`
enforces it). Every control carries `data-action`, `data-input`, `data-change` or `data-submit`,
routed by four delegated listeners in `main.js`, which look the name up in `AIP_ACTIONS`:

- `data-arg` → handler receives that literal (parsed to bool/number when it looks like one)
- `data-arg-from="x"` → handler receives `element.dataset.x`
- `data-submit` → handler receives `(event, element)`
- otherwise → handler receives `(element, event)`

---

## 13. Security posture (as implemented)

- Session cookie `AIPLEDGERSESS`: `HttpOnly`, `SameSite=Lax`, `Secure` only when TLS is actually in
  front; strict mode; idle 8 h / absolute 12 h enforced server-side; id regenerated on sign-in and
  password change.
- `password_hash` / `password_verify`; failed lookups still cost a hash; failures are generic.
- Throttling: 5 failures per username+IP in 15 minutes → 429 with `Retry-After`.
- Password policy: 12+ chars, upper, lower, digit, symbol, not the username. Temporary passwords
  expire after 48 h. Forced change is enforced by the server, not the dialog.
- CSRF: `X-CSRF-Token` compared with `hash_equals` on every POST; mismatch → 401.
- Request ceiling 8 MiB (`AIP_MAX_REQUEST_BYTES`) refused with 413 before the body is read.
- Headers: `nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`, restrictive
  `Permissions-Policy`, `Cross-Origin-Opener-Policy: same-origin`, HSTS only over TLS; HTML pages
  get a CSP with `default-src 'self'`, `object-src 'none'`, `frame-ancestors 'none'`.
  **CSP exception:** `script-src` allows `'unsafe-eval'` and the Tailwind CDN — the price of no
  build step. `AIP_CSP_EXTRA_SCRIPT` can add hosts.
- Every read/write is re-authorised server-side; office and year are resolved server-side;
  `updatedAt` is server-stamped; revisions are server-owned.
- Audit trail covers sign-in/out, password changes, account changes, every write, imports, review
  decisions, approval requests/decisions and CSV/XLSX exports.
- Accepted gaps (in `docs/hardening.md`, still true): no TLS provisioning, no MFA/SSO, no file
  uploads, CSRF token per session (not per request), throttling only on sign-in, approval queue has
  no withdrawal/expiry, carry-forward is whole-year, and "Add New" files into the **active** year
  even when an older year is on screen.

---

## 14. Tests — current, measured results

| Gate | Command | Result (19 Nov 2026) |
|---|---|---|
| PHP syntax | `for f in *.php tests/*.php tools/*.php; do /opt/lampp/bin/php -l $f; done` | **26/26 clean** |
| PHP domain tests | `/opt/lampp/bin/php tests/run.php` | **111/111 pass**, 986 assertions, 30.4 ms |
| PHP DB tests | `/opt/lampp/bin/php tests/ref_codes.php` | **7/7 pass** (all work rolled back; DB unchanged) |
| JS module + wiring tests | `node --test "tests/js/*.test.mjs"` | **74/74 pass**, 0 fail, 542 ms |
| HTTP smoke | `AIP_BASE=… bash tests/smoke.sh` | **broken** — 301 checks written for retired roles (§16A) |
| Browser E2E | `node tests/browser.mjs` | **broken** — same, plus needs Firefox + a served install |

`tests/run.php` is deliberately **connection-free** (it requires bootstrap/import/analytics/
ledger_store/carry_forward/approvals/reports but never opens PDO or a session). Tests that need a
database live in `tests/ref_codes.php` instead.

JS test files: `action-wiring.test.mjs` (240 lines, includes the frozen `AIP_ACTIONS`/capability
contracts), `workflow-modules.test.mjs` (372), `navigation.test.mjs` (212, holds the frozen
per-role capability map — **edit this whenever you edit the matrix**), `password.test.mjs` (79),
`pure-modules.test.mjs` (72), `audit.test.mjs` (27).

---

## 15. What changed since the 18 November snapshot

The previous `CURRENT_STATE.md` is obsolete in these specific, verified ways:

| Then (18 Nov) | Now (19 Nov) |
|---|---|
| Workspace `~/Desktop/AIP_ORG` | Workspace **`~/Desktop/AIP`** |
| `tests/run.php` 107/108 (1 failure) | **111/111** — the `import.monitoring` / IT_ADMIN contradiction is gone; the matrix was redesigned and the test suite grew |
| `node --test` 68/73 (5 failures) | **74/74** — the dead `onImportApprovalChange` hook is **now registered** (`main.js:5,886`) and the stale fixtures were repaired |
| `permissions.php` full-matrix incl. IT_ADMIN everywhere | **IT_ADMIN stripped to `manage.users` + `view.users` + `view.audit`**; `fiscal.manage` is CPDC-only; `aip.review`/`aip.delete*`/`aip.remarks`/`review.comment` are CPDC-only; `budget.delete.bulk` is BUDGET_ADMIN; new `aip.duplicate.override`; `reset.system` removed |
| `users` 0 rows | **1** — `it_admin` seeded 2026-11-18 15:06:35, still `must_change_password = 1`, never signed in |
| 12 tables, `ledger_entry_data` JSON with `CHECK json_valid` | **14 tables** incl. `aip_ref_counters`; the column is **LONGTEXT** on this install |
| `reset` web action in the API | **removed**; `tools/reset.php` CLI instead |
| Six view sections | **Seven** (`adminLandingView` added) |
| Labels: "Annual Investment", "CPDO Obligation Register" | Labels renamed to "Annual Investment **Program**" and "**Obligation Request**" (report *type keys* unchanged) — see `docs/rename-inventory.md` |
| `main.js` 5,908 lines, `app.html` 1,753 | `main.js` **5,965**, `app.html` **1,777** |
| 23 PHP files | **26** (`tests/ref_codes.php`, `tools/reset.php`, plus the existing set) |
| — | `docs/rename-inventory.md` added (label/identifier inventory + P0 verification notes) |

Nothing else about the architecture changed: same request flow, same JSON AIP record, same
optimistic locking, same event feed, same report catalogue.

---

## 16. Open problems (all verified today)

### A. Structural — the two HTTP/browser gates cannot run (largest outstanding item)

`tests/smoke.sh` inserts its throwaway accounts directly into `users` with the **retired seven-role
vocabulary**:

```
tests/smoke.sh:201  role "ADMIN"           (aip_smoke)
                   :202  "ADMIN"           (aip_smoke_forced)
                   :203  "ADMIN"           (aip_smoke_expired)
                   :204  "ENCODER"         (aip_smoke_encoder)   ← valid
                   :205  "OFFICE_ENCODER"  (aip_smoke_office_encoder)
                   :206  "OFFICE_ADMIN"    (aip_smoke_office_admin)
                   :207  "APPROVER"        (aip_smoke_approver)
                   :208  "MONITOR"         (aip_smoke_monitor)
                   :209  "AUDITOR"         (aip_smoke_auditor)
```

`users.role` is `ENUM('ENCODER','CPDC_ADMIN','BUDGET_ADMIN','MONITORING','IT_ADMIN')`, so those
inserts fail (or silently truncate to `''` under non-strict SQL mode), and the ~301 assertions that
follow are written against capabilities those roles no longer have. `tests/browser.mjs` has the
same problem (it creates an account with the retired `ADMIN` role) plus needs Firefox and a served
install. `docs/rename-inventory.md` records that this was **deliberately left unfixed** in P0
because blindly patching 301 assertions against a different role model would weaken the gate.

Fixing this means rewriting both gates for the five-role model (IT_ADMIN no longer reads the
program; CPDC owns review/fiscal; BUDGET owns the queue). It is a real, self-contained task.

### B. Deployment — the app is not installed in Apache

Evidence: `/opt/lampp/htdocs` holds only XAMPP's dashboard; `http://localhost/AIP/` → 404; nothing
listens on 8080/8000. The app has been proven to work under `php -S` (§2), so this is purely a
serving/alias problem.

```bash
# 1. No admin rights needed — PHP's built-in server (verified working today):
/opt/lampp/bin/php -S 127.0.0.1:8080 -t /home/tyler/Desktop/AIP
#    then open http://127.0.0.1:8080/  (redirects to login.php)

# 2. Proper XAMPP install (needs admin rights; do not run as a normal user):
sudo ln -s /home/tyler/Desktop/AIP /opt/lampp/htdocs/AIP
#    then open http://localhost/AIP/
```

Note: `php -S` is single-threaded per request; the 4-second event polling in the shell is fine for
one operator but a real multi-user load should go through Apache.

### C. First sign-in — one account, forced password change

`users` holds exactly `it_admin` / `admin12345` with `must_change_password = 1` and
`last_login_at = NULL`. Sign in once and set a real password; the server refuses every other action
until you do. `setup.php` is already self-closed (302) because a user exists; re-open deliberately
with `AIP_SETUP_ALLOWED=1`. Then create real accounts through the Users dialog (IT_ADMIN), assigning
ENCODER accounts an office and leaving MONITORING/administrators without one.

### D. Real (small) copy bug — stale "Only IT administrators" messages

Three guards were re-assigned to other roles but their messages were not updated:

| Site | Message | Actually requires |
|---|---|---|
| `api.php:268` | "Budget dashboard access is restricted to CPDC, Budget, and IT administrators." | `view.budget` = CPDC + BUDGET (IT is excluded) |
| `api.php:495` | "Only IT administrators can clear AIP ledger entries." | `aip.delete` = CPDC |
| `api.php:506` | "Only IT administrators can clear all Executive Budget entries." | `budget.delete.bulk` = BUDGET_ADMIN |
| `ledger_store.php:984` | same budget message | `budget.delete.bulk` = BUDGET_ADMIN |

Effect is user-facing only (the guard is correct); an IT administrator reading it will believe they
have access they do not have. This is the only known stale string of consequence, and
`tests/js/navigation.test.mjs` does not check message text.

### E. Documentation drift (why this file exists)

`README.md` (425 lines) and `docs/hardening.md` (20,362 B) still describe superseded design:

| Doc claim | Reality |
|---|---|
| Seven roles: `ENCODER_CHO`, `ENCODER_CEO`, `OFFICE_ADMIN`, `APPROVER`, `MONITOR`, `AUDITOR`, `ADMIN` | Five roles: `ENCODER` (+ independent `office_code`), `CPDC_ADMIN`, `BUDGET_ADMIN`, `MONITORING`, `IT_ADMIN` |
| IT_ADMIN has city-wide program authority, `fiscal.manage`, deletion | IT_ADMIN is administration-only (users + audit). CPDC owns review/fiscal/deletion |
| `fiscal.manage` is IT_ADMIN only | CPDC_ADMIN only |
| Navigaton sections: Workspace / Plans & Registers / Finance & Reports / Management | Review Inbox / Plans & Registers / Finance & Reports / Management |
| SQL file is `aip_ledger.sql` | `annual_investment_program_ledger.sql` |
| Stylesheet is `assets/js/app.css` | `assets/css/app.css` (+ `ui.css`, `report.css`) |
| "Required fields (title, office, expected outputs)" only | plus funding source and both schedule dates |
| Office matching "exact then containment" | also alias table, code matching and a `/ , & and` split |
| `reset` endpoint listed in the API | removed; CLI only |
| Six view sections | seven (`adminLandingView`) |

`docs/rename-inventory.md` is accurate but is a **P0 point-in-time document** (line numbers from an
older commit); treat its line references as approximate.

### F. Housekeeping / traps

- **There is no git repository here** (`git status` → "not a git repository"). No `.git`, no
  `.gitignore` at the project root. There is no version-control safety net: nothing can be
  `git checkout`-ed back. If you are about to make a risky change, copy the file first.
- `~$AIP-2026.1 (1).csv` (165 B) — an Excel lock file, binary junk, delete on sight.
- `aip_role_based_ledger_system.html` (13 lines) — a 385-byte meta-refresh stub to `app.html`;
  harmless legacy.
- `dashboard_events`, `dashboard_peers` — legacy empty tables, unused by any code path.
- `users.office` (VARCHAR 160) — legacy column still present and in the SQL dump; the code never
  reads it, and `schema.php` does not drop it.
- `config.local.php` is present and holds `DATABASE_USER = root` with an **empty password**. Correct
  for local XAMPP; must not travel to a real deployment. It takes precedence over `AIP_DB_*` env vars.
- `.freebuff/project-id` is Freebuff's own marker — do not treat it as app config.
- `main.js` is served with `?v=17`; bump it when changing JS or a browser may keep the old module.
- `tests/js/navigation.test.mjs` hard-codes the per-role capability map. Changing
  `permissions.php` without changing that file turns a green suite red — that is deliberate, and
  the fix is to update both together.
- The SQL dump's `users` table has no `AUTO_INCREMENT` in its `CREATE` (added by a trailing
  `ALTER`), so it must be imported whole rather than table-by-table.
- The 4 `audit_logs` rows are probe leftovers, not real activity; do not treat them as evidence
  that a human has used the system.

---

## 17. Getting to a working install (exact steps)

```bash
# 0. Sanity: the code is green as-is
cd /home/tyler/Desktop/AIP
/opt/lampp/bin/php tests/run.php            # 111/111
node --test "tests/js/*.test.mjs"           # 74/74
/opt/lampp/bin/php tests/ref_codes.php      # 7/7 (needs MySQL)

# 1. Serve the app (no sudo):
/opt/lampp/bin/php -S 127.0.0.1:8080 -t /home/tyler/Desktop/AIP

# 2. Open http://127.0.0.1:8080/  → redirects to login.php
#    Sign in as it_admin / admin12345 and set a real password when prompted.
#    (Schema, 29 offices, and FY 2026 are already in place; migrate is a no-op but safe:
#     /opt/lampp/bin/php migrate.php)

# 3. Create real accounts (Users dialog, IT_ADMIN):
#    assign ENCODER accounts their office; leave MONITORING and administrators without one.
#    CPDC_ADMIN and BUDGET_ADMIN carry no office requirement for authoring scope.

# 4. Exercise it: create an AIP as an encoder, submit, approve as CPDC, then open Reports.
```

Notes:

- Database credentials come from `config.local.php` (present, `root`/empty) or
  `AIP_DB_HOST` / `AIP_DB_NAME` / `AIP_DB_USER` / `AIP_DB_PASSWORD`; the local file wins.
- `reset` stays disabled unless `AIP_ALLOW_RESET=1` is set on the server, and is CLI-only.
- If a table ever reports `Table '…' doesn't exist in engine`, run `php migrate.php` — it recreates
  a missing table, but rows in an unattachable tablespace are not recoverable through the server.

---

## 18. File map (line counts measured today)

```
api.php                    748   HTTP router: session, guards, dispatch, JSON, error mapping
bootstrap.php              269   config boot, session policy, CSP/security headers, CSRF,
                                 audit + ledger-event helpers
config.php                  53   env/local-file database configuration
config.local.php             8   local overrides (root, no password) — local only
exceptions.php              41   ValidationException (status), ConflictException (current row)
validation.php             398   AIP field rules, roles, statuses, funding sources, fiscal vocabulary (pure)
permissions.php            192   THE 35-capability matrix + office rule + client capability map
offices.php                209   canonical 29 offices, aliases, title→code resolution (pure)
fiscal.php                 234   fiscal_years, active year, open/closed guard, carry targets
reviews.php                129   review vocabulary, decisions, immutable thread
ledger_store.php         2,400   every DB read/write, row authority, audit, feed, carry-forward,
                                 bulk clear, import commit, login/password/accounts
approvals.php              287   queued writes: submit, decide, replay, dry-run validation
reports.php                669   six reports built from posted rows (pure)
analytics.php              259   four exception rules (pure)
import.php               1,877   CSV parsing, .xlsx → ledger CSV normalisation, row validation
carry_forward.php          177   what a carried draft takes and leaves (pure)
schema.php                 665   idempotent migration + DDL + default admin seed
setup.php                  228   one-time web setup (self-closing; currently closed)
migrate.php                 60   CLI migration
index.php / login.php / app.php / report.php   page entry points
app.html                 1,777   the shell (markup only, 157,751 bytes)
assets/js/main.js        5,965   application behaviour + action dispatch (AIP_ACTIONS at 5,817)
assets/js/*.js                  api, session, navigation, ledger, review, budget, reports,
                                 format, csv, ui, audit, password, report, login, tailwind-config
assets/css/{app,ui,report}.css   175 / 112 / 221 lines
images/                          favicon set, apple-touch-icon, logo.png
site.webmanifest                 PWA manifest ("OCPDC PPA Tracker", #1c2a4a)
tests/run.php                   111 domain tests, no database required
tests/ref_codes.php             7 DB-backed reference-code checks (rolled back)
tests/js/*.test.mjs             74 pure-module + static-wiring tests (6 files)
tests/smoke.sh                  301 HTTP checks — BROKEN (retired roles)
tests/browser.mjs               195 real-browser checks over WebDriver BiDi — BROKEN (retired roles)
tools/reset.php                 CLI-only system reset (AIP_ALLOW_RESET=1, named operator)
docs/hardening.md               security posture (partly stale)
docs/rename-inventory.md        label/identifier inventory + P0 verification notes
annual_investment_program_ledger.sql   schema dump (offline reference)
plan.md                         the original "Form-First GovPlan" completion plan
README.md                       install/feature documentation (partly stale)
CURRENT_STATE.md                this file
~$AIP-2026.1 (1).csv            junk Excel lock file
```

---

## 19. One-paragraph summary

A no-build PHP 8 / MySQL AIP ledger for the Laoag city government whose authority lives in a single
capability matrix (35 capabilities over five roles) plus a per-row office code; AIPs are stored as
validated JSON in a year-scoped, revision-locked table; encoders author only for their own office
and submit into a `DRAFT → PENDING → POSTED` review thread with required reasons and an immutable
event log, while their budget and obligation-register edits queue for CPDC/Budget to apply; CPDC
alone reviews, deletes, manages fiscal years and carries a finished year forward (a closed year
freezes writes, not reads); six posted-only reports and four analytics exceptions read the result;
and IT_ADMIN now administers accounts and the audit trail only. **As of 19 November 2026 the code
is fully green** — 26/26 PHP files lint clean, 111/111 domain tests, 74/74 JS tests, 7/7 DB checks —
and the app has been proven to serve correctly under `php -S`. What remains is operational: Apache
still serves none of it (the folder is outside `/opt/lampp/htdocs`), the single seeded `it_admin`
account has never signed in and must change its password, the two HTTP/browser gates still speak
the retired seven-role vocabulary and cannot run, and a handful of guard messages still claim
"Only IT administrators" where the matrix now says CPDC or Budget. There is no git repository, so
nothing here is version-controlled.
