<?php

declare(strict_types=1);

/**
 * Idempotent schema evolution for the AIP ledger.
 *
 * Every step is guarded by an information_schema check, so the function is safe to run
 * on a fresh database, an already-migrated one, or repeatedly. Returns a list of the
 * steps that were actually applied, so callers can report what changed.
 *
 * `revision` is the authoritative optimistic-lock token for a row. It replaces the
 * client-supplied `updatedAt` string, which depended on the browser's clock and format.
 * `ledger_events` is the append-only change feed that drives live updates.
 *
 * The same migration also owns the office list, the per-account office assignment and the
 * approval queue. Those are what make the role model enforceable: without an office on the
 * account and on the row, a department encoder cannot be scoped to its department.
 */

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/offices.php';

/**
 * The built-in System Administrator account.
 *
 * setup.php and `php migrate.php` both run the migration below, so a freshly configured
 * system can be signed into straight away instead of hand-creating the first account.
 */
const DEFAULT_ADMINISTRATOR_USERNAME = 'it_admin';
const DEFAULT_ADMINISTRATOR_DISPLAY_NAME = 'System Administrator';
const DEFAULT_ADMINISTRATOR_PASSWORD = 'admin12345';

/**
 * Provisions the default System Administrator account when the system has no administrator.
 *
 * Idempotent, and safe to run on every setup/migration pass: it returns true only from the
 * call that actually inserts the row, so callers can report first-time provisioning without
 * mistaking a repeat run for a new account. An existing administrator is never replaced, and
 * a password is never overwritten -- if any administrator already exists, or if the username
 * belongs to some other account, nothing is touched.
 */
function ensure_default_administrator(PDO $db): bool
{
    $hasAdministrator = $db->prepare('SELECT COUNT(*) FROM users WHERE role = ?');
    $hasAdministrator->execute(['IT_ADMIN']);
    if ((int)$hasAdministrator->fetchColumn() > 0) {
        return false;
    }

    $usernameTaken = $db->prepare('SELECT COUNT(*) FROM users WHERE username = ?');
    $usernameTaken->execute([DEFAULT_ADMINISTRATOR_USERNAME]);
    if ((int)$usernameTaken->fetchColumn() > 0) {
        return false;
    }

    // must_change_password = 1 forces the well-known default password to be replaced on first
    // sign-in; the column is added by the migration below and defaults to 0 for existing rows.
    $insert = $db->prepare('INSERT INTO users (username, display_name, role, password_hash, must_change_password) VALUES (?, ?, ?, ?, 1)');
    $insert->execute([
        DEFAULT_ADMINISTRATOR_USERNAME,
        DEFAULT_ADMINISTRATOR_DISPLAY_NAME,
        'IT_ADMIN',
        password_hash(DEFAULT_ADMINISTRATOR_PASSWORD, PASSWORD_DEFAULT),
    ]);
    return true;
}

function ensure_ledger_identity_indexes(PDO $db): array
{
    $identities = [
        'users' => ['user_identifier', 'index_users_identity'],
        'ledger_entries' => ['ledger_entry_identifier', 'index_ledger_entries_identity'],
        'executive_budget_entries' => ['budget_entry_identifier', 'index_executive_budget_entries_identity'],
        'offices' => ['office_code', 'index_offices_identity'],
    ];
    $applied = [];

    $officeTableExists = $db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'offices'")->fetchColumn() > 0;
    if ($officeTableExists) {
        $canonicalOfficeCodes = array_column(aip_offices(), 'code');
        $duplicateOfficeCodes = $db->query('SELECT office_code FROM offices GROUP BY office_code HAVING COUNT(*) > 1')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($duplicateOfficeCodes as $officeCode) {
            if (!in_array((string)$officeCode, $canonicalOfficeCodes, true)) {
                throw new RuntimeException('Cannot restore the offices identity index because office code ' . $officeCode . ' is duplicated.');
            }
            $variants = $db->prepare('SELECT COUNT(DISTINCT office_name), COUNT(DISTINCT sector) FROM offices WHERE office_code = ?');
            $variants->execute([$officeCode]);
            $variantCounts = $variants->fetch(PDO::FETCH_NUM);
            if ((int)$variantCounts[0] !== 1 || (int)$variantCounts[1] !== 1) {
                throw new RuntimeException('Cannot restore the offices identity index because office code ' . $officeCode . ' has conflicting details.');
            }
            $deleteDuplicate = $db->prepare('DELETE FROM offices WHERE office_code = ?');
            $deleteDuplicate->execute([$officeCode]);
            $applied[] = 'duplicate offices entries for ' . $officeCode . ' removed for canonical reseeding';
        }
    }

    foreach ($identities as $table => [$column, $index]) {
        $tableExists = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $tableExists->execute([$table]);
        if ((int)$tableExists->fetchColumn() === 0) {
            continue;
        }

        $columnExists = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $columnExists->execute([$table, $column]);
        if ((int)$columnExists->fetchColumn() === 0) {
            throw new RuntimeException('Cannot restore the ' . $table . ' identity index because ' . $column . ' is missing.');
        }

        $uniqueIndexExists = $db->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? AND SEQ_IN_INDEX = 1 AND NON_UNIQUE = 0');
        $uniqueIndexExists->execute([$table, $column]);
        if ((int)$uniqueIndexExists->fetchColumn() === 0) {
            $db->exec('ALTER TABLE `' . $table . '` ADD UNIQUE KEY `' . $index . '` (`' . $column . '`)');
            $applied[] = $table . '.' . $column . ' unique index restored';
        }
    }

    $usersAutoIncrement = $db->prepare("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'user_identifier'");
    $usersAutoIncrement->execute();
    $extra = $usersAutoIncrement->fetchColumn();
    if ($extra !== false && !str_contains((string)$extra, 'auto_increment')) {
        $db->exec('ALTER TABLE users MODIFY user_identifier INT UNSIGNED NOT NULL AUTO_INCREMENT');
        $applied[] = 'users.user_identifier auto increment restored';
    }

    return $applied;
}

function apply_ledger_schema_migration(PDO $db): array
{
    $applied = [];
    $database = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    if ($database === '') {
        return $applied;
    }

    $tableExists = static function (string $table) use ($db, $database): bool {
        $statement = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
        $statement->execute([$database, $table]);
        return (int)$statement->fetchColumn() > 0;
    };
    $columnExists = static function (string $table, string $column) use ($db, $database): bool {
        $statement = $db->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $statement->execute([$database, $table, $column]);
        return (int)$statement->fetchColumn() > 0;
    };
    $indexExists = static function (string $table, string $index) use ($db, $database): bool {
        $statement = $db->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $statement->execute([$database, $table, $index]);
        return (int)$statement->fetchColumn() > 0;
    };
    // Checked by the columns involved rather than by constraint name: MariaDB does not always
    // honour an explicit CONSTRAINT symbol on ALTER TABLE and silently assigns ibfk_N instead,
    // which would make a name-based check re-run the step forever.
    $foreignKeyExists = static function (string $table, string $column, string $refTable, string $refColumn) use ($db, $database): bool {
        $statement = $db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?');
        $statement->execute([$database, $table, $column, $refTable, $refColumn]);
        return (int)$statement->fetchColumn() > 0;
    };

    $applied = array_merge($applied, ensure_ledger_identity_indexes($db));

    // --- ledger_entries: revision + updated_by -------------------------------------------
    if ($tableExists('ledger_entries')) {
        if (!$columnExists('ledger_entries', 'revision')) {
            $db->exec('ALTER TABLE ledger_entries ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1 AFTER ledger_entry_data');
            $applied[] = 'ledger_entries.revision added';
        }
        if (!$columnExists('ledger_entries', 'updated_by')) {
            $db->exec('ALTER TABLE ledger_entries ADD COLUMN updated_by INT UNSIGNED NULL AFTER owner_user_identifier');
            $applied[] = 'ledger_entries.updated_by added';
        }
        if (!$indexExists('ledger_entries', 'index_ledger_entries_updated_by')) {
            $db->exec('ALTER TABLE ledger_entries ADD KEY index_ledger_entries_updated_by (updated_by)');
            $applied[] = 'ledger_entries.updated_by index added';
        }
        if (!$foreignKeyExists('ledger_entries', 'updated_by', 'users', 'user_identifier')) {
            $db->exec('ALTER TABLE ledger_entries ADD CONSTRAINT foreign_key_ledger_entries_updated_by FOREIGN KEY (updated_by) REFERENCES users(user_identifier) ON DELETE SET NULL');
            $applied[] = 'ledger_entries.updated_by foreign key added';
        }
    }

    // --- executive_budget_entries: the table itself, then its revision --------------------
    // Created here as well as in annual_investment_program_ledger.sql, so a deployment whose budget table is missing
    // or unusable (InnoDB can hold a definition it can no longer open, and then every budget
    // read fails and every AIP delete is refused) can be brought back by the one command the
    // app already documents, `php migrate.php`, instead of by reinstalling the database.
    if (!$tableExists('executive_budget_entries')) {
        $db->exec(
            "CREATE TABLE executive_budget_entries (
                budget_entry_identifier VARCHAR(80) NOT NULL,
                aip_entry_identifier VARCHAR(80) NULL,
                fiscal_year INT UNSIGNED NOT NULL DEFAULT 2026,
                implementing_office VARCHAR(160) NOT NULL,
                budget_description VARCHAR(240) NOT NULL,
                account_code VARCHAR(80) NOT NULL DEFAULT '',
                aip_ref_office VARCHAR(160) NULL,
                funding_source VARCHAR(80) NOT NULL,
                personal_services DECIMAL(15,2) NOT NULL DEFAULT 0,
                maintenance_operating DECIMAL(15,2) NOT NULL DEFAULT 0,
                financial_expenses DECIMAL(15,2) NOT NULL DEFAULT 0,
                capital_outlay DECIMAL(15,2) NOT NULL DEFAULT 0,
                special_purpose_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                remarks VARCHAR(1000) NOT NULL DEFAULT '',
                expenditure_indexes LONGTEXT NULL,
                adopted_at TIMESTAMP NULL DEFAULT NULL,
                adopted_by INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                updated_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (budget_entry_identifier),
                KEY index_executive_budget_entries_office (implementing_office),
                KEY index_executive_budget_entries_aip (aip_entry_identifier),
                KEY index_executive_budget_entries_fiscal_year (fiscal_year),
                CONSTRAINT foreign_key_executive_budget_entries_created_by
                    FOREIGN KEY (created_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_executive_budget_entries_updated_by
                    FOREIGN KEY (updated_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_executive_budget_entries_adopted_by
                    FOREIGN KEY (adopted_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_executive_budget_entries_aip
                    FOREIGN KEY (aip_entry_identifier) REFERENCES ledger_entries(ledger_entry_identifier) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'executive_budget_entries created';
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'special_purpose_amount')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN special_purpose_amount DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER capital_outlay');
        $db->exec(
            "UPDATE executive_budget_entries
             SET special_purpose_amount = personal_services + maintenance_operating + financial_expenses + capital_outlay
             WHERE aip_entry_identifier IS NULL
               AND funding_source IN ('20% Development Fund', 'LDRRMF (5% Calamity)', 'GAD Fund', 'Other Special Purpose Appropriation')
               AND special_purpose_amount = 0"
        );
        $applied[] = 'executive_budget_entries.special_purpose_amount added and existing SPA allocations preserved';
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'revision')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1 AFTER capital_outlay');
        $applied[] = 'executive_budget_entries.revision added';
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'account_code')) {
        $db->exec("ALTER TABLE executive_budget_entries ADD COLUMN account_code VARCHAR(80) NOT NULL DEFAULT '' AFTER budget_description");
        $applied[] = 'executive_budget_entries.account_code added';
        $legacyOfficeBudgetRows = $db->query("SELECT budget_entry_identifier, remarks FROM executive_budget_entries WHERE budget_entry_identifier LIKE 'budget-import-office-%' AND account_code = '' AND remarks LIKE '%account code %'")->fetchAll();
        $saveLegacyAccountCode = $db->prepare('UPDATE executive_budget_entries SET account_code = ? WHERE budget_entry_identifier = ? AND account_code = \'\'');
        foreach ($legacyOfficeBudgetRows as $legacyRow) {
            if (preg_match('/(?:^|;\s*)account code\s+([^;]+)/i', (string)$legacyRow['remarks'], $matches) === 1) {
                $accountCode = trim($matches[1]);
                if ($accountCode !== '' && strlen($accountCode) <= 80) {
                    $saveLegacyAccountCode->execute([$accountCode, $legacyRow['budget_entry_identifier']]);
                }
            }
        }
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'aip_ref_office')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN aip_ref_office VARCHAR(160) NULL AFTER account_code');
        $applied[] = 'executive_budget_entries.aip_ref_office added';
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'expenditure_indexes')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN expenditure_indexes LONGTEXT NULL AFTER remarks');
        $applied[] = 'executive_budget_entries.expenditure_indexes added';
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'adopted_at')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN adopted_at TIMESTAMP NULL DEFAULT NULL AFTER expenditure_indexes');
        $applied[] = 'executive_budget_entries.adopted_at added';
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'adopted_by')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN adopted_by INT UNSIGNED NULL AFTER adopted_at');
        $applied[] = 'executive_budget_entries.adopted_by added';
    }
    if ($tableExists('executive_budget_entries')
        && $columnExists('executive_budget_entries', 'adopted_by')
        && !$foreignKeyExists('executive_budget_entries', 'adopted_by', 'users', 'user_identifier')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD CONSTRAINT foreign_key_executive_budget_entries_adopted_by FOREIGN KEY (adopted_by) REFERENCES users(user_identifier) ON DELETE SET NULL');
        $applied[] = 'executive_budget_entries.adopted_by foreign key added';
    }
    if (!$tableExists('aip_annual_budgets')) {
        $db->exec(
            "CREATE TABLE aip_annual_budgets (
                aip_entry_identifier VARCHAR(80) NOT NULL,
                fiscal_year INT UNSIGNED NOT NULL,
                personal_services DECIMAL(15,2) NOT NULL DEFAULT 0,
                maintenance_operating DECIMAL(15,2) NOT NULL DEFAULT 0,
                financial_expenses DECIMAL(15,2) NOT NULL DEFAULT 0,
                capital_outlay DECIMAL(15,2) NOT NULL DEFAULT 0,
                development_fund DECIMAL(15,2) NOT NULL DEFAULT 0,
                ldrrmf DECIMAL(15,2) NOT NULL DEFAULT 0,
                gad DECIMAL(15,2) NOT NULL DEFAULT 0,
                other_spas DECIMAL(15,2) NOT NULL DEFAULT 0,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                adopted_at TIMESTAMP NULL DEFAULT NULL,
                adopted_by INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                updated_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (aip_entry_identifier, fiscal_year),
                KEY index_aip_annual_budgets_fiscal_year (fiscal_year),
                CONSTRAINT foreign_key_aip_annual_budgets_aip
                    FOREIGN KEY (aip_entry_identifier) REFERENCES ledger_entries(ledger_entry_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_aip_annual_budgets_adopted_by
                    FOREIGN KEY (adopted_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_aip_annual_budgets_created_by
                    FOREIGN KEY (created_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_aip_annual_budgets_updated_by
                    FOREIGN KEY (updated_by) REFERENCES users(user_identifier) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'aip_annual_budgets created';
    }
    foreach ([
        'development_fund' => 'Development Fund',
        'ldrrmf' => 'LDRRMF',
        'gad' => 'GAD',
        'other_spas' => 'other SPAs',
    ] as $column => $label) {
        if ($tableExists('aip_annual_budgets') && !$columnExists('aip_annual_budgets', $column)) {
            $db->exec('ALTER TABLE aip_annual_budgets ADD COLUMN ' . $column . ' DECIMAL(15,2) NOT NULL DEFAULT 0');
            $applied[] = 'aip_annual_budgets.' . $label . ' added';
        }
    }
    if ($tableExists('executive_budget_entries') && !$columnExists('executive_budget_entries', 'recap_aip_entry_identifier')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN recap_aip_entry_identifier VARCHAR(80) NULL AFTER aip_entry_identifier');
        $applied[] = 'executive_budget_entries.recap_aip_entry_identifier added';
    }
    if ($tableExists('executive_budget_entries')
        && $columnExists('executive_budget_entries', 'recap_aip_entry_identifier')
        && !$indexExists('executive_budget_entries', 'index_executive_budget_entries_recap_aip')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD KEY index_executive_budget_entries_recap_aip (recap_aip_entry_identifier)');
        $applied[] = 'executive_budget_entries.recap_aip_entry_identifier index added';
    }
    if ($tableExists('executive_budget_entries')
        && $columnExists('executive_budget_entries', 'recap_aip_entry_identifier')
        && !$foreignKeyExists('executive_budget_entries', 'recap_aip_entry_identifier', 'ledger_entries', 'ledger_entry_identifier')) {
        $db->exec('ALTER TABLE executive_budget_entries ADD CONSTRAINT foreign_key_executive_budget_entries_recap_aip FOREIGN KEY (recap_aip_entry_identifier) REFERENCES ledger_entries(ledger_entry_identifier) ON DELETE SET NULL');
        $applied[] = 'executive_budget_entries.recap_aip_entry_identifier foreign key added';
    }
    if (!$tableExists('executive_budget_augmentations')) {
        $db->exec(
            "CREATE TABLE executive_budget_augmentations (
                augmentation_identifier BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiscal_year INT UNSIGNED NOT NULL,
                lender_budget_entry_identifier VARCHAR(80) NOT NULL,
                borrower_budget_entry_identifier VARCHAR(80) NOT NULL,
                expenditure_category VARCHAR(20) NOT NULL,
                amount DECIMAL(15,2) NOT NULL,
                remarks VARCHAR(1000) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'APPROVED',
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                decided_by INT UNSIGNED NULL,
                decided_at TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (augmentation_identifier),
                KEY index_exec_budget_augmentations_lender (fiscal_year, lender_budget_entry_identifier, expenditure_category),
                KEY index_exec_budget_augmentations_borrower (fiscal_year, borrower_budget_entry_identifier, expenditure_category),
                KEY index_exec_budget_augmentations_status_year (fiscal_year, status),
                CONSTRAINT foreign_key_exec_budget_augmentations_lender
                    FOREIGN KEY (lender_budget_entry_identifier) REFERENCES executive_budget_entries(budget_entry_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_exec_budget_augmentations_borrower
                    FOREIGN KEY (borrower_budget_entry_identifier) REFERENCES executive_budget_entries(budget_entry_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_exec_budget_augmentations_creator
                    FOREIGN KEY (created_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_exec_budget_augmentations_decider
                    FOREIGN KEY (decided_by) REFERENCES users(user_identifier) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'executive_budget_augmentations created';
    }
    if ($tableExists('executive_budget_augmentations') && !$columnExists('executive_budget_augmentations', 'status')) {
        $db->exec("ALTER TABLE executive_budget_augmentations ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'APPROVED' AFTER remarks");
        $applied[] = 'executive_budget_augmentations.status added';
    }
    if ($tableExists('executive_budget_augmentations') && !$columnExists('executive_budget_augmentations', 'decided_by')) {
        $db->exec('ALTER TABLE executive_budget_augmentations ADD COLUMN decided_by INT UNSIGNED NULL AFTER created_at');
        $applied[] = 'executive_budget_augmentations.decided_by added';
    }
    if ($tableExists('executive_budget_augmentations') && !$columnExists('executive_budget_augmentations', 'decided_at')) {
        $db->exec('ALTER TABLE executive_budget_augmentations ADD COLUMN decided_at TIMESTAMP NULL DEFAULT NULL AFTER decided_by');
        $applied[] = 'executive_budget_augmentations.decided_at added';
    }
    if ($tableExists('executive_budget_augmentations')
        && $columnExists('executive_budget_augmentations', 'status')
        && !$indexExists('executive_budget_augmentations', 'index_exec_budget_augmentations_status_year')) {
        $db->exec('ALTER TABLE executive_budget_augmentations ADD KEY index_exec_budget_augmentations_status_year (fiscal_year, status)');
        $applied[] = 'executive_budget_augmentations status index added';
    }
    if ($tableExists('executive_budget_augmentations')
        && $columnExists('executive_budget_augmentations', 'decided_by')
        && !$foreignKeyExists('executive_budget_augmentations', 'decided_by', 'users', 'user_identifier')) {
        $db->exec('ALTER TABLE executive_budget_augmentations ADD CONSTRAINT foreign_key_exec_budget_augmentations_decider FOREIGN KEY (decided_by) REFERENCES users(user_identifier) ON DELETE SET NULL');
        $applied[] = 'executive_budget_augmentations.decided_by foreign key added';
    }
    // --- offices: the built-in and imported office directory -------------------------------
    // A table rather than a PHP constant alone: account assignments reference it with a foreign
    // key, and imported offices remain available to selectors and office-scoped access checks.
    if (!$tableExists('offices')) {
        $db->exec(
            "CREATE TABLE offices (
                office_code VARCHAR(20) NOT NULL,
                office_name VARCHAR(160) NOT NULL,
                sector VARCHAR(40) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (office_code)
            ) ENGINE=InnoDB"
        );
        $applied[] = 'offices table created';
    }
    $applied = array_merge($applied, ensure_ledger_identity_indexes($db));
    // Seeded on every pass so a corrected title or a newly created office reaches an existing
    // database without a hand-written UPDATE. Idempotent by primary key.
    $canonicalOfficeCodes = array_column(aip_offices(), 'code');
    $officePlaceholders = implode(',', array_fill(0, count($canonicalOfficeCodes), '?'));
    $countCanonicalOffices = $db->prepare('SELECT COUNT(*) FROM offices WHERE office_code IN (' . $officePlaceholders . ')');
    $countCanonicalOffices->execute($canonicalOfficeCodes);
    $canonicalOfficeCount = (int)$countCanonicalOffices->fetchColumn();
    $seedOffice = $db->prepare('INSERT INTO offices (office_code, office_name, sector) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE office_name = VALUES(office_name), sector = VALUES(sector)');
    foreach (aip_offices() as $office) {
        $seedOffice->execute([$office['code'], $office['name'], $office['sector']]);
    }
    if ($canonicalOfficeCount !== count($canonicalOfficeCodes)) {
        $applied[] = count(aip_offices()) . ' offices synchronised';
    }

    if (!$tableExists('office_expenditure_objects')) {
        $db->exec(
            "CREATE TABLE office_expenditure_objects (
                office_expenditure_object_identifier BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiscal_year INT UNSIGNED NOT NULL,
                office_code VARCHAR(20) NOT NULL,
                expense_line VARCHAR(4) NOT NULL,
                funding_source VARCHAR(80) NOT NULL DEFAULT 'General Fund',
                account_code VARCHAR(80) NOT NULL,
                account_expense VARCHAR(240) NOT NULL,
                aip_ref_office VARCHAR(160) NULL,
                annual_budget DECIMAL(15,2) NOT NULL DEFAULT 0,
                expenditure_indexes LONGTEXT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                adopted_at TIMESTAMP NULL DEFAULT NULL,
                adopted_by INT UNSIGNED NULL,
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (office_expenditure_object_identifier),
                UNIQUE KEY unique_office_expenditure_object (fiscal_year, office_code, expense_line, account_code, account_expense),
                KEY index_office_expenditure_objects_creator (created_by),
                CONSTRAINT foreign_key_office_expenditure_objects_office
                    FOREIGN KEY (office_code) REFERENCES offices(office_code) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_office_expenditure_objects_creator
                    FOREIGN KEY (created_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_office_expenditure_objects_adopted_by
                    FOREIGN KEY (adopted_by) REFERENCES users(user_identifier) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'office_expenditure_objects created';
    }
    if ($tableExists('office_expenditure_objects')) {
        if (!$columnExists('office_expenditure_objects', 'funding_source')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN funding_source VARCHAR(80) NULL AFTER expense_line');
            $db->exec(
                "UPDATE office_expenditure_objects
                 SET funding_source = CASE expense_line
                    WHEN 'DEVF' THEN '20% Development Fund'
                    WHEN 'LDRR' THEN 'LDRRMF (5% Calamity)'
                    WHEN 'GAD' THEN 'GAD Fund'
                    WHEN 'OTHR' THEN 'Other Special Purpose Appropriation'
                    ELSE 'General Fund'
                 END
                 WHERE funding_source IS NULL"
            );
            $db->exec("ALTER TABLE office_expenditure_objects MODIFY COLUMN funding_source VARCHAR(80) NOT NULL DEFAULT 'General Fund'");
            $applied[] = 'office_expenditure_objects.funding_source added and existing sources preserved';
        }
        if (!$columnExists('office_expenditure_objects', 'expenditure_indexes')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN expenditure_indexes LONGTEXT NULL AFTER account_expense');
            $applied[] = 'office_expenditure_objects.expenditure_indexes added';
        }
        if (!$columnExists('office_expenditure_objects', 'annual_budget')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN annual_budget DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER account_expense');
            $objects = $db->query(
                'SELECT office_expenditure_object_identifier, expenditure_indexes
                 FROM office_expenditure_objects'
            )->fetchAll(PDO::FETCH_ASSOC);
            $backfill = $db->prepare(
                'UPDATE office_expenditure_objects
                 SET annual_budget = ?
                 WHERE office_expenditure_object_identifier = ?'
            );
            foreach ($objects as $object) {
                $rawIndexes = $object['expenditure_indexes'];
                $indexes = $rawIndexes === null || $rawIndexes === ''
                    ? []
                    : json_decode((string)$rawIndexes, true);
                if (!is_array($indexes) || !valid_expenditure_indexes($indexes)) {
                    throw new RuntimeException(
                        'Cannot migrate annual budgets because office Object of Expenditure '
                            . (int)$object['office_expenditure_object_identifier']
                            . ' has invalid index data.'
                    );
                }
                $annualBudget = array_sum(array_map(
                    static fn(array $index): float => (float)$index['appropriation'],
                    $indexes
                ));
                $backfill->execute([
                    number_format($annualBudget, 2, '.', ''),
                    (int)$object['office_expenditure_object_identifier'],
                ]);
            }
            $applied[] = 'office_expenditure_objects.annual_budget added and existing index appropriations backfilled';
        }
        if (!$columnExists('office_expenditure_objects', 'aip_ref_office')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN aip_ref_office VARCHAR(160) NULL AFTER account_expense');
            $applied[] = 'office_expenditure_objects.aip_ref_office added';
        }
        if (!$columnExists('office_expenditure_objects', 'revision')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN revision INT UNSIGNED NOT NULL DEFAULT 1 AFTER expenditure_indexes');
            $applied[] = 'office_expenditure_objects.revision added';
        }
        if (!$columnExists('office_expenditure_objects', 'adopted_at')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN adopted_at TIMESTAMP NULL DEFAULT NULL AFTER revision');
            $applied[] = 'office_expenditure_objects.adopted_at added';
        }
        if (!$columnExists('office_expenditure_objects', 'adopted_by')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD COLUMN adopted_by INT UNSIGNED NULL AFTER adopted_at');
            $applied[] = 'office_expenditure_objects.adopted_by added';
        }
        if ($columnExists('office_expenditure_objects', 'adopted_by')
            && !$foreignKeyExists('office_expenditure_objects', 'adopted_by', 'users', 'user_identifier')) {
            $db->exec('ALTER TABLE office_expenditure_objects ADD CONSTRAINT foreign_key_office_expenditure_objects_adopted_by FOREIGN KEY (adopted_by) REFERENCES users(user_identifier) ON DELETE SET NULL');
            $applied[] = 'office_expenditure_objects.adopted_by foreign key added';
        }
    }
    if (!$tableExists('budget_object_augmentations')) {
        $db->exec(
            "CREATE TABLE budget_object_augmentations (
                augmentation_identifier BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiscal_year INT UNSIGNED NOT NULL,
                lender_type VARCHAR(12) NOT NULL,
                lender_budget_entry_identifier VARCHAR(80) NULL,
                lender_office_expenditure_object_identifier BIGINT UNSIGNED NULL,
                borrower_type VARCHAR(12) NOT NULL,
                borrower_budget_entry_identifier VARCHAR(80) NULL,
                borrower_office_expenditure_object_identifier BIGINT UNSIGNED NULL,
                expenditure_category VARCHAR(20) NOT NULL,
                amount DECIMAL(15,2) NOT NULL,
                remarks VARCHAR(1000) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
                created_by INT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                decided_by INT UNSIGNED NULL,
                decided_at TIMESTAMP NULL DEFAULT NULL,
                PRIMARY KEY (augmentation_identifier),
                KEY index_budget_object_augmentations_lender (fiscal_year, lender_type, lender_budget_entry_identifier, lender_office_expenditure_object_identifier, expenditure_category),
                KEY index_budget_object_augmentations_borrower (fiscal_year, borrower_type, borrower_budget_entry_identifier, borrower_office_expenditure_object_identifier, expenditure_category),
                KEY index_budget_object_augmentations_status_year (fiscal_year, status),
                CONSTRAINT foreign_key_budget_object_augmentations_lender_budget
                    FOREIGN KEY (lender_budget_entry_identifier) REFERENCES executive_budget_entries(budget_entry_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_budget_object_augmentations_lender_office
                    FOREIGN KEY (lender_office_expenditure_object_identifier) REFERENCES office_expenditure_objects(office_expenditure_object_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_budget_object_augmentations_borrower_budget
                    FOREIGN KEY (borrower_budget_entry_identifier) REFERENCES executive_budget_entries(budget_entry_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_budget_object_augmentations_borrower_office
                    FOREIGN KEY (borrower_office_expenditure_object_identifier) REFERENCES office_expenditure_objects(office_expenditure_object_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_budget_object_augmentations_creator
                    FOREIGN KEY (created_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_budget_object_augmentations_decider
                    FOREIGN KEY (decided_by) REFERENCES users(user_identifier) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'budget_object_augmentations created';
    }

    // --- users: account lifecycle columns ------------------------------------------------
    if ($tableExists('users')) {
        foreach ([
            'is_active' => "TINYINT(1) NOT NULL DEFAULT 1 AFTER role",
            'must_change_password' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active",
            'temp_password_expires_at' => "DATETIME NULL AFTER must_change_password",
            'last_login_at' => "TIMESTAMP NULL DEFAULT NULL AFTER temp_password_expires_at",
            'updated_at' => "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
        ] as $column => $definition) {
            if (!$columnExists('users', $column)) {
                $db->exec('ALTER TABLE users ADD COLUMN `' . $column . '` ' . $definition);
                $applied[] = 'users.' . $column . ' added';
            }
        }
    }

    // --- users: role enum and independent office assignment -------------------------------
    if ($tableExists('users')) {
        if (!$columnExists('users', 'office_code')) {
            $db->exec('ALTER TABLE users ADD COLUMN office_code VARCHAR(20) NULL AFTER role');
            $applied[] = 'users.office_code added';
        }

        $currentEnum = strtolower((string)$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'")->fetchColumn());
        $legacyEncoderRoles = ["'encoder_cho'", "'encoder_ceo'"];
        if (array_filter($legacyEncoderRoles, static fn(string $role): bool => str_contains($currentEnum, $role)) !== []) {
            $transitionRoles = array_values(array_unique(['ENCODER_CHO', 'ENCODER_CEO', ...aip_user_roles()]));
            $db->exec("ALTER TABLE users MODIFY role ENUM('" . implode("','", $transitionRoles) . "') NOT NULL");
            $db->exec("UPDATE users SET office_code = CASE role WHEN 'ENCODER_CHO' THEN 'OCHO' WHEN 'ENCODER_CEO' THEN 'OCE' ELSE office_code END WHERE role IN ('ENCODER_CHO','ENCODER_CEO') AND (office_code IS NULL OR office_code = '')");
            $migratedEncoders = $db->exec("UPDATE users SET role = 'ENCODER' WHERE role IN ('ENCODER_CHO','ENCODER_CEO')");
            if ($migratedEncoders > 0) {
                $applied[] = $migratedEncoders . ' legacy encoder account(s) migrated to the Encoder role with their office assignments preserved';
            }
        }

        // Repair invalid role values before restoring the role matrix. A blank role cannot be
        // safely inferred, so the account is deactivated and flagged for an operator.
        $brokenRoles = $db->query("SELECT username FROM users WHERE role = '' OR role IS NULL ORDER BY username")->fetchAll(PDO::FETCH_COLUMN);
        if ($brokenRoles !== []) {
            $db->exec("UPDATE users SET is_active = 0 WHERE role = '' OR role IS NULL");
            $applied[] = count($brokenRoles) . ' account(s) with an unknown role were deactivated and need a role: ' . implode(', ', $brokenRoles);
        }
        $retiredMonitoringAccounts = $db->exec("UPDATE users SET role = 'ENCODER', is_active = 0 WHERE role = 'MONITORING'");
        if ($retiredMonitoringAccounts > 0) {
            $applied[] = $retiredMonitoringAccounts . ' retired Monitoring account(s) deactivated and converted to Encoder for administrator review';
        }
        $expectedEnum = "enum('" . implode("','", aip_user_roles()) . "')";
        $currentEnum = (string)$db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'")->fetchColumn();
        if (strcasecmp(str_replace(' ', '', $currentEnum), str_replace(' ', '', $expectedEnum)) !== 0) {
            $db->exec("ALTER TABLE users MODIFY role ENUM('" . implode("','", aip_user_roles()) . "') NOT NULL");
            $applied[] = 'users.role enum restored to the declared roles';
        }
        if (!$indexExists('users', 'index_users_office_code')) {
            $db->exec('ALTER TABLE users ADD KEY index_users_office_code (office_code)');
            $applied[] = 'users.office_code index added';
        }
        if ($tableExists('offices') && !$foreignKeyExists('users', 'office_code', 'offices', 'office_code')) {
            $db->exec('ALTER TABLE users ADD CONSTRAINT foreign_key_users_office_code FOREIGN KEY (office_code) REFERENCES offices(office_code) ON DELETE SET NULL');
            $applied[] = 'users.office_code foreign key added';
        }
    }

    // --- ledger_entries: the office each row belongs to ----------------------------------
    if ($tableExists('ledger_entries')) {
        if (!$columnExists('ledger_entries', 'office_code')) {
            $db->exec('ALTER TABLE ledger_entries ADD COLUMN office_code VARCHAR(20) NULL AFTER owner_user_identifier');
            $applied[] = 'ledger_entries.office_code added';
        }
        if (!$indexExists('ledger_entries', 'index_ledger_entries_office_code')) {
            $db->exec('ALTER TABLE ledger_entries ADD KEY index_ledger_entries_office_code (office_code)');
            $applied[] = 'ledger_entries.office_code index added';
        }
        // Rows written before the column existed are adopted from their stored implementing
        // office, so department scoping works on the first sign-in instead of only after every
        // row has been saved again. A row whose office cannot be resolved is reported, not
        // invented: it stays unassigned and remains repairable by the system administrator.
        $adopt = $db->prepare('UPDATE ledger_entries SET office_code = ? WHERE ledger_entry_identifier = ?');
        $adopted = 0;
        $unassigned = 0;
        foreach ($db->query('SELECT ledger_entry_identifier AS id, ledger_entry_data FROM ledger_entries WHERE office_code IS NULL')->fetchAll() as $row) {
            $data = json_decode((string)$row['ledger_entry_data'], true);
            $code = is_array($data) ? office_code_for_department((string)($data['officeDepartment'] ?? '')) : null;
            if ($code === null) {
                $unassigned++;
                continue;
            }
            $adopt->execute([$code, $row['id']]);
            $adopted++;
        }
        if ($adopted > 0) {
            $applied[] = $adopted . ' ledger row(s) matched to an office';
        }
        if ($unassigned > 0) {
            $applied[] = $unassigned . ' ledger row(s) name an office that is not in the canonical list and stay unassigned';
        }
        if ($tableExists('offices') && !$foreignKeyExists('ledger_entries', 'office_code', 'offices', 'office_code')) {
            $db->exec('ALTER TABLE ledger_entries ADD CONSTRAINT foreign_key_ledger_entries_office_code FOREIGN KEY (office_code) REFERENCES offices(office_code) ON DELETE SET NULL');
            $applied[] = 'ledger_entries.office_code foreign key added';
        }
    }

    // --- obligation_requests: office-budget ObR workflow, with legacy AIP links retained ----
    if (!$tableExists('obligation_requests')) {
        $db->exec(
            "CREATE TABLE obligation_requests (
                request_identifier VARCHAR(80) NOT NULL,
                obr_number VARCHAR(80) NOT NULL,
                fiscal_year INT UNSIGNED NOT NULL,
                aip_entry_identifier VARCHAR(80) NULL,
                budget_basis ENUM('AIP_REGISTER','OFFICE_BUDGET') NOT NULL DEFAULT 'AIP_REGISTER',
                office_code VARCHAR(20) NOT NULL,
                request_date DATE NOT NULL,
                payee VARCHAR(180) NOT NULL,
                particulars VARCHAR(1000) NOT NULL,
                expense_line ENUM('PS','MOOE','FE','CO') NOT NULL,
                account_code VARCHAR(80) NOT NULL,
                account_expense VARCHAR(240) NOT NULL,
                amount DECIMAL(15,2) NOT NULL,
                status ENUM('PENDING','APPROVED','REJECTED','DISBURSED') NOT NULL DEFAULT 'PENDING',
                revision INT UNSIGNED NOT NULL DEFAULT 1,
                requested_by INT UNSIGNED DEFAULT NULL,
                reviewed_by INT UNSIGNED DEFAULT NULL,
                reviewed_at TIMESTAMP NULL DEFAULT NULL,
                review_remarks VARCHAR(1000) NOT NULL DEFAULT '',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (request_identifier),
                UNIQUE KEY index_obligation_requests_number (obr_number),
                KEY index_obligation_requests_year_status (fiscal_year, status),
                KEY index_obligation_requests_aip_line (aip_entry_identifier, expense_line, status),
                KEY index_obligation_requests_office (office_code, fiscal_year),
                KEY index_obligation_requests_requester (requested_by),
                CONSTRAINT foreign_key_obligation_requests_aip
                    FOREIGN KEY (aip_entry_identifier) REFERENCES ledger_entries(ledger_entry_identifier) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_obligation_requests_office
                    FOREIGN KEY (office_code) REFERENCES offices(office_code) ON DELETE RESTRICT,
                CONSTRAINT foreign_key_obligation_requests_requester
                    FOREIGN KEY (requested_by) REFERENCES users(user_identifier) ON DELETE SET NULL,
                CONSTRAINT foreign_key_obligation_requests_reviewer
                    FOREIGN KEY (reviewed_by) REFERENCES users(user_identifier) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $applied[] = 'obligation_requests table created';
    }
    if ($tableExists('obligation_requests')) {
        if (!$columnExists('obligation_requests', 'aip_entry_identifier')) {
            $db->exec("ALTER TABLE obligation_requests ADD COLUMN aip_entry_identifier VARCHAR(80) NULL AFTER fiscal_year");
            $applied[] = 'obligation_requests.aip_entry_identifier added';
        } else {
            $aipLinkNullable = $db->prepare("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'obligation_requests' AND COLUMN_NAME = 'aip_entry_identifier'");
            $aipLinkNullable->execute();
            if (strtoupper((string)$aipLinkNullable->fetchColumn()) !== 'YES') {
                $db->exec('ALTER TABLE obligation_requests MODIFY aip_entry_identifier VARCHAR(80) NULL');
                $applied[] = 'obligation_requests.aip_entry_identifier made nullable for office requests';
            }
        }
        if (!$columnExists('obligation_requests', 'account_code')) {
            $db->exec("ALTER TABLE obligation_requests ADD COLUMN account_code VARCHAR(80) NOT NULL DEFAULT '' AFTER expense_line");
            $applied[] = 'obligation_requests.account_code added';
        }
        if (!$columnExists('obligation_requests', 'account_expense')) {
            $db->exec("ALTER TABLE obligation_requests ADD COLUMN account_expense VARCHAR(240) NOT NULL DEFAULT '' AFTER account_code");
            $applied[] = 'obligation_requests.account_expense added';
        }
        if (!$columnExists('obligation_requests', 'budget_basis')) {
            $db->exec("ALTER TABLE obligation_requests ADD COLUMN budget_basis ENUM('AIP_REGISTER','OFFICE_BUDGET') NOT NULL DEFAULT 'AIP_REGISTER' AFTER aip_entry_identifier");
            $applied[] = 'obligation_requests.budget_basis added';
        }
    }

    // --- login_attempts: brute-force throttling ------------------------------------------
    if (!$tableExists('login_attempts')) {
        $db->exec(
            "CREATE TABLE login_attempts (
                attempt_identifier BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(80) NOT NULL DEFAULT '',
                ip_address VARCHAR(45) NOT NULL DEFAULT '',
                succeeded TINYINT(1) NOT NULL DEFAULT 0,
                attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY index_login_attempts_lookup (username, ip_address, attempted_at),
                KEY index_login_attempts_time (attempted_at)
            ) ENGINE=InnoDB"
        );
        $applied[] = 'login_attempts table created';
    }

    // --- ledger_events: the change feed --------------------------------------------------
    if (!$tableExists('ledger_events')) {
        $db->exec(
            "CREATE TABLE ledger_events (
                event_identifier BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                entry_identifier VARCHAR(80) NULL,
                event_type ENUM('created','updated','deleted','status','register','budget','audit','reset') NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 0,
                actor_user_identifier INT UNSIGNED NULL,
                actor_name VARCHAR(120) NOT NULL DEFAULT '',
                payload MEDIUMTEXT NULL,
                created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                KEY index_ledger_events_created_at (created_at),
                KEY index_ledger_events_entry (entry_identifier)
            ) ENGINE=InnoDB"
        );
        $applied[] = 'ledger_events table created';
    }

    // --- backfill: one baseline event per ledger row so cursors start from a known point --
    if ($tableExists('ledger_events') && $tableExists('ledger_entries')) {
        $missing = $db->query(
            "SELECT l.ledger_entry_identifier AS id, l.owner_user_identifier AS owner, l.revision AS revision, l.ledger_entry_data AS data
             FROM ledger_entries l
             LEFT JOIN ledger_events e ON e.entry_identifier = l.ledger_entry_identifier AND e.event_type IN ('created','updated','status')
             WHERE e.event_identifier IS NULL"
        )->fetchAll();
        if ($missing !== []) {
            $insert = $db->prepare("INSERT INTO ledger_events (entry_identifier, event_type, revision, actor_user_identifier, actor_name, payload) VALUES (?, 'created', ?, ?, '', ?)");
            foreach ($missing as $row) {
                $insert->execute([$row['id'], (int)$row['revision'], $row['owner'] === null ? null : (int)$row['owner'], (string)$row['data']]);
            }
            $applied[] = count($missing) . ' baseline ledger event(s) backfilled';
        }
    }

    // --- aip_ref_counters: one reference-number sequence per office ----------------------
    // An AIP reference code is the program's identity key, so it is allocated rather than
    // invented: the counter row is locked, incremented and formatted inside the same transaction
    // as the insert. Seeded from codes already written in the AIP-{OFFICE}-{NNNN} shape, so an
    // installation that predates the counter never reissues a number it already used.
    if (!$tableExists('aip_ref_counters')) {
        $db->exec(
            "CREATE TABLE aip_ref_counters (
                office_code VARCHAR(20) NOT NULL,
                last_number INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (office_code)
            ) ENGINE=InnoDB"
        );
        $applied[] = 'aip_ref_counters table created';
    }
    if ($tableExists('aip_ref_counters') && $tableExists('ledger_entries')) {
        $highest = [];
        foreach ($db->query('SELECT ledger_entry_data FROM ledger_entries')->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $data = json_decode((string)$json, true);
            $code = is_array($data) ? strtoupper(trim((string)($data['aipRefCode'] ?? ''))) : '';
            if ($code !== '' && preg_match('/^AIP-([A-Z0-9]{1,20})-(\d{1,9})$/', $code, $match)) {
                $highest[$match[1]] = max($highest[$match[1]] ?? 0, (int)$match[2]);
            }
        }
        if ($highest !== []) {
            $seed = $db->prepare('INSERT INTO aip_ref_counters (office_code, last_number) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number, VALUES(last_number))');
            foreach ($highest as $officeCode => $number) {
                $seed->execute([$officeCode, $number]);
            }
            $applied[] = 'aip_ref_counters seeded from existing reference codes';
        }
    }

    // The supplied office sheet is authoritative: CPD is PopCom's AIP acronym, OCPDC is
    // CPDO's, and OCPDO is not listed. Preserve unresolved legacy CPD/OCPDO rows for CPDC
    // repair instead of silently assigning them to a different department.
    $legacyCodes = ['CPD', 'OCPDC', 'OCPDO'];
    $legacyPlaceholders = implode(',', array_fill(0, count($legacyCodes), '?'));
    $findLegacyOffices = $db->prepare('SELECT office_code FROM offices WHERE office_code IN (' . $legacyPlaceholders . ')');
    $findLegacyOffices->execute($legacyCodes);
    $legacyOfficesFound = array_map('strval', $findLegacyOffices->fetchAll(PDO::FETCH_COLUMN));
    if ($legacyOfficesFound !== []) {
        $ownsTransaction = !$db->inTransaction();
        if ($ownsTransaction) {
            $db->beginTransaction();
        }
        try {
            $migratedOfficeRows = 0;
            if ($tableExists('ledger_entries') && $columnExists('ledger_entries', 'office_code')) {
                $legacyEntries = $db->prepare('SELECT ledger_entry_identifier, ledger_entry_data FROM ledger_entries WHERE office_code = ? FOR UPDATE');
                $mapEntry = $db->prepare('UPDATE ledger_entries SET office_code = ?, ledger_entry_data = ?, revision = revision + 1 WHERE ledger_entry_identifier = ? AND office_code = ?');
                $unassignEntry = $db->prepare('UPDATE ledger_entries SET office_code = NULL, revision = revision + 1 WHERE ledger_entry_identifier = ? AND office_code = ?');
                $migratedEntryCount = 0;
                foreach (['OCPDC' => 'CPDO'] as $oldCode => $newCode) {
                    $legacyEntries->execute([$oldCode]);
                    foreach ($legacyEntries->fetchAll(PDO::FETCH_ASSOC) as $entryRow) {
                        $entry = json_decode((string)$entryRow['ledger_entry_data'], true);
                        if (!is_array($entry)) {
                            $unassignEntry->execute([$entryRow['ledger_entry_identifier'], $oldCode]);
                            $migratedEntryCount += $unassignEntry->rowCount();
                            continue;
                        }
                        $entry['officeDepartment'] = aip_office_name($newCode);
                        $mapEntry->execute([
                            $newCode,
                            json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            $entryRow['ledger_entry_identifier'],
                            $oldCode,
                        ]);
                        $migratedEntryCount += $mapEntry->rowCount();
                    }
                }
                foreach (['CPD', 'OCPDO'] as $oldCode) {
                    $legacyEntries->execute([$oldCode]);
                    foreach ($legacyEntries->fetchAll(PDO::FETCH_ASSOC) as $entryRow) {
                        $entry = json_decode((string)$entryRow['ledger_entry_data'], true);
                        if (!is_array($entry)) {
                            $unassignEntry->execute([$entryRow['ledger_entry_identifier'], $oldCode]);
                            $migratedEntryCount += $unassignEntry->rowCount();
                            continue;
                        }
                        $entry['officeDepartment'] = 'Unassigned legacy office (' . $oldCode . ')';
                        $mapEntry->execute([
                            null,
                            json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                            $entryRow['ledger_entry_identifier'],
                            $oldCode,
                        ]);
                        $migratedEntryCount += $mapEntry->rowCount();
                    }
                }
                $migratedOfficeRows += $migratedEntryCount;
            }
            if ($tableExists('users') && $columnExists('users', 'office_code')) {
                $mapUsers = $db->prepare('UPDATE users SET office_code = ? WHERE office_code = ?');
                $unassignUsers = $db->prepare('UPDATE users SET office_code = NULL WHERE office_code IN (?, ?)');
                $mapUsers->execute(['CPDO', 'OCPDC']);
                $migratedOfficeRows += $mapUsers->rowCount();
                $unassignUsers->execute(['CPD', 'OCPDO']);
                $migratedOfficeRows += $unassignUsers->rowCount();
            }
            if ($tableExists('obligation_requests') && $columnExists('obligation_requests', 'office_code')) {
                $mapRequests = $db->prepare('UPDATE obligation_requests SET office_code = ? WHERE office_code = ?');
                $mapRequests->execute(['CPDO', 'OCPDC']);
                $migratedOfficeRows += $mapRequests->rowCount();
            }

            $deleteOffice = $db->prepare('DELETE FROM offices WHERE office_code = ?');
            foreach (['OCPDC', 'CPD', 'OCPDO'] as $oldCode) {
                $requestCount = 0;
                if ($tableExists('obligation_requests')) {
                    $countRequests = $db->prepare('SELECT COUNT(*) FROM obligation_requests WHERE office_code = ?');
                    $countRequests->execute([$oldCode]);
                    $requestCount = (int)$countRequests->fetchColumn();
                }
                if ($requestCount === 0) {
                    $deleteOffice->execute([$oldCode]);
                    $migratedOfficeRows += $deleteOffice->rowCount();
                }
            }
            if ($ownsTransaction) {
                $db->commit();
            }
            if ($migratedOfficeRows > 0) {
                $applied[] = 'legacy office codes normalized to the supplied office list';
            }
        } catch (Throwable $exception) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    // --- fiscal_years: the year every ledger and budget record belongs to ----------------
    // Requirement: the ledger, the budget, the obligation register, analytics, approvals,
    // imports, exports and reports are all scoped to a fiscal year, with exactly one active year.
    // The baseline year is where every pre-existing record is adopted, so upgrading an install
    // never loses a row and never guesses at a year.
    $baselineYear = aip_baseline_fiscal_year();
    if (!$tableExists('fiscal_years')) {
        $db->exec(
            "CREATE TABLE fiscal_years (
                fiscal_year INT UNSIGNED NOT NULL,
                year_label VARCHAR(40) NOT NULL DEFAULT '',
                status ENUM('OPEN','CLOSED') NOT NULL DEFAULT 'OPEN',
                is_active TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (fiscal_year),
                KEY index_fiscal_years_active (is_active)
            ) ENGINE=InnoDB"
        );
        $applied[] = 'fiscal_years table created';
    }
    // Older installs may have created this table without its identity key. Consolidate
    // repeated years before restoring uniqueness, keeping an active flag if any duplicate
    // had it, retaining the earliest creation time, and never reopening a closed year.
    $duplicateFiscalYears = $db->query(
        "SELECT fiscal_year, MAX(is_active) AS is_active,
                IF(SUM(status = 'CLOSED') > 0, 'CLOSED', 'OPEN') AS status,
                COALESCE(MAX(NULLIF(year_label, '')), '') AS year_label,
                MIN(created_at) AS created_at
         FROM fiscal_years
         GROUP BY fiscal_year
         HAVING COUNT(*) > 1"
    )->fetchAll(PDO::FETCH_ASSOC);
    if ($duplicateFiscalYears !== []) {
        $deleteFiscalYear = $db->prepare('DELETE FROM fiscal_years WHERE fiscal_year = ?');
        $insertFiscalYear = $db->prepare('INSERT INTO fiscal_years (fiscal_year, year_label, status, is_active, created_at) VALUES (?, ?, ?, ?, ?)');
        foreach ($duplicateFiscalYears as $row) {
            $deleteFiscalYear->execute([(int)$row['fiscal_year']]);
            $insertFiscalYear->execute([
                (int)$row['fiscal_year'],
                (string)$row['year_label'],
                (string)$row['status'],
                (int)$row['is_active'],
                (string)$row['created_at'],
            ]);
        }
        $applied[] = count($duplicateFiscalYears) . ' duplicate fiscal year group(s) consolidated';
    }

    // ON DUPLICATE KEY in the year-creation paths is only idempotent when this identity is
    // actually unique. A composite index does not prevent duplicate fiscal_year values.
    $uniqueFiscalYearIndex = $db->prepare(
        "SELECT COUNT(*) FROM (
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'fiscal_years' AND NON_UNIQUE = 0
            GROUP BY INDEX_NAME
            HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME = 'fiscal_year') = 1
        ) AS fiscal_year_unique_indexes"
    );
    $uniqueFiscalYearIndex->execute([$database]);
    if ((int)$uniqueFiscalYearIndex->fetchColumn() === 0) {
        $db->exec('ALTER TABLE fiscal_years ADD UNIQUE KEY unique_fiscal_years_year (fiscal_year)');
        $applied[] = 'fiscal_years.fiscal_year unique index restored';
    }

    // Seeded idempotently: the baseline year is inserted if absent, and never takes the active
    // flag away from a year an operator already chose.
    $yearCount = (int)$db->query('SELECT COUNT(*) FROM fiscal_years')->fetchColumn();
    $seedYear = $db->prepare("INSERT INTO fiscal_years (fiscal_year, year_label, status, is_active) VALUES (?, ?, 'OPEN', ?) ON DUPLICATE KEY UPDATE year_label = VALUES(year_label)");
    $seedYear->execute([$baselineYear, aip_fiscal_year_label($baselineYear), $yearCount === 0 ? 1 : 0]);
    if ($yearCount === 0) {
        $applied[] = 'fiscal year ' . $baselineYear . ' seeded as the active year';
    }
    if ((int)$db->query('SELECT COUNT(*) FROM fiscal_years WHERE is_active = 1')->fetchColumn() === 0) {
        $db->exec('UPDATE fiscal_years SET is_active = 1 WHERE fiscal_year = (SELECT fiscal_year FROM (SELECT fiscal_year FROM fiscal_years ORDER BY fiscal_year DESC LIMIT 1) AS newest_year)');
        $applied[] = 'fiscal_years active year reselected';
    }

    // --- ledger_entries.fiscal_year ------------------------------------------------------
    if ($tableExists('ledger_entries')) {
        if (!$columnExists('ledger_entries', 'fiscal_year')) {
            $db->exec('ALTER TABLE ledger_entries ADD COLUMN fiscal_year INT UNSIGNED NOT NULL DEFAULT ' . $baselineYear . ' AFTER office_code');
            $applied[] = 'ledger_entries.fiscal_year added';
        }
        if (!$indexExists('ledger_entries', 'index_ledger_entries_fiscal_year')) {
            $db->exec('ALTER TABLE ledger_entries ADD KEY index_ledger_entries_fiscal_year (fiscal_year)');
            $applied[] = 'ledger_entries.fiscal_year index added';
        }
    }

    // --- executive_budget_entries.fiscal_year -------------------------------------------
    if ($tableExists('executive_budget_entries')) {
        if (!$columnExists('executive_budget_entries', 'fiscal_year')) {
            $db->exec('ALTER TABLE executive_budget_entries ADD COLUMN fiscal_year INT UNSIGNED NOT NULL DEFAULT ' . $baselineYear . ' AFTER aip_entry_identifier');
            $applied[] = 'executive_budget_entries.fiscal_year added';
        }
        if (!$indexExists('executive_budget_entries', 'index_executive_budget_entries_fiscal_year')) {
            $db->exec('ALTER TABLE executive_budget_entries ADD KEY index_executive_budget_entries_fiscal_year (fiscal_year)');
            $applied[] = 'executive_budget_entries.fiscal_year index added';
        }
        // Adopt a budget row into the year of the AIP it is linked to, so a cross-year link can
        // never survive the migration even if it was written before the column existed.
        if ($tableExists('ledger_entries')) {
            $adoptedBudgetYears = $db->exec('UPDATE executive_budget_entries b JOIN ledger_entries l ON l.ledger_entry_identifier = b.aip_entry_identifier SET b.fiscal_year = l.fiscal_year WHERE b.aip_entry_identifier IS NOT NULL AND b.fiscal_year <> l.fiscal_year');
            if ($adoptedBudgetYears > 0) {
                $applied[] = $adoptedBudgetYears . ' budget row(s) adopted the fiscal year of their linked AIP';
            }
        }
    }

    // --- review_events: the immutable review thread --------------------------------------
    if (!$tableExists('review_events')) {
        $db->exec(
            "CREATE TABLE review_events (
                review_event_identifier BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                entry_identifier VARCHAR(80) NOT NULL,
                fiscal_year INT UNSIGNED NOT NULL DEFAULT 0,
                action ENUM('SUBMIT','RESUBMIT','APPROVE','REQUEST_CHANGES','REJECT','COMMENT') NOT NULL,
                message TEXT NULL,
                prior_status ENUM('DRAFT','PENDING','POSTED','CHANGES_REQUESTED','REJECTED') NULL,
                new_status ENUM('DRAFT','PENDING','POSTED','CHANGES_REQUESTED','REJECTED') NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 0,
                actor_user_identifier INT UNSIGNED NULL,
                actor_name VARCHAR(120) NOT NULL DEFAULT '',
                created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                PRIMARY KEY (review_event_identifier),
                KEY index_review_events_entry (entry_identifier, created_at),
                KEY index_review_events_year (fiscal_year),
                CONSTRAINT foreign_key_review_events_actor FOREIGN KEY (actor_user_identifier) REFERENCES users(user_identifier) ON DELETE SET NULL
            ) ENGINE=InnoDB"
        );
        $applied[] = 'review_events table created';
    }

    // --- default System Administrator account -------------------------------------------
    // Runs here rather than only in setup.php so `php migrate.php` provisions it as well.
    if ($tableExists('users') && ensure_default_administrator($db)) {
        $applied[] = 'default System Administrator account seeded';
    }

    return $applied;
}
