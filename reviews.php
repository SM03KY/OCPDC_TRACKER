<?php

declare(strict_types=1);

/**
 * The AIP review thread.
 *
 * Requirement: the lifecycle is `DRAFT -> PENDING -> POSTED`, plus `CHANGES_REQUESTED` and
 * `REJECTED`, and every step leaves an immutable event -- author, timestamp, action, optional
 * message, revision, and the status before and after -- linked to the entry. A rejection and a
 * request for changes must carry a reason; a resubmission keeps the earlier history, so the
 * reviewer of a revised entry can read what was asked and what changed.
 *
 * This module owns the thread: the action vocabulary, the decision-to-status mapping, and the
 * two insert/read functions. Applying a transition -- the row write, the audit row and the change
 * feed event -- stays in ledger_store.php, which calls record_review_event() inside its own
 * transaction so the thread can never disagree with the row it describes.
 */

require_once __DIR__ . '/exceptions.php';
require_once __DIR__ . '/validation.php';

/**
 * The review actions, and the label the thread shows.
 *
 * `COMMENT` is the one action that changes nothing: a reviewer (or an office administrator) may
 * leave a note on a submission without moving it.
 */
function review_actions(): array
{
    return [
        'SUBMIT' => 'Submitted for review',
        'RESUBMIT' => 'Resubmitted after revision',
        'APPROVE' => 'Approved and posted',
        'REQUEST_CHANGES' => 'Changes requested',
        'REJECT' => 'Rejected',
        'COMMENT' => 'Comment',
    ];
}

/**
 * decision => the status it moves an entry to.
 *
 * `comment` is absent on purpose: it is a note, not a transition, and is answered separately so
 * a comment can never be mistaken for a decision.
 */
function review_decision_statuses(): array
{
    return [
        'approve' => 'POSTED',
        'request_changes' => 'CHANGES_REQUESTED',
        'reject' => 'REJECTED',
    ];
}

/** A decision that must carry a reason, because the encoder has to be told what to fix. */
function review_decision_requires_message(string $decision): bool
{
    return in_array($decision, ['request_changes', 'reject'], true);
}

/** The review action a status transition is recorded as, or COMMENT when nothing moved. */
function review_action_for_transition(?string $from, ?string $to): string
{
    if ($from === null || $to === null) {
        return 'COMMENT';
    }
    return match ([$from, $to]) {
        ['DRAFT', 'PENDING'] => 'SUBMIT',
        ['CHANGES_REQUESTED', 'PENDING'], ['REJECTED', 'PENDING'] => 'RESUBMIT',
        ['DRAFT', 'POSTED'], ['PENDING', 'POSTED'] => 'APPROVE',
        ['PENDING', 'CHANGES_REQUESTED'] => 'REQUEST_CHANGES',
        ['PENDING', 'REJECTED'] => 'REJECT',
        default => 'COMMENT',
    };
}

/**
 * Appends one immutable event to the thread.
 *
 * Called inside the caller's transaction, beside the row write and the audit row, so an event
 * cannot exist for a change that was rolled back, and a change cannot exist without its event.
 */
function record_review_event(PDO $db, string $entryId, int $fiscalYear, string $action, ?string $message, ?string $priorStatus, ?string $newStatus, int $revision, array $user): void
{
    if (!array_key_exists($action, review_actions())) {
        $action = 'COMMENT';
    }
    $insert = $db->prepare('INSERT INTO review_events (entry_identifier, fiscal_year, action, message, prior_status, new_status, revision, actor_user_identifier, actor_name) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([
        substr($entryId, 0, 80),
        $fiscalYear,
        $action,
        $message === null || trim($message) === '' ? null : substr(trim($message), 0, 4000),
        $priorStatus,
        $newStatus,
        max(0, $revision),
        isset($user['id']) ? (int)$user['id'] : null,
        substr((string)($user['name'] ?? ''), 0, 120),
    ]);
}

/** The thread for one entry, oldest first, with the action label resolved for the UI. */
function store_review_history(PDO $db, string $entryId, int $limit = 200): array
{
    $limit = max(1, min($limit, 500));
    $statement = $db->prepare('SELECT review_event_identifier AS id, action, message, prior_status AS priorStatus, new_status AS newStatus, revision, actor_name AS actor, actor_user_identifier AS actorUserId, fiscal_year AS fiscalYear, created_at AS createdAt FROM review_events WHERE entry_identifier = ? ORDER BY review_event_identifier ASC LIMIT ?');
    $statement->bindValue(1, substr($entryId, 0, 80), PDO::PARAM_STR);
    $statement->bindValue(2, $limit, PDO::PARAM_INT);
    $statement->execute();
    $labels = review_actions();
    $events = $statement->fetchAll();
    foreach ($events as &$event) {
        $event['id'] = (int)$event['id'];
        $event['revision'] = (int)$event['revision'];
        $event['fiscalYear'] = (int)$event['fiscalYear'];
        $event['actionLabel'] = $labels[$event['action']] ?? (string)$event['action'];
        $event['requiresMessage'] = false;
    }
    unset($event);
    return $events;
}

/** Removes an entry's thread. Called only when the entry itself is deleted. */
function store_review_history_delete(PDO $db, string $entryId): void
{
    $delete = $db->prepare('DELETE FROM review_events WHERE entry_identifier = ?');
    $delete->execute([$entryId]);
}
