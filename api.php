<?php

declare(strict_types=1);

/**
 * API router.
 *
 * Every request is: session + headers -> action dispatch -> store call -> JSON reply.
 * Field errors arrive as ValidationException (whose status the router honours), lost races
 * as ConflictException (409 with the current row), everything else as a generic 500.
 *
 * Authorisation is delegated: `aip_require()` / `aip_role_allows()` from permissions.php answer
 * the role questions, and the store functions answer the row-level ones (which office owns this
 * AIP, which fields may this role touch). `cpdo-register` writes are restricted to the citywide
 * planning and budget administrators.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/ledger_store.php';
require_once __DIR__ . '/fiscal.php';
require_once __DIR__ . '/reviews.php';
require_once __DIR__ . '/reports.php';

aip_send_security_headers(false);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
aip_start_session();
aip_enforce_request_size();

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function session_user(array $account): array
{
    return [
        'id' => (int)$account['id'],
        'username' => $account['username'],
        'name' => $account['display_name'],
        'role' => $account['role'],
        'officeCode' => (string)($account['office_code'] ?? ''),
        'mustChangePassword' => (int)($account['must_change_password'] ?? 0) === 1,
    ];
}

/**
 * The session envelope every sign-in and `me` answer carries.
 *
 * The capability map and the office list travel with the session so the shell can render exactly
 * the controls this account may use, instead of inferring them from the role name. The map is
 * role-level; the office half of the authoring rule is applied per row in the browser and
 * re-checked by the server on every write.
 */
function session_payload(PDO $db, array $user): array
{
    return [
        'user' => $user,
        'csrfToken' => (string)($_SESSION['csrf_token'] ?? ''),
        'capabilities' => aip_client_capabilities($user),
        'offices' => aip_offices(),
        'roleLabels' => aip_role_labels(),
        // The fiscal years travel with the session so the shell can render the year picker and
        // default every form and view to the active one, exactly as the server defaults reads.
        'fiscalYears' => store_fiscal_years($db),
        'activeFiscalYear' => store_active_fiscal_year($db),
    ];
}

try {
    $action = (string)($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'];

    if ($action === 'logout' && $method === 'POST') {
        // Signing out never depends on the account still being usable: an administrator may have
        // just deactivated it, and the session has to be disposable either way.
        $user = is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : null;
        if ($user !== null) {
            verify_csrf();
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $cookie = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $cookie['path'],
                'domain' => $cookie['domain'],
                'secure' => $cookie['secure'],
                'httponly' => $cookie['httponly'],
                'samesite' => $cookie['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();

        if ($user === null) {
            reply(['ok' => true]);
        }

        try {
            add_audit(ledger_database_connection(), $user, 'LOGOUT', 'N/A', 'Signed out.');
        } catch (Throwable $exception) {
            error_log('Sign-out completed, but its audit event could not be saved: ' . $exception->getMessage());
            reply(['ok' => true, 'auditWarning' => 'You are signed out, but the sign-out event could not be recorded.']);
        }
        reply(['ok' => true]);
    }

    $db = ledger_database_connection();
    aip_set_runtime_offices($db->query('SELECT office_code AS code, office_name AS name, sector FROM offices ORDER BY office_name')->fetchAll());

    if ($action === 'login' && $method === 'POST') {
        $payload = input();
        $username = trim((string)($payload['username'] ?? ''));
        if (store_login_is_throttled($db, $username, client_ip())) {
            header('Retry-After: ' . AIP_LOGIN_WINDOW_SECONDS);
            reply(['error' => 'Too many failed sign-in attempts. Try again in a few minutes.'], 429);
        }
        $query = $db->prepare('SELECT user_identifier AS id, username, display_name, role, office_code, password_hash, is_active, must_change_password, temp_password_expires_at FROM users WHERE username = ?');
        $query->execute([$username]);
        $account = $query->fetch();
        if (!$account || !password_verify((string)($payload['password'] ?? ''), $account['password_hash']) || (int)$account['is_active'] !== 1) {
            store_record_login_attempt($db, $username, client_ip(), false);
            reply(['error' => 'Incorrect username or password.'], 401);
        }
        if (!empty($account['temp_password_expires_at']) && strtotime((string)$account['temp_password_expires_at']) < time()) {
            store_record_login_attempt($db, $username, client_ip(), false);
            reply(['error' => 'This temporary password has expired. Ask an administrator to issue a new one.'], 401);
        }
        store_record_login_attempt($db, $username, client_ip(), true);
        session_regenerate_id(true);
        $_SESSION['user'] = session_user($account);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $stamp = $db->prepare('UPDATE users SET last_login_at = NOW() WHERE user_identifier = ?');
        $stamp->execute([(int)$account['id']]);
        add_audit($db, $_SESSION['user'], 'LOGIN', 'N/A', 'Signed in.');
        reply(session_payload($db, $_SESSION['user']));
    }

    $user = signed_in();

    // A forced password change is enforced here, not just in the browser: an account that has
    // not replaced its temporary password can read its own session and change the password, and
    // nothing else. Without this guard the modal was only a suggestion.
    if (!empty($user['mustChangePassword']) && !in_array($action, ['me', 'change-password'], true)) {
        reply(['error' => 'You must change your password before continuing.', 'mustChangePassword' => true], 403);
    }

    if ($action === 'me' && $method === 'GET') {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        reply(session_payload($db, $user));
    }

    if ($action === 'change-password' && $method === 'POST') {
        verify_csrf();
        $payload = input();
        store_change_password($db, $user, (string)($payload['currentPassword'] ?? ''), (string)($payload['newPassword'] ?? ''));
        $_SESSION['user']['mustChangePassword'] = false;
        session_regenerate_id(true);
        add_audit($db, $user, 'PASSWORD_CHANGE', $user['username'], 'Changed their own password.');
        reply(['ok' => true, 'user' => $_SESSION['user']]);
    }

    // ---- fiscal years ------------------------------------------------------------------------
    if ($action === 'fiscal-years' && $method === 'GET') {
        aip_require($user, 'fiscal.select', 'Your role cannot read the fiscal years.');
        reply(['fiscalYears' => store_fiscal_years($db), 'activeFiscalYear' => store_active_fiscal_year($db)]);
    }

    if ($action === 'fiscal-year-set' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'fiscal.manage', 'Only administrators can change the active fiscal year.');
        $payload = input();
        $year = (int)($payload['year'] ?? 0);
        $expectedActiveYear = isset($payload['previousYear']) ? (int)$payload['previousYear'] : null;
        reply(['ok' => true, ...store_set_active_fiscal_year($db, $user, $year, $expectedActiveYear), 'eventId' => last_event_identifier($db)]);
    }

    // Closing a year is the freeze: it stays selectable and reportable, and every write into it is
    // refused by the store rather than by the browser that would have hidden the button.
    if ($action === 'fiscal-year-status' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'fiscal.manage', 'Only administrators can close or reopen a fiscal year.');
        $payload = input();
        $year = (int)($payload['year'] ?? 0);
        $status = (string)($payload['status'] ?? '');
        reply(['ok' => true, ...store_set_fiscal_year_status($db, $user, $year, $status), 'eventId' => last_event_identifier($db)]);
    }

    // Requirement: the year that ended is the starting point for the next one. The posted program
    // of one fiscal year is carried into another as drafts -- one row per posted AIP, for the
    // office it belongs to to adjust -- rather than being retyped. The store answers what was
    // carried, what the target year already held, and what could not be carried and why.
    if ($action === 'fiscal-carry-forward' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'fiscal.manage', 'Only administrators can carry a fiscal year\'s program forward.');
        $payload = input();
        $fromYear = (int)($payload['fromYear'] ?? 0);
        $toYear = (int)($payload['toYear'] ?? 0);
        reply(['ok' => true, ...store_carry_forward($db, $user, $fromYear, $toYear), 'eventId' => last_event_identifier($db)]);
    }

    // ---- reads -------------------------------------------------------------------------------
    if ($action === 'ledger' && $method === 'GET') {
        aip_require($user, 'view.ledger', 'Your role cannot read the ledger.');
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        $officeScope = aip_assigned_office_scope($user);
        reply([
            'entries' => store_ledger_entries($db, $year, $officeScope),
            'auditLogs' => $officeScope === null ? store_audit_logs($db) : [],
            'lastEventId' => store_last_event_identifier($db, $officeScope),
            'fiscalYear' => $year,
        ]);
    }

    if ($action === 'events' && $method === 'GET') {
        aip_require($user, 'view.ledger', 'Your role cannot read the ledger.');
        reply(store_events_since($db, (int)($_GET['since'] ?? 0), (int)($_GET['limit'] ?? 200), aip_assigned_office_scope($user)));
    }

    if ($action === 'entries' && $method === 'GET') {
        aip_require($user, 'view.ledger', 'Your role cannot read the ledger.');
        $ids = isset($_GET['ids']) ? explode(',', (string)$_GET['ids']) : [];
        reply(['entries' => store_entries_by_ids($db, $ids, aip_assigned_office_scope($user))]);
    }

    if ($action === 'review-history' && $method === 'GET') {
        aip_require($user, 'view.ledger', 'Your role cannot read the ledger.');
        $id = (string)($_GET['id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid ledger entry identifier.');
        }
        if (store_get_entry($db, $id, aip_assigned_office_scope($user)) === null) {
            reply(['error' => 'That ledger entry no longer exists.'], 404);
        }
        reply(['events' => store_review_history($db, $id), 'actions' => review_actions()]);
    }

    if ($action === 'entry' && $method === 'GET') {
        aip_require($user, 'view.ledger', 'Your role cannot read the ledger.');
        $id = (string)($_GET['id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid ledger entry identifier.');
        }
        $found = store_get_entry($db, $id, aip_assigned_office_scope($user));
        if ($found === null) {
            reply(['error' => 'That ledger entry no longer exists.'], 404);
        }
        reply(['entry' => $found['entry']]);
    }

    if ($action === 'audit' && $method === 'GET') {
        aip_require($user, 'view.audit', 'Your role cannot read the audit trail.');
        $before = isset($_GET['before']) ? (string)$_GET['before'] : null;
        if ($before !== null && !preg_match('/^[1-9][0-9]{0,19}$/', $before)) {
            throw new ValidationException('Invalid audit log page cursor.');
        }
        $page = store_audit_logs($db, 501, $before);
        $hasMore = count($page) > 500;
        if ($hasMore) {
            array_pop($page);
        }
        reply(['auditLogs' => $page, 'hasMore' => $hasMore]);
    }

    if ($action === 'budgets' && $method === 'GET') {
        aip_require($user, 'view.budget.objects', 'Your role cannot read Executive Budget objects.');
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        $officeScope = null;
        if ((string)($user['role'] ?? '') === 'ENCODER') {
            $officeScope = aip_assigned_office_scope($user);
            if ($officeScope === null || $officeScope === '' || !aip_valid_office_code($officeScope)) {
                reply(['entries' => [], 'officeObjects' => [], 'obligationTotals' => [], 'fiscalYear' => $year]);
            }
        }
        $canViewAugmentations = aip_role_allows($user, 'budget.write');
        $budgetEntries = store_budgets($db, $year, $officeScope, $canViewAugmentations);
        reply([
            'entries' => $budgetEntries,
            'officeObjects' => store_office_expenditure_objects($db, $year, $officeScope, $canViewAugmentations),
            'obligationTotals' => store_budget_obligation_totals($db, $year, $officeScope, $budgetEntries),
            'fiscalYear' => $year,
        ]);
    }

    if ($action === 'ppa-budget-totals' && $method === 'GET') {
        aip_require($user, 'view.ppa.budget', 'Your role cannot read linked PPA annual budget totals.');
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        $officeScope = (string)($user['role'] ?? '') === 'ENCODER'
            ? aip_assigned_office_scope($user)
            : null;
        reply([
            'entries' => (object)store_ppa_budget_totals($db, $year, $officeScope),
            'fiscalYear' => $year,
        ]);
    }

    if ($action === 'cpdo-registers' && $method === 'GET') {
        aip_require($user, 'view.obligations', 'Your role cannot access the obligation register.');
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        reply(['aipEntryIds' => store_cpdo_register_ids($db, $year, aip_assigned_office_scope($user))]);
    }

    if ($action === 'obligation-requests' && $method === 'GET') {
        aip_require($user, 'view.obligations', 'Your role cannot access ObR requests.');
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        store_obligation_requests_remove_unfunded_encoder_objects($db, $user, $year);
        $officeScope = aip_assigned_office_scope($user);
        $officeBudgets = store_obligation_office_budgets($db, $year, $officeScope);
        reply([
            'requests' => store_obligation_requests($db, $user, $year, $officeBudgets),
            'officeBudgets' => $officeBudgets,
            'fiscalYear' => $year,
            'canCreate' => aip_role_allows($user, 'obligation.request.create'),
            'canDecide' => aip_role_allows($user, 'obligation.request.decide'),
        ]);
    }

    if ($action === 'analytics' && $method === 'GET') {
        aip_require($user, 'view.analytics', 'Your role cannot read the analytics report.');
        // The office filter is a ceiling the server applies, not a widening the client may ask
        // for: a departmental account reads its own department's exceptions, and naming another
        // office is refused outright rather than quietly ignored, so an attempt to see past the
        // scope is visible instead of silent. `ALL` resolves to whatever the caller is allowed.
        $scope = aip_analytics_office_scope($user);
        $requested = trim((string)($_GET['office'] ?? ''));
        $wantsEveryOffice = $requested === '' || strcasecmp($requested, 'ALL') === 0;
        $office = $wantsEveryOffice ? null : aip_find_office($requested);
        if (!$wantsEveryOffice && $office === null) {
            throw new ValidationException('Choose an implementing office from the official office list.');
        }
        $requestedCode = $office['code'] ?? null;
        if ($scope !== null) {
            if (!$wantsEveryOffice && strcasecmp((string)$requestedCode, $scope) !== 0) {
                throw new ValidationException('Analytics is limited to the office this account is assigned to.', 403);
            }
            $filter = $scope;
        } else {
            $filter = $requestedCode;
        }
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        $report = store_analytics($db, $filter, $year);
        // The scope is echoed back so the shell can render the picker for a city-wide reader and
        // a fixed label for a confined one, rather than inferring it from its capability map.
        $report['scope'] = [
            'cityWide' => $scope === null,
            'officeCode' => (string)($filter ?? ''),
        ];
        $report['fiscalYear'] = $year;
        reply($report);
    }

    // ---- reports -----------------------------------------------------------------------------
    if (($action === 'report-data' || $action === 'report-csv') && $method === 'GET') {
        aip_require($user, 'view.reports', 'Your role cannot read the reports.');
        $type = (string)($_GET['type'] ?? '');
        if (!report_type_exists($type)) {
            throw new ValidationException('Choose one of the available reports.');
        }
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? null);
        // The comparison names a second year and the grouping it reads by; every other report
        // reads exactly one year in one shape, so both fields are resolved only for the report
        // that uses them -- a stray query string can never fail a report that ignores it. Either
        // year may be any year the ledger holds rather than only the active one.
        $compareYear = null;
        $group = null;
        if (report_needs_comparison($type)) {
            $group = report_resolve_group($_GET['group'] ?? null);
            $requestedCompare = trim((string)($_GET['compare'] ?? ''));
            if ($requestedCompare === '') {
                throw new ValidationException('Choose the fiscal year to compare with.');
            }
            $compareYear = store_resolve_fiscal_year($db, $requestedCompare);
            if ($compareYear === $year) {
                throw new ValidationException('Choose two different fiscal years to compare.');
            }
        }
        // The office parameter follows the analytics rule: a city-wide reader may name one office,
        // a departmental reader is confined to its own, and naming another is refused outright.
        $scope = aip_analytics_office_scope($user);
        $requested = trim((string)($_GET['office'] ?? ''));
        $wantsEveryOffice = $requested === '' || strcasecmp($requested, 'ALL') === 0;
        $office = $wantsEveryOffice ? null : aip_find_office($requested);
        if (!$wantsEveryOffice && $office === null) {
            throw new ValidationException('Choose an implementing office from the official office list.');
        }
        $requestedCode = $office['code'] ?? null;
        if ($scope !== null) {
            if (!$wantsEveryOffice && strcasecmp((string)$requestedCode, $scope) !== 0) {
                throw new ValidationException('Reports are limited to the office this account is assigned to.', 403);
            }
            $filter = $scope;
        } else {
            $filter = $requestedCode;
        }
        $reportsUsingOfficeObligations = ['project_monitoring', 'analytics_exceptions', 'fiscal_comparison'];
        $analyticsRows = in_array($type, $reportsUsingOfficeObligations, true)
            ? store_analytics($db, $filter, $year)['rows']
            : [];
        $compareAnalyticsRows = $type === 'fiscal_comparison' && $compareYear !== null
            ? store_analytics($db, $filter, $compareYear)['rows']
            : [];
        $report = build_report($type, [
            'year' => $year,
            'group' => $group,
            'compareYear' => $compareYear,
            'officeCode' => $filter === null ? null : (string)$filter,
            'officeLabel' => $filter === null ? 'All offices' : (aip_office_name((string)$filter) ?: 'No office assigned'),
            'entries' => store_ledger_entries($db, $year, $filter),
            'compareEntries' => $compareYear === null ? [] : store_ledger_entries($db, $compareYear, $filter),
            'analyticsRows' => $analyticsRows,
            'compareAnalyticsRows' => $compareAnalyticsRows,
            'budgets' => aip_role_allows($user, 'view.budget')
                ? store_budgets($db, $year, null, aip_role_allows($user, 'budget.write'))
                : [],
            'compareBudgets' => $compareYear !== null && aip_role_allows($user, 'view.budget')
                ? store_budgets($db, $compareYear, null, aip_role_allows($user, 'budget.write'))
                : [],
            'officeObjects' => aip_role_allows($user, 'view.budget')
                ? store_office_expenditure_objects($db, $year, null, aip_role_allows($user, 'budget.write'))
                : [],
            'compareOfficeObjects' => $compareYear !== null && aip_role_allows($user, 'view.budget')
                ? store_office_expenditure_objects($db, $compareYear, null, aip_role_allows($user, 'budget.write'))
                : [],
            'officeRequests' => aip_role_allows($user, 'view.budget') || $type === 'cpdo_obligation_register'
                ? store_report_office_requests($db, $year, $filter)
                : [],
            'compareOfficeRequests' => $compareYear !== null && aip_role_allows($user, 'view.budget')
                ? store_report_office_requests($db, $compareYear, $filter)
                : [],
        ]);
        if ($action === 'report-csv') {
            add_audit($db, $user, 'EXPORT_CSV', $report['type'], 'Exported the ' . $report['title'] . ' report for ' . report_period_label($report) . ' (' . $report['officeScope']['label'] . ').');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . report_file_name($report) . '"');
            echo report_csv($report);
            exit;
        }
        reply($report);
    }

    // ---- ledger writes -----------------------------------------------------------------------
    if ($action === 'entry-save' && $method === 'POST') {
        verify_csrf();
        // The coarse gate keeps read-only roles out of the write path; whether *this* account may
        // edit *this* row (its office, its status, which fields) is decided in the store, which
        // is the only place that holds both the stored row and the submitted one.
        if (!aip_role_allows($user, 'aip.edit') && !aip_role_allows($user, 'aip.create') && !aip_role_allows($user, 'aip.performance')) {
            throw new ValidationException('Your role cannot write AIP ledger entries.', 403);
        }
        $payload = input();
        $entry = validate_entry_payload($payload['entry'] ?? null);
        $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
        // A named fiscal year must be one that exists; an unnamed one falls to the active year.
        $fiscalYear = array_key_exists('fiscalYear', $payload) && $payload['fiscalYear'] !== null
            ? store_resolve_fiscal_year($db, $payload['fiscalYear'])
            : null;
        $result = store_save_entry($db, $user, $entry, $baseRevision, $fiscalYear);
        reply(['ok' => true, 'entry' => $result['entry'], 'eventId' => last_event_identifier($db)]);
    }

    if ($action === 'entry-status' && $method === 'POST') {
        verify_csrf();
        if (!aip_role_allows($user, 'aip.submit') && !aip_role_allows($user, 'aip.review')) {
            throw new ValidationException('Your role cannot change an entry\'s review state.', 403);
        }
        $payload = input();
        $id = (string)($payload['id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid ledger entry identifier.');
        }
        $status = (string)($payload['status'] ?? '');
        if (!in_array($status, aip_entry_statuses(), true)) {
            throw new ValidationException('Invalid entry status.');
        }
        $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
        $result = store_entry_status($db, $user, $id, $status, $baseRevision, $payload);
        reply(['ok' => true, 'entry' => $result['entry'], 'eventId' => last_event_identifier($db)]);
    }

    // Requirement: the reviewer's decision endpoint. Approve posts, request-changes and reject
    // return the entry to the encoder with the reason they must carry, and a comment leaves the
    // status alone. Every one of them records an immutable event in the review thread.
    if ($action === 'review-decide' && $method === 'POST') {
        verify_csrf();
        $payload = input();
        $id = (string)($payload['id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid ledger entry identifier.');
        }
        $decision = (string)($payload['decision'] ?? '');
        $message = (string)($payload['message'] ?? '');
        $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
        if ($decision === 'comment') {
            aip_require($user, 'review.comment', 'Your role cannot comment on a submission.');
            $found = store_get_entry($db, $id);
            if ($found === null) {
                reply(['error' => 'That ledger entry no longer exists.'], 404);
            }
            $result = store_entry_status($db, $user, $id, (string)($found['entry']['status'] ?? 'DRAFT'), $baseRevision, ['message' => $message]);
            reply(['ok' => true, 'entry' => $result['entry'], 'eventId' => last_event_identifier($db)]);
        }
        aip_require($user, 'aip.review', 'Only authorized administrators can decide a submitted AIP.');
        $statuses = review_decision_statuses();
        if (!array_key_exists($decision, $statuses)) {
            throw new ValidationException('Choose whether to approve, request changes, or reject this AIP.');
        }
        if (review_decision_requires_message($decision) && trim($message) === '') {
            throw new ValidationException('A reason is required when requesting changes or rejecting an AIP.');
        }
        $extra = ['message' => $message];
        if ($decision === 'approve') {
            $extra['approvedBy'] = $user['name'];
        }
        $result = store_entry_status($db, $user, $id, $statuses[$decision], $baseRevision, $extra);
        reply(['ok' => true, 'entry' => $result['entry'], 'decision' => $decision, 'eventId' => last_event_identifier($db)]);
    }

    if ($action === 'clear-active-aips' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'aip.delete', 'Only CPDC administrators can clear AIP ledger entries.');
        $payload = input();
        $expectedYear = filter_var($payload['fiscalYear'] ?? null, FILTER_VALIDATE_INT);
        if ($expectedYear === false || $expectedYear === null) {
            throw new ValidationException('Confirm the active fiscal year before clearing AIP entries.');
        }
        reply(['ok' => true, ...store_clear_active_aips($db, $user, (int)$expectedYear)]);
    }

    if ($action === 'clear-active-budgets' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'budget.delete.bulk', 'Only Budget administrators can clear the active-year budget.');
        $payload = input();
        $expectedYear = filter_var($payload['fiscalYear'] ?? null, FILTER_VALIDATE_INT);
        if ($expectedYear === false || $expectedYear === null) {
            throw new ValidationException('Confirm the active fiscal year before clearing the budget.');
        }
        reply(['ok' => true, ...store_clear_active_budgets($db, $user, (int)$expectedYear)]);
    }

    if ($action === 'entry-delete' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'aip.delete.entry', 'Your role cannot delete individual AIP entries.');
        $payload = input();
        $id = (string)($payload['id'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid ledger entry identifier.');
        }
        $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
        $deleted = store_delete_entry($db, $user, $id, $baseRevision);
        reply(['ok' => true, 'deleted' => $id, ...$deleted, 'eventId' => last_event_identifier($db)]);
    }

    // ---- budget writes -----------------------------------------------------------------------
    if ($action === 'cpdo-register' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'obligation.write', 'Your role cannot update the CPDO obligation register.');
        $payload = input();
        $result = store_cpdo_save($db, $user, $payload);
        reply(['ok' => true, 'entry' => $result['entry'], 'eventId' => last_event_identifier($db)]);
    }

    if ($action === 'obligation-request' && $method === 'POST') {
        verify_csrf();
        $payload = input();
        $year = store_resolve_fiscal_year($db, $payload['fiscalYear'] ?? null);
        $request = store_obligation_request_create($db, $user, $payload, $year);
        reply(['ok' => true, 'request' => $request]);
    }

    if ($action === 'office-expenditure-object' && $method === 'POST') {
        verify_csrf();
        $payload = input();
        $year = store_resolve_fiscal_year($db, $payload['fiscalYear'] ?? null);
        $object = store_office_expenditure_object_create($db, $user, $payload, $year);
        reply(['ok' => true, 'object' => $object]);
    }

    if ($action === 'office-expenditure-object-update' && $method === 'POST') {
        verify_csrf();
        $object = store_office_expenditure_object_update($db, $user, input());
        reply(['ok' => true, 'object' => $object]);
    }

    if ($action === 'office-expenditure-object-adopt' && $method === 'POST') {
        verify_csrf();
        $object = store_office_expenditure_object_adopt($db, $user, input());
        reply(['ok' => true, 'object' => $object]);
    }

    if ($action === 'office-expenditure-object-delete' && $method === 'POST') {
        verify_csrf();
        store_office_expenditure_object_delete($db, $user, input());
        reply(['ok' => true]);
    }

    if ($action === 'office-expenditure-object-index-save' && $method === 'POST') {
        verify_csrf();
        $result = store_office_expenditure_object_index_save($db, $user, input());
        reply(['ok' => true, ...$result]);
    }

    if ($action === 'office-expenditure-object-index-transaction-edit' && $method === 'POST') {
        verify_csrf();
        $result = store_office_expenditure_object_index_transaction_edit($db, $user, input());
        reply(['ok' => true, ...$result]);
    }

    if ($action === 'obligation-request-status' && $method === 'POST') {
        verify_csrf();
        $payload = input();
        $identifier = (string)($payload['id'] ?? '');
        if (!preg_match('/^obr-[a-f0-9]{32}$/', $identifier)) {
            throw new ValidationException('Invalid ObR request identifier.');
        }
        $result = store_obligation_request_decide($db, $user, $identifier, (string)($payload['status'] ?? ''), (string)($payload['remarks'] ?? ''));
        reply(['ok' => true, ...$result]);
    }

    if ($action === 'obligation-request-delete' && $method === 'POST') {
        verify_csrf();
        $payload = input();
        $identifier = (string)($payload['id'] ?? '');
        if (!preg_match('/^obr-[a-f0-9]{32}$/', $identifier)) {
            throw new ValidationException('Invalid ObR request identifier.');
        }
        store_obligation_request_delete($db, $user, $identifier);
        reply(['ok' => true, 'deleted' => $identifier]);
    }

    if ($action === 'budget-save' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'budget.write', 'Your role cannot edit Executive Budget entries.');
        $payload = input();
        $entry = is_array($payload['entry'] ?? null) ? $payload['entry'] : [];
        if (isset($entry['id']) && !is_string($entry['id'])) {
            throw new ValidationException('Invalid budget entry identifier.');
        }
        $identifier = trim((string)($entry['id'] ?? ''));
        if ($identifier === '') {
            throw new ValidationException('New Executive Budget entries must be added through the authorized import workflow.', 403);
        }
        $result = store_budget_save($db, $user, $payload);
        reply(['ok' => true, 'id' => $result['id'], 'revision' => $result['revision']]);
    }

    if ($action === 'budget-adopt' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'budget.adopt', 'Your role cannot approve or adopt Executive Budget entries.');
        $payload = input();
        $id = trim((string)($payload['id'] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid Executive Budget entry.');
        }
        $baseRevision = isset($payload['baseRevision']) ? (int)$payload['baseRevision'] : null;
        reply(['ok' => true, ...store_budget_adopt($db, $user, $id, $baseRevision)]);
    }

    if ($action === 'budget-index-append' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'budget.write', 'Your role cannot add Index of Expenditure records.');
        $payload = input();
        $id = trim((string)($payload['id'] ?? ''));
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid Executive Budget entry.');
        }
        $baseRevision = isset($payload['baseRevision']) ? (int)$payload['baseRevision'] : null;
        reply(['ok' => true, ...store_budget_append_expenditure_indexes($db, $user, $id, $baseRevision, $payload['indexes'] ?? null)]);
    }

    if ($action === 'budget-index-transaction-edit' && $method === 'POST') {
        verify_csrf();
        reply(['ok' => true, ...store_budget_edit_expenditure_transaction($db, $user, input())]);
    }

    if ($action === 'budget-augment' && $method === 'POST') {
        verify_csrf();
        reply(['ok' => true, ...store_budget_augment($db, $user, input())]);
    }

    if ($action === 'budget-augmentation-decision' && $method === 'POST') {
        verify_csrf();
        reply(['ok' => true, ...store_budget_augmentation_decide($db, $user, input())]);
    }

    if ($action === 'budget-augmentation-edit' && $method === 'POST') {
        verify_csrf();
        reply(['ok' => true, ...store_budget_edit_augmentation($db, $user, input())]);
    }

    if ($action === 'budget-recap-save' && $method === 'POST') {
        verify_csrf();
        $result = store_budget_recap_save($db, $user, input());
        reply(['ok' => true, ...$result]);
    }

    if ($action === 'budget-delete' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'budget.write', 'Your role cannot delete Executive Budget entries.');
        $payload = input();
        if (!is_string($payload['id'] ?? null)) {
            throw new ValidationException('Invalid budget entry.');
        }
        $id = trim($payload['id']);
        if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
            throw new ValidationException('Invalid budget entry.');
        }
        $baseRevision = (isset($payload['baseRevision']) && $payload['baseRevision'] !== null) ? (int)$payload['baseRevision'] : null;
        store_budget_delete($db, $user, $id, $baseRevision);
        reply(['ok' => true]);
    }

    // ---- bulk import -------------------------------------------------------------------------
    if (($action === 'import-validate' || $action === 'import-commit' || $action === 'import-office-apply') && $method === 'POST') {
        verify_csrf();
        $payload = input();
        $kind = (string)($payload['kind'] ?? '');
        $csv = (string)($payload['csv'] ?? '');
        $alreadyApproved = ($payload['alreadyApproved'] ?? false) === true;
        if (!in_array($kind, ['aip', 'budget', 'monitoring'], true)) {
            throw new ValidationException('Choose whether you are importing AIP/PPA, budget, or PPA monitoring rows.');
        }
        if ($alreadyApproved) {
            aip_require($user, 'aip.review', 'Only an authorized AIP reviewer can import entries as already approved.');
            if ($kind !== 'aip') {
                throw new ValidationException('Only AIP entries can be marked as already approved.');
            }
        }
        $capability = ['aip' => 'import.aip', 'budget' => 'import.budget', 'monitoring' => 'import.monitoring'][$kind];
        $message = [
            'aip' => 'Your role cannot import AIP/PPA rows.',
            'budget' => 'Your role cannot import budget rows.',
            'monitoring' => 'Your role cannot import PPA monitoring data.',
        ][$kind];
        aip_require($user, $capability, $message);
        if (trim($csv) === '') {
            throw new ValidationException('Choose a CSV file to import.');
        }
        $year = store_resolve_fiscal_year($db, $_GET['year'] ?? ($payload['fiscalYear'] ?? null));
        if ($action === 'import-validate' || $action === 'import-office-apply') {
            if ($kind === 'monitoring') {
                if ($action === 'import-office-apply') {
                    throw new ValidationException('Monitoring imports must use an existing office.');
                }
                $preview = import_validate($kind, $csv, [], [], false, false, store_ledger_entries($db, $year));
                unset($preview['updates']);
                unset($preview['revisionHash']);
                reply($preview);
            }
            [$existing, $posted, $postedEntries, $budgetEntries, $officeObjects] = store_import_context($db, $year, $kind === 'budget');
            $preview = import_validate($kind, $csv, array_keys($existing), array_keys($posted), $kind === 'aip' && (string)$user['role'] === 'CPDC_ADMIN', $alreadyApproved, $postedEntries, $year, $budgetEntries, $officeObjects);
            if ($action === 'import-office-apply') {
                $line = $payload['line'] ?? null;
                if (!is_int($line) || $line < 2) {
                    throw new ValidationException('Choose a valid import row.');
                }
                $office = import_office_apply_target($preview, $line);
                $db->beginTransaction();
                $created = false;
                try {
                    $findOffice = $db->prepare('SELECT office_name FROM offices WHERE office_code = ? FOR UPDATE');
                    $findOffice->execute([$office['code']]);
                    $existingName = $findOffice->fetchColumn();
                    if ($existingName === false) {
                        $db->prepare('INSERT INTO offices (office_code, office_name, sector) VALUES (?, ?, ?)')->execute([$office['code'], $office['name'], '']);
                        add_audit($db, $user, 'CREATE_OFFICE', $office['code'], 'Created office "' . $office['name'] . '" from an import preview.');
                        $created = true;
                    } elseif (aip_normalize_office((string)$existingName) !== aip_normalize_office($office['name'])) {
                        throw new ConflictException('The proposed office code is already assigned. Preview the file again.');
                    }
                    $db->commit();
                } catch (Throwable $exception) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $exception;
                }
                aip_add_runtime_office(['code' => $office['code'], 'name' => $office['name'], 'sector' => '']);
                $preview = import_validate($kind, $csv, array_keys($existing), array_keys($posted), $kind === 'aip' && (string)$user['role'] === 'CPDC_ADMIN', $alreadyApproved, $postedEntries, $year, $budgetEntries, $officeObjects);
                reply([...$preview, 'officeApplied' => ['code' => $office['code'], 'name' => $office['name'], 'created' => $created]]);
            }
            reply($preview);
        }
        $result = store_import_commit($db, $user, $kind, $csv, (string)($payload['hash'] ?? ''), $year, $alreadyApproved);
        reply(['ok' => true, ...$result, 'eventId' => last_event_identifier($db)]);
    }

    // ---- accounts ----------------------------------------------------------------------------
    if ($action === 'users' && $method === 'GET') {
        aip_require($user, 'manage.users', 'Administrator access required.');
        reply([
            'users' => store_users($db),
            'offices' => aip_offices(),
            'roles' => aip_user_roles(),
            'roleLabels' => aip_role_labels(),
        ]);
    }

    if ($action === 'users' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'manage.users', 'Administrator access required.');
        store_user_create($db, $user, input());
        reply(['ok' => true]);
    }

    if ($action === 'user-update' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'manage.users', 'Administrator access required.');
        $payload = input();
        store_user_update($db, $user, $payload);
        // An administrator is the only account that can edit itself, and the office assignment is
        // half of what scopes its AIP authority: the incumbent administrator account starts with no
        // office, so it has to be able to give itself one without signing out and back in. Re-read
        // the row and answer with the refreshed session whenever the edit targeted the caller.
        if ((int)($payload['id'] ?? 0) === (int)$user['id']) {
            $fresh = $db->prepare('SELECT user_identifier AS id, username, display_name, role, office_code, is_active, must_change_password FROM users WHERE user_identifier = ?');
            $fresh->execute([(int)$user['id']]);
            $account = $fresh->fetch();
            if ($account) {
                $_SESSION['user'] = session_user($account);
                reply(['ok' => true, 'session' => session_payload($db, $_SESSION['user'])]);
            }
        }
        reply(['ok' => true]);
    }

    if ($action === 'user-delete' && $method === 'POST') {
        verify_csrf();
        aip_require($user, 'manage.users', 'Administrator access required.');
        $payload = input();
        store_user_delete($db, $user, (int)($payload['id'] ?? 0));
        reply(['ok' => true]);
    }

    if ($action === 'audit' && $method === 'POST') {
        verify_csrf();
        $event = input();
        $action = (string)($event['action'] ?? '');
        if (!in_array($action, ['EXPORT_CSV', 'EXPORT_XLSX'], true)) {
            throw new ValidationException('This audit event is recorded by the server.', 403);
        }
        add_audit($db, $user, $action, (string)($event['refCode'] ?? 'ALL'), (string)($event['details'] ?? 'Exported ledger data.'));
        reply(['ok' => true]);
    }

    // The system reset has no web action. Clearing a year's program is destructive and rare, so it
    // lives in tools/reset.php, which is command line only and still requires AIP_ALLOW_RESET=1.

    reply(['error' => 'Unknown action.'], 404);
} catch (ValidationException $exception) {
    reply(['error' => $exception->getMessage()], $exception->status());
} catch (ConflictException $exception) {
    reply_conflict($exception);
} catch (Throwable $exception) {
    error_log('AIP ledger error: ' . $exception->getMessage());
    if ($exception instanceof PDOException
        && (in_array((string)$exception->getCode(), ['42S02', '42S22'], true)
            || str_contains($exception->getMessage(), 'Unknown column'))) {
        reply(['error' => 'The database schema is out of date. Run "php migrate.php" or open setup.php once.'], 500);
    }
    reply(['error' => 'Server error. Check that MySQL is running and the database is configured.'], 500);
}
