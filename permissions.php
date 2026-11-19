<?php

declare(strict_types=1);

/**
 * The one place that decides what a role may do.
 *
 * Before this module the rules lived as ~25 inline `$user['role'] === '...'` comparisons spread
 * across api.php, ledger_store.php and assets/js/main.js. Two were already disagreeing with the
 * database, and every new role made that worse: the front end could show a button the server
 * would refuse, and a read endpoint could be reachable by a role nobody intended.
 *
 * Now there is a single capability matrix. The API guards endpoints with it, the store layer
 * guards row-level rules with it, and the front end receives the same matrix on `me`/`login` so
 * the controls it renders can no longer disagree with what the server allows. Hiding a control
 * remains presentation only -- every request is re-checked here.
 *
 * Two kinds of rule:
 *   - role rules, answered by `aip_role_allows()` from the matrix below;
 *   - office rules, answered by `aip_office_matches()`, which scope AIP authoring to the account
 *     assigned to that department. Ledger reads use `aip_assigned_office_scope()` to apply the
 *     same department boundary to ENCODER accounts. `aip_can()` combines role and authoring rules.
 */

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/offices.php';

/** Capabilities that are additionally scoped to the account's assigned office. */
function aip_office_scoped_capabilities(): array
{
    return ['aip.create', 'aip.edit', 'aip.submit'];
}


function aip_capability_matrix(): array
{
    // IT_ADMIN administers accounts and reads the audit trail, and nothing else. It is absent from
    // every ledger, budget, review, obligation, import and fiscal-year row below on purpose: the
    // role's authority is the user table and the audit log, not the program.
    $program = ['ENCODER', 'CPDC_ADMIN', 'BUDGET_ADMIN', 'MONITORING'];
    $citywide = ['CPDC_ADMIN', 'BUDGET_ADMIN'];
    $encoders = ['ENCODER'];
    return [
        'view.ledger' => $program,
        'view.audit' => ['MONITORING', 'IT_ADMIN'],
        'view.budget' => ['CPDC_ADMIN', 'BUDGET_ADMIN'],
        'view.ppa.budget' => ['CPDC_ADMIN', 'BUDGET_ADMIN', 'MONITORING'],
        'view.obligations' => array_values(array_merge($encoders, $citywide, ['MONITORING'])),
        'view.analytics' => array_values(array_merge($citywide, $encoders, ['MONITORING'])),
        'view.analytics.all' => array_values(array_merge($citywide, ['MONITORING'])),
        'view.users' => ['IT_ADMIN'],
        'view.approvals' => array_values(array_merge($citywide, $encoders)),

        'aip.create' => array_values(array_merge($encoders, ['CPDC_ADMIN'])),
        'aip.edit' => array_values(array_merge($encoders, ['CPDC_ADMIN'])),
        'aip.submit' => array_values(array_merge($encoders, ['CPDC_ADMIN'])),
        'aip.review' => ['CPDC_ADMIN'],
        // Bulk clearing is a planning act, so it follows the planning office rather than IT.
        'aip.delete' => ['CPDC_ADMIN'],
        'aip.delete.entry' => ['CPDC_ADMIN'],
        'aip.remarks' => ['CPDC_ADMIN'],
        'aip.plan' => $citywide,
        'aip.performance' => ['MONITORING'],
        // Choosing how an import treats a duplicate reference code is the planning office's
        // decision; every importing role still sees duplicates and the skipped rows.
        'aip.duplicate.override' => ['CPDC_ADMIN'],
        'review.comment' => ['CPDC_ADMIN'],

        'view.reports' => array_values(array_merge($citywide, ['MONITORING'])),
        // Selecting a fiscal year is a read concern every account that reads the program shares;
        // opening, closing and carrying one is the planning office's alone.
        'fiscal.select' => $program,
        'fiscal.manage' => ['CPDC_ADMIN'],

        'budget.write' => $citywide,
        'budget.delete.bulk' => ['BUDGET_ADMIN'],
        'obligation.write' => array_values(array_merge($encoders, $citywide)),
        'obligation.request.create' => array_values(array_merge($encoders, $citywide)),
        'obligation.request.decide' => $citywide,
        'obligation.request.delete' => $encoders,
        'approval.submit' => $encoders,
        'approval.decide' => $citywide,

        'import.aip' => ['CPDC_ADMIN'],
        'import.budget' => ['BUDGET_ADMIN', 'CPDC_ADMIN'],
        'import.monitoring' => ['CPDC_ADMIN', 'MONITORING'],

        'manage.users' => ['IT_ADMIN'],
    ];
}

/** Role membership only: is this capability in the role's gift at all? */
function aip_role_allows(array $user, string $capability): bool
{
    $roles = aip_capability_matrix()[$capability] ?? null;
    return $roles !== null && in_array((string)($user['role'] ?? ''), $roles, true);
}

/**
 * Is the caller assigned to the office the row belongs to?
 *
 * `$legacy` marks a row whose implementing office is not in the canonical list (or is blank).
 * Such a row has no department encoder to own it, so the system administrator may still repair
 * it -- otherwise it would be permanently uneditable, and the only way out would be to edit the
 * database by hand.
 */
function aip_office_matches(array $user, ?string $officeCode, bool $legacy = false): bool
{
    $role = (string)($user['role'] ?? '');
    if ($role === 'CPDC_ADMIN') {
        // The planning office covers the city, and is also the role that repairs a stored row whose
        // implementing office cannot be resolved (there is no department encoder to own it).
        return $officeCode !== null && $officeCode !== '' || $legacy;
    }
    $mine = (string)($user['officeCode'] ?? '');
    if ($officeCode !== null && $officeCode !== '' && $mine !== '' && strcasecmp($mine, $officeCode) === 0) {
        return true;
    }
    return false;
}

/**
 * The full rule: role membership, plus the office scope for authoring capabilities.
 *
 * `$context['officeCode']` is the office the row belongs to (or, for a create, the office the
 * new row will belong to). `$context['legacy']` marks a stored row with no resolvable office.
 */
function aip_can(array $user, string $capability, array $context = []): bool
{
    if (!aip_role_allows($user, $capability)) {
        return false;
    }
    if (!in_array($capability, aip_office_scoped_capabilities(), true)) {
        return true;
    }
    $officeCode = isset($context['officeCode']) && is_string($context['officeCode']) ? $context['officeCode'] : null;
    return aip_office_matches($user, $officeCode, (bool)($context['legacy'] ?? false));
}

/**
 * The office an analytics reader is confined to, or null for the whole city.
 *
 * A departmental encoder reads the exceptions of its
 * own department, and the answer is decided from the capability matrix rather than from a
 * parameter, so naming another office in the request cannot widen it. An office-scoped account
 * that has not been assigned an office is confined to nothing at all: the empty string is a real
 * answer, and the caller is told so instead of being handed the city-wide report.
 */
function aip_analytics_office_scope(array $user): ?string
{
    if (aip_role_allows($user, 'view.analytics.all')) {
        return null;
    }
    return (string)($user['officeCode'] ?? '');
}

/**
 * The ledger office filter for department encoders, or null for roles with their existing
 * role-based read scope. An empty string deliberately means no assigned office and therefore
 * matches no ledger rows.
 */
function aip_assigned_office_scope(array $user): ?string
{
    if ((string)($user['role'] ?? '') !== 'ENCODER') {
        return null;
    }
    return trim((string)($user['officeCode'] ?? $user['office_code'] ?? ''));
}

/** Throws a 403 when a capability is missing, so a guard is one line at the call site. */
function aip_require(array $user, string $capability, string $message, array $context = []): void
{
    if (!aip_can($user, $capability, $context)) {
        throw new ValidationException($message, 403);
    }
}

/**
 * The capability map the browser receives.
 *
 * Role-level answers only: the office rule needs row context the shell does not have at load
 * time, so for the three office-scoped capabilities the client applies the same rule locally
 * (see `canEditAipEntry()` in assets/js/main.js) and the server re-checks it on every write.
 */
function aip_client_capabilities(array $user): array
{
    $capabilities = [];
    foreach (array_keys(aip_capability_matrix()) as $capability) {
        $capabilities[$capability] = aip_role_allows($user, $capability);
    }
    return $capabilities;
}
