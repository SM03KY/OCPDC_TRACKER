# Hardening notes

What this build does about security, and what it deliberately does not do yet. The deployment
target for this phase is the LGU internal LAN, served by Apache from a single host.

---

## Threat model in one paragraph

The ledger is used by staff inside the LGU network. The realistic risks are: an ordinary user
reaching data or actions their role should not allow, a mistaken or malicious payload reaching
the database, a stolen or guessed password, a session that outlives the person at the keyboard,
and clickjacking or script injection through the served page. Everything below is aimed at
those, not at a hostile internet-facing deployment.

---

## Sessions

- The session cookie is named `AIPLEDGERSESS` and is `HttpOnly`, `SameSite=Lax`, path `/`,
  and marked `Secure` **only when TLS is actually in front** (`HTTPS`, `X-Forwarded-Proto`, or
  port 443). A plain-HTTP LAN install keeps working without silently losing the cookie.
- `session.use_strict_mode` and `session.use_only_cookies` are on, so an unknown session id is
  never adopted.
- An idle timeout (8 h) and an absolute lifetime (12 h) are enforced on every request inside
  `aip_start_session()`. Exceeding either destroys the session and regenerates the id.
- The session id is regenerated on sign-in and on password change.
- A failed read is **not** treated as a lost session. The shell signs out only when the server
  answers 401 (or a 403 whose message says the session ended); every other failure -- a 500, a
  dropped connection -- is reported in the dashboard, in the server's own words, with a reload
  control, and the shell stays usable. Treating any failed load as "signed out" caused a redirect
  loop: `login.php` saw a valid session and returned the browser to `app.php`, which failed to
  load its data, which sent it back again.

## Authentication

- Passwords are stored with `password_hash()` (`PASSWORD_DEFAULT`) and checked with
  `password_verify()`; a failed lookup still costs a hash comparison.
- **Login throttling** records attempts in `login_attempts`. Five failures for the same
  username *and* IP within fifteen minutes returns 429 with `Retry-After`. A successful sign-in
  clears that pair's failures.
- **Password policy** (12+ characters, upper case, lower case, a number, a symbol, not equal to
  the username) is enforced server-side on both self-service change and administrator-issued
  temporary passwords.
- **Temporary passwords expire** after 48 hours (`temp_password_expires_at`).
- **Forced password change is enforced by the server, not just the modal.** While
  `must_change_password` is set, only `me` and `change-password` are reachable; every other
  action answers 403 with `mustChangePassword: true`. The dialog itself can be dismissed -- a
  person may want to check the temporary password they were given -- but closing it leaves the
  requirement, and the shell says so rather than pretending the change was made.
- Signing out deletes the session and records a `LOGOUT` audit event. If the audit write fails
  the sign-out still completes and the response says so.

## Authorisation

- There is **one** capability matrix, in `permissions.php`, and it is the only place a role is
  compared. It replaced ~25 inline `$user['role'] === '...'` comparisons spread over `api.php`,
  `ledger_store.php` and the browser; two of those had already drifted from the database, which
  is how the front end came to offer controls the server refused.
- Three layers read the same matrix: the API guards each endpoint with `aip_require()`, the store
  layer guards row-level rules with `aip_can()`/`aip_role_allows()`, and the browser renders
  controls from the map `me`/`login` ships. Hiding a control is still presentation only — every
  write is re-checked server-side, so an unchecked box grants nothing.
- **Office scoping is the second half of the rule.** Rows carry an `office_code` derived
  server-side from the implementing office (never from client input), and the authoring
  capabilities `aip.create`, `aip.edit` and `aip.submit` are office-scoped; `aip.physical.performance`
  is office-scoped for Encoders while Monitoring remains city-wide. A department encoder therefore
  cannot touch another department's AIP even though its role permits authoring in general.
  Reassigning an existing row's implementing office is refused outright, and a row whose office
  cannot be resolved is repairable only by an administrator, who is the escape hatch for a row
  that would otherwise be permanently stuck.
- **Field-level authority.** `assert_entry_change_allowed()` maps each writable field to one
  capability (`budgetPlan` → `aip.plan`, `budgetPerformance` → `aip.performance`,
  `physicalPerformance` → `aip.physical.performance`, `adminRemarks` → `aip.remarks`, AIP content
  → `aip.edit`, …), so a role cannot write a field it does not own. A field with no rule is
  refused rather than silently writable. ENCODER may update physical performance only on posted
  AIPs in its assigned office; MONITORING may record both performance blocks on posted AIPs and
  nothing else. Review transitions are checked as transitions, not as field edits.
- **Encoder-submitted obligation writes are two-phase.** `approval.submit` and `approval.decide`
  are separate capabilities, and encoders hold only the first. A queued request stores
  the payload and the revision it was written against; approval re-validates and re-applies it
  through the same store functions as a direct write, so nothing reaches the database by a route
  a direct write could not, and a stale request conflicts instead of overwriting newer work. An
  already-decided request cannot be decided twice.
- Reads are scoped by capability: `budgets` to `view.budget`, `analytics` to `view.analytics`,
  `users` to `view.users`, and the approval queue to `view.approvals` (a decider sees every
  request, everyone else only their own).
- **Analytics is scoped a second time, by office.** `view.analytics.all` is the city-wide scope and
  only the oversight roles hold it; without it the account is confined to its own department, and
  the confinement is applied to the entries before the report is built, so the KPIs are as narrow
  as the rows. The `office` parameter can only ever narrow what the caller may already see: naming
  another office is a 403, and `ALL` resolves to the caller's own scope rather than to everything.
  A departmental account with no office assigned is confined to nothing -- the answer is an empty,
  well-formed report, not a silent fall-back to the city-wide one.
- **The fiscal year is server-resolved, never client-trusted.** A read or write that names no
  year is answered with the one active year; a year that is named must already exist (422),
  because quietly answering with the active year would look like an empty program rather than a
  mistake. Only `fiscal.manage` (IT_ADMIN) may activate a year, and reference-code uniqueness and the
  budget/obligation links are enforced within a year, so two years can hold the same code and one
  year's budget cannot point at another year's AIP.
- **Closing a year is a write freeze, not a visibility change.** The closed year keeps its
  register, reports, CSV exports and audit trail, and its status is stored in `fiscal_years`.
  Every year-scoped write calls one guard -- `assert_fiscal_year_open()`, called from AIP create
  and edit, review transitions and comments, deletion, the budget, the obligation register, the
  import commit and the system reset -- so the rule holds for the API and for the approval queue
  (whose submission dry run and apply both reach the same store functions) rather than for the
  browser, which only says so first. The refusal is a 409 naming the year, and the active year
  cannot be closed, which keeps "active" and "writable" the same state. `tests/run.php` asserts
  the guard is present in each of those functions and absent from the reads.
- **Carrying a finished year forward is one administrative act, and it is guarded as one.**
  `fiscal-carry-forward` (`fiscal.manage`, IT_ADMIN only) turns the posted rows of one fiscal year
  into drafts in another. It is the one write that does not go through `store_save_entry()`:
  that path is office-scoped to the account's own department, so re-applying it per row would
  refuse every office the administrator is not assigned to, and the act is program-wide by
  nature. The authority is the capability, the target year must exist and pass the same
  `assert_fiscal_year_open()` guard as every other write, the source is only read (so a closed
  year -- the normal thing to carry from -- still works), and each draft is stored against the
  office code derived server-side from its implementing office, which is what lets that office's
  encoder edit it afterwards. A row that cannot be carried is skipped with its reason, never
  stored half-formed.
- **Review decisions are transitions with an author and a reason.** `aip.review` gates approve,
  request-changes and reject for CPDC administrators; request-changes and reject are refused
  without a message (422), and every decision or comment is appended to `review_events` with the
  actor, the prior and new status and the revision -- never edited or deleted. Reviewers have
  city-wide review authority by the role matrix. AIP approval does not wait for a quarterly plan;
  Budget administrators complete or adjust that plan after CPDC posts the AIP. Reports are built
  only from posted rows, filtered
  to the selected year and the caller's office scope before any total is summed.
  The fiscal-year comparison reads two years, and the office scope is applied to *each* of them,
  so a departmental reader cannot use the second year to see past its own department -- and the
  comparison is refused outright (422) when the other year is missing, unknown, or the same year
  as the one on screen rather than being answered with a report of no change.
- The last active administrator cannot be demoted or deactivated.
- A user account can be permanently deleted only by IT_ADMIN. The server refuses
  self-deletion and deletion of the last active administrator, and records the action before the
  delete; foreign-key references to the removed account are nulled so ledger and audit history
  remain intact.
- **Limits, stated plainly:** a role is a set of capabilities, not a per-row policy engine — an
  CPDC_ADMIN and IT_ADMIN have city-wide AIP authoring; encoders are office-scoped. MONITORING
  accounts hold no office and cannot author AIP entries.

## Requests and writes

- **CSRF**: every state-changing endpoint requires `X-CSRF-Token` matching the session token,
  compared with `hash_equals`. A missing or mismatched token is a 401.
- **Request size**: `aip_enforce_request_size()` refuses bodies over `AIP_MAX_REQUEST_BYTES`
  (8 MiB) with 413 *before* the body is read into memory.
- **Validation**: `validation.php` runs on every write. Core AIP fields are required, dates must
  be real calendar dates in order, amounts must be finite and non-negative, climate tagging
  cannot exceed the total investment, quarterly budget plans must sum to the annual category
  amounts, and the CPDO register is checked against both its adjusted appropriation and the
  approved AIP budget.
- **Duplicate AIP reference codes** are rejected case-insensitively in PHP, so behaviour is
  identical on MySQL and MariaDB.
- **Optimistic concurrency**: every row carries a server-owned revision. A write without the
  current revision fails with 409 and the *current* row, which the conflict dialog shows.
- **The bulk import is preview-then-commit.** CSV files are parsed directly and official AIP
  workbooks are normalized to the ledger's CSV shape. Blank AIP fields are allowed in imports,
  and missing AIP reference codes receive a stable generated code; budget rows still require a
  reference to a posted AIP. The commit re-sends the file and the SHA-256 of the normalized
  content from the preview; a mismatch is refused, so the rows that were reviewed are the rows
  written. Import never changes an existing entry's review state or audit identity.
- `updatedAt` is stamped by the server. A client clock can never reach a stored row.

## Transport and headers

- `aip_send_security_headers()` sets `X-Content-Type-Options: nosniff`,
  `X-Frame-Options: DENY`, `Referrer-Policy: same-origin`, a restrictive
  `Permissions-Policy`, and `Cross-Origin-Opener-Policy: same-origin` on every response.
  `Strict-Transport-Security` is added when TLS is detected.
- The HTML pages (served through `app.php` / `login.php` / `setup.php`) carry a
  Content-Security-Policy: `default-src 'self'`, and `object-src 'none'`,
  `base-uri 'self'`, `form-action 'self'`, `frame-ancestors 'none'`.
- **One CSP exception:** `script-src` includes `'unsafe-eval'` and the Tailwind Play CDN.
  Tailwind's browser build compiles utilities at runtime and needs `eval`. This is the cost of
  having no build step. Inline `<script>` is still refused: there are no inline event handlers
  left in the shell — every control uses `data-action`, `data-change`, `data-input` or
  `data-submit`, routed by delegated listeners in `assets/js/main.js`. Additional script hosts
  can be added without editing code via `AIP_CSP_EXTRA_SCRIPT`.
- **The delegated hooks have a stated call convention, and it is tested.** The dispatcher hands a
  handler the *value* on a `data-arg` / `data-arg-from` control, the *event* on a `data-submit`,
  and the *element* otherwise, always with the element as the second argument. A control wired
  the other way round used to be silent rather than loud: the handler was handed an element where
  it read an id (or an element where it read a boolean flag) and the click quietly did something
  else. `tests/js/action-wiring.test.mjs` reads the real markup — `app.html` and the strings
  `main.js` builds its rows from — and fails when a hook names something not in the dispatcher's
  map, when a mapped handler is wired nowhere, when a handler is called with an argument shape it
  does not declare (or is handed a value it never takes), and when a `data-arg-from` points at an
  attribute the element does not carry. A new parameter name has to be classified in that check,
  so the convention stays deliberate.
- API responses are `Cache-Control: no-store`.

## Accounts and configuration

- Database credentials come from the environment (`AIP_DB_*`) or an untracked
  `config.local.php`; nothing secret lives in tracked source.
- `setup.php` **closes itself** as soon as any account exists, unless `AIP_SETUP_ALLOWED=1`.
  It still applies the schema migration first, so first-run and upgrade use the same code path.
- `migrate.php` is command-line only; a second web-reachable schema-altering endpoint is not
  worth the exposure.
- The migration **creates a missing table** as well as altering existing ones. InnoDB can hold a
  table definition whose tablespace it can no longer attach (a crash mid-write is one way to get
  there), and then the table reads as simply absent to every query, so the budget module fails and
  AIP deletion is refused. `php migrate.php` brings it back empty -- the rows in the unusable file
  are not readable through the server -- which is the repair path to reach for before considering
  a reinstall.
- Sign-in failures reveal nothing about whether a username exists ("Incorrect username or
  password").

## Audit

`audit_logs` records actor, role, action, reference code, details and timestamp for sign-in,
sign-out, password changes, account creation/updates, every entry write and review decision,
budget and CPDO changes, imports, exports and the system reset. Edit events include changed fields
and before/after values; review events include the review note. The audit viewer can filter by
timestamp, action and text, and pages through older entries so filtering can cover the retained
history. Changes are also appended to `ledger_events` in the same transaction as the data change,
so the change feed can never disagree with the table.

---

## Not done yet (and why)

- **No TLS termination included.** The app detects and adapts to TLS, but provisioning
  certificates for the LAN host is an infrastructure step. Until then, use the app only inside
  the LAN; cookies are not marked `Secure` over plain HTTP.
- **No HSTS in plain HTTP** — by design, since it would strand a working install.
- **No MFA, no SSO.** Accounts are local; that matches the phase-1 scope.
- **No file uploads or attachments**, so there is no upload quarantine or file-type allowlist
  to speak of.
- **No CSRF token rotation per request**; the token is per session and rotated on sign-in and
  password change.
- **Rate limiting covers sign-in only**, and it is per username+IP rather than global.
- **Office matching is deliberately literal.** Office titles are resolved to a code by exact
  title, then by containment; a title the list spells differently (say "Office of the City
  Agriculture" against the canonical "Office of the City Agriculturist") does not match. It is
  refused with a message naming the official list rather than guessed at, because a wrong match
  would hand a row's editing rights to the wrong department. Fuzzy matching is left for a phase
  with real data to calibrate against.
- **The approval queue has no withdrawal or expiry.** A pending request stays pending until a
  decider acts on it, and an approver cannot edit a queued payload before applying it — it is
  approve or reject, with a remark.
- **Carrying a year forward is whole-year, not a selection.** Every posted row of the source year
  becomes a draft in one act; there is no way to pick a subset, or to exclude a single office's
  program, beyond the automatic skip of a code the target year already holds. A chooser would
  need the preview-then-commit shape the CSV import has, and there is no evidence yet of what
  planners would want to leave out.
- **`'unsafe-eval'` in the CSP** would be removed by precompiling Tailwind CSS.
- **A new entry is filed under the active year, not the year on screen.** The guided form sends
  no fiscal year and the store falls back to the active one, so with an older (or closed) year
  selected, "Add New" writes a row into a year the register is not showing, and neither the form
  nor the refusal path says so. `tests/browser.mjs` drives the closed-year freeze through an
  *edit* — a path the shell really has, where the server refuses with the year named — and leaves
  the new-entry case here. Sending the selected year, or withholding "Add New" for a year that
  cannot be written, is a product decision rather than a repair.

## Verification

```bash
php -l api.php && php -l ledger_store.php   # and the rest of the PHP files
php tests/run.php                           # domain rules: validation, import, analytics, reviews, fiscal years, the closed-year freeze, carrying a program forward, reports, permissions, offices
node --test "tests/js/*.test.mjs"           # pure browser helpers: formatting, CSV, ledger, review, reports, session; and the shell's data-action wiring
bash tests/smoke.sh                         # live HTTP: auth, CSRF, concurrency, feed, lifecycle, fiscal years (including a closed one), carrying a program forward, reports (including the two-year comparison and its printable page), import, logout
node tests/browser.mjs                      # the real UI in a real browser: sign-in, the guided form and its draft, the review loop, fiscal-year switching, the closed-year refusal, carrying the posted program into the next year, every navigation control, cleanup
```

`tests/browser.mjs` needs a browser but no packages: it speaks WebDriver BiDi to Firefox (or to
Chrome/Edge via `AIP_BROWSER`). It is the only check that can see three failure classes the
static and HTTP gates cannot: a control whose handler reads the wrong element (a static check
guesses at that, a browser proves it), a view or dialog that is opened but never shown, and an
uncaught error thrown the moment a handler touches something that is not there. Two rules are
enforced over the whole run — no unhandled action was logged, and nothing threw — and the run
deletes the rows, the account and the year it created, restoring the active year and any year
status it displaced.

The smoke script creates and removes its own throwaway administrator and writes, then deletes,
the rows it needs -- including the fiscal year it opened and the year it closed. Nothing is left
in the database.
