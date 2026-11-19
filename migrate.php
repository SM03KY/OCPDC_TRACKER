<?php

declare(strict_types=1);

/**
 * Applies the ledger schema migration to an existing database.
 *
 * Command line only on purpose: the app already ships one web-reachable setup entry
 * point (setup.php), and a second one that alters tables is not worth the exposure.
 *
 *   C:\xampp\php\php migrate.php
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/schema.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Run this migration from the command line: php migrate.php\n";
    exit;
}

try {
    $database = new PDO(
        'mysql:host=' . DATABASE_HOST . ';dbname=' . DATABASE_NAME . ';charset=utf8mb4',
        DATABASE_USER,
        DATABASE_PASSWORD,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Throwable $exception) {
    fwrite(STDERR, 'Could not connect using config.php: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

try {
    $applied = apply_ledger_schema_migration($database);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Migration failed and was rolled back by MySQL where possible: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

if ($applied === []) {
    echo "Schema already up to date. Nothing to do.\n";
} else {
    echo "Migration applied:\n";
    foreach ($applied as $step) {
        echo '  - ' . $step . PHP_EOL;
    }
}

$counts = $database->query(
    "SELECT
        (SELECT COUNT(*) FROM ledger_entries) AS ledger_entries,
        (SELECT COUNT(*) FROM executive_budget_entries) AS budget_entries,
        (SELECT COUNT(*) FROM ledger_events) AS events"
)->fetch();
echo PHP_EOL . 'ledger_entries=' . $counts['ledger_entries']
    . ' executive_budget_entries=' . $counts['budget_entries']
    . ' ledger_events=' . $counts['events'] . PHP_EOL;
