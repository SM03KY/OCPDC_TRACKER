<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
// The cookie is minted on this first session_start(), so the hardened flags have to be
// set here -- api.php's identical call never reaches the browser for a fresh session.
require_once __DIR__ . '/bootstrap.php';
aip_start_session();
aip_send_security_headers(true);

$error = '';
$complete = false;
$created = false;
$defaultAdministratorCreated = false;
$userCount = 0;
try {
    $server = new PDO(
        'mysql:host=' . DATABASE_HOST . ';charset=utf8mb4',
        DATABASE_USER,
        DATABASE_PASSWORD,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $server->exec('CREATE DATABASE IF NOT EXISTS `' . DATABASE_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $server->exec('USE `' . DATABASE_NAME . '`');
    require_once __DIR__ . '/schema.php';
    $server->exec("CREATE TABLE IF NOT EXISTS users (
        user_identifier INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(80) NOT NULL UNIQUE,
        display_name VARCHAR(120) NOT NULL,
        role ENUM('ENCODER','CPDC_ADMIN','BUDGET_ADMIN','MONITORING','IT_ADMIN') NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    ensure_ledger_identity_indexes($server);
    $server->exec("CREATE TABLE IF NOT EXISTS ledger_entries (
        ledger_entry_identifier VARCHAR(80) PRIMARY KEY,
        owner_user_identifier INT UNSIGNED NULL,
        ledger_entry_data JSON NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY index_ledger_entries_owner_user_identifier (owner_user_identifier),
        CONSTRAINT foreign_key_ledger_entries_owner_user FOREIGN KEY (owner_user_identifier) REFERENCES users(user_identifier) ON DELETE SET NULL
    ) ENGINE=InnoDB");
    ensure_ledger_identity_indexes($server);
    $server->exec("CREATE TABLE IF NOT EXISTS executive_budget_entries (
        budget_entry_identifier VARCHAR(80) PRIMARY KEY,
        aip_entry_identifier VARCHAR(80) NULL,
        implementing_office VARCHAR(160) NOT NULL,
        budget_description VARCHAR(240) NOT NULL,
        funding_source VARCHAR(80) NOT NULL,
        personal_services DECIMAL(15,2) NOT NULL DEFAULT 0,
        maintenance_operating DECIMAL(15,2) NOT NULL DEFAULT 0,
        financial_expenses DECIMAL(15,2) NOT NULL DEFAULT 0,
        capital_outlay DECIMAL(15,2) NOT NULL DEFAULT 0,
        remarks VARCHAR(1000) NOT NULL DEFAULT '',
        created_by INT UNSIGNED NULL,
        updated_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY index_executive_budget_entries_office (implementing_office),
        KEY index_executive_budget_entries_aip (aip_entry_identifier),
        CONSTRAINT foreign_key_executive_budget_entries_created_by FOREIGN KEY (created_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
        CONSTRAINT foreign_key_executive_budget_entries_updated_by FOREIGN KEY (updated_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
        CONSTRAINT foreign_key_executive_budget_entries_aip FOREIGN KEY (aip_entry_identifier) REFERENCES ledger_entries(ledger_entry_identifier) ON DELETE RESTRICT
    ) ENGINE=InnoDB");
    ensure_ledger_identity_indexes($server);
    $budgetAipColumn = $server->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'executive_budget_entries' AND COLUMN_NAME = 'aip_entry_identifier'");
    $budgetAipColumn->execute();
    if ((int)$budgetAipColumn->fetchColumn() === 0) {
        $server->exec('ALTER TABLE executive_budget_entries ADD COLUMN aip_entry_identifier VARCHAR(80) NULL AFTER budget_entry_identifier');
    }
    $budgetAipIndex = $server->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'executive_budget_entries' AND INDEX_NAME = 'index_executive_budget_entries_aip'");
    $budgetAipIndex->execute();
    if ((int)$budgetAipIndex->fetchColumn() === 0) {
        $server->exec('ALTER TABLE executive_budget_entries ADD KEY index_executive_budget_entries_aip (aip_entry_identifier)');
    }
    $budgetAipConstraint = $server->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'executive_budget_entries' AND COLUMN_NAME = 'aip_entry_identifier' AND REFERENCED_TABLE_NAME = 'ledger_entries' AND REFERENCED_COLUMN_NAME = 'ledger_entry_identifier'");
    $budgetAipConstraint->execute();
    if ((int)$budgetAipConstraint->fetchColumn() === 0) {
        $server->exec('ALTER TABLE executive_budget_entries ADD CONSTRAINT foreign_key_executive_budget_entries_aip FOREIGN KEY (aip_entry_identifier) REFERENCES ledger_entries(ledger_entry_identifier) ON DELETE RESTRICT');
    }
    $server->exec("CREATE TABLE IF NOT EXISTS audit_logs (
        audit_log_identifier BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        user_identifier INT UNSIGNED NULL,
        username VARCHAR(80) NOT NULL,
        role VARCHAR(20) NOT NULL,
        action VARCHAR(80) NOT NULL,
        reference_code VARCHAR(100) NOT NULL,
        details TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY index_audit_logs_created_at (created_at),
        KEY index_audit_logs_user_identifier (user_identifier),
        CONSTRAINT foreign_key_audit_logs_user FOREIGN KEY (user_identifier) REFERENCES users(user_identifier) ON DELETE SET NULL
    ) ENGINE=InnoDB");

    $legacyDatabase = 'aip_ledger';
    $legacyDatabaseExists = $server->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
    $legacyDatabaseExists->execute([$legacyDatabase]);
    if ((int)$legacyDatabaseExists->fetchColumn() > 0) {
        $legacyTables = $server->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ('users', 'ledger_entries', 'audit_logs')");
        $legacyTables->execute([$legacyDatabase]);
        $targetRows = (int)$server->query('SELECT (SELECT COUNT(*) FROM users) + (SELECT COUNT(*) FROM ledger_entries) + (SELECT COUNT(*) FROM audit_logs)')->fetchColumn();
        if ((int)$legacyTables->fetchColumn() === 3 && $targetRows === 0) {
            $server->beginTransaction();
            try {
                $server->exec("INSERT IGNORE INTO users (user_identifier, username, display_name, role, password_hash, created_at)
                    SELECT id, username, display_name, role, password_hash, created_at FROM `{$legacyDatabase}`.users");
                $server->exec("INSERT IGNORE INTO ledger_entries (ledger_entry_identifier, owner_user_identifier, ledger_entry_data, updated_at)
                    SELECT entry_id, owner_user_id, data_json, updated_at FROM `{$legacyDatabase}`.ledger_entries");
                $server->exec("INSERT IGNORE INTO audit_logs (audit_log_identifier, user_identifier, username, role, action, reference_code, details, created_at)
                    SELECT id, user_id, username, role, action, ref_code, details, created_at FROM `{$legacyDatabase}`.audit_logs");
                $server->commit();
            } catch (Throwable $exception) {
                if ($server->inTransaction()) $server->rollBack();
                throw $exception;
            }
        }
    }

    // Once the system already has accounts, setup is closed unless an operator re-opens it
    // deliberately. This keeps a stale setup.php from being a second way into the database.
    $alreadyConfigured = (int)$server->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
    if ($alreadyConfigured && getenv('AIP_SETUP_ALLOWED') !== '1') {
        header('Location: login.php');
        exit;
    }

    // Bring the database up to the current schema (account lifecycle columns, change feed,
    // login throttling) before any account is provisioned, so the insert can use those columns.
    $applied = apply_ledger_schema_migration($server);
    $defaultAdministratorCreated = in_array('default System Administrator account seeded', $applied, true);

    $userCount = (int)$server->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $userCount === 0) {
        $username = trim((string)($_POST['username'] ?? ''));
        $displayName = trim((string)($_POST['display_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if (!hash_equals((string)($_SESSION['setup_token'] ?? ''), (string)($_POST['token'] ?? ''))) {
            $error = 'The setup form expired. Reload and try again.';
        } elseif (!preg_match('/^[a-zA-Z0-9._-]{3,80}$/', $username)) {
            $error = 'Use 3-80 letters, numbers, dots, underscores, or hyphens for the username.';
        } elseif ($displayName === '' || strlen($displayName) > 120) {
            $error = 'Enter a display name (up to 120 characters).';
        } elseif (strlen($password) < 12) {
            $error = 'Choose a password with at least 12 characters.';
        } else {
            $statement = $server->prepare('INSERT INTO users (username, display_name, role, password_hash, must_change_password) VALUES (?, ?, ?, ?, 1)');
            $statement->execute([$username, $displayName, 'IT_ADMIN', password_hash($password, PASSWORD_DEFAULT)]);
            $created = true;
            $complete = true;
        }
    } else {
        $complete = $userCount > 0;
    }
} catch (Throwable $exception) {
    $error = 'Database setup failed. Confirm MySQL is running and the credentials in config.php are correct.';
    error_log('AIP database setup failed: ' . $exception->getMessage());
    if (AIP_DEBUG) {
        $error .= ' ' . $exception->getMessage();
    }
}

if (!isset($_SESSION['setup_token'])) {
    $_SESSION['setup_token'] = bin2hex(random_bytes(32));
}
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>OCPDC PPA Tracker Setup</title>
    <link rel="icon" href="images/favicon.ico" sizes="any">
    <link rel="icon" href="images/favicon-32x32.png" type="image/png" sizes="32x32">
    <link rel="icon" href="images/favicon-16x16.png" type="image/png" sizes="16x16">
    <link rel="apple-touch-icon" href="images/apple-touch-icon.png" sizes="180x180">
    <link rel="manifest" href="site.webmanifest">
    <meta name="theme-color" content="#1c2a4a">
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="assets/js/tailwind-config.js"></script>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/ui.css">
    <style>h1, h2 { font-family: 'Manrope', sans-serif; }</style>
</head>
<body class="min-h-screen bg-slate-50 text-slate-800 flex items-center justify-center p-4 sm:p-6">
    <main class="w-full max-w-xl overflow-hidden rounded-2xl border border-slate-200 border-t-4 border-t-[#1c2a4a] bg-white shadow-2xl shadow-slate-900/10">
        <div class="p-6 sm:p-10">
            <p class="text-xs font-bold uppercase tracking-[.16em] text-brand-700">Initial configuration</p>
            <h1 class="mt-2 text-3xl font-extrabold tracking-tight text-slate-900">Database setup</h1>
            <p class="mt-2 text-sm leading-6 text-slate-600">Connect MySQL and prepare access for your IT administrator.</p>

            <?php if ($error !== ''): ?><div role="alert" class="mt-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm leading-5 text-red-800"><?= h($error) ?></div><?php endif; ?>
            <?php if ($complete): ?>
                <div role="status" class="mt-7 rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-sm leading-6 text-emerald-900">
                    <p class="font-semibold">
                        <?php if ($created): ?>Setup complete. Your administrator account is ready.<?php elseif ($defaultAdministratorCreated): ?>Setup complete. The default IT administrator account is ready.<?php elseif ($userCount > 0): ?>An administrator account already exists, so nothing was created.<?php else: ?>AIP database is ready.<?php endif; ?>
                    </p>
                    <?php if ($defaultAdministratorCreated): ?><p class="mt-2">Sign in as <strong>it_admin</strong> with the password <strong>admin12345</strong>. You will be asked to replace it on first sign-in.</p><?php elseif ($userCount > 0 && !$created): ?><p class="mt-2">Sign in with your existing account instead.</p><?php endif; ?>
                </div>
                <a class="mt-6 inline-flex min-h-12 w-full items-center justify-center rounded-lg bg-[#1c2a4a] px-5 py-3 text-sm font-bold text-white hover:bg-[#16223c] focus:ring-4 focus:ring-brand-600/20 sm:w-auto" href="login.php">Continue to sign in</a>
                <p class="mt-6 border-t border-slate-100 pt-4 text-xs leading-5 text-slate-500">For security, remove or rename setup.php after creating the first administrator.</p>
            <?php else: ?>
                <div class="mt-7 rounded-xl border border-slate-200 bg-slate-50 px-4 py-3.5 text-sm leading-6 text-slate-600">
                    This creates the <strong class="break-words text-slate-800">annual_investment_program_ledger</strong> database and the first account with the <strong class="text-slate-800">IT_ADMIN</strong> role. Create additional role accounts after signing in.
                </div>
                <form method="post" class="mt-7 space-y-5">
                    <input type="hidden" name="token" value="<?= h($_SESSION['setup_token']) ?>">
                    <label class="block text-sm font-semibold text-slate-700">IT administrator name
                        <input required name="display_name" maxlength="120" autocomplete="name" class="mt-1.5 min-h-12 w-full rounded-lg border border-slate-300 px-3.5 py-3 outline-none focus:border-brand-600 focus:ring-2 focus:ring-brand-600/15">
                    </label>
                    <label class="block text-sm font-semibold text-slate-700">Username
                        <input required name="username" pattern="[a-zA-Z0-9._\x2d]{3,80}" autocomplete="username" aria-describedby="username-help" class="mt-1.5 min-h-12 w-full rounded-lg border border-slate-300 px-3.5 py-3 outline-none focus:border-brand-600 focus:ring-2 focus:ring-brand-600/15">
                        <span id="username-help" class="mt-1.5 block text-xs font-normal text-slate-500">3–80 characters: letters, numbers, dots, underscores, or hyphens.</span>
                    </label>
                    <label class="block text-sm font-semibold text-slate-700">Password
                        <input required type="password" name="password" minlength="12" autocomplete="new-password" aria-describedby="password-help" class="mt-1.5 min-h-12 w-full rounded-lg border border-slate-300 px-3.5 py-3 outline-none focus:border-brand-600 focus:ring-2 focus:ring-brand-600/15">
                        <span id="password-help" class="mt-1.5 block text-xs font-normal text-slate-500">Use at least 12 characters. Choose a password you have not used elsewhere.</span>
                    </label>
                    <button class="min-h-12 w-full rounded-lg bg-[#1c2a4a] px-5 py-3 text-sm font-bold text-white hover:bg-[#16223c] focus:ring-4 focus:ring-brand-600/20">Create database and IT administrator</button>
                </form>
                <p class="mt-6 border-t border-slate-100 pt-4 text-xs leading-5 text-slate-500">Your password is securely hashed before it is stored.</p>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
