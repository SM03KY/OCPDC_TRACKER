#!/usr/bin/env bash
#
# End-to-end smoke test against a running Apache/PHP/MySQL install.
#
# It signs in, writes a temporary AIP entry, checks the incremental change feed, reads
# analytics, previews and commits a bulk import, then deletes everything it created and signs
# out. Nothing is left behind.
#
# Usage:
#   bash tests/smoke.sh                                        # invents a throwaway admin
#   AIP_BASE=http://localhost/AIP AIP_USER=admin AIP_PASS=secret bash tests/smoke.sh
#
# With no AIP_USER/AIP_PASS it creates a temporary "aip_smoke" administrator directly in MySQL
# (so the run is repeatable) and deletes it afterwards.
#
# Exit status is 0 only when every check passes.
set -uo pipefail

BASE="${AIP_BASE:-http://localhost/AIP}"
SMOKE_USER="${AIP_USER:-}"
SMOKE_PASS="${AIP_PASS:-}"
BOOTSTRAPPED=0

WORK="$(cd "$(dirname "$0")/.." && pwd)/.smoke"
JAR="$WORK/cookies.txt"
BODY_CSRF=""
FAILURES=0
CHECKS=0
SKIPPED=0

pass() { CHECKS=$((CHECKS + 1)); printf '  [PASS] %s\n' "$1"; }
fail() { CHECKS=$((CHECKS + 1)); FAILURES=$((FAILURES + 1)); printf '  [FAIL] %s\n' "$1"; }
skip() { SKIPPED=$((SKIPPED + 1)); printf '  [SKIP] %s\n' "$1"; }
assert_eq() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1 (expected '$3', got '$2')"; fi; }
assert_ne() { if [ "$2" != "$3" ]; then pass "$1"; else fail "$1 (must not be '$3')"; fi; }

# Reads a JSON body from stdin and prints the value of a JS expression ($1) evaluated against it.
jsonq() {
  node -e '
    let body = "";
    process.stdin.on("data", chunk => (body += chunk));
    process.stdin.on("end", () => {
      let data = {};
      try { data = JSON.parse(body); } catch (error) { data = {}; }
      let value;
      try { value = Function("o", "return (" + process.argv[1] + ")")(data); } catch (error) { value = undefined; }
      process.stdout.write(value === undefined || value === null ? "" : String(value));
    });
  ' "$1"
}

# request METHOD ACTION [JSON] -> prints "<status>\t<body>"
request() {
  local method="$1" action="$2" body="${3:-}"
  local args=(-s -b "$JAR" -c "$JAR" -w '\t%{http_code}' -X "$method" "$BASE/api.php?action=$action")
  if [ -n "$BODY_CSRF" ]; then args+=(-H "X-CSRF-Token: $BODY_CSRF"); fi
  if [ -n "$body" ]; then args+=(-H 'Content-Type: application/json' --data "$body"); fi
  curl "${args[@]}"
}

status_of() { printf '%s' "${1##*$'\t'}"; }
body_of() { printf '%s' "${1%$'\t'*}"; }

# Like jsonq, but prints the value as compact JSON so it can be fed back into another request.
json_obj() {
  node -e '
    let body = "";
    process.stdin.on("data", chunk => (body += chunk));
    process.stdin.on("end", () => {
      let data = {};
      try { data = JSON.parse(body); } catch (error) { data = {}; }
      let value;
      try { value = Function("o", "return (" + process.argv[1] + ")")(data); } catch (error) { value = undefined; }
      process.stdout.write(JSON.stringify(value === undefined ? null : value));
    });
  ' "$1"
}

# sign_in USER PASSWORD JAR -> prints the CSRF token (empty string when sign-in failed)
sign_in() {
  local user="$1" password="$2" jar="$3" payload
  payload="$(node -e 'process.stdout.write(JSON.stringify({username: process.argv[1], password: process.argv[2]}))' "$user" "$password")"
  curl -s -b "$jar" -c "$jar" -X POST -H 'Content-Type: application/json' --data "$payload" "$BASE/api.php?action=login" | jsonq 'o.csrfToken'
}

# request_as JAR CSRF METHOD ACTION [JSON] -> prints "<status>\t<body>"
request_as() {
  local jar="$1" csrf="$2" method="$3" action="$4" body="${5:-}"
  local args=(-s -b "$jar" -c "$jar" -w '\t%{http_code}' -X "$method" "$BASE/api.php?action=$action")
  if [ -n "$csrf" ]; then args+=(-H "X-CSRF-Token: $csrf"); fi
  if [ -n "$body" ]; then args+=(-H 'Content-Type: application/json' --data "$body"); fi
  curl "${args[@]}"
}

cleanup() {
  if [ -n "${SMOKE_REF:-}" ] && [ -f "$JAR" ]; then
    local ledger id
    ledger="$(request GET ledger 2>/dev/null)"
    id="$(body_of "$ledger" | jsonq "((o.entries||[]).find(e => e.aipRefCode === '$SMOKE_REF')||{}).id || ''")"
    if [ -n "$id" ]; then
      request POST entry-delete "{\"id\":\"$id\",\"baseRevision\":1}" >/dev/null 2>&1
    fi
  fi
  # The fiscal-year section notes whether the year it opened was already there and which year was
  # active before it, so cleanup can remove only what this run created and restore the rest.
  local FISCAL_STATE=""
  if [ -f "$WORK/fiscal-state.txt" ]; then FISCAL_STATE="$(cat "$WORK/fiscal-state.txt")"; fi
  rm -rf "$WORK"
  # The throttle account's failed attempts are always removed: throttling writes to a table this
  # app owns, so they are residue even when the script ran against credentials it did not create.
  # The invented accounts are only removed when the script created them.
  "${PHP:-php}" -r '
    try {
      require $argv[1] . "/config.php";
      $db = ledger_database_connection();
      $accounts = $argv[2] !== "" ? [$argv[2]] : [];
      if ($argv[3] === "1") {
        $accounts = array_merge($accounts, ["aip_smoke", "aip_smoke_forced", "aip_smoke_expired", "aip_smoke_encoder", "aip_smoke_office_encoder", "aip_smoke_office_admin", "aip_smoke_approver", "aip_smoke_monitor", "aip_smoke_auditor", "aip_smoke_it"]);
      }
      $attempts = $db->prepare("DELETE FROM login_attempts WHERE username = ?");
      $users = $db->prepare("DELETE FROM users WHERE username = ?");
      // Rows this run created that the API cannot delete on its own: a queued request (whose
      // requester is about to be removed) and the budget entry an approved queued request wrote.
      // The budget entry has to go before its AIP can, because the link is ON DELETE RESTRICT.
      $ids = [];
      $find = $db->prepare("SELECT user_identifier FROM users WHERE username = ?");
      foreach ($accounts as $account) { $find->execute([$account]); foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $id) { $ids[] = (int)$id; } }
      if ($ids !== []) {
        $placeholders = implode(",", array_fill(0, count($ids), "?"));
        $db->prepare("DELETE FROM approval_requests WHERE requested_by IN ($placeholders)")->execute($ids);
        // The change feed and the audit trail are what this script is exercising, so the rows it
        // caused are removed too -- but only for the accounts it created, never for accounts it
        // merely signed in as.
        $db->prepare("DELETE FROM ledger_events WHERE actor_user_identifier IN ($placeholders)")->execute($ids);
        if ($argv[3] === "1") {
          $names = implode(",", array_fill(0, count($accounts), "?"));
          $db->prepare("DELETE FROM audit_logs WHERE username IN ($names)")->execute($accounts);
        }
      }
      $db->exec("DELETE FROM executive_budget_entries WHERE budget_description LIKE \"Smoke office-encoder budget%\" OR budget_description LIKE \"Smoke bad queued budget%\"");
      foreach ($accounts as $account) {
        $attempts->execute([$account]);
        $users->execute([$account]);
      }
      // The fiscal year this run opened is dropped when the run created it, and the year it
      // displaced is made active again, so the picker looks exactly as it did before the run.
      $fiscal = $argv[4] !== "" ? preg_split("/\r?\n/", trim($argv[4])) : [];
      if (($fiscal[0] ?? "") === "0") {
        $db->exec("DELETE FROM fiscal_years WHERE fiscal_year = 2027");
      }
      $restore = (int)($fiscal[1] ?? 0);
      if ($restore >= 1900) {
        $db->exec("UPDATE fiscal_years SET is_active = 0 WHERE is_active = 1");
        $db->prepare("UPDATE fiscal_years SET is_active = 1 WHERE fiscal_year = ?")->execute([$restore]);
      }
      // A year this run closed goes back to the status the run found it in: the freeze is a
      // decision an operator makes deliberately, never something a test suite leaves behind.
      $closed = explode(":", (string)($fiscal[2] ?? ""));
      if (count($closed) === 2 && $closed[1] === "OPEN") {
        $db->prepare("UPDATE fiscal_years SET status = 'OPEN' WHERE fiscal_year = ?")->execute([(int)$closed[0]]);
      }
    } catch (Throwable $e) {}
  ' "$(cd "$(dirname "$0")/.." && pwd)" "${THROTTLE_USER:-}" "$BOOTSTRAPPED" "$FISCAL_STATE" >/dev/null 2>&1
}
trap cleanup EXIT

mkdir -p "$WORK"
rm -f "$JAR"
THROTTLE_USER=""

# The forced-change account signs in with a temporary password it has never replaced; the
# expired account carries a temporary password whose window has already closed.
FORCED_USER="aip_smoke_forced"
FORCED_PASS="ForcedTemp1!x"
FORCED_NEW_PASS="ForcedNew9!z"
EXPIRED_USER="aip_smoke_expired"
EXPIRED_PASS="ExpiredTemp1!x"

rm -f "$WORK/cookies_forced.txt"
JAR_FORCED="$WORK/cookies_forced.txt"

echo "AIP ledger smoke test against $BASE"

# --- credentials -----------------------------------------------------------------------------
if [ -z "$SMOKE_USER" ]; then
  SMOKE_USER="aip_smoke"
  SMOKE_PASS="SmokeTest1!x"
  BOOTSTRAPPED=1
  "${PHP:-php}" -r '
    $root = $argv[1];
    require $root . "/config.php";
    $db = ledger_database_connection();
    $accounts = ["aip_smoke", "aip_smoke_forced", "aip_smoke_expired", "aip_smoke_encoder", "aip_smoke_office_encoder", "aip_smoke_office_admin", "aip_smoke_approver", "aip_smoke_monitor", "aip_smoke_auditor", "aip_smoke_it"];
    $clean = $db->prepare("DELETE FROM users WHERE username = ?");
    $attempts = $db->prepare("DELETE FROM login_attempts WHERE username = ?");
    foreach ($accounts as $account) { $attempts->execute([$account]); $clean->execute([$account]); }
    // Five roles, as the capability matrix defines them. office_code is what scopes an encoder to
    // its department, so the planning administrator and the encoders carry the office of the rows
    // they write; the city-wide and administrative roles carry none.
    $insert = $db->prepare("INSERT INTO users (username, display_name, role, office_code, password_hash, is_active, must_change_password, temp_password_expires_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)");
    $password = password_hash("SmokeTest1!x", PASSWORD_DEFAULT);
    $insert->execute(["aip_smoke", "Smoke Test", "CPDC_ADMIN", "CPDO", $password, 0, null]);
    $insert->execute(["aip_smoke_forced", "Smoke Forced", "CPDC_ADMIN", "CPDO", password_hash("ForcedTemp1!x", PASSWORD_DEFAULT), 1, gmdate("Y-m-d H:i:s", time() + 172800)]);
    $insert->execute(["aip_smoke_expired", "Smoke Expired", "CPDC_ADMIN", "CPDO", password_hash("ExpiredTemp1!x", PASSWORD_DEFAULT), 1, gmdate("Y-m-d H:i:s", time() - 3600)]);
    $insert->execute(["aip_smoke_encoder", "Smoke Encoder", "ENCODER", "CPDO", $password, 0, null]);
    $insert->execute(["aip_smoke_office_encoder", "Smoke Office Encoder", "ENCODER", "OCBO", $password, 0, null]);
    $insert->execute(["aip_smoke_office_admin", "Smoke Office Admin", "CPDC_ADMIN", "CPDO", $password, 0, null]);
    $insert->execute(["aip_smoke_approver", "Smoke Approver", "BUDGET_ADMIN", "OCBO", $password, 0, null]);
    $insert->execute(["aip_smoke_monitor", "Smoke Monitor", "MONITORING", null, $password, 0, null]);
    $insert->execute(["aip_smoke_auditor", "Smoke Auditor", "MONITORING", null, $password, 0, null]);
    $insert->execute(["aip_smoke_it", "Smoke IT Admin", "IT_ADMIN", null, $password, 0, null]);
    echo "temporary smoke accounts created\n";
  ' "$(cd "$(dirname "$0")/.." && pwd)"
  if [ $? -ne 0 ]; then echo "Could not create the temporary smoke accounts (is MySQL running?)."; exit 2; fi
fi

# --- unauthenticated and bad-credential checks -----------------------------------------------
RESULT="$(request GET ledger)"
assert_eq "signed-out ledger read is refused (401)" "$(status_of "$RESULT")" "401"

RESULT="$(request POST login "{\"username\":\"$SMOKE_USER\",\"password\":\"wrong-password\"}")"
assert_eq "a wrong password is refused (401)" "$(status_of "$RESULT")" "401"

# --- sign in ---------------------------------------------------------------------------------
RESULT="$(request POST login "{\"username\":\"$SMOKE_USER\",\"password\":\"$SMOKE_PASS\"}")"
assert_eq "sign-in succeeds (200)" "$(status_of "$RESULT")" "200"
BODY_CSRF="$(body_of "$RESULT" | jsonq 'o.csrfToken')"
assert_ne "sign-in returns a CSRF token" "$BODY_CSRF" ""
LOGIN_BODY="$(body_of "$RESULT")"

# --- CSRF ------------------------------------------------------------------------------------
SAVED_CSRF="$BODY_CSRF"
BODY_CSRF=""
RESULT="$(request POST entry-save '{"entry":{"id":"smoke-nope"}}')"
assert_eq "a write without a CSRF token is refused (401)" "$(status_of "$RESULT")" "401"
BODY_CSRF="$SAVED_CSRF"

# --- reads -----------------------------------------------------------------------------------
RESULT="$(request GET ledger)"
assert_eq "ledger read succeeds (200)" "$(status_of "$RESULT")" "200"
LEDGER_BODY="$(body_of "$RESULT")"
LAST_EVENT="$(printf '%s' "$LEDGER_BODY" | jsonq 'o.lastEventId')"
assert_ne "ledger reports an event cursor" "$LAST_EVENT" ""

RESULT="$(request GET "events&since=0")"
assert_eq "change feed read succeeds (200)" "$(status_of "$RESULT")" "200"
assert_ne "change feed returns a cursor" "$(body_of "$RESULT" | jsonq 'o.lastEventId')" ""

# --- write a temporary entry -----------------------------------------------------------------
SMOKE_REF="SMOKE-$(date +%s)"
# A complete plan is included so the entry can be posted: the posting guard requires each
# quarterly budget plan to add up to its annual fund category amount.
PLAN='{"Q1":{"psAmount":1000,"mooeAmount":2000,"feAmount":0,"coAmount":3000},"Q2":{"psAmount":0,"mooeAmount":0,"feAmount":0,"coAmount":0},"Q3":{"psAmount":0,"mooeAmount":0,"feAmount":0,"coAmount":0},"Q4":{"psAmount":0,"mooeAmount":0,"feAmount":0,"coAmount":0}}'
ENTRY="{\"entry\":{\"id\":\"smoke-$RANDOM\",\"aipRefCode\":\"$SMOKE_REF\",\"ppaDescription\":\"Smoke test PPA\",\"officeDepartment\":\"Office of the City Planning and Development Coordinator\",\"startDate\":\"2026-01-01\",\"completionDate\":\"2026-06-30\",\"expectedOutputs\":\"One smoke test\",\"fundingSource\":\"General Fund\",\"psAmount\":1000,\"mooeAmount\":2000,\"feAmount\":0,\"coAmount\":3000,\"ccAdaptation\":500,\"ccMitigation\":0,\"ccTypologyCode\":\"N/A\",\"status\":\"DRAFT\",\"budgetPlan\":$PLAN},\"baseRevision\":null}"
RESULT="$(request POST entry-save "$ENTRY")"
assert_eq "an AIP entry is created (200)" "$(status_of "$RESULT")" "200"
ENTRY_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"
WRITE_EVENT="$(body_of "$RESULT" | jsonq 'o.eventId')"
assert_ne "the write returns an entry id" "$ENTRY_ID" ""

RESULT="$(request POST entry-save "$ENTRY")"
assert_eq "a stale revision is refused (409)" "$(status_of "$RESULT")" "409"

# --- incremental updates ---------------------------------------------------------------------
RESULT="$(request GET "entries&ids=$ENTRY_ID")"
assert_eq "targeted entry read succeeds (200)" "$(status_of "$RESULT")" "200"
assert_eq "the read returns exactly the requested entry" "$(body_of "$RESULT" | jsonq 'o.entries.length')" "1"

RESULT="$(request GET "events&since=$((WRITE_EVENT - 1))")"
assert_eq "the change feed reports the new entry" "$(body_of "$RESULT" | jsonq "((o.events||[]).some(e => e.entryId === '$ENTRY_ID')) ? 1 : 0")" "1"

# --- review flow -----------------------------------------------------------------------------
RESULT="$(request POST entry-status "{\"id\":\"$ENTRY_ID\",\"status\":\"POSTED\",\"baseRevision\":1}")"
assert_eq "the entry is posted (200)" "$(status_of "$RESULT")" "200"

# --- the extended review lifecycle -----------------------------------------------------------
# DRAFT -> PENDING -> CHANGES_REQUESTED -> PENDING -> POSTED, with a reason required at each
# return and the whole thread recorded. A second entry is used so the posted smoke AIP above is
# left in the state the later checks expect.
LIFECYCLE_REF="$SMOKE_REF-LC"
LIFECYCLE_ENTRY="$(node -e 'process.stdout.write(JSON.stringify({ entry: { id: "smoke-lc-" + process.argv[3], aipRefCode: process.argv[1], ppaDescription: "Smoke lifecycle PPA", officeDepartment: "Office of the City Planning and Development Coordinator", startDate: "2026-01-01", completionDate: "2026-06-30", expectedOutputs: "One", fundingSource: "General Fund", psAmount: 1000, mooeAmount: 2000, feAmount: 0, coAmount: 3000, ccAdaptation: 0, ccMitigation: 0, ccTypologyCode: "N/A", status: "DRAFT", budgetPlan: JSON.parse(process.argv[2]) }, baseRevision: null }))' "$LIFECYCLE_REF" "$PLAN" "$RANDOM")"
RESULT="$(request POST entry-save "$LIFECYCLE_ENTRY")"
assert_eq "a lifecycle entry is created (200)" "$(status_of "$RESULT")" "200"
LIFECYCLE_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"
LIFECYCLE_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"

RESULT="$(request POST entry-status "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],status:"PENDING",baseRevision:Number(process.argv[2])}))' "$LIFECYCLE_ID" "$LIFECYCLE_REV")")"
assert_eq "a draft is submitted for review (200)" "$(status_of "$RESULT")" "200"
LIFECYCLE_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"

RESULT="$(request POST review-decide "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],decision:"request_changes",message:"",baseRevision:Number(process.argv[2])}))' "$LIFECYCLE_ID" "$LIFECYCLE_REV")")"
assert_eq "requesting changes without a reason is refused (422)" "$(status_of "$RESULT")" "422"

RESULT="$(request POST review-decide "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],decision:"request_changes",message:"Itemise the MOOE.",baseRevision:Number(process.argv[2])}))' "$LIFECYCLE_ID" "$LIFECYCLE_REV")")"
assert_eq "the reviewer requests changes with a reason (200)" "$(status_of "$RESULT")" "200"
assert_eq "the entry is returned to the encoder" "$(body_of "$RESULT" | jsonq 'o.entry.status')" "CHANGES_REQUESTED"
LIFECYCLE_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"

RESULT="$(request POST entry-status "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],status:"PENDING",baseRevision:Number(process.argv[2])}))' "$LIFECYCLE_ID" "$LIFECYCLE_REV")")"
assert_eq "the encoder resubmits the returned entry (200)" "$(status_of "$RESULT")" "200"
assert_eq "and it is pending again" "$(body_of "$RESULT" | jsonq 'o.entry.status')" "PENDING"
LIFECYCLE_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"

RESULT="$(request POST review-decide "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],decision:"approve",message:"Approved.",baseRevision:Number(process.argv[2])}))' "$LIFECYCLE_ID" "$LIFECYCLE_REV")")"
assert_eq "the reviewer approves and posts it (200)" "$(status_of "$RESULT")" "200"
assert_eq "the entry is posted" "$(body_of "$RESULT" | jsonq 'o.entry.status')" "POSTED"

RESULT="$(request GET "review-history&id=$LIFECYCLE_ID")"
assert_eq "the review thread reads back (200)" "$(status_of "$RESULT")" "200"
assert_eq "and holds every step" "$(body_of "$RESULT" | jsonq 'o.events.length >= 4 ? 1 : 0')" "1"
assert_eq "the first event is the submission" "$(body_of "$RESULT" | jsonq 'o.events[0].action')" "SUBMIT"
assert_eq "a returned entry carries its reason" "$(body_of "$RESULT" | jsonq "((o.events||[]).some(e => e.action === 'REQUEST_CHANGES' && (e.message||'').includes('MOOE'))) ? 1 : 0")" "1"

# --- fiscal years ----------------------------------------------------------------------------
RESULT="$(request GET fiscal-years)"
assert_eq "the fiscal years are listed (200)" "$(status_of "$RESULT")" "200"
assert_eq "the baseline year is present" "$(body_of "$RESULT" | jsonq '((o.fiscalYears||[]).some(y => y.year === 2026) ? 1 : 0)')" "1"
assert_eq "the session names the active year" "$(body_of "$(request GET me)" | jsonq 'o.activeFiscalYear')" "2026"
assert_eq "the ledger reads a named fiscal year (200)" "$(status_of "$(request GET "ledger&year=2026")")" "200"
assert_eq "an unknown fiscal year is refused (422)" "$(status_of "$(request GET "ledger&year=1999")")" "422"

# The active year is never also closed: new work is written into it, so freezing it would turn
# every unnamed write into the same refusal. Open the next year first, then close the finished one.
assert_eq "the active year cannot be closed (409)" "$(status_of "$(request POST fiscal-year-status '{"year":2026,"status":"CLOSED"}')")" "409"

# Opening a year the ledger has never held: the server creates the row and makes it exactly the
# one active year, and the new year's reads start empty rather than borrowing the baseline's rows.
# What the run found is written down first, because cleanup only removes a year it created and
# must put back the year it displaced.
FISCAL_BEFORE="$(body_of "$(request GET fiscal-years)")"
printf '%s\n%s\n' \
  "$(printf '%s' "$FISCAL_BEFORE" | jsonq '((o.fiscalYears||[]).some(y => y.year === 2027) ? 1 : 0)')" \
  "$(printf '%s' "$FISCAL_BEFORE" | jsonq 'o.activeFiscalYear')" > "$WORK/fiscal-state.txt"

RESULT="$(request POST fiscal-year-set '{"year":2027}')"
assert_eq "an administrator opens a new fiscal year (200)" "$(status_of "$RESULT")" "200"
assert_eq "and it becomes the active year" "$(body_of "$RESULT" | jsonq 'o.activeYear')" "2027"
assert_eq "and the picker lists it as active" "$(body_of "$RESULT" | jsonq '((o.years||[]).some(y => y.year === 2027 && y.isActive) ? 1 : 0)')" "1"
assert_eq "the new year does not borrow the baseline year's rows" "$(body_of "$(request GET "ledger&year=2027")" | jsonq "((o.entries||[]).some(e => e.aipRefCode === '$SMOKE_REF') ? 1 : 0)")" "0"
assert_eq "and an unnamed read now answers with it" "$(body_of "$(request GET ledger)" | jsonq 'o.fiscalYear')" "2027"
assert_eq "a year before the calendar is refused (422)" "$(status_of "$(request POST fiscal-year-set '{"year":1800}')")" "422"

# Reference codes are unique within a year, not across the ledger: FY 2027 may hold the code the
# FY 2026 entry already uses, and the row belongs to the year that was asked for.
REUSE_ONE="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-reuse-" + Math.floor(Math.random() * 1000000);
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2027 }));
' "$ENTRY")"
RESULT="$(request POST entry-save "$REUSE_ONE")"
assert_eq "a code the baseline year uses is free in the next one (200)" "$(status_of "$RESULT")" "200"
REUSE_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"
REUSE_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"
assert_eq "and the row reads back in the year it was written to" "$(body_of "$(request GET "ledger&year=2027")" | jsonq "((o.entries||[]).some(e => e.id === '$REUSE_ID') ? 1 : 0)")" "1"
assert_eq "and the baseline year does not see it" "$(body_of "$(request GET "ledger&year=2026")" | jsonq "((o.entries||[]).some(e => e.id === '$REUSE_ID') ? 1 : 0)")" "0"
REUSE_TWO="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-reuse-dup-" + Math.floor(Math.random() * 1000000);
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2027 }));
' "$ENTRY")"
assert_eq "the same code twice inside one year is still refused (422)" "$(status_of "$(request POST entry-save "$REUSE_TWO")")" "422"

# A budget row belongs to the year of the AIP it is linked to, never to the year that happens to
# be active, so one year's budget cannot point at another year's program.
CROSS_BUDGET="$(node -e 'process.stdout.write(JSON.stringify({ entry: { id: "", aipEntryId: process.argv[1], description: "Smoke cross-year budget", psAmount: 0, mooeAmount: 0, feAmount: 0, coAmount: 0, remarks: "" }, baseRevision: null }))' "$ENTRY_ID")"
RESULT="$(request POST budget-save "$CROSS_BUDGET")"
assert_eq "a budget row for a posted AIP is saved while another year is active (200)" "$(status_of "$RESULT")" "200"
CROSS_BUDGET_ID="$(body_of "$RESULT" | jsonq 'o.id')"
CROSS_BUDGET_REV="$(body_of "$RESULT" | jsonq 'o.revision')"
assert_eq "and it lands in the AIP's year" "$(body_of "$(request GET "budgets&year=2026")" | jsonq "((o.entries||[]).some(b => b.id === '$CROSS_BUDGET_ID') ? 1 : 0)")" "1"
assert_eq "so the active year stays free of it" "$(body_of "$(request GET "budgets&year=2027")" | jsonq "((o.entries||[]).some(b => b.id === '$CROSS_BUDGET_ID') ? 1 : 0)")" "0"

# The probes above are removed the way the app removes them, so cleanup has nothing to guess at.
RESULT="$(request POST budget-delete "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], baseRevision: Number(process.argv[2]) }))' "$CROSS_BUDGET_ID" "$CROSS_BUDGET_REV")")"
assert_eq "the cross-year budget probe is deleted (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], baseRevision: Number(process.argv[2]) }))' "$REUSE_ID" "$REUSE_REV")")"
assert_eq "the reused-code probe is deleted (200)" "$(status_of "$RESULT")" "200"
assert_eq "leaving that year's ledger with none of the baseline year's rows" "$(body_of "$(request GET "ledger&year=2027")" | jsonq "((o.entries||[]).some(e => e.aipRefCode === '$SMOKE_REF') ? 1 : 0)")" "0"

# --- a closed fiscal year is read-only --------------------------------------------------------
# Closing a year freezes it: it stays listed, selectable, readable, reportable and exportable, and
# every write into it is refused by the store, which is where the rule lives -- so it holds for a
# request that never went near the browser. The baseline year is closed here, as it would be once
# its program is finished, while the next year is the active one.
FISCAL_BASELINE_STATUS="$(body_of "$(request GET fiscal-years)" | jsonq "((o.fiscalYears||[]).find(y => y.year === 2026)||{}).status")"
assert_eq "the baseline year starts open" "$FISCAL_BASELINE_STATUS" "OPEN"
printf '%s\n' "2026:$FISCAL_BASELINE_STATUS" >> "$WORK/fiscal-state.txt"

RESULT="$(request POST fiscal-year-status '{"year":2026,"status":"CLOSED"}')"
assert_eq "the baseline year is closed (200)" "$(status_of "$RESULT")" "200"
assert_eq "and the answer records the change" "$(body_of "$RESULT" | jsonq 'o.changed')" "true"
assert_eq "and lists it as closed" "$(body_of "$RESULT" | jsonq "((o.years||[]).find(y => y.year === 2026)||{}).status")" "CLOSED"
assert_eq "closing it twice records no second change" "$(body_of "$(request POST fiscal-year-status '{"year":2026,"status":"CLOSED"}')" | jsonq 'o.changed')" "false"
assert_eq "a status that is neither open nor closed is refused (422)" "$(status_of "$(request POST fiscal-year-status '{"year":2026,"status":"ARCHIVED"}')")" "422"
assert_eq "and so is a year the ledger does not hold (422)" "$(status_of "$(request POST fiscal-year-status '{"year":2031,"status":"CLOSED"}')")" "422"
assert_eq "a closed year cannot be made active again (409)" "$(status_of "$(request POST fiscal-year-set '{"year":2026}')")" "409"

# Reads are untouched: the register, the report, its CSV and the audit trail all still answer.
RESULT="$(request GET "ledger&year=2026")"
assert_eq "the closed year still lists its register (200)" "$(status_of "$RESULT")" "200"
assert_eq "with its posted row still in it" "$(body_of "$RESULT" | jsonq "((o.entries||[]).some(e => e.id === '$ENTRY_ID') ? 1 : 0)")" "1"
assert_eq "the closed year still builds its report (200)" "$(status_of "$(request GET "report-data&type=aip_register&year=2026")")" "200"
assert_eq "and still exports to CSV (200)" "$(status_of "$(request GET "report-csv&type=aip_register&year=2026")")" "200"
assert_eq "and still reports its exceptions (200)" "$(status_of "$(request GET "analytics&year=2026")")" "200"

# Writes are refused, and the refusal names the year rather than blaming the caller.
CLOSED_SAVE="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-closed-" + Math.floor(Math.random() * 1000000);
  payload.entry.aipRefCode = "SMOKE-CL-" + Math.floor(Math.random() * 1000000);
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2026 }));
' "$ENTRY")"
RESULT="$(request POST entry-save "$CLOSED_SAVE")"
assert_eq "a new AIP in a closed year is refused (409)" "$(status_of "$RESULT")" "409"
assert_eq "and the refusal names the year" "$(body_of "$RESULT" | jsonq "((o.error||'').indexOf('FY 2026') >= 0 ? 1 : 0)")" "1"
CLOSED_REV="$(body_of "$(request GET "entry&id=$ENTRY_ID")" | jsonq 'o.entry.revision')"
assert_eq "a review transition in a closed year is refused (409)" "$(status_of "$(request POST entry-status "{\"id\":\"$ENTRY_ID\",\"status\":\"POSTED\",\"baseRevision\":$CLOSED_REV}")")" "409"
assert_eq "a late review comment in a closed year is refused (409)" "$(status_of "$(request POST review-decide "{\"id\":\"$ENTRY_ID\",\"decision\":\"comment\",\"message\":\"a late note\",\"baseRevision\":$CLOSED_REV}")")" "409"
assert_eq "deleting a closed year's AIP is refused (409)" "$(status_of "$(request POST entry-delete "{\"id\":\"$ENTRY_ID\",\"baseRevision\":$CLOSED_REV}")")" "409"
RESULT="$(request POST budget-save "$(node -e 'process.stdout.write(JSON.stringify({ entry: { id: "", aipEntryId: process.argv[1], description: "Smoke closed-year budget", psAmount: 0, mooeAmount: 0, feAmount: 0, coAmount: 0, remarks: "" }, baseRevision: null }))' "$ENTRY_ID")")"
assert_eq "and a budget entry linked into it (409)" "$(status_of "$RESULT")" "409"

# The import is refused at the commit, not at the preview: inspecting a file against a closed year
# is a read, and the dry run is where a mistake is cheapest to find.
CLOSED_CSV="AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation
$SMOKE_REF-CL,Closed year import,Office of the City Planning and Development Coordinator,2026-01-01,2026-12-31,One row,General Fund,1,0,0,0,0,0"
RESULT="$(request POST import-validate "$(node -e 'process.stdout.write(JSON.stringify({kind:"aip",csv:process.argv[1]}))' "$CLOSED_CSV")")"
assert_eq "a file can still be previewed against a closed year (200)" "$(status_of "$RESULT")" "200"
CLOSED_HASH="$(body_of "$RESULT" | jsonq 'o.hash')"
RESULT="$(request POST import-commit "$(node -e 'process.stdout.write(JSON.stringify({kind:"aip",csv:process.argv[1],hash:process.argv[2],fiscalYear:2026}))' "$CLOSED_CSV" "$CLOSED_HASH")")"
assert_eq "but importing into it is refused (409)" "$(status_of "$RESULT")" "409"
assert_eq "and the closed year gained no row" "$(body_of "$(request GET "ledger&year=2026")" | jsonq "((o.entries||[]).some(e => e.aipRefCode === '$SMOKE_REF-CL') ? 1 : 0)")" "0"

# Reopening lifts the freeze, which is what makes closing a decision rather than a one-way door.
RESULT="$(request POST fiscal-year-status '{"year":2026,"status":"OPEN"}')"
assert_eq "the baseline year is reopened (200)" "$(status_of "$RESULT")" "200"
assert_eq "and lists as open again" "$(body_of "$RESULT" | jsonq "((o.years||[]).find(y => y.year === 2026)||{}).status")" "OPEN"
REOPENED_SAVE="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-reopened-" + Math.floor(Math.random() * 1000000);
  payload.entry.aipRefCode = "SMOKE-RO-" + Math.floor(Math.random() * 1000000);
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2026 }));
' "$ENTRY")"
RESULT="$(request POST entry-save "$REOPENED_SAVE")"
assert_eq "and the year can be written into again (200)" "$(status_of "$RESULT")" "200"
REOPENED_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"
REOPENED_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"
RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], baseRevision: Number(process.argv[2]) }))' "$REOPENED_ID" "$REOPENED_REV")")"
assert_eq "and its probe row is deleted (200)" "$(status_of "$RESULT")" "200"

# The baseline year is put back before anything else reads the ledger, so the rest of the run keeps
# its FY 2026 assumptions even when it is interrupted here.
RESULT="$(request POST fiscal-year-set '{"year":2026}')"
assert_eq "the baseline year is made active again (200)" "$(status_of "$RESULT")" "200"
assert_eq "and exactly one year is active" "$(body_of "$RESULT" | jsonq '((o.years||[]).filter(y => y.isActive).length)')" "1"
assert_eq "and it is the baseline" "$(body_of "$RESULT" | jsonq 'o.activeYear')" "2026"

# --- reports hub -----------------------------------------------------------------------------
RESULT="$(request GET "report-data&type=aip_register&year=2026")"
assert_eq "the AIP register report builds (200)" "$(status_of "$RESULT")" "200"
assert_eq "and names its fiscal year" "$(body_of "$RESULT" | jsonq 'o.fiscalYear')" "2026"
assert_ne "and carries columns" "$(body_of "$RESULT" | jsonq 'o.columns.length')" "0"
assert_eq "an unknown report is refused (422)" "$(status_of "$(request GET "report-data&type=nope&year=2026")")" "422"
RESULT="$(request GET "report-csv&type=aip_register&year=2026")"
assert_eq "the matching CSV export is served (200)" "$(status_of "$RESULT")" "200"

# --- the fiscal-year comparison ----------------------------------------------------------------
# The comparison reads two years at once. FY 2026 holds this run's posted smoke AIP; FY 2027 is
# open and gets one posted probe of its own, so the report has rows on both sides of the pair to
# line up. The earlier year is the base whichever order the pair is named in, every office or
# funding source that posted in either year keeps a row, and each row's change is the later year
# less the earlier one -- all of it computed by the server, which is where the figures live.
CMP_REF="SMOKE-CMP-$(date +%s)"
CMP_ENTRY="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-cmp-" + Math.floor(Math.random() * 1000000);
  payload.entry.aipRefCode = process.argv[2];
  payload.entry.ppaDescription = "Smoke comparison probe";
  // The smoke administrator is assigned CPDO, so the probe belongs to that office; its funding
  // source is what makes it a distinct row in the funding-source reading of the same pair.
  payload.entry.fundingSource = "GAD Fund";
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2027 }));
' "$ENTRY" "$CMP_REF") "
RESULT="$(request POST entry-save "$CMP_ENTRY")"
assert_eq "a probe is written into the later year (200)" "$(status_of "$RESULT")" "200"
CMP_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"
CMP_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"
RESULT="$(request POST entry-status "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],status:"POSTED",baseRevision:Number(process.argv[2])}))' "$CMP_ID" "$CMP_REV")")"
assert_eq "and posted, so the later year has something to show (200)" "$(status_of "$RESULT")" "200"
CMP_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"

# The comparison also reads each year's money movement, which comes from the quarterly performance
# a posted row records. The probe records some, so the later side of the pair has a release and an
# obligation to show; utilization is read as obligated over released, the same definition the
# project monitoring report and the analytics dashboard use.
RESULT="$(request GET "entry&id=$CMP_ID")"
CMP_MONITOR="$(node -e '
  const entry = JSON.parse(process.argv[1]);
  const quarters = ["Q1", "Q2", "Q3", "Q4"];
  entry.budgetPerformance = Object.fromEntries(quarters.map(q => [q, { released: 0, obligated: 0, disbursed: 0, accomplishment: 0, remarks: "", proofOfPayment: false, checkNumber: "" }]));
  entry.budgetPerformance.Q1.released = 400;
  entry.budgetPerformance.Q1.obligated = 200;
  process.stdout.write(JSON.stringify({ entry, baseRevision: entry.revision }));
' "$(body_of "$RESULT" | json_obj 'o.entry')") "
RESULT="$(request POST entry-save "$CMP_MONITOR")"
assert_eq "the later year's probe records a release and an obligation (200)" "$(status_of "$RESULT")" "200"
CMP_REV="$(body_of "$RESULT" | jsonq 'o.entry.revision')"

RESULT="$(request GET "report-data&type=fiscal_comparison&year=2026&compare=2027")"
assert_eq "the comparison builds (200)" "$(status_of "$RESULT")" "200"
assert_eq "and names the earlier year as its base" "$(body_of "$RESULT" | jsonq 'o.fiscalYear')" "2026"
assert_eq "and the later year as what it is compared with" "$(body_of "$RESULT" | jsonq 'o.compareFiscalYear')" "2027"
assert_eq "and labels the pair earlier to later" "$(body_of "$RESULT" | jsonq 'o.comparisonLabel')" "FY 2026 → FY 2027"
assert_eq "grouped by implementing office by default" "$(body_of "$RESULT" | jsonq 'o.groupLabel')" "Implementing Office"
assert_eq "the office that posted in both years keeps one row" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.entity === 'Office of the City Planning and Development Coordinator' && r.baseTotal > 0 && r.compareTotal >= 6000) ? 1 : 0)")" "1"
assert_eq "and an office that posted in neither year has no row" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.entity === 'Office of the City Treasurer') ? 1 : 0)")" "0"
assert_eq "every row's change is the later year less the earlier one" "$(body_of "$RESULT" | jsonq '((o.rows||[]).length > 0 && (o.rows||[]).every(r => Math.abs((r.compareTotal - r.baseTotal) - r.change) < 0.005)) ? 1 : 0')" "1"
assert_eq "and the totals follow the same rule" "$(body_of "$RESULT" | jsonq 'Math.abs((o.totals.compareTotal - o.totals.baseTotal) - o.totals.change) < 0.005 ? 1 : 0')" "1"

# Beside the appropriation, the pair is read for what each year released, what it obligated and
# how much of the release that used -- with the movement in each. The rules below hold whatever
# the data happens to be, so they test the report's arithmetic rather than today's figures.
assert_eq "the comparison carries a released column per year and their movement" \
  "$(body_of "$RESULT" | jsonq "((o.columns||[]).filter(c => ['baseReleased','compareReleased','releasedChange'].includes(c.key)).length)")" "3"
assert_eq "and the same for obligations and utilization" \
  "$(body_of "$RESULT" | jsonq "((o.columns||[]).filter(c => ['baseObligated','compareObligated','obligatedChange','baseUtilization','compareUtilization','utilizationChange'].includes(c.key)).length)")" "6"
assert_eq "the released column names its year and its metric" \
  "$(body_of "$RESULT" | jsonq "((o.columns||[]).some(c => c.key === 'compareReleased' && c.label === 'FY 2027 Released') ? 1 : 0)")" "1"
assert_eq "and the utilization movement says it is in points" \
  "$(body_of "$RESULT" | jsonq "((o.columns||[]).some(c => c.key === 'utilizationChange' && /pp/i.test(c.label)) ? 1 : 0)")" "1"
assert_eq "every row's released and obligated change is the later year less the earlier one" \
  "$(body_of "$RESULT" | jsonq '((o.rows||[]).length > 0 && (o.rows||[]).every(r => Math.abs((r.compareReleased - r.baseReleased) - r.releasedChange) < 0.005 && Math.abs((r.compareObligated - r.baseObligated) - r.obligatedChange) < 0.005)) ? 1 : 0')" "1"
assert_eq "utilization is obligations over releases, or a dash where a year released nothing" \
  "$(body_of "$RESULT" | jsonq '((o.rows||[]).every(r => (r.baseReleased > 0 ? Math.abs(r.baseUtilization - r.baseObligated / r.baseReleased * 100) < 0.005 : r.baseUtilization === null)) && (o.rows||[]).every(r => (r.compareReleased > 0 ? Math.abs(r.compareUtilization - r.compareObligated / r.compareReleased * 100) < 0.005 : r.compareUtilization === null))) ? 1 : 0')" "1"
assert_eq "a utilization change is stated only when both years have a rate" \
  "$(body_of "$RESULT" | jsonq '((o.rows||[]).every(r => ((r.baseUtilization === null || r.compareUtilization === null) ? r.utilizationChange === null : Math.abs(r.utilizationChange - (r.compareUtilization - r.baseUtilization)) < 0.005))) ? 1 : 0')" "1"
assert_eq "the amounts the later year recorded reach the report" \
  "$(body_of "$RESULT" | jsonq 'o.totals.compareReleased >= 400 && o.totals.compareObligated >= 200 ? 1 : 0')" "1"
assert_eq "and the table states a rate of its own columns, not a mean of the rows" \
  "$(body_of "$RESULT" | jsonq '(o.totals.compareReleased > 0 ? Math.abs(o.totals.compareUtilization - o.totals.compareObligated / o.totals.compareReleased * 100) < 0.005 : o.totals.compareUtilization === null) ? 1 : 0')" "1"

# The same pair read the other way round builds the same report, not the mirror of it.
CMP_CHANGE="$(body_of "$RESULT" | jsonq 'o.totals.change')"
RESULT="$(request GET "report-data&type=fiscal_comparison&year=2027&compare=2026")"
assert_eq "the pair read the other way round still builds (200)" "$(status_of "$RESULT")" "200"
assert_eq "with the same earlier year as its base" "$(body_of "$RESULT" | jsonq 'o.fiscalYear')" "2026"
assert_eq "and the same change" "$(body_of "$RESULT" | jsonq 'o.totals.change')" "$CMP_CHANGE"

# The same program read the other way: per funding source rather than per office.
RESULT="$(request GET "report-data&type=fiscal_comparison&year=2026&compare=2027&group=funding_source")"
assert_eq "the comparison can group by funding source (200)" "$(status_of "$RESULT")" "200"
assert_eq "and says so on the report" "$(body_of "$RESULT" | jsonq 'o.groupLabel')" "Funding Source"
assert_eq "with a row per funding source" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.entity === 'General Fund') && (o.rows||[]).some(r => r.entity === 'GAD Fund' && r.compareTotal >= 6000)) ? 1 : 0")" "1"

# A pair it cannot report on is refused by the server, not silently mis-drawn by the browser.
assert_eq "comparing a year with itself is refused (422)" "$(status_of "$(request GET "report-data&type=fiscal_comparison&year=2026&compare=2026")")" "422"
assert_eq "a comparison with no other year is refused (422)" "$(status_of "$(request GET "report-data&type=fiscal_comparison&year=2026")")" "422"
assert_eq "an unknown grouping is refused (422)" "$(status_of "$(request GET "report-data&type=fiscal_comparison&year=2026&compare=2027&group=sector")")" "422"
assert_eq "and a year the ledger does not hold (422)" "$(status_of "$(request GET "report-data&type=fiscal_comparison&year=2026&compare=1999")")" "422"

# A one-year report is unaffected: the comparison's two fields reach only the comparison.
assert_eq "a one-year report ignores the comparison's fields (200)" "$(status_of "$(request GET "report-data&type=aip_register&year=2026&compare=2027&group=funding_source")")" "200"
assert_eq "even a grouping it does not use cannot fail it (200)" "$(status_of "$(request GET "report-data&type=aip_register&year=2026&group=sector")")" "200"
assert_eq "and carries no second year" "$(body_of "$(request GET "report-data&type=aip_register&year=2026&compare=2027")" | jsonq '(o.compareFiscalYear === undefined || o.compareFiscalYear === null) ? 1 : 0')" "1"

# The export and the printable page describe the same pair as the on-screen table.
RESULT="$(request GET "report-csv&type=fiscal_comparison&year=2026&compare=2027&group=funding_source")"
assert_eq "the comparison exports to CSV (200)" "$(status_of "$RESULT")" "200"
CMP_CSV="$(body_of "$RESULT")"
assert_eq "and its CSV names the year it is compared with" "$(printf '%s' "$CMP_CSV" | grep -c 'Compared with')" "1"
assert_eq "and the grouping it was read by" "$(printf '%s' "$CMP_CSV" | grep -c 'Grouped by')" "1"
assert_ne "and its CSV carries the released columns" "$(printf '%s' "$CMP_CSV" | grep -c 'FY 2026 Released')" "0"
assert_ne "the utilization movement is in the CSV too" "$(printf '%s' "$CMP_CSV" | grep -c 'Utilization Change (pp)')" "0"
assert_ne "along with the released and obligated movement" "$(printf '%s' "$CMP_CSV" | grep -c 'Released Change')" "0"
assert_ne "each of them, not just one" "$(printf '%s' "$CMP_CSV" | grep -c 'Obligated Change')" "0"
assert_ne "with the release the later year recorded" "$(printf '%s' "$CMP_CSV" | grep -c '400.00')" "0"
CMP_PAGE_STATUS="$(curl -s -o "$WORK/compare.html" -w '%{http_code}' -b "$JAR" -c "$JAR" "$BASE/report.php?type=fiscal_comparison&year=2026&compare=2027")"
assert_eq "the printable comparison page renders (200)" "$CMP_PAGE_STATUS" "200"
assert_eq "and shows the year it is compared with" "$(grep -c 'Compared with' "$WORK/compare.html")" "1"
assert_eq "and the grouping it was read by" "$(grep -c 'Grouped by' "$WORK/compare.html")" "1"
assert_ne "and carries the utilization movement on paper too" "$(grep -c 'Utilization Change (pp)' "$WORK/compare.html")" "0"
assert_ne "with the released and obligated movement printed beside it" "$(grep -c 'Released Change' "$WORK/compare.html")" "0"
assert_ne "which the earlier year has figures for" "$(grep -c 'Obligated Change' "$WORK/compare.html")" "0"

# The probe is removed the way the app removes it, so the later year is left as it was found.
RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], baseRevision: Number(process.argv[2]) }))' "$CMP_ID" "$CMP_REV")")"
assert_eq "the comparison probe is deleted (200)" "$(status_of "$RESULT")" "200"

# --- carrying a finished program forward --------------------------------------------------------
# The year that just ended is the starting point for the next one: carrying its posted program into
# the next fiscal year makes each posted AIP a draft there, for the office it belongs to to adjust
# instead of retyping. Only the posted rows travel -- a draft, a submission and a returned AIP are
# not the finished program -- and a row the target year already holds keeps it, so carrying twice
# is safe. The finished year is normally closed by the time this happens, and a closed year still
# reads: the carry reads the source and writes only into the target.
CARRY_POSTED_REF="$SMOKE_REF-CFP"
CARRY_STAYED_REF="$SMOKE_REF-CFS"
CARRY_POSTED="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-cfp-" + Math.floor(Math.random() * 1000000);
  payload.entry.aipRefCode = process.argv[2];
  payload.entry.ppaDescription = "Smoke carry-forward probe";
  payload.entry.status = "POSTED";
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2026 }));
' "$ENTRY" "$CARRY_POSTED_REF") "
RESULT="$(request POST entry-save "$CARRY_POSTED")"
assert_eq "a posted AIP is written as the finished year's program (200)" "$(status_of "$RESULT")" "200"
CARRY_POSTED_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"
CARRY_PERF="$(node -e '
  const entry = JSON.parse(process.argv[1]);
  const quarters = ["Q1", "Q2", "Q3", "Q4"];
  entry.budgetPerformance = Object.fromEntries(quarters.map(q => [q, { released: 0, obligated: 0, disbursed: 0, accomplishment: 0, remarks: "", proofOfPayment: false, checkNumber: "" }]));
  entry.budgetPerformance.Q1.released = 250;
  entry.budgetPerformance.Q1.obligated = 100;
  process.stdout.write(JSON.stringify({ entry, baseRevision: entry.revision }));
' "$(body_of "$RESULT" | json_obj 'o.entry')") "
RESULT="$(request POST entry-save "$CARRY_PERF")"
assert_eq "and records the quarterly actuals the finished year produced (200)" "$(status_of "$RESULT")" "200"
CARRY_STAYED="$(node -e '
  const payload = JSON.parse(process.argv[1]);
  payload.entry.id = "smoke-cfs-" + Math.floor(Math.random() * 1000000);
  payload.entry.aipRefCode = process.argv[2];
  payload.entry.ppaDescription = "Smoke carry-forward draft that stays put";
  payload.entry.status = "DRAFT";
  process.stdout.write(JSON.stringify({ entry: payload.entry, baseRevision: null, fiscalYear: 2026 }));
' "$ENTRY" "$CARRY_STAYED_REF") "
RESULT="$(request POST entry-save "$CARRY_STAYED")"
assert_eq "a draft is written beside it, still in the office's hands (200)" "$(status_of "$RESULT")" "200"
CARRY_STAYED_ID="$(body_of "$RESULT" | jsonq 'o.entry.id')"

# What the target year already holds, remembered by id, so cleanup can remove exactly what the
# carry adds and nothing that was already there.
CARRY_BEFORE="$(body_of "$(request GET "ledger&year=2027")" | jsonq "((o.entries||[]).map(e => e.id).sort().join(','))")"

# The active year cannot be closed (new work is written into it), so the next year is made active
# for the length of the check and the baseline year is put back at the end of it.
RESULT="$(request POST fiscal-year-set '{"year":2027}')"
assert_eq "the next year is made active so the finished one can be closed (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST fiscal-year-status '{"year":2026,"status":"CLOSED"}')"
assert_eq "and the finished year is closed (200)" "$(status_of "$RESULT")" "200"

RESULT="$(request POST fiscal-carry-forward '{"fromYear":2026,"toYear":2027}')"
assert_eq "a closed finished year's posted program is carried forward (200)" "$(status_of "$RESULT")" "200"
assert_eq "and the answer names the year it came from" "$(body_of "$RESULT" | jsonq 'o.fromYear')" "2026"
assert_eq "and the year the drafts landed in" "$(body_of "$RESULT" | jsonq 'o.toYear')" "2027"
assert_eq "every posted AIP of the finished year became a draft" "$(body_of "$RESULT" | jsonq 'o.carried >= 3 ? 1 : 0')" "1"
assert_eq "and the answer lists them by reference code" "$(body_of "$RESULT" | jsonq "['$SMOKE_REF','$LIFECYCLE_REF','$CARRY_POSTED_REF'].every(ref => (o.carriedRefs||[]).includes(ref)) ? 1 : 0")" "1"
assert_eq "the draft still in the office's hands did not travel" "$(body_of "$RESULT" | jsonq "((o.skippedRefs||[]).find(item => item.refCode === '$CARRY_STAYED_REF')||{}).reason || ''")" "not_posted"
assert_ne "and the planner is told why" "$(body_of "$RESULT" | jsonq "((o.skippedRefs||[]).find(item => item.refCode === '$CARRY_STAYED_REF')||{}).label || ''")" ""

CARRY_TARGET="$(body_of "$(request GET "ledger&year=2027")")"
CARRY_ROW="$(printf '%s' "$CARRY_TARGET" | json_obj "((o.entries||[]).find(e => e.aipRefCode === '$CARRY_POSTED_REF') || null)")"
assert_ne "the carried AIP is in the target year" "$CARRY_ROW" "null"
assert_eq "as a draft" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.status')" "DRAFT"
assert_eq "under the reference code it already had" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.aipRefCode')" "$CARRY_POSTED_REF"
assert_eq "with its amounts" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.psAmount')" "1000"
assert_eq "and the quarterly plan that has to add up to them" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.budgetPlan && o.budgetPlan.Q1.psAmount')" "1000"
assert_eq "the schedule moved onto the year it landed in" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.startDate')" "2027-01-01"
assert_eq "and its completion date with it" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.completionDate')" "2027-06-30"
assert_eq "the finished year's actuals stayed with it" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.budgetPerformance === undefined ? 1 : 0')" "1"
assert_eq "and so did its approval and its remarks" "$(printf '%s' "$CARRY_ROW" | jsonq '((o.approvedBy === undefined || o.approvedBy === null) && (o.adminRemarks === undefined || o.adminRemarks === null)) ? 1 : 0')" "1"
assert_eq "the draft is authored by the account that carried it" "$(printf '%s' "$CARRY_ROW" | jsonq 'o.createdBy')" "Smoke Test"
assert_eq "and it is a row of its own, not the finished year's" "$(printf '%s' "$CARRY_ROW" | jsonq "o.id !== '$CARRY_POSTED_ID' ? 1 : 0")" "1"

# A closed year still reads: the source is exactly as it was, including the actuals the draft left
# behind, and the row that stayed behind is still the office's working copy.
CARRY_SOURCE="$(body_of "$(request GET "ledger&year=2026")")"
CARRY_SOURCE_ROW="$(printf '%s' "$CARRY_SOURCE" | json_obj "((o.entries||[]).find(e => e.id === '$CARRY_POSTED_ID') || null)")"
assert_ne "the finished year still holds its own row" "$CARRY_SOURCE_ROW" "null"
assert_eq "still posted" "$(printf '%s' "$CARRY_SOURCE_ROW" | jsonq 'o.status')" "POSTED"
assert_eq "on the schedule it ran on" "$(printf '%s' "$CARRY_SOURCE_ROW" | jsonq 'o.startDate')" "2026-01-01"
assert_eq "with the actuals it recorded" "$(printf '%s' "$CARRY_SOURCE_ROW" | jsonq 'o.budgetPerformance.Q1.released')" "250"
assert_eq "and the draft beside it is still a draft" "$(printf '%s' "$CARRY_SOURCE" | jsonq "((o.entries||[]).find(e => e.aipRefCode === '$CARRY_STAYED_REF')||{}).status || ''")" "DRAFT"
assert_eq "so the carry is on the audit trail too" "$(body_of "$(request GET audit)" | jsonq "((o.auditLogs||[]).some(entry => entry.action === 'CARRY_FORWARD' && (entry.refCode||'').includes('$CARRY_POSTED_REF')) ? 1 : 0)")" "1"

RESULT="$(request POST fiscal-year-status '{"year":2026,"status":"OPEN"}')"
assert_eq "the finished year is reopened (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST fiscal-year-set '{"year":2026}')"
assert_eq "and the baseline year is active again (200)" "$(status_of "$RESULT")" "200"

# Carrying twice is what the same-code rule is for: the second run recognises the drafts it made
# and adds nothing, which is what makes an interrupted carry safe to repeat.
RESULT="$(request POST fiscal-carry-forward '{"fromYear":2026,"toYear":2027}')"
assert_eq "carrying the same program again succeeds (200)" "$(status_of "$RESULT")" "200"
assert_eq "and creates nothing" "$(body_of "$RESULT" | jsonq 'o.carried')" "0"
assert_eq "because every code is already in the target year" "$(body_of "$RESULT" | jsonq "((o.skippedRefs||[]).filter(item => item.reason === 'already_in_year').length >= 3) ? 1 : 0")" "1"
assert_eq "and the target year gained no second copy" "$(body_of "$(request GET "ledger&year=2027")" | jsonq "((o.entries||[]).filter(e => e.aipRefCode === '$CARRY_POSTED_REF').length)")" "1"

# A pair the carry cannot act on is refused by the server, with the reason a planner needs.
assert_eq "a year cannot be carried into itself (422)" "$(status_of "$(request POST fiscal-carry-forward '{"fromYear":2026,"toYear":2026}')")" "422"
RESULT="$(request POST fiscal-carry-forward '{"fromYear":2026,"toYear":2029}')"
assert_eq "a year the ledger does not hold yet is refused (422)" "$(status_of "$RESULT")" "422"
assert_eq "and the refusal says to open it first" "$(body_of "$RESULT" | jsonq "((o.error||'').includes('Open it first') ? 1 : 0)")" "1"
assert_eq "a source year the ledger does not hold is refused (422)" "$(status_of "$(request POST fiscal-carry-forward '{"fromYear":1999,"toYear":2027}')")" "422"
assert_eq "a target year that is not named at all is refused (422)" "$(status_of "$(request POST fiscal-carry-forward '{"fromYear":2026}')")" "422"
assert_eq "and no year is invented by any of the attempts" "$(body_of "$(request GET fiscal-years)" | jsonq '((o.fiscalYears||[]).some(y => y.year === 2029) ? 1 : 0)')" "0"

# The freeze covers the carry as it covers every other write: drafts are writes.
RESULT="$(request POST fiscal-year-status '{"year":2027,"status":"CLOSED"}')"
assert_eq "the target year is closed (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST fiscal-carry-forward '{"fromYear":2026,"toYear":2027}')"
assert_eq "carrying into a closed year is refused (409)" "$(status_of "$RESULT")" "409"
assert_eq "and the refusal names the frozen year" "$(body_of "$RESULT" | jsonq "((o.error||'').includes('FY 2027') ? 1 : 0)")" "1"
RESULT="$(request POST fiscal-year-status '{"year":2027,"status":"OPEN"}')"
assert_eq "and it is reopened (200)" "$(status_of "$RESULT")" "200"

# The point of the carry is that the office adjusts the draft rather than retyping it, so the
# department the draft belongs to can edit what it was handed. This needs the accounts the script
# creates, so it is reported as skipped rather than silently passed when it cannot run.
if [ "$BOOTSTRAPPED" != "1" ]; then
  skip "the department that receives a carried draft can adjust it (needs the accounts this script creates)"
else
  CARRY_ENC_JAR="$WORK/cookies_carry_encoder.txt"; rm -f "$CARRY_ENC_JAR"
  CARRY_ENC_CSRF="$(sign_in aip_smoke_encoder "$SMOKE_PASS" "$CARRY_ENC_JAR")"
  assert_ne "the department encoder can sign in" "$CARRY_ENC_CSRF" ""
  CARRY_ENC_EDIT="$(node -e '
    const entry = JSON.parse(process.argv[1]);
    entry.ppaDescription = entry.ppaDescription + " (adjusted for the new year)";
    process.stdout.write(JSON.stringify({ entry, baseRevision: entry.revision }));
  ' "$(body_of "$(request_as "$CARRY_ENC_JAR" "$CARRY_ENC_CSRF" GET "ledger&year=2027")" | json_obj "((o.entries||[]).find(e => e.aipRefCode === '$CARRY_POSTED_REF') || null)")") "
  RESULT="$(request_as "$CARRY_ENC_JAR" "$CARRY_ENC_CSRF" POST entry-save "$CARRY_ENC_EDIT")"
  assert_eq "the office the draft belongs to adjusts it (200)" "$(status_of "$RESULT")" "200"
  assert_eq "and the adjustment is what the draft now says" "$(body_of "$RESULT" | jsonq "((o.entry.ppaDescription||'').includes('adjusted for the new year') ? 1 : 0)")" "1"
fi

# Everything the carry created is removed, whatever the target year held before it: the ids that
# were there are remembered and every id that appeared afterwards is deleted, so a row that was
# already in the year is never touched.
CARRY_CREATED="$(body_of "$(request GET "ledger&year=2027")" | jsonq "(o.entries||[]).filter(e => !'$CARRY_BEFORE'.split(',').includes(e.id)).map(e => e.id + '|' + e.revision).join(' ')")"
for ROW in $CARRY_CREATED; do
  RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({id: process.argv[1], baseRevision: Number(process.argv[2])}))' "${ROW%%|*}" "${ROW##*|}")")"
  assert_eq "the draft the carry created is deleted (200)" "$(status_of "$RESULT")" "200"
done
assert_eq "and the target year holds exactly what it held before the carry" "$(body_of "$(request GET "ledger&year=2027")" | jsonq "((o.entries||[]).map(e => e.id).sort().join(','))")" "$CARRY_BEFORE"

RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({id: process.argv[1], baseRevision: Number(process.argv[2])}))' "$CARRY_POSTED_ID" "$(body_of "$(request GET "entry&id=$CARRY_POSTED_ID")" | jsonq 'o.entry.revision')")")"
assert_eq "the posted carry probe is deleted (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({id: process.argv[1], baseRevision: Number(process.argv[2])}))' "$CARRY_STAYED_ID" "$(body_of "$(request GET "entry&id=$CARRY_STAYED_ID")" | jsonq 'o.entry.revision')")")"
assert_eq "and so is the draft that stayed behind (200)" "$(status_of "$RESULT")" "200"
assert_eq "leaving the baseline year with neither of them" "$(body_of "$(request GET "ledger&year=2026")" | jsonq "((o.entries||[]).some(e => e.aipRefCode === '$CARRY_POSTED_REF' || e.aipRefCode === '$CARRY_STAYED_REF') ? 1 : 0)")" "0"

# --- analytics -------------------------------------------------------------------------------
RESULT="$(request GET analytics)"
assert_eq "analytics read succeeds (200)" "$(status_of "$RESULT")" "200"
assert_ne "analytics reports a project count" "$(body_of "$RESULT" | jsonq 'o.kpis.projects')" ""
assert_eq "the administrator's analytics are city-wide" "$(body_of "$RESULT" | jsonq 'o.scope.cityWide')" "true"

# --- bulk import -----------------------------------------------------------------------------
CSV="AIP Ref Code,Programs Projects and Activities,Implementing Office,Start Date,Completion Date,Expected Outputs,Funding Source,PS,MOOE,FE,CO,CC Adaptation,CC Mitigation
$SMOKE_REF-IMP,Imported smoke PPA,Office of the City Planning and Development Coordinator,2026-01-01,2026-12-31,One import,General Fund,10,20,0,30,5,0"
CSV_JSON="$(node -e 'process.stdout.write(JSON.stringify({kind:"aip",csv:process.argv[1]}))' "$CSV")"
RESULT="$(request POST import-validate "$CSV_JSON")"
assert_eq "import preview succeeds (200)" "$(status_of "$RESULT")" "200"
assert_eq "import preview finds no errors" "$(body_of "$RESULT" | jsonq 'o.summary.error')" "0"
IMPORT_HASH="$(body_of "$RESULT" | jsonq 'o.hash')"

RESULT="$(request POST import-commit "$(node -e 'process.stdout.write(JSON.stringify({kind:"aip",csv:process.argv[1],hash:process.argv[2]}))' "$CSV" "$IMPORT_HASH")")"
assert_eq "import commit succeeds (200)" "$(status_of "$RESULT")" "200"
assert_eq "import commit creates one row" "$(body_of "$RESULT" | jsonq 'o.created')" "1"

RESULT="$(request POST import-commit "$(node -e 'process.stdout.write(JSON.stringify({kind:"aip",csv:process.argv[1],hash:"deadbeef"}))' "$CSV")")"
assert_eq "a mismatched import hash is refused (409)" "$(status_of "$RESULT")" "409"

# --- the authorization model ---------------------------------------------------------------
# The reset control is gone from the interface, and the endpoint behind it is off unless a
# deployment deliberately turns it on, so one misplaced click can no longer empty the ledger.
RESULT="$(request POST reset '{}')"
assert_eq "the system reset is refused without AIP_ALLOW_RESET (403)" "$(status_of "$RESULT")" "403"

RESULT="$(request GET me)"
assert_eq "me ships the capability map" "$(body_of "$RESULT" | jsonq 'o.capabilities["manage.users"]')" "true"
assert_eq "me ships the audit capability" "$(body_of "$RESULT" | jsonq 'o.capabilities["view.audit"]')" "true"
# 32: the workbook's 29 sheets plus CPD, OCPDC and OCPDO, which are separate departments there.
assert_eq "me ships the canonical office list" "$(body_of "$RESULT" | jsonq 'o.offices.length')" "32"
assert_eq "me reports this account's office assignment" "$(body_of "$RESULT" | jsonq 'o.user.officeCode')" "CPDO"

# Requirement 4: an administrator may edit the AIP only for the office it is assigned to. The
# smoke administrator belongs to CPDO, so another department's project is out of reach.
RESULT="$(request POST entry-save '{"entry":{"id":"smoke-offscope","aipRefCode":"SMOKE-OFF-1","ppaDescription":"Another office project","officeDepartment":"Office of the City Health Officer","startDate":"2026-01-01","completionDate":"2026-06-30","expectedOutputs":"One","fundingSource":"General Fund","psAmount":1,"mooeAmount":1,"feAmount":0,"coAmount":1,"ccAdaptation":0,"ccMitigation":0,"ccTypologyCode":"N/A","status":"DRAFT"},"baseRevision":null}')"
assert_eq "an AIP for another office is refused (403)" "$(status_of "$RESULT")" "403"

# An office the canonical list does not contain cannot be scoped to any department encoder, so it
# is refused outright rather than stored with no owner.
RESULT="$(request POST entry-save '{"entry":{"id":"smoke-noncanon","aipRefCode":"SMOKE-NC-1","ppaDescription":"Nowhere","officeDepartment":"Some Office We Invented","startDate":"2026-01-01","completionDate":"2026-06-30","expectedOutputs":"One","fundingSource":"General Fund","psAmount":1,"mooeAmount":1,"feAmount":0,"coAmount":1,"ccAdaptation":0,"ccMitigation":0,"ccTypologyCode":"N/A","status":"DRAFT"},"baseRevision":null}')"
assert_eq "an AIP naming an unknown office is refused (422)" "$(status_of "$RESULT")" "422"

if [ "$BOOTSTRAPPED" != "1" ]; then
  skip "the per-role capability checks (need the accounts this script creates; rerun without AIP_USER)"
  skip "the approval queue lifecycle (need the accounts this script creates; rerun without AIP_USER)"
else

# --- per-role capabilities ---------------------------------------------------------------------
SHARED_PASS="$SMOKE_PASS"

# AUDITOR: the role the earlier build could not even store. Its ENUM was missing AUDITOR while the
# account UI offered it, and MySQL is not in strict mode here, so choosing it silently wrote an
# empty role. The migration adds the value back and deactivates any such row.
AUD_JAR="$WORK/cookies_auditor.txt"; rm -f "$AUD_JAR"
AUD_CSRF="$(sign_in aip_smoke_auditor "$SHARED_PASS" "$AUD_JAR")"
assert_ne "the auditor can sign in" "$AUD_CSRF" ""
RESULT="$(request_as "$AUD_JAR" "$AUD_CSRF" GET me)"
assert_eq "the auditor's role survived storage" "$(body_of "$RESULT" | jsonq 'o.user.role')" "AUDITOR"
assert_eq "the auditor reads the audit trail (200)" "$(status_of "$(request_as "$AUD_JAR" "$AUD_CSRF" GET audit)")" "200"
assert_eq "the auditor cannot list accounts (403)" "$(status_of "$(request_as "$AUD_JAR" "$AUD_CSRF" GET users)")" "403"
assert_eq "the auditor cannot write an AIP (403)" "$(status_of "$(request_as "$AUD_JAR" "$AUD_CSRF" POST entry-save '{"entry":{"id":"auditor-nope"}}')")" "403"
assert_eq "the auditor cannot read the budget dashboard (403)" "$(status_of "$(request_as "$AUD_JAR" "$AUD_CSRF" GET budgets)")" "403"
RESULT="$(request_as "$AUD_JAR" "$AUD_CSRF" GET analytics)"
assert_eq "the auditor can read analytics (200)" "$(status_of "$RESULT")" "200"
assert_eq "and its view is city-wide" "$(body_of "$RESULT" | jsonq 'o.scope.cityWide')" "true"

# OFFICE_ADMIN: sees the register, the budget, the obligations and the audit trail, and may leave
# remarks, but account administration and AIP authoring stay out of reach.
OA_JAR="$WORK/cookies_office_admin.txt"; rm -f "$OA_JAR"
OA_CSRF="$(sign_in aip_smoke_office_admin "$SHARED_PASS" "$OA_JAR")"
RESULT="$(request_as "$OA_JAR" "$OA_CSRF" GET me)"
assert_eq "the office administrator can read the budget" "$(body_of "$RESULT" | jsonq 'o.capabilities["view.budget"]')" "true"
assert_eq "the office administrator can read the audit trail" "$(body_of "$RESULT" | jsonq 'o.capabilities["view.audit"]')" "true"
assert_eq "the office administrator can leave remarks" "$(body_of "$RESULT" | jsonq 'o.capabilities["aip.remarks"]')" "true"
assert_eq "the office administrator cannot manage accounts" "$(body_of "$RESULT" | jsonq 'o.capabilities["manage.users"]')" "false"
assert_eq "the office administrator cannot edit the AIP" "$(body_of "$RESULT" | jsonq 'o.capabilities["aip.edit"]')" "false"
assert_eq "the office administrator cannot list accounts (403)" "$(status_of "$(request_as "$OA_JAR" "$OA_CSRF" GET users)")" "403"

# MONITOR: requirement 3 -- it may encode physical and financial performance, and nothing else.
MON_JAR="$WORK/cookies_monitor.txt"; rm -f "$MON_JAR"
MON_CSRF="$(sign_in aip_smoke_monitor "$SHARED_PASS" "$MON_JAR")"
RESULT="$(request_as "$MON_JAR" "$MON_CSRF" GET "entry&id=$ENTRY_ID")"
MON_ENTRY="$(body_of "$RESULT" | json_obj 'o.entry')"
MON_PERF="$(node -e '
  const entry = JSON.parse(process.argv[1]);
  const quarters = ["Q1", "Q2", "Q3", "Q4"];
  entry.budgetPerformance = Object.fromEntries(quarters.map(q => [q, { released: 0, obligated: 0, disbursed: 0, accomplishment: 0, remarks: "", proofOfPayment: false, checkNumber: "" }]));
  entry.budgetPerformance.Q1.released = 100;
  entry.budgetPerformance.Q1.obligated = 60;
  entry.physicalPerformance = { ...Object.fromEntries(quarters.map(q => [q, { target: 10, actual: 5 }])), varianceAsOf: "2026-06-30", remarks: "monitored" };
  process.stdout.write(JSON.stringify({ entry, baseRevision: entry.revision }));
' "$MON_ENTRY")"
RESULT="$(request_as "$MON_JAR" "$MON_CSRF" POST entry-save "$MON_PERF")"
assert_eq "monitoring can record physical and financial performance (200)" "$(status_of "$RESULT")" "200"

RESULT="$(request_as "$MON_JAR" "$MON_CSRF" GET "entry&id=$ENTRY_ID")"
MON_ENTRY="$(body_of "$RESULT" | json_obj 'o.entry')"
assert_eq "the recorded performance is stored" "$(printf '%s' "$MON_ENTRY" | json_obj 'o.budgetPerformance.Q1.obligated')" "60"
MON_CONTENT="$(node -e 'const entry = JSON.parse(process.argv[1]); entry.ppaDescription = "Rewritten by monitoring"; process.stdout.write(JSON.stringify({ entry, baseRevision: entry.revision }));' "$MON_ENTRY")"
RESULT="$(request_as "$MON_JAR" "$MON_CSRF" POST entry-save "$MON_CONTENT")"
assert_eq "monitoring cannot edit the AIP itself (403)" "$(status_of "$RESULT")" "403"
RESULT="$(request_as "$MON_JAR" "$MON_CSRF" POST budget-save '{"entry":{"aipEntryId":"x","description":"monitor budget"}}')"
assert_eq "monitoring cannot write a budget entry (403)" "$(status_of "$RESULT")" "403"
RESULT="$(request_as "$MON_JAR" "$MON_CSRF" POST entry-delete "{\"id\":\"$ENTRY_ID\"}")"
assert_eq "monitoring cannot delete an AIP (403)" "$(status_of "$RESULT")" "403"

# --- the analytics office scope -----------------------------------------------------------------
# The office filter is the server's, not the browser's, and this is the point in the run where it
# can be seen working: the smoke AIP is posted with recorded performance, so a report that covers
# its office must contain it and a report for another office must not -- KPIs included.
RESULT="$(request GET "analytics&office=CPDO")"
assert_eq "analytics can be read for one office (200)" "$(status_of "$RESULT")" "200"
assert_eq "the office filter is echoed back" "$(body_of "$RESULT" | jsonq 'o.scope.officeCode')" "CPDO"
assert_eq "every filtered row belongs to that office" "$(body_of "$RESULT" | jsonq '(o.rows||[]).every(r => r.officeCode === "CPDO")')" "true"
assert_eq "the office's own posted AIP is in its report" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.aipRefCode === '$SMOKE_REF') ? 1 : 0)")" "1"
RESULT="$(request GET "analytics&office=OCBO")"
assert_eq "a second office is readable (200)" "$(status_of "$RESULT")" "200"
assert_eq "but holds none of the first office's rows" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.aipRefCode === '$SMOKE_REF') ? 1 : 0)")" "0"
assert_eq "and none of its appropriation" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.officeCode === 'CPDO') ? 1 : 0)")" "0"
RESULT="$(request GET "analytics&office=NotAnOffice")"
assert_eq "an office that does not exist is refused (422)" "$(status_of "$RESULT")" "422"

# A departmental account reads its own department's exceptions and nothing else. The scope comes
# from the capability matrix rather than the query, so naming another office is refused, and
# asking for every office simply answers with its own.
RESULT="$(request_as "$OA_JAR" "$OA_CSRF" GET analytics)"
assert_eq "the office administrator reads analytics (200)" "$(status_of "$RESULT")" "200"
assert_eq "its view is not city-wide" "$(body_of "$RESULT" | jsonq 'o.scope.cityWide')" "false"
assert_eq "it is confined to its own office" "$(body_of "$RESULT" | jsonq 'o.scope.officeCode')" "CPDO"
assert_eq "every row it sees belongs to that office" "$(body_of "$RESULT" | jsonq '(o.rows||[]).every(r => r.officeCode === "CPDO")')" "true"
assert_eq "including the posted smoke AIP of its own office" "$(body_of "$RESULT" | jsonq "((o.rows||[]).some(r => r.aipRefCode === '$SMOKE_REF') ? 1 : 0)")" "1"
assert_eq "naming another office is refused (403)" "$(status_of "$(request_as "$OA_JAR" "$OA_CSRF" GET "analytics&office=OCBO")")" "403"
RESULT="$(request_as "$OA_JAR" "$OA_CSRF" GET "analytics&office=ALL")"
assert_eq "asking for every office still answers (200)" "$(status_of "$RESULT")" "200"
assert_eq "and changes nothing" "$(body_of "$RESULT" | jsonq 'o.scope.officeCode')" "CPDO"

# The department encoder -- the role that writes the rows -- reads the same office's exceptions.
ENC_JAR="$WORK/cookies_encoder.txt"; rm -f "$ENC_JAR"
ENC_CSRF="$(sign_in aip_smoke_encoder "$SHARED_PASS" "$ENC_JAR")"
assert_ne "the department encoder can sign in" "$ENC_CSRF" ""
RESULT="$(request_as "$ENC_JAR" "$ENC_CSRF" GET me)"
assert_eq "the encoder may read analytics" "$(body_of "$RESULT" | jsonq 'o.capabilities["view.analytics"]')" "true"
assert_eq "but holds no city-wide scope" "$(body_of "$RESULT" | jsonq 'o.capabilities["view.analytics.all"]')" "false"
RESULT="$(request_as "$ENC_JAR" "$ENC_CSRF" GET analytics)"
assert_eq "the encoder reads its own office's exceptions (200)" "$(status_of "$RESULT")" "200"
assert_eq "confined to its own office too" "$(body_of "$RESULT" | jsonq 'o.scope.officeCode')" "CPDO"
assert_eq "the encoder cannot read another office's exceptions (403)" "$(status_of "$(request_as "$ENC_JAR" "$ENC_CSRF" GET "analytics&office=OCBO")")" "403"
assert_eq "and cannot open a fiscal year (403)" "$(status_of "$(request_as "$ENC_JAR" "$ENC_CSRF" POST fiscal-year-set '{"year":2028}')")" "403"
assert_eq "and cannot carry a program forward either (403)" "$(status_of "$(request_as "$ENC_JAR" "$ENC_CSRF" POST fiscal-carry-forward '{"fromYear":2026,"toYear":2027}')")" "403"
assert_eq "so no year was opened by the attempt" "$(body_of "$(request GET fiscal-years)" | jsonq '((o.fiscalYears||[]).some(y => y.year === 2028) ? 1 : 0)')" "0"

# A departmental account with no office is confined to nothing, and the answer says so instead of
# falling back to the city-wide report. The office is cleared and put back through the API.
OA_ID="$(body_of "$(request_as "$OA_JAR" "$OA_CSRF" GET me)" | jsonq 'o.user.id')"
RESULT="$(request POST user-update "{\"id\":$OA_ID,\"officeCode\":\"\"}")"
assert_eq "the office administrator's office is cleared (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request_as "$OA_JAR" "$OA_CSRF" GET analytics)"
assert_eq "an unassigned office administrator still reads the view (200)" "$(status_of "$RESULT")" "200"
assert_eq "but is not treated as city-wide" "$(body_of "$RESULT" | jsonq 'o.scope.cityWide')" "false"
assert_eq "with no office to report on" "$(body_of "$RESULT" | jsonq 'o.scope.officeCode')" ""
assert_eq "so there are no rows" "$(body_of "$RESULT" | jsonq '(o.rows||[]).length')" "0"
assert_eq "and no appropriation to leak" "$(body_of "$RESULT" | jsonq 'o.kpis.appropriation')" "0"
RESULT="$(request POST user-update "{\"id\":$OA_ID,\"officeCode\":\"CPDO\"}")"
assert_eq "the office administrator's office is put back (200)" "$(status_of "$RESULT")" "200"

# --- the approval queue (requirement 2) --------------------------------------------------------
# The Budget Office encoder may do the budget officer's work, but every write it makes is applied
# by the budget officer instead of by itself.
OE_JAR="$WORK/cookies_office_encoder.txt"; rm -f "$OE_JAR"
OE_CSRF="$(sign_in aip_smoke_office_encoder "$SHARED_PASS" "$OE_JAR")"
assert_ne "the budget office encoder can sign in" "$OE_CSRF" ""
RESULT="$(request_as "$OE_JAR" "$OE_CSRF" GET me)"
assert_eq "the budget office encoder's writes are queued, not direct" "$(body_of "$RESULT" | jsonq 'o.capabilities["approval.submit"]')" "true"
assert_eq "the budget office encoder cannot manage accounts" "$(body_of "$RESULT" | jsonq 'o.capabilities["manage.users"]')" "false"
assert_eq "the budget office encoder is pinned to the Budget Office" "$(body_of "$RESULT" | jsonq 'o.user.officeCode')" "OCBO"

# A payload that could never be applied is refused before it ever reaches the queue, because the
# queue validates with the real write and rolls it back.
RESULT="$(request_as "$OE_JAR" "$OE_CSRF" POST budget-save '{"entry":{"id":"","aipEntryId":"no-such-aip","description":"Smoke invalid queued budget","psAmount":1,"mooeAmount":0,"feAmount":0,"coAmount":0},"baseRevision":null}')"
assert_eq "an unapplicable queued payload is refused at submit time (422)" "$(status_of "$RESULT")" "422"

QUEUE_ONE="$(node -e 'process.stdout.write(JSON.stringify({ entry: { id: "", aipEntryId: process.argv[1], description: "Smoke office-encoder budget", psAmount: 1, mooeAmount: 2, feAmount: 0, coAmount: 3, remarks: "" }, baseRevision: null }))' "$ENTRY_ID")"
RESULT="$(request_as "$OE_JAR" "$OE_CSRF" POST budget-save "$QUEUE_ONE")"
assert_eq "the budget office encoder's save is accepted (200)" "$(status_of "$RESULT")" "200"
assert_eq "the save is queued rather than written" "$(body_of "$RESULT" | jsonq 'o.queued')" "true"
REQUEST_ID="$(body_of "$RESULT" | jsonq 'o.request.id')"
assert_ne "the queue returns a request identifier" "$REQUEST_ID" ""

RESULT="$(request GET budgets)"
assert_eq "the queued entry is not in the budget list yet" "$(body_of "$RESULT" | jsonq "((o.entries||[]).find(e => e.description === 'Smoke office-encoder budget')||{}).id ? 1 : 0")" "0"

# A role without the decision capability cannot approve anything, including its own request.
RESULT="$(request_as "$OE_JAR" "$OE_CSRF" POST approval-decide "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], decision: "approve" }))' "$REQUEST_ID")")"
assert_eq "a role without the decision capability cannot approve (403)" "$(status_of "$RESULT")" "403"

# A second request that will be rejected, to prove a rejection changes nothing.
QUEUE_TWO="$(node -e 'process.stdout.write(JSON.stringify({ entry: { id: "", aipEntryId: process.argv[1], description: "Smoke bad queued budget", psAmount: 5, mooeAmount: 0, feAmount: 0, coAmount: 0, remarks: "" }, baseRevision: null }))' "$ENTRY_ID")"
RESULT="$(request_as "$OE_JAR" "$OE_CSRF" POST budget-save "$QUEUE_TWO")"
assert_eq "a second queued save is accepted (200)" "$(status_of "$RESULT")" "200"
REJECT_ID="$(body_of "$RESULT" | jsonq 'o.request.id')"

AP_JAR="$WORK/cookies_approver.txt"; rm -f "$AP_JAR"
AP_CSRF="$(sign_in aip_smoke_approver "$SHARED_PASS" "$AP_JAR")"
RESULT="$(request_as "$AP_JAR" "$AP_CSRF" GET approvals)"
assert_eq "the budget officer can read the queue (200)" "$(status_of "$RESULT")" "200"
assert_eq "the budget officer holds the decision capability" "$(body_of "$RESULT" | jsonq 'o.canDecide')" "true"
assert_eq "the queue holds the pending request" "$(body_of "$RESULT" | jsonq "((o.approvals||[]).find(a => a.id === '$REQUEST_ID')||{}).status || ''")" "PENDING"

RESULT="$(request_as "$AP_JAR" "$AP_CSRF" POST approval-decide "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], decision: "approve", remarks: "smoke approved" }))' "$REQUEST_ID")")"
assert_eq "the budget officer approves the queued save (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request GET budgets)"
assert_eq "the approved change is applied to the budget" "$(body_of "$RESULT" | jsonq "((o.entries||[]).find(e => e.description === 'Smoke office-encoder budget')||{}).id ? 1 : 0")" "1"

RESULT="$(request_as "$AP_JAR" "$AP_CSRF" POST approval-decide "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], decision: "approve" }))' "$REQUEST_ID")")"
assert_eq "an already-decided request cannot be decided again (409)" "$(status_of "$RESULT")" "409"

RESULT="$(request_as "$AP_JAR" "$AP_CSRF" POST approval-decide "$(node -e 'process.stdout.write(JSON.stringify({ id: process.argv[1], decision: "reject", remarks: "not this month" }))' "$REJECT_ID")")"
assert_eq "the budget officer rejects the second request (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request GET budgets)"
assert_eq "a rejected request changes nothing" "$(body_of "$RESULT" | jsonq "((o.entries||[]).find(e => e.description === 'Smoke bad queued budget')||{}).id ? 1 : 0")" "0"

# The requester sees its own requests and their outcome, without the decision controls.
RESULT="$(request_as "$OE_JAR" "$OE_CSRF" GET approvals)"
assert_eq "the requester sees its own queue" "$(body_of "$RESULT" | jsonq "((o.approvals||[]).find(a => a.id === '$REQUEST_ID')||{}).status || ''")" "APPROVED"
assert_eq "the requester cannot decide" "$(body_of "$RESULT" | jsonq 'o.canDecide')" "false"

fi

# --- an administrator may assign itself the office that scopes its authority -------------------
# The account the first install creates has no office, and the office is half of what authorises an
# AIP write, so changing it has to move the session too -- otherwise the administrator has to sign
# out and back in before the controls it just enabled appear.
ADMIN_ID="$(body_of "$(request GET me)" | jsonq 'o.user.id')"
RESULT="$(request POST user-update "{\"id\":$ADMIN_ID,\"officeCode\":\"OCBO\"}")"
assert_eq "an administrator can change its own office (200)" "$(status_of "$RESULT")" "200"
assert_eq "the answer carries the refreshed session" "$(body_of "$RESULT" | jsonq 'o.session.user.officeCode')" "OCBO"
RESULT="$(request GET me)"
assert_eq "the new office survives into the next request" "$(body_of "$RESULT" | jsonq 'o.user.officeCode')" "OCBO"
RESULT="$(request POST user-update "{\"id\":$ADMIN_ID,\"officeCode\":\"CPDO\"}")"
assert_eq "the office is put back (200)" "$(status_of "$RESULT")" "200"
assert_eq "and the session follows it back" "$(body_of "$RESULT" | jsonq 'o.session.user.officeCode')" "CPDO"

# --- cleanup and sign-out --------------------------------------------------------------------
# The approved queued request left a budget entry linked to the smoke AIP, and that link is
# ON DELETE RESTRICT, so the budget row goes first -- through the API, as the administrator.
BUDGETS="$(request GET budgets)"
BUDGET_ID="$(body_of "$BUDGETS" | jsonq "((o.entries||[]).find(e => e.description === 'Smoke office-encoder budget')||{}).id || ''")"
if [ -n "$BUDGET_ID" ]; then
  BUDGET_REV="$(body_of "$BUDGETS" | jsonq "((o.entries||[]).find(e => e.description === 'Smoke office-encoder budget')||{}).revision || 1")"
  RESULT="$(request POST budget-delete "$(node -e 'process.stdout.write(JSON.stringify({id: process.argv[1], baseRevision: Number(process.argv[2])}))' "$BUDGET_ID" "$BUDGET_REV")")"
  assert_eq "the smoke budget entry is deleted (200)" "$(status_of "$RESULT")" "200"
fi

LEDGER="$(request GET ledger)"
IMPORTED_ID="$(body_of "$LEDGER" | jsonq "((o.entries||[]).find(e => e.aipRefCode === '$SMOKE_REF-IMP')||{}).id || ''")"
if [ -n "$IMPORTED_ID" ]; then
  request POST entry-delete "{\"id\":\"$IMPORTED_ID\",\"baseRevision\":1}" >/dev/null
fi
# The row has been written several times by now (posted, then monitored), so the delete carries the
# revision the ledger actually holds rather than a number hard-coded to the old flow.
ENTRY_REV="$(body_of "$LEDGER" | jsonq "((o.entries||[]).find(e => e.id === '$ENTRY_ID')||{}).revision || 1")"
RESULT="$(request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({id: process.argv[1], baseRevision: Number(process.argv[2])}))' "$ENTRY_ID" "$ENTRY_REV")")"
assert_eq "the temporary entry is deleted (200)" "$(status_of "$RESULT")" "200"

# The lifecycle entry written above is removed the same way, at the revision the ledger holds.
LIFECYCLE_FINAL="$(body_of "$LEDGER" | jsonq "((o.entries||[]).find(e => e.aipRefCode === '$LIFECYCLE_REF')||{}).id || ''")"
if [ -n "$LIFECYCLE_FINAL" ]; then
  LIFECYCLE_FINAL_REV="$(body_of "$LEDGER" | jsonq "((o.entries||[]).find(e => e.aipRefCode === '$LIFECYCLE_REF')||{}).revision || 1")"
  request POST entry-delete "$(node -e 'process.stdout.write(JSON.stringify({id:process.argv[1],baseRevision:Number(process.argv[2])}))' "$LIFECYCLE_FINAL" "$LIFECYCLE_FINAL_REV")" >/dev/null
fi

RESULT="$(request POST logout '{}')"
assert_eq "sign-out succeeds (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request GET ledger)"
assert_eq "the ledger is unreadable after sign-out (401)" "$(status_of "$RESULT")" "401"

# --- login throttling ------------------------------------------------------------------------
# The fifth failure is still a plain 401; the next request from the same username and address is
# rate limited, which is what makes the lockout real rather than cosmetic.
THROTTLE_USER="aip_smoke_throttle_$RANDOM"
for attempt in 1 2 3 4 5; do
  RESULT="$(request POST login "{\"username\":\"$THROTTLE_USER\",\"password\":\"wrong-$attempt\"}")"
  assert_eq "throttling: attempt $attempt is refused (401)" "$(status_of "$RESULT")" "401"
done
RESULT="$(request POST login "{\"username\":\"$THROTTLE_USER\",\"password\":\"wrong-6\"}")"
assert_eq "throttling: the sixth attempt is rate limited (429)" "$(status_of "$RESULT")" "429"

# --- account lifecycle checks that need accounts this script created -----------------------------------
# These need a temporary password the server issued, so they only run when the script provisioned
# its own accounts. With AIP_USER/AIP_PASS they are reported as skipped, never as passed.
if [ "$BOOTSTRAPPED" != "1" ]; then
  skip "an expired temporary password is refused (needs an account this script creates; rerun without AIP_USER)"
  skip "the forced password change guard (needs an account this script creates; rerun without AIP_USER)"
else

# --- an expired temporary password -------------------------------------------------------------------
RESULT="$(request POST login "{\"username\":\"$EXPIRED_USER\",\"password\":\"$EXPIRED_PASS\"}")"
assert_eq "an expired temporary password is refused (401)" "$(status_of "$RESULT")" "401"

# --- a forced password change is enforced by the server -------------------------------------------------
JAR="$JAR_FORCED"
RESULT="$(request POST login "{\"username\":\"$FORCED_USER\",\"password\":\"$FORCED_PASS\"}")"
assert_eq "forced change: sign-in succeeds (200)" "$(status_of "$RESULT")" "200"
BODY_CSRF="$(body_of "$RESULT" | jsonq 'o.csrfToken')"
assert_eq "forced change: the session says a change is required" "$(body_of "$RESULT" | jsonq 'o.user.mustChangePassword')" "true"
RESULT="$(request GET ledger)"
assert_eq "forced change: a ledger read is refused (403)" "$(status_of "$RESULT")" "403"
RESULT="$(request POST entry-save '{"entry":{"id":"smoke-forced"}}')"
assert_eq "forced change: a write is refused (403)" "$(status_of "$RESULT")" "403"
RESULT="$(request GET me)"
assert_eq "forced change: the session itself still reads (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST change-password "{\"currentPassword\":\"$FORCED_PASS\",\"newPassword\":\"$FORCED_NEW_PASS\"}")"
assert_eq "forced change: the password can be replaced (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request GET ledger)"
assert_eq "forced change: reads work again afterwards (200)" "$(status_of "$RESULT")" "200"
RESULT="$(request POST change-password "{\"currentPassword\":\"$FORCED_NEW_PASS\",\"newPassword\":\"short\"}")"
assert_eq "forced change: a weak new password is refused (422)" "$(status_of "$RESULT")" "422"
RESULT="$(request POST logout '{}')"
assert_eq "forced change: sign-out succeeds (200)" "$(status_of "$RESULT")" "200"
JAR="$WORK/cookies.txt"
BODY_CSRF=""

fi

echo
if [ "$FAILURES" -gt 0 ]; then
  echo "$FAILURES of $CHECKS smoke checks failed"$([ "$SKIPPED" -gt 0 ] && echo ", $SKIPPED skipped")"."
  exit 1
fi
echo "All $CHECKS smoke checks passed"$([ "$SKIPPED" -gt 0 ] && echo ", $SKIPPED skipped (set no AIP_USER for full coverage)")"."
exit 0
