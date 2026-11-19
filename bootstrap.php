<?php

declare(strict_types=1);

/**
 * Application bootstrap: configuration, session policy, security headers, and the helpers
 * shared by api.php, the page entry points and the migration script.
 *
 * Nothing here runs on include; a caller opts in with aip_start_session() and
 * aip_send_security_headers() so the pure modules stay testable in isolation.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/exceptions.php';
require_once __DIR__ . '/validation.php';

/** Session cookie name; distinct from the PHP default so the app's cookie is recognisable. */
const AIP_SESSION_NAME = 'AIPLEDGERSESS';
/** 8 MiB request ceiling, well above the largest JSON write the UI can produce. */
const AIP_DEFAULT_MAX_REQUEST_BYTES = 8388608;

function aip_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') {
        return true;
    }
    return (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
}

function aip_max_request_bytes(): int
{
    $configured = getenv('AIP_MAX_REQUEST_BYTES');
    $value = is_string($configured) && ctype_digit($configured) ? (int)$configured : 0;
    return $value > 0 ? $value : AIP_DEFAULT_MAX_REQUEST_BYTES;
}

/**
 * Starts the hardened session once per request.
 *
 * The cookie is httponly with SameSite=Lax and only marked Secure when TLS is actually in
 * front, so a plain-HTTP LAN install still works. Idle and absolute timeouts are enforced
 * here, which is the only place a session is created.
 */
function aip_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name(AIP_SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => aip_is_https(),
        'samesite' => 'Lax',
    ]);
    session_start();

    $now = time();
    $idleSeconds = (int)(getenv('AIP_SESSION_IDLE_SECONDS') ?: 28800);
    $maximumSeconds = (int)(getenv('AIP_SESSION_MAX_SECONDS') ?: 43200);
    if (empty($_SESSION['aip_created_at'])) {
        $_SESSION['aip_created_at'] = $now;
    }
    if (!empty($_SESSION['user'])) {
        $lastSeen = (int)($_SESSION['aip_last_seen_at'] ?? $now);
        if (($now - $lastSeen) > $idleSeconds || ($now - (int)$_SESSION['aip_created_at']) > $maximumSeconds) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
    }
    $_SESSION['aip_last_seen_at'] = $now;
}

/**
 * The page CSP.
 *
 * Tailwind's Play CDN compiles utilities in the browser and needs eval, which is the one
 * relaxation and is called out in docs/hardening.md; AIP_CSP_EXTRA_SCRIPT can add hosts
 * without editing code. Everything else is same-origin, so an injected <script> from any
 * other origin (or an inline one) is still refused.
 */
function aip_content_security_policy(): string
{
    $extraScript = (string)(getenv('AIP_CSP_EXTRA_SCRIPT') ?: '');
    return "default-src 'self'; "
        . "script-src 'self' 'unsafe-eval' https://cdn.tailwindcss.com https://cdn.jsdelivr.net" . $extraScript . '; '
        . "style-src 'self' 'unsafe-inline' https://cdnjs.cloudflare.com https://fonts.googleapis.com; "
        . "font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com; "
        . "img-src 'self' data:; "
        . "connect-src 'self'; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";
}

function aip_send_security_headers(bool $html = false): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (aip_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    if ($html) {
        header('Content-Security-Policy: ' . aip_content_security_policy());
    }
}

/** Refuses an oversized body before it is read into memory. */
function aip_enforce_request_size(): void
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $limit = aip_max_request_bytes();
    if ($length > $limit) {
        http_response_code(413);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'This request is larger than the limit of ' . $limit . ' bytes.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

function reply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function input(): array
{
    $value = json_decode((string)file_get_contents('php://input'), true);
    return is_array($value) ? $value : [];
}

/**
 * Re-reads the signed-in account on every request.
 *
 * The session holds a copy of the user, but an account can be deactivated, deleted, or have its
 * role changed while a session is open. Re-reading makes those changes take effect immediately
 * instead of at the session's next expiry. Returns null -- and clears the session copy -- when
 * the account is gone or inactive, so a removed account cannot keep working.
 */
function aip_load_session_user(): ?array
{
    if (empty($_SESSION['user']['id'])) {
        return null;
    }
    try {
        $statement = ledger_database_connection()->prepare('SELECT user_identifier, username, display_name, role, office_code, is_active, must_change_password FROM users WHERE user_identifier = ?');
        $statement->execute([(int)$_SESSION['user']['id']]);
        $account = $statement->fetch();
    } catch (Throwable $exception) {
        // A database outage must never grant access. It must not silently sign everyone out
        // either, so the session copy is left intact and this request is simply treated as
        // signed out -- which can only ever deny, never allow.
        return null;
    }
    if (!$account || (int)$account['is_active'] !== 1) {
        unset($_SESSION['user']);
        return null;
    }
    $_SESSION['user'] = [
        'id' => (int)$account['user_identifier'],
        'username' => (string)$account['username'],
        'name' => (string)$account['display_name'],
        'role' => (string)$account['role'],
        'officeCode' => (string)($account['office_code'] ?? ''),
        'mustChangePassword' => (int)$account['must_change_password'] === 1,
    ];
    return $_SESSION['user'];
}

function signed_in(): array
{
    $user = aip_load_session_user();
    if ($user === null) {
        reply(['error' => 'Please sign in again.'], 401);
    }
    return $user;
}

function verify_csrf(): void
{
    $token = (string)($_SESSION['csrf_token'] ?? '');
    if ($token === '' || !hash_equals($token, (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        // 419 cannot survive this Apache/PHP stack (non-standard codes are rewritten to 500),
        // so CSRF/session loss uses 401 -- the same contract signed_in() already uses.
        reply(['error' => 'Please sign in again.'], 401);
    }
}

function add_audit(PDO $db, array $user, string $action, string $refCode, string $details): void
{
    $statement = $db->prepare('INSERT INTO audit_logs (user_identifier, username, role, action, reference_code, details) VALUES (?, ?, ?, ?, ?, ?)');
    $statement->execute([
        $user['id'],
        $user['username'],
        $user['role'],
        substr($action, 0, 80),
        substr($refCode, 0, 100),
        substr($details, 0, 4000),
    ]);
}

function last_event_identifier(PDO $db): int
{
    return (int)$db->query('SELECT COALESCE(MAX(event_identifier), 0) FROM ledger_events')->fetchColumn();
}

/**
 * Appends a row to the change feed. Call this inside the same transaction as the data
 * change so the feed can never disagree with the table.
 */
function record_ledger_event(PDO $db, string $type, ?string $entryId, int $revision, ?int $actorId, string $actorName, ?array $payload): void
{
    $statement = $db->prepare('INSERT INTO ledger_events (entry_identifier, event_type, revision, actor_user_identifier, actor_name, payload) VALUES (?, ?, ?, ?, ?, ?)');
    $statement->execute([
        $entryId,
        $type,
        $revision,
        $actorId,
        substr($actorName, 0, 120),
        $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
}

/** Server-owned revision timestamp, so no client clock ever decides a version. */
function stamp_entry(array $entry, array $user): array
{
    $entry['updatedAt'] = gmdate('c');
    unset($entry['revision']);
    return $entry;
}

function with_revision(array $entry, int $revision): array
{
    $entry['revision'] = $revision;
    return $entry;
}

function reply_conflict(ConflictException $exception): never
{
    $body = ['error' => $exception->getMessage()];
    if ($exception->current() !== []) {
        $body['current'] = $exception->current();
    }
    reply($body, 409);
}

/** Shared revision precondition for a single row: throws a 409 carrying the current version. */
function assert_revision_matches(?int $baseRevision, int $storedRevision, array $currentEntry): void
{
    if ($baseRevision === null || $baseRevision !== $storedRevision) {
        throw new ConflictException(
            'This record was changed by someone else. Review the differences and choose how to continue.',
            $currentEntry
        );
    }
}
