# Gate triage — after the Phase A harness rewrite

**Date:** 19 November 2026 · **Phase:** A of `IMPLEMENTATION_PLAN_2.md` · **Machine:** `/home/tyler/Desktop/AIP`

## Baseline before any change (19 Nov)

| Gate | Result |
|---|---|
| `php -l` over `*.php tests/*.php tools/*.php` (26 files) | clean |
| `php tests/run.php` | **111/111**, 986 assertions, 26.9 ms |
| `node --test "tests/js/*.test.mjs"` | **74/74**, 617 ms |
| `php tests/ref_codes.php` | 7/7 (needs MySQL, rolls back) |

## What Phase A changed in the harness (no assertions patched)

1. **Five-role accounts.** `tests/smoke.sh` no longer inserts the retired roles. The temporary
   accounts are now:

   | Account | Role | Office |
   |---|---|---|
   | `aip_smoke` | CPDC_ADMIN | CPDO |
   | `aip_smoke_forced` / `aip_smoke_expired` | CPDC_ADMIN | CPDO |
   | `aip_smoke_encoder` | ENCODER | CPDO |
   | `aip_smoke_office_encoder` | ENCODER | OCBO |
   | `aip_smoke_office_admin` | CPDC_ADMIN | CPDO |
   | `aip_smoke_approver` | BUDGET_ADMIN | OCBO |
   | `aip_smoke_monitor` / `aip_smoke_auditor` | MONITORING | — |
   | `aip_smoke_it` (new) | IT_ADMIN | — |

   `aip_smoke_it` exists so Phase G has the account-administration role available; nothing asserts
   with it yet.
2. **The CLI binary.** Both gates hard-coded `php`, which is not on this machine's PATH (XAMPP
   installs it at `/opt/lampp/bin/php`). `tests/smoke.sh` now uses `${PHP:-php}` and
   `tests/browser.mjs` uses `process.env.PHP || "php"`. Run them as:

   ```bash
   # with php -S 127.0.0.1:8080 -t . running
   AIP_BASE=http://127.0.0.1:8080 PHP=/opt/lampp/bin/php bash tests/smoke.sh
   AIP_BASE=http://127.0.0.1:8080 PHP=/opt/lampp/bin/php node tests/browser.mjs
   ```

3. `tests/browser.mjs` was **already** five-role (`CPDC_ADMIN` / CPDO); it needed only the PHP
   binary fix.

## Results

| Gate | Result |
|---|---|
| `tests/smoke.sh` | **237 of 299 checks pass, 62 fail, 0 skipped** (exit 1) |
| `tests/browser.mjs` | **181/181 pass** (exit 0, Firefox headless) |
| `tests/run.php` | 112/112 |

The browser gate is green. Every smoke failure has a stale cause; **none is a real regression.**

## The 62 failures, by root cause

### 1. One write as the wrong role cascades through 29 checks — *stale role*

| Evidence | Verdict |
|---|---|
| "the later year's probe records a release and an obligation (200)" → **403** | The run writes `budgetPerformance` as `aip_smoke`, which is now CPDC_ADMIN. `aip.performance` belongs to MONITORING alone. |
| The comparison then finds no figures: "the amounts the later year recorded reach the report" → 0, "with the release the later year recorded" → 0, "the comparison probe is deleted (200)" → **409** (its revision never moved) | Cascade of the 403. |
| "a posted AIP is written as the finished year's program (200)" → **403**, then 24 more in *carrying a finished program forward* (draft never created, so every read of it is empty) | Same cause: the carry fixture is written with monitoring fields by the CPDC account. |

**Fix belongs in Phase G:** record performance as the MONITORING account (`aip_smoke_monitor`), or
strip the performance block from that fixture. The section's intent is unaffected.

### 2. The approval queue has no five-role equivalent as written — 11 checks — *stale behaviour*

"The budget office encoder's save is accepted (200)" → **403**, and everything after it.

The fixture signs in as an ENCODER (OCBO) and saves a budget line, expecting the queue to accept
it. In the five-role matrix `budget.write` is CPDC + BUDGET only, and `view.budget` excludes
ENCODER, so the request is refused before it can be queued. This is a genuine design question the
plan did not settle: **does anything still queue budget writes?** Either the queue is for a
budget-office encoder the new matrix does not have, or queued budget writes are gone and only
ObR/approval flows remain. Decide in Phase G; do not paper over it by granting ENCODER budget
access.

### 3. The reset endpoint was removed — 1 check — *stale behaviour*

"the system reset is refused without AIP_ALLOW_RESET (403)" → **404**. The `reset` action no longer
exists (it is `tools/reset.php`, CLI-only). The assertion should assert the action is absent, not
refused.

### 4. Role-mapping expectations — 21 checks — *stale role*

| Assertion | Now |
|---|---|
| "me ships the capability map" / "me ships the audit capability" → true | false: the run account is CPDC_ADMIN, which holds neither `manage.users` nor `view.audit` |
| "an AIP for another office is refused (403)" → 200 | CPDC is city-wide, so it may author for any office. The *capability* rule has not changed; the expectation belonged to the old ADMIN split |
| "the auditor's role survived storage" → AUDITOR | MONITORING (the mapping the plan prescribes) |
| "the auditor cannot write an AIP (403)" → 422 | invalid payload is refused before authorization |
| "the office administrator can read the audit trail" → true | false: CPDC does not hold `view.audit` |
| "the office administrator cannot edit the AIP" → false | true: CPDC holds `aip.edit` |
| "its view is not city-wide" / "confined to its own office" / "naming another office is refused" | CPDC_ADMIN is city-wide (`view.analytics.all`) |
| "the office administrator's office is cleared (200)" → 403 | `user-update` is IT-only; this block should run as `aip_smoke_it` |
| "an administrator can change its own office (200)" → 403 | same; the office-assignment block is IT-only now |

## Residue

A failing run leaves rows behind, because the assertions that delete them also fail:

- `smoke-offscope` (FY 2026) — created because CPDC *may* author for another office; its delete
  assertion expected the 403 that no longer comes.
- `smoke-cmp-*` (FY 2027) — the comparison probe whose delete answered 409.

Both were removed by hand after this triage; the database is back to **0 ledger entries, FY 2026
OPEN and active, one `it_admin` account**. Phase G must make cleanup unconditional (delete by the
run's own reference prefix and recorded ids, never by an assertion's outcome).

## User-facing "ledger" wording left for Phase F

Confirmed: **"Open AIP Ledger" does not exist** in this build (`docs/rename-inventory.md:55`).
Remaining user-facing copy that names the ledger, to be renamed to *matrix* in Phase F:

| File:line | Copy |
|---|---|
| `app.html:169` | "Manage accounts and maintain the AIP ledger." |
| `app.html:212` | "Matching current ledger filters" |
| `app.html:286` | "Live ledger data" |
| `app.html:708` | "Updates with ledger changes" |
| `app.html:1069` | "Open a year the ledger does not hold yet" |
| `app.html:1600` | "the version the ledger holds now" |

The product title ("AIP Role-Based Ledger") is out of scope by the owner's decision.

## Stale copy fixed in Phase A

Four guards the plan named, plus a fifth the new test found, plus three strings in `main.js`:

| Location | Was | Now |
|---|---|---|
| `api.php:269` | "CPDC, Budget, and IT administrators" | "CPDC and Budget administrators" |
| `api.php:495` | "Only IT administrators can clear AIP ledger entries." | "Only CPDC administrators…" |
| `ledger_store.php:883` | "Only **an** IT administrator can clear AIP ledger entries." | "Only CPDC administrators…" |
| `api.php:506`, `ledger_store.php:984` | "Only IT administrators can clear all Executive Budget entries." | "Only Budget administrators…" |
| `main.js:4978`, `5324`, `5338` | CPDC **or IT** decides approvals/reviews | CPDC (review) and CPDC or Budget (queue) |

`tests/run.php` now holds every literal `aip_require()` message to the matrix: it fails if a message
names a retired role, or promises a capability to IT administration that the matrix does not give
it. This is what caught `ledger_store.php:883`.

## Phase B (office identity) — gate note

`offices.php` now declares **32** offices: CPD, OCPDC and OCPDO are separate departments in the
owner's structure, and the `cpd`/`ocpdc` aliases that folded them into CPDO are gone. Two
assertions that recorded the old count were updated, each with the reason in a comment beside it:
`tests/run.php` (the canonical-list count, 29 → 32) and `tests/smoke.sh:773` ("me ships the
canonical office list", 29 → 32). Neither assertion was loosened; both still require an exact
match, and the 32 is the number the code is deliberately declaring.

That count is the only smoke result Phase B changes, which is why its first run after the office
change reported 63 failures rather than 62: the extra failure was the stale count, not a
regression. After the update the suite is back to the same 62 failures triaged above.

| Gate | After Phase B |
|---|---|
| `php tests/run.php` | **115/115**, 1413 assertions |
| `node --test "tests/js/*.test.mjs"` | **75/75** |
| `tests/browser.mjs` | **181/181** (exit 0) |
| `tests/smoke.sh` | 237/299 pass, **62 fail**, 0 skipped (same causes) |

The client's three office filters (ledger table, project monitoring, CPDO dashboard) now compare
`entry.officeCode` rather than the typed department name, so two spellings of one office filter
together. `executive_budget_entries.implementing_office` is still free text with no code column;
that stays Phase D work.
