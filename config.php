<?php

declare(strict_types=1);

/**
 * Database configuration.
 *
 * The defaults match a stock XAMPP install, so nothing has to be edited to run locally.
 * A deployment can override any value through the environment (AIP_DB_HOST, AIP_DB_NAME,
 * AIP_DB_USER, AIP_DB_PASSWORD) or by creating config.local.php beside this file -- both
 * keep real credentials out of the tracked source.
 */

$localConfiguration = __DIR__ . '/config.local.php';
if (is_file($localConfiguration)) {
    require $localConfiguration;
}

if (!defined('DATABASE_HOST')) {
    define('DATABASE_HOST', getenv('AIP_DB_HOST') !== false ? (string)getenv('AIP_DB_HOST') : '');
}
if (!defined('DATABASE_NAME')) {
    define('DATABASE_NAME', getenv('AIP_DB_NAME') !== false ? (string)getenv('AIP_DB_NAME') : '');
}
if (!defined('DATABASE_USER')) {
    define('DATABASE_USER', getenv('AIP_DB_USER') !== false ? (string)getenv('AIP_DB_USER') : '');
}
if (!defined('DATABASE_PASSWORD')) {
    define('DATABASE_PASSWORD', getenv('AIP_DB_PASSWORD') !== false ? (string)getenv('AIP_DB_PASSWORD') : '');
}
if (!defined('AIP_DEBUG')) {
    define('AIP_DEBUG', getenv('AIP_DEBUG') === '1');
}

function ledger_database_connection(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo = new PDO(
        'mysql:host=' . DATABASE_HOST . ';dbname=' . DATABASE_NAME . ';charset=utf8mb4',
        DATABASE_USER,
        DATABASE_PASSWORD,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    return $pdo;
}
