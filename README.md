# OCPDC PPA Tracker — AIP Role-Based Ledger

An Annual Investment Program (AIP) ledger for the City Government of Laoag. It keeps the
PPA/AIP encoding system, climate tagging, the quarterly budget plan and the CPDO obligation
register, and wraps them in a role-based review workflow (DRAFT → PENDING → POSTED, plus
CHANGES_REQUESTED and REJECTED) with a full audit trail. Everything is scoped to a fiscal year,
and every report is built from posted records in the selected year -- or, for the fiscal-year
comparison, from two.

Two rules shape who may do what. Roles decide the *kind* of work an account can do, and an
**office assignment** decides *whose* AIP entries an encoder can touch. The two encoder roles
submit obligation requests to the approval queue; the budget administrator decides them.

The application is a PHP + MySQL backend with a no-build front end: plain ES modules served as
static files, styled with the Tailwind Play CDN. There is no Node/npm build step and no
framework to install.

---

## Requirements

| Component | Version | Notes |
|---|---|---|
| PHP | 8.1+ | needs `pdo_mysql`, `json`, and `simplexml`; `zip` enables Excel workbook imports, with `phar` ZIP support and `zlib` as a fallback |
| MySQL / MariaDB | 5.7+ / 10.4+ | InnoDB, `utf8mb4` |
| Browser | any current Chromium/Firefox/Safari | ES modules, `fetch` |

Nothing else. XAMPP on Windows is the reference setup (`C:\xampp\htdocs\AIP`).

---

## Install

1. Copy this directory into the web root, for example `C:\xampp\htdocs\AIP`.
2. Start Apache and MySQL.
3. Either open **`setup.php`** once in a browser, or run the migration by hand:

   ```bash
   php migrate.php
   ```

   `setup.php` creates the database `annual_investment_program_ledger`, the tables, and a
   default IT administrator (`it_admin` / `admin12345`) that must change its password on first
   sign-in. It closes itself as soon as an account exists.
4. Browse to `http://localhost/AIP/` and sign in. `index.php` routes to `login.php` or
   `app.php` depending on the session.

> With a fresh install, sign in as `it_admin` / `admin12345` and set a real password when the
> change-password dialog appears. The server refuses every other action until you do.

### Configuration

Nothing has to be edited for a stock XAMPP install. For anything else, config.php reads the
environment, and `config.local.php` (untracked) may define the same constants directly. The local
file takes precedence over environment variables, which is useful when Apache has inherited
`AIP_DB_*` settings for another application:

| Variable | Default | Meaning |
|---|---|---|
| `AIP_DB_HOST` | `127.0.0.1` | database host |
| `AIP_DB_NAME` | `annual_investment_program_ledger` | database name |
| `AIP_DB_USER` | `root` | database user |
| `AIP_DB_PASSWORD` | *(empty)* | database password |
| `AIP_DEBUG` | `0` | `1` enables verbose diagnostics |
| `AIP_SESSION_IDLE_SECONDS` | `28800` | idle timeout (8 h) |
| `AIP_SESSION_MAX_SECONDS` | `43200` | absolute session lifetime (12 h) |
| `AIP_MAX_REQUEST_BYTES` | `8388608` | request body ceiling (8 MiB) |
| `AIP_CSP_EXTRA_SCRIPT` | *(empty)* | extra `script-src` hosts, e.g. ` https://host` |
| `AIP_SETUP_ALLOWED` | *(empty)* | set to `1` to re-open `setup.php` deliberately |
| `AIP_ALLOW_RESET` | *(empty)* | set to `1` to enable the `reset` endpoint; refused (403) otherwise |

---

## Roles

Every account carries a role and, where the work is departmental, an **office assignment**:
example

| Role | Office | Can do |
|---|---|---|
| **ENCODER_CHO** | City Health Office (`OCHO`) | Create/edit and submit AIPs for its assigned office; create, track and withdraw its own ObR requests; office-scoped analytics |
| **ENCODER_CEO** | City Engineer's Office (`OCE`) | Create/edit and submit AIPs for its assigned office; create, track and withdraw its own ObR requests; office-scoped analytics |
| **CPDC_ADMIN** | Planning and Development Office (`CPDO`) | City-wide AIP planning/review; review ObR requests; maintain allocations and analytics |
| **BUDGET_ADMIN** | Budget Office (`OCBO`) | Maintain budget and quarterly plans; review, approve/reject and mark ObR requests disbursed |
| **MONITORING** | City-wide | Read-only oversight and analytics; record performance and review the audit trail |
| **IT_ADMIN** | City-wide | User administration, audit trail, fiscal-year administration, performance oversight, reset when enabled |

The two encoders are confined to their assigned offices for AIP authoring and analytics. CPDC,
Budget and IT administrators have city-wide oversight. Account administration and destructive
system operations are restricted to IT_ADMIN; audit-trail access belongs to MONITORING and
IT_ADMIN. All capabilities are enforced on the server; the browser role matrix only controls
presentation.

The **ObR Requests** panel is a persistent workflow separate from the CPDO appropriation register.
Requests link to a posted AIP and expense line, and the server reserves pending, approved and
disbursed amounts against that line's allocation. CPDC, Budget and IT administrators review requests;
only the requester (while pending) or IT_ADMIN can withdraw them. ObR data remains scoped to the
fiscal year and encoder's assigned office.

IT administrators manage accounts from the **Users** dialog: create an account and set its role
(the role matrix assigns or locks its office), activate/deactivate, or issue a temporary password
(which expires after 48 hours and must be replaced at first sign-in). Accounts can also be
permanently deleted; the administrator must confirm, cannot delete their own account, and cannot
remove the last active administrator.
Existing ledger and audit records are retained. Department roles are pinned to their official
office, city-wide roles have no office assignment, and the server enforces both rules.

### The approval queue

Encoder changes to CPDO appropriation registers are queued in **Approvals**; authorized
administrators see the whole queue there and approve or reject them with a remark. A queued
request stores the payload and revision it was written against, so approval re-validates and
re-applies it through the same code path as a direct write. Standalone ObR requests have their
own linked-AIP workflow in the Obligation Register dashboard.

---

## What is in the app

- **AIP ledger** — the 15-field standard AIP record filled in through a guided form (saved
drafts, field-level errors, a progress meter and a pre-submission summary), climate-change
tagging, funding source, schedule, MFO/performance indicators, and the standard CSV export.
- **Fiscal years** — one active year that every form and view defaults to, with the fiscal-year
  picker for historical years and an administrator action that opens a year the ledger has never
  held. AIP reference codes are unique within a year, and budget/obligation links never cross
  years.
- **Closing a year** — an administrator closes a finished year and it becomes read-only. It stays
  listed, selectable, readable, reportable and exportable; every write into it (AIP, review
  transition, comment, budget, obligation register, import, reset) is refused by the store with a
  message naming the year, and the year is reopened when the freeze should be lifted. The active
  year cannot be closed, so "open next year's program, then close the finished one" is the order
  the ledger expects.
- **Carry a finished program forward** — an administrator carries a finished year's posted
  program into another fiscal year as drafts, one per posted AIP, for the office it belongs to to
  adjust instead of retyping it. The program travels (title, office, outputs, indicators, fund
  source, amounts and the quarterly plan, which must keep adding up to them) and the schedule is
  re-based on the new year keeping its month and day; the review state starts as DRAFT, and the
  approval, the remarks, the quarterly actuals and the obligation register stay with the year that
  produced them. A row the target year already holds keeps it, so carrying twice adds nothing and
  an interrupted carry is safe to repeat, and what could not be carried (a draft still on
  someone's desk, a row with no canonical office, a row that no longer validates) is reported
  with the reason rather than silently dropped. The target year must exist and be open, and the
  store refuses the whole act otherwise — the freeze covers a carry like every other write.
- **Review workflow** — DRAFT → PENDING → POSTED, with CHANGES_REQUESTED and REJECTED for a
  reviewer who asks for revisions or refuses; both require a reason. Encoders revise and resubmit
  without losing the thread. Server-owned revisions, an optimistic-concurrency conflict dialog,
  and an immutable, commented review history per entry.
- **Reports hub** — the AIP register, project monitoring, Executive Budget recap, CPDO
  obligation register and analytics/exceptions, each rendered as a printable page (browser
  print-to-PDF) with a matching CSV export, built only from posted records in the selected fiscal
  year and the reader's office scope.
- **Fiscal Year Comparison** — the program read across two years: posted totals per implementing
  office or per funding source, side by side, with the year-over-year change and its percentage.
  Beside the appropriation each entity also shows what it had **released**, what it had
  **obligated**, and its **utilization** (obligated over released) for each year, with the
  movement in each -- including utilization movement in percentage points, so a planner can see
  a year that released more but used less. The earlier year is always the base whichever order
  the pair is named in, an office or fund that posted in only one of the years still gets a row (a
  program appearing or disappearing is the largest change there is), and a percentage is left
  blank rather than infinite when the earlier year holds nothing to measure against -- the same
  rule applies to a utilization movement when either year released nothing. One report, two
  readings, so the same pair of years can never disagree with itself.
- **Quarterly budget plan and performance** — per-quarter PS/MOOE/FE/CO allocations that must
  sum to the annual category amounts before an AIP can be posted.
- **Executive Budget recap** — budget entries linked to posted AIPs, with its own CSV export.
- **CPDO obligation register** — account codes, adjustments (ADD/LESS) and OBRE obligations,
  validated against the adjusted appropriation and the approved AIP budget.
- **ObR Requests** — standalone, AIP-linked requests with payee, purpose, expense line, amount,
  pending/approved/rejected/disbursed statuses, live remaining-allocation checks and audit events.
- **Analytics & exceptions** — posted projects with over-obligation, idle funds, a
  financial/physical gap, and spending-without-progress flags, exportable to CSV. A city-wide
  reader may filter to a single office; an encoder is confined to its own
  department by the server, and the export names the scope it covers.
- **Bulk import** — preview every row (errors and warnings) before anything is written. CSV
  files and the official AIP `.xlsx` workbook are supported; the workbook is normalized before
  preview and commit. Blank AIP fields are kept blank; a blank AIP reference code is generated
  automatically. Standard CSV budget rows need a reference to a posted AIP. The FY 2026
  Executive Budget workbook also imports identifiable office object-expenditure lines as
  standalone, unlinked Executive Budget entries; unrecognized office names are retained under
  “Unassigned office” with their source name in the entry remarks. GAD and 20% Development Fund
  totals are mapped to MOOE as configured for this workbook. The alternate LDRRM plan, recap/history tabs, and
  unsupported sheets are reported as skipped to avoid duplicate or misleading entries. The
  commit re-sends the file and its SHA-256 so the rows you approved are the rows written.
- **Excel exports** — export the selected fiscal year's AIP matrix and the caller's visible ObR
  request list as `.xlsx` workbooks. The spreadsheet library loads only when an export is requested.
- **Live updates** — the client follows the `ledger_events` change feed every four seconds and
  fetches only the entries that moved, instead of re-downloading the whole ledger.
- **Office scoping** — each row's implementing office is resolved to a code from the official
  FY 2026 list, and that code is what limits who may edit the row. An unchecked control in the
  browser never grants anything: the server re-checks every write.
- **Approval queue** — encoder-submitted obligation-register changes are queued and applied only
  when an authorized administrator approves them, with the revision they were written against.
- **One header, assembled from a catalogue** — the top bar holds the brand and the fiscal-year
  picker on the left, the account's sections in the center, and the theme control and the account
  menu on the right. What the sections *are* is data (`assets/js/navigation.js`): each item declares
  the capability that unlocks it, the section it belongs in, its icon and its description, and the
  shell renders only the items the account may open — so a role that is not permitted an item
  never sees it, and a section with nothing left is dropped rather than shown empty. The sections
  are dropdown menus (Workspace, Plans & Registers, Finance & Reports, Management), the account
  menu carries the signed-in name, role badge, office, change-password and sign-out, and below the
  row's width the same items move into a hamburger drawer. Opening a year, closing or reopening
  one, making one active and carrying a finished program forward left the header for the fiscal
  year dialog, so the bar is a single, uncluttered row.
- **Audit trail** — sign-in/out, password changes, account changes, every write, imports,
  review decisions, approval requests and decisions, and CSV exports, searchable in-app and via
  `api.php?action=audit`.

---

## HTTP API

All endpoints live in `api.php` and answer JSON. Writes require the `X-CSRF-Token` header
returned by `login` / `me`.

| Method | `action` | Notes |
|---|---|---|
| POST | `login` | username + password; returns user + CSRF token |
| GET | `me` | current session user + CSRF token |

The session envelope (`login` and `me`) also carries `capabilities` (the role→capability map the
shell renders from), `offices` (the canonical list for the office picker), `roleLabels`,
`user.officeCode` and `pendingApprovals`.
| POST | `logout` | clears the session |
| POST | `change-password` | `currentPassword`, `newPassword` |
| GET | `ledger` | entries, audit logs, `lastEventId`; `year` selects the fiscal year (default: the active one) |
| GET | `events` | `since`, `limit` — the change feed |
| GET | `entries` | `ids` (comma-separated) — fetch only changed rows |
| GET | `entry` | `id` |
| GET | `audit` | audit log |
| GET | `users` / POST `users` / POST `user-update` | accounts (IT_ADMIN) |
| GET | `fiscal-years` | every year, newest first, with the active one flagged |
| POST | `fiscal-year-set` | IT_ADMIN: opens (creating it if new) and activates one year |
| POST | `fiscal-year-status` | IT_ADMIN: `year` + `status` (`OPEN` / `CLOSED`) — closing a year makes it read-only |
| POST | `fiscal-carry-forward` | IT_ADMIN: `fromYear` + `toYear` — the posted AIPs of `fromYear` become drafts in `toYear`, which must exist and be open; a code `toYear` already holds is skipped, so it is safe to repeat |
| GET | `review-history` | `id` — the immutable review thread for an entry |
| POST | `review-decide` | `id`, `decision` (`approve` / `request_changes` / `reject` / `comment`), `message`, `baseRevision` |
| GET | `report-data` | `type`, `year`, optional `office` — a report's metadata, columns, rows and totals |
| GET | `report-csv` | the same report as CSV |
| — | *comparison* | `type=fiscal_comparison` adds `compare` (the other year, required and different) and `group` (`office` — the default — or `funding_source`); every other report ignores both |
| POST | `entry-save` | create/update with `baseRevision` precondition and an optional `fiscalYear` |
| POST | `entry-status` | status transitions |
| POST | `entry-delete` | CPDC_ADMIN and IT_ADMIN: one AIP at a time; rows with linked budgets or ObR history must be resolved first |
| GET | `budgets` / POST `budget-save` / POST `budget-delete` | Executive Budget; individual budget deletion follows budget-write access |
| POST | `clear-active-aips` / POST `clear-active-budgets` | IT_ADMIN only; permanently removes all entries of the selected type in the active fiscal year |
| GET | `cpdo-registers` / POST `cpdo-register` | obligation register |
| GET | `obligation-requests` | ObR requests for the selected fiscal year; encoders receive only their office |
| POST | `obligation-request` | create an ObR against a posted AIP expense line, within remaining allocation |
| POST | `obligation-request-status` | BUDGET_ADMIN/IT_ADMIN: approve, reject with a reason, or mark approved as disbursed |
| POST | `obligation-request-delete` | withdraw a pending request (requester or IT_ADMIN) |
| GET | `analytics` | oversight roles; `office` limits it to one office (encoders are confined to their assigned offices) |
| GET | `approvals` | the queue: every pending request for a decider, its own requests for anyone else |
| POST | `approval-decide` | approve or reject a queued request with a remark |
| POST | `import-validate` / `import-commit` | bulk CSV import (CPDC_ADMIN or IT_ADMIN) |
| POST | `reset` | IT_ADMIN **and** `AIP_ALLOW_RESET=1`; blocked while budgets are linked |

---

## Tests

Four gates, all dependency-free:

```bash
php -l api.php && php -l ledger_store.php     # syntax on every PHP file
php tests/run.php                             # PHP domain tests (validation, import, analytics, reviews, fiscal years, ObR, reports, permissions, offices)
node --test "tests/js/*.test.mjs"             # JavaScript module tests (format, CSV, budget, ledger, review, reports, session, password policy, navigation, action wiring)
bash tests/smoke.sh                           # 301 HTTP checks against a running install
node tests/browser.mjs                        # 195 browser checks that sign in and drive the real UI
```

`tests/run.php` covers the rules that do not need a database: field validation, CSV import and
analytics (including the office scope it is limited to), the capability matrix, office-title
resolution, the field-level write rules, the password policy, the review lifecycle and its
transitions, the fiscal-year vocabulary and the migration that adopts existing rows into the
baseline year and that creates a table the install schema also creates, from the same definition
(the install and the upgrade are read side by side, so one cannot drift from the other), the
closed-year freeze (a structural check that every year-scoped write carries the guard and that the
reads do not), carrying a finished year's program forward (the fields that
travel and the ones left behind, the schedule re-basing, the posted-only rule, the same-code skip
that makes a second carry a no-op, and the rows that cannot be carried), and the report builder
(posted-only rows, year and office
totals, the two-year comparison -- both directions, both groupings, the rows for entities that
posted in only one of the years, its appropriation, released, obligated and utilization movement
with the dash rules for a rate that does not exist, the totals and its refusals -- and the CSV it
produces). Among them is a guard that the role list, its labels and
the SQL `ENUM`s in `aip_ledger.sql`, `setup.php` and `schema.php` still agree — the earlier build
let them drift, and MySQL (not in strict mode) stored an empty role instead of refusing it.

`tests/smoke.sh` invents throwaway accounts -- an administrator, one still holding a
never-replaced temporary password, one whose temporary password has expired, and one for each of
six other roles -- and then exercises authentication, CSRF, optimistic concurrency, the change
feed, the review flow (including a returned entry and its reason), the fiscal years it opens,
closes and puts back, carrying a closed year's posted program forward into an open one (the
drafts it creates and the actuals it leaves behind, the office that adjusts a draft, the second
carry that adds nothing, and the pair, the closed target and the unknown year it refuses), the
reports hub and its two-year comparison (including the printable page
and the CSV of the same pair), analytics and its office scope (both halves -- what a
city-wide reader may filter to and what a departmental account is confined to), the bulk import,
login throttling, the forced password change, sign-out and the per-role refusals. It deletes every
account and row it created, reopens the year it closed, and removes the fiscal year it opened. Point it elsewhere with
`AIP_BASE=... AIP_USER=... AIP_PASS=... bash tests/smoke.sh`.

`tests/js/navigation.test.mjs` proves the header is data: every route `headerNavigation()` can take
for any capability map or role, that an item is offered only when the account holds the capability
it names (or the role it is reserved for), that a section whose every item is withheld is dropped
rather than rendered empty, that a role's alternate label is used, that a register an account may
read but not write is labelled read-only, and that only a view item -- never a dialog -- can be the
section on screen. Because it is pure it needs no browser, and it is what lets a new role be added
by declaring capabilities rather than by editing the shell.

`tests/js/action-wiring.test.mjs` is a static check rather than a module test: it reads `app.html`
and `assets/js/main.js` and holds the shell to the dispatcher's call convention — the first
argument is a value on `data-arg` / `data-arg-from` controls, the event on a `data-submit`, and
the element otherwise, with the element always second. A control wired the other way round (an
id read off a button, a flag that is really an element) is caught here instead of failing
quietly in the browser, along with a hook naming a handler that does not exist, a mapped handler
no control is wired to, and a `data-arg-from` pointing at an attribute the element does not carry.

`tests/browser.mjs` is the only gate that uses the application the way a person does. It starts
a browser (Firefox, over WebDriver BiDi; no npm install and no build step), signs in with a
throwaway administrator, and drives the workflow end to end: the guided form and its progress
meter and pre-submission summary, the browser-kept draft (saved, restored across a reload,
discarded, and gone after the next one), the review loop (submit, a decision refused without a
reason, request changes, revise, resubmit, reject, revise again, the approval's quarterly-plan
guard, plan, approve), fiscal-year switching (open a year, switch between them, close one and watch a write be refused
with the year named, reopen it), carrying the finished year's posted program into the next year as
drafts and adjusting one of them through the form, a walk over every navigation control and modal,
and the deletion of everything it created. It also fails a read on purpose (stubbing one module's
answer with a 500) and holds the shell to the rule that a server fault is reported in place, with
the reason it gave, instead of being mistaken for a lost session and bouncing the signed-in user
back to the sign-in page -- the loop a missing table used to cause. On top of the behaviour it
holds the page to the two things no other gate can see: nothing was logged as an unhandled action,
and nothing threw. Point it elsewhere
with `AIP_BASE=... AIP_BROWSER=/path/to/firefox node tests/browser.mjs`; `AIP_BROWSER_HEADED=1`
shows the window, `AIP_KEEP=1` leaves the profile and logs behind, and a machine with no browser
exits 2 as a blocker rather than a failure.

See [docs/hardening.md](docs/hardening.md) for the security posture and what is deliberately
left out.

---

## Layout

```
api.php                  HTTP router (session, headers, dispatch, JSON)
bootstrap.php            config, session policy, security headers, shared helpers
ledger_store.php         every database read/write
fiscal.php               the fiscal_years table and the active-year rule (pure + SQL)
carry_forward.php        what a carried-forward draft is: the fields that travel, the schedule
                         re-basing, the skip rules (pure)
reviews.php              the review lifecycle vocabulary and the review_events thread
reports.php              the six reports, built from posted rows only (pure)
report.php               printable HTML page for one report
permissions.php          the capability matrix and the office-scope rule (pure)
offices.php              the canonical 29-office list and title→code resolution (pure)
approvals.php            the approval queue: submit, list, decide, apply
validation.php           field-level AIP/PPA rules (pure)
import.php               CSV parsing and row validation (pure)
analytics.php            exception analysis (pure)
schema.php               idempotent schema migration
config.php               environment-driven database configuration
setup.php                one-time database + first-admin creation
migrate.php              CLI schema migration
login.php                sign-in page
app.html                 application shell (markup only)
assets/css/app.css       app styles
assets/css/report.css    print stylesheet for the report pages
assets/js/main.js        application logic (ES module)
assets/js/api.js         the JSON API client (session, CSRF, errors)
assets/js/session.js     session, capability and fiscal-year state (pure)
assets/js/navigation.js  the header's sections and their items, as data (pure)
assets/js/ledger.js      entry fields, totals and filter rules (pure)
assets/js/review.js      review labels, transitions, validation and form progress (pure)
assets/js/budget.js      quarterly budget-plan rules (pure)
assets/js/reports.js     report catalogue and value formatting (pure)
assets/js/ui.js          modal, notification and inline-error helpers
assets/js/report.js      printable report page logic
assets/js/login.js       sign-in logic
assets/js/format.js      pure formatting helpers
assets/js/csv.js         pure CSV helpers
assets/js/tailwind-config.js
app.php                  serves app.html with the security headers applied
index.php                session-aware redirect between login and the app
tests/run.php            domain tests (no database needed)
tests/js/                pure-module tests for the browser helpers
tests/smoke.sh           end-to-end HTTP checks against a running install
```

## Troubleshooting

- **"The database schema is out of date"** — run `php migrate.php`.
- **A table cannot be opened** (`Table '...' doesn't exist in engine`) — InnoDB is holding a
  definition whose tablespace file it can no longer attach, which a crash mid-write can leave
  behind. The table reads as absent, so the module that uses it fails; `php migrate.php` recreates
  the empty table. The rows in the unusable file are not readable through the server, so restore a
  dump if they matter.
- **Signing in loops back to the sign-in page** — this was the shell treating *any* failed data
  load as a lost session, and it is fixed: a server fault is now reported inside the dashboard,
  naming the part that could not be loaded, and the session is left alone. If an old tab still
  loops, hard-reload it; then read the notice (and the browser console) for the real reason, which
  is usually the database entry above.
- **Setup page bounces to login** — accounts already exist. Set `AIP_SETUP_ALLOWED=1` to
  re-open it deliberately.
- **"Too many failed sign-in attempts"** — five failures per username/IP in fifteen minutes
  triggers a temporary lock; wait a few minutes.
- **Blank page after a change** — check the browser console; the CSP blocks inline scripts by
  design, so new markup must use `data-action` / `data-change` / `data-input` / `data-submit`.
- **A button does nothing, or the wrong thing happens** — the hook is wired to a handler that
  expects different arguments. A handler that reads a value must sit on a control carrying
  `data-arg` (a literal) or `data-arg-from` (the element's own data attribute), and a handler
  that reads the control itself must be wired with neither. Run
  `node --test tests/js/action-wiring.test.mjs` and it will name the control and the parameter.
- **An encoder cannot edit an AIP** — encoders are scoped to their fixed assigned office
  (OCHO for ENCODER_CHO, OCE for ENCODER_CEO); the server refuses access to other offices.
- **The Analytics view is empty for an encoder** — analytics is scoped the same way
  the ledger is: an encoder sees its assigned department's exceptions. City-wide oversight roles
  (CPDC_ADMIN, BUDGET_ADMIN, MONITORING and IT_ADMIN) see every office and may filter to one.
- **An AIP is refused with "Choose an implementing office from the official office list"** — the
  implementing office is not one of the canonical titles. Office matching is literal on purpose
  (the code it resolves to is what scopes the row's editor), so pick the official title in the
  office dropdown or fix the import file.
- **A legacy `users.office` column** — a database upgraded from the earlier prototype may still
  carry an `office` column on `users`. This build names every column explicitly and never reads
  it, so it is inert; `schema.php` and `aip_ledger.sql` both define the current table. Drop it
  by hand if you want the two to agree exactly.
