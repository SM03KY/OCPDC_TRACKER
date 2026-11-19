<?php

declare(strict_types=1);

/**
 * System reset, command line only.
 *
 * The web action was removed: clearing a fiscal year's program is destructive, happens a few times
 * at most, and does not belong behind a button inside the shell. The act itself is unchanged --
 * it is still scoped to one fiscal year, still refused while budget entries are linked to AIPs,
 * still refused for a closed year -- and it is still gated on AIP_ALLOW_RESET=1.
 *
 * The operator is named on the command line, and the audit row records that account, so the trail
 * still answers "who cleared this year" instead of pointing at a faceless system user.
 *
 *   AIP_ALLOW_RESET=1 php tools/reset.php <username> [fiscal-year]
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../ledger_store.php';
require_once __DIR__ . '/../fiscal.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Run this from the command line: php tools/reset.php <username> [fiscal-year]\n";
    exit(1);
}

function reset_fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if (getenv('AIP_ALLOW_RESET') !== '1') {
    reset_fail('The system reset is disabled. Set AIP_ALLOW_RESET=1 for this command.');
}

$username = trim((string)($argv[1] ?? ''));
if ($username === '') {
    reset_fail('Name the operator whose account the reset is recorded against: php tools/reset.php <username> [fiscal-year]');
}

try {
    $db = ledger_database_connection();
    $find = $db->prepare('SELECT user_identifier AS id, username, display_name AS name, role, office_code AS officeCode FROM users WHERE username = ? AND is_active = 1');
    $find->execute([$username]);
    $actor = $find->fetch();
    if (!$actor) {
        reset_fail('No active account is named ' . $username . '.');
    }
    $actor['id'] = (int)$actor['id'];
    $actor['officeCode'] = (string)($actor['officeCode'] ?? '');

    $requestedYear = $argv[2] ?? null;
    $year = $requestedYear === null || trim((string)$requestedYear) === ''
        ? store_active_fiscal_year($db)
        : store_resolve_fiscal_year($db, $requestedYear);

    store_reset($db, $actor, $year);
    echo 'Cleared every ledger entry in ' . aip_fiscal_year_label($year) . ', recorded against ' . $actor['username'] . '.' . PHP_EOL;
} catch (Throwable $exception) {
    reset_fail('Reset failed: ' . $exception->getMessage());
}
