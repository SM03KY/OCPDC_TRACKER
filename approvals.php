<?php

declare(strict_types=1);

/**
 * The approval queue.
 *
 * Requirement: departmental encoders may submit obligation requests, but nothing they write takes
 * effect until an authorized administrator approves it. This module is that two-phase
 * write.
 *
 * A queued request stores the exact payload the direct endpoint would have received, together
 * with the revision the requester was looking at. Approval re-validates and re-applies that
 * payload through the same store functions the direct path uses, so a queued write cannot reach
 * the database by any route the direct write could not -- and the stored revision means a request
 * that has gone stale is refused with a conflict instead of overwriting newer work.
 *
 * The table is not created here: schema.php owns the DDL (it already existed in the target
 * database from an earlier prototype, and the migration adopts it).
 */

require_once __DIR__ . '/exceptions.php';
require_once __DIR__ . '/permissions.php';

/**
 * The kinds of queued work, and the label the inbox shows.
 *
 * Only the two writes the office encoder actually owns are listed. The earlier prototype's table
 * also reserved `budget_plan` and `performance`, but neither is reachable: the quarterly plan and
 * the performance blocks belong to `aip.plan`/`aip.performance`, which encoders do not
 * hold, so a request of that kind could be queued and then found un-applicable at decision time.
 * The stored ENUM keeps the reserved values (widening an existing column buys nothing), while
 * this map is the code's list and `approval_replay()` is what has to be able to apply each entry.
 */
function approval_request_types(): array
{
    return [
        'budget_entry' => 'Executive Budget entry',
        'obligation_register' => 'Obligation register',
    ];
}

function approval_actions(): array
{
    return ['create', 'update', 'delete'];
}

function approval_pending_status(): string
{
    return 'PENDING';
}

/**
 * Records a queued write.
 *
 * The caller is responsible for validating the payload first: a request that could never be
 * applied should never reach the inbox. $summary is the one-line description the approver reads.
 */
function store_approval_submit(PDO $db, array $user, string $type, string $action, ?string $targetId, ?int $baseRevision, array $payload, string $summary): array
{
    if (!array_key_exists($type, approval_request_types())) {
        throw new ValidationException('That kind of change cannot be queued for approval.');
    }
    if (!in_array($action, approval_actions(), true)) {
        throw new ValidationException('That approval action is not recognised.');
    }
    $identifier = 'apr-' . bin2hex(random_bytes(16));
    $insert = $db->prepare('INSERT INTO approval_requests (request_identifier, request_type, action, target_identifier, base_revision, payload, summary, status, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([
        $identifier,
        $type,
        $action,
        $targetId === null ? null : substr($targetId, 0, 80),
        max(0, (int)$baseRevision),
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        substr($summary, 0, 400),
        approval_pending_status(),
        (int)$user['id'],
    ]);
    add_audit($db, $user, 'APPROVAL_REQUESTED', (string)($targetId ?? 'N/A'), 'Queued for authorized administrator approval: ' . $summary);
    return [
        'id' => $identifier,
        'type' => $type,
        'action' => $action,
        'target' => $targetId,
        'summary' => $summary,
        'status' => approval_pending_status(),
    ];
}

/**
 * The inbox.
 *
 * A decider sees every request; everyone else sees only the ones they raised, so an encoder can
 * follow the progress of its own work without reading the whole queue.
 */
function store_approvals(PDO $db, array $user, int $limit = 200): array
{
    $limit = max(1, min($limit, 500));
    $mayDecide = aip_role_allows($user, 'approval.decide');
    $sql = 'SELECT r.request_identifier AS id, r.request_type AS type, r.action, r.target_identifier AS target, r.summary, r.status, r.decision_remarks AS remarks, r.requested_at AS requestedAt, r.decided_at AS decidedAt, requester.display_name AS requestedBy, decider.display_name AS decidedBy'
        . ' FROM approval_requests r'
        . ' LEFT JOIN users requester ON requester.user_identifier = r.requested_by'
        . ' LEFT JOIN users decider ON decider.user_identifier = r.decided_by';
    $params = [];
    if (!$mayDecide) {
        $sql .= ' WHERE r.requested_by = ?';
        $params[] = (int)$user['id'];
    }
    $sql .= ' ORDER BY (r.status = ?) DESC, r.requested_at DESC, r.request_identifier DESC LIMIT ?';
    $params[] = approval_pending_status();
    $params[] = $limit;
    $statement = $db->prepare($sql);
    $bind = 1;
    foreach ($params as $value) {
        $statement->bindValue($bind++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $statement->execute();
    $types = approval_request_types();
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['typeLabel'] = $types[$row['type']] ?? (string)$row['type'];
    }
    unset($row);
    return $rows;
}

function store_approval_get(PDO $db, string $identifier): ?array
{
    $statement = $db->prepare('SELECT request_identifier AS id, request_type AS type, action, target_identifier AS target, base_revision, payload, summary, status, requested_by, decision_remarks AS remarks FROM approval_requests WHERE request_identifier = ?');
    $statement->execute([$identifier]);
    $row = $statement->fetch();
    if (!$row) {
        return null;
    }
    $row['base_revision'] = (int)$row['base_revision'];
    $decoded = json_decode((string)$row['payload'], true);
    $row['decoded'] = is_array($decoded) ? $decoded : [];
    return $row;
}

/**
 * Approves or rejects a queued request.
 *
 * The decision is claimed with a guarded UPDATE before anything is applied, so two approvers
 * pressing the button at the same moment cannot both act on the same request. If the apply then
 * fails -- a stale revision, a validation rule that no longer holds -- the claim is released and
 * the request stays pending, which is what makes a refused approval retryable rather than lost.
 */
function store_approval_decide(PDO $db, array $user, string $identifier, string $decision, string $remarks): array
{
    if (!in_array($decision, ['approve', 'reject'], true)) {
        throw new ValidationException('Choose whether to approve or reject this request.');
    }
    $request = store_approval_get($db, $identifier);
    if ($request === null) {
        throw new ValidationException('That approval request no longer exists.', 404);
    }
    if ($request['status'] !== approval_pending_status()) {
        throw new ConflictException('This request has already been ' . strtolower((string)$request['status']) . '.');
    }
    if ($request['requested_by'] !== null && (int)$request['requested_by'] === (int)$user['id']) {
        throw new ValidationException('A request must be approved by someone other than the person who raised it.', 403);
    }
    $remarks = trim($remarks);
    if (strlen($remarks) > 1000) {
        throw new ValidationException('Decision remarks must be 1,000 characters or fewer.');
    }

    $status = $decision === 'approve' ? 'APPROVED' : 'REJECTED';
    $claim = $db->prepare('UPDATE approval_requests SET status = ?, decided_by = ?, decided_at = NOW(), decision_remarks = ? WHERE request_identifier = ? AND status = ?');
    $claim->execute([$status, (int)$user['id'], $remarks, $identifier, approval_pending_status()]);
    if ($claim->rowCount() !== 1) {
        throw new ConflictException('Someone else already decided this request. Reload the approval inbox.');
    }

    try {
        if ($decision === 'approve') {
            approval_apply($db, $user, $request);
        }
    } catch (Throwable $exception) {
        $release = $db->prepare('UPDATE approval_requests SET status = ?, decided_by = NULL, decided_at = NULL, decision_remarks = ? WHERE request_identifier = ?');
        $release->execute([approval_pending_status(), $remarks, $identifier]);
        throw $exception;
    }

    add_audit(
        $db,
        $user,
        $decision === 'approve' ? 'APPROVAL_GRANTED' : 'APPROVAL_REJECTED',
        (string)($request['target'] ?? 'N/A'),
        ($decision === 'approve' ? 'Applied' : 'Rejected') . ' queued request ' . $identifier . ': ' . (string)$request['summary'] . ($remarks === '' ? '' : ' (' . $remarks . ')')
    );
    return ['ok' => true, 'id' => $identifier, 'status' => $status];
}

/**
 * Replays a queued payload through the same store function the direct write would have used.
 *
 * Submission validates through this function and approval applies through it, so a request kind
 * cannot be accepted into the queue and then turn out to be un-applicable when an authorized
 * administrator presses approve: the two paths are the same code, not two lists that have to be kept in step.
 */
function approval_replay(PDO $db, array $actor, string $type, string $action, array $payload): void
{
    if (!is_array($payload) || $payload === []) {
        throw new ValidationException('This request has no stored change to apply.');
    }
    if ($type === 'budget_entry') {
        if ($action === 'delete') {
            $id = (string)($payload['id'] ?? '');
            if (!preg_match('/^[a-zA-Z0-9_-]{1,80}$/', $id)) {
                throw new ValidationException('This request no longer carries a valid budget entry.');
            }
            store_budget_delete($db, $actor, $id, isset($payload['baseRevision']) ? (int)$payload['baseRevision'] : null);
            return;
        }
        store_budget_save($db, $actor, $payload);
        return;
    }
    if ($type === 'obligation_register') {
        store_cpdo_save($db, $actor, $payload);
        return;
    }
    throw new ValidationException('That kind of change cannot be queued for approval.');
}

/** Applies an approved request. */
function approval_apply(PDO $db, array $user, array $request): void
{
    approval_replay($db, $user, (string)$request['type'], (string)$request['action'], $request['decoded'] ?? []);
}

/**
 * Validates a payload by running the real write inside a transaction and rolling it back.
 *
 * A queued payload has to satisfy exactly the rules a direct write satisfies, and the write
 * function is the only complete statement of those rules. Borrowing it here -- rather than
 * restating the validation and letting the two drift apart -- is the reason this exists. Nothing
 * is persisted: the transaction this opens is always rolled back, so the audit rows and change
 * feed events the write produces are discarded with it.
 *
 * The acting user keeps its identity but takes the budget administrator's role for the duration, because the
 * direct-write guards are exactly what routes this role to the queue in the first place. Every
 * value the write actually inspects -- amounts, dates, the referenced AIP, the revision -- is the
 * requester's, untouched.
 */
function approval_validate_payload(PDO $db, array $user, string $type, string $action, array $payload): void
{
    $officeScope = aip_assigned_office_scope($user);
    if ($type === 'obligation_register' && $officeScope !== null) {
        $aipEntryId = trim((string)($payload['aipEntryId'] ?? ''));
        if (store_get_entry($db, $aipEntryId, $officeScope) === null) {
            throw new ValidationException('That ledger entry is not available to this office.', 403);
        }
    }
    $actor = $user;
    $actor['role'] = 'BUDGET_ADMIN';
    $db->beginTransaction();
    try {
        approval_replay($db, $actor, $type, $action, $payload);
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

/** The number of requests still waiting for a decision, for the inbox badge. */
function store_approval_pending_count(PDO $db): int
{
    return (int)$db->query("SELECT COUNT(*) FROM approval_requests WHERE status = 'PENDING'")->fetchColumn();
}

/**
 * The badge count as this account sees it: every pending request for a decider, its own for a role
 * that can only raise them.
 */
function store_approval_visible_pending_count(PDO $db, array $user): int
{
    if (aip_role_allows($user, 'approval.decide')) {
        return store_approval_pending_count($db);
    }
    $statement = $db->prepare("SELECT COUNT(*) FROM approval_requests WHERE status = ? AND requested_by = ?");
    $statement->execute([approval_pending_status(), (int)$user['id']]);
    return (int)$statement->fetchColumn();
}
