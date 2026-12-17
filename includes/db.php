<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';

/**
 * Backfills first_name, middle_name, and last_name from full_name for legacy rows.
 */
function backfill_split_names(PDO $pdo): void
{
    try {
        $rows = $pdo->query("SELECT id, full_name FROM users WHERE (first_name IS NULL OR first_name = '') AND full_name != ''")->fetchAll();
        if (empty($rows)) {
            return;
        }
        $upd = $pdo->prepare('UPDATE users SET first_name = ?, middle_name = ?, last_name = ? WHERE id = ?');
        foreach ($rows as $row) {
            $parts = preg_split('/\s+/', trim((string) $row['full_name'])) ?: [];
            $count = count($parts);
            if ($count === 1) {
                $first = $parts[0];
                $middle = '';
                $last = '';
            } elseif ($count === 2) {
                $first = $parts[0];
                $middle = '';
                $last = $parts[1];
            } else {
                $first = $parts[0];
                $last = array_pop($parts);
                array_shift($parts);
                $middle = implode(' ', $parts);
            }
            $upd->execute([
                mb_substr($first, 0, 60),
                mb_substr($middle, 0, 60),
                mb_substr($last, 0, 60),
                (int) $row['id'],
            ]);
        }
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Name Backfill] ' . $ex->getMessage());
    }
}

const SCHOLARLOCAL_SCHEMA_VERSION = '1.3.2';

/**
 * Checks whether the current database has already completed schema migrations
 * for SCHOLARLOCAL_SCHEMA_VERSION via a single lightweight SELECT query.
 */
function is_schema_up_to_date(PDO $pdo): bool
{
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'schema_version' LIMIT 1");
        $stmt->execute();
        return (string) ($stmt->fetchColumn() ?: '') === SCHOLARLOCAL_SCHEMA_VERSION;
    } catch (Throwable $ex) {
        return false;
    }
}

function mark_schema_up_to_date(PDO $pdo): void
{
    try {
        if (DB_DRIVER === 'sqlite') {
            $stmt = $pdo->prepare(
                "INSERT INTO system_settings (setting_key, setting_value, description)
                 VALUES ('schema_version', ?, 'Applied ScholarLocal schema migration version')
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value"
            );
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO `system_settings` (`setting_key`, `setting_value`, `description`)
                 VALUES ('schema_version', ?, 'Applied ScholarLocal schema migration version')
                 ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)"
            );
        }
        $stmt->execute([SCHOLARLOCAL_SCHEMA_VERSION]);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Schema Version] ' . $ex->getMessage());
    }
}

/**
 * Ensures incremental schema additions exist on existing SQLite databases.
 */
function ensure_sqlite_migrations(PDO $pdo): void
{
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;

    if (is_schema_up_to_date($pdo)) {
        return;
    }

    try {
        // 1. Studies table incremental columns
        $cols = $pdo->query("PRAGMA table_info('studies')")->fetchAll();
        $studyColNames = array_column($cols, 'name');
        if (!in_array('extraction_method', $studyColNames, true)) {
            $pdo->exec("ALTER TABLE studies ADD COLUMN extraction_method TEXT NOT NULL DEFAULT 'manual'");
        }

        // 2. Users table incremental columns
        $userCols = $pdo->query("PRAGMA table_info('users')")->fetchAll();
        $userColNames = array_column($userCols, 'name');
        $addedEmailVerified = false;
        $addedSplitNames = false;

        if (!in_array('first_name', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN first_name TEXT NOT NULL DEFAULT ''");
            $addedSplitNames = true;
        }
        if (!in_array('middle_name', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN middle_name TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('last_name', $userColNames, true)) {
            $pdo->exec("ALTER TABLE users ADD COLUMN last_name TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('secondary_email', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN secondary_email TEXT DEFAULT NULL');
        }
        if (!in_array('secondary_email_verified', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN secondary_email_verified INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('pending_secondary_email', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN pending_secondary_email TEXT DEFAULT NULL');
        }
        if (!in_array('email_verified', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN email_verified INTEGER NOT NULL DEFAULT 0');
            $addedEmailVerified = true;
        }
        if (!in_array('verify_code_hash', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN verify_code_hash TEXT DEFAULT NULL');
        }
        if (!in_array('verify_expires_at', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN verify_expires_at INTEGER DEFAULT NULL');
        }
        if (!in_array('verify_sent_at', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN verify_sent_at INTEGER DEFAULT NULL');
        }
        if (!in_array('verify_attempts', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN verify_attempts INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('otp_purpose', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN otp_purpose TEXT DEFAULT NULL');
        }
        if (!in_array('anomaly_ignored_before_id', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN anomaly_ignored_before_id INTEGER NOT NULL DEFAULT 0');
        }
        if (!in_array('anomaly_ignored_at', $userColNames, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN anomaly_ignored_at DATETIME DEFAULT NULL');
        }
        if ($addedEmailVerified) {
            $pdo->exec("UPDATE users SET email_verified = 1 WHERE account_status = 'active'");
        }
        if ($addedSplitNames) {
            backfill_split_names($pdo);
        }

        // 3. Audit logs telemetry columns (location, device_info, user_agent)
        $auditCols = $pdo->query("PRAGMA table_info('audit_logs')")->fetchAll();
        $auditColNames = array_column($auditCols, 'name');
        if (!in_array('location', $auditColNames, true)) {
            $pdo->exec("ALTER TABLE audit_logs ADD COLUMN location TEXT NOT NULL DEFAULT 'Unknown'");
        }
        if (!in_array('device_info', $auditColNames, true)) {
            $pdo->exec("ALTER TABLE audit_logs ADD COLUMN device_info TEXT NOT NULL DEFAULT 'Unknown Device'");
        }
        if (!in_array('user_agent', $auditColNames, true)) {
            $pdo->exec("ALTER TABLE audit_logs ADD COLUMN user_agent TEXT NOT NULL DEFAULT ''");
        }

        // 4. Auxiliary tables
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS role_change_logs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                changed_by INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
                old_role TEXT NOT NULL,
                new_role TEXT NOT NULL,
                reason TEXT NOT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS study_vectors (
                study_id INTEGER PRIMARY KEY REFERENCES studies(id) ON DELETE CASCADE,
                token_count INTEGER NOT NULL DEFAULT 0,
                tf_json TEXT NOT NULL DEFAULT \'{}\',
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS corpus_idf (
                token TEXT PRIMARY KEY,
                df INTEGER NOT NULL DEFAULT 0,
                idf REAL NOT NULL DEFAULT 1.0,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS rate_limits (
                bucket_key TEXT PRIMARY KEY,
                hits INTEGER NOT NULL DEFAULT 0,
                window_start INTEGER NOT NULL
            )'
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS profile_change_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                requested_first_name TEXT NOT NULL DEFAULT '',
                requested_middle_name TEXT NOT NULL DEFAULT '',
                requested_last_name TEXT NOT NULL DEFAULT '',
                requested_student_id TEXT NOT NULL DEFAULT '',
                requested_program TEXT NOT NULL DEFAULT '',
                reason TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','denied')),
                review_note TEXT DEFAULT NULL,
                reviewed_by INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
                reviewed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )"
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS ip_geo_cache (
                ip_address TEXT PRIMARY KEY,
                location TEXT NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_secondary_email ON users (secondary_email)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_user_created ON audit_logs (user_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_target ON audit_logs (target_type, target_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_ip ON audit_logs (ip_address)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_role_change_user ON role_change_logs (user_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_profile_req_user_status ON profile_change_requests (user_id, status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_profile_req_status ON profile_change_requests (status, created_at)');

        // 5. Ensure email_verification_required setting exists
        $pdo->exec(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, description)
             VALUES ('email_verification_required', 'enabled', 'Require 6-digit PUP email OTP verification for new accounts')"
        );
        mark_schema_up_to_date($pdo);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal SQLite Migration] ' . $ex->getMessage());
    }
}

/**
 * Ensures incremental schema additions exist on live MySQL / TiDB Cloud databases
 * without requiring manual SQL execution.
 */
function ensure_mysql_migrations(PDO $pdo): void
{
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;

    if (is_schema_up_to_date($pdo)) {
        return;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'"
        );
        $stmt->execute();
        $userColNames = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($userColNames)) {
            $addedEmailVerified = false;
            $addedSplitNames = false;

            if (!in_array('first_name', $userColNames, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `first_name` VARCHAR(60) NOT NULL DEFAULT '' AFTER `id`");
                $addedSplitNames = true;
            }
            if (!in_array('middle_name', $userColNames, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `middle_name` VARCHAR(60) NOT NULL DEFAULT '' AFTER `first_name`");
            }
            if (!in_array('last_name', $userColNames, true)) {
                $pdo->exec("ALTER TABLE `users` ADD COLUMN `last_name` VARCHAR(60) NOT NULL DEFAULT '' AFTER `middle_name`");
            }
            if (!in_array('secondary_email', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `secondary_email` VARCHAR(160) NULL DEFAULT NULL AFTER `email`');
            }
            if (!in_array('secondary_email_verified', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `secondary_email_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `secondary_email`');
            }
            if (!in_array('pending_secondary_email', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `pending_secondary_email` VARCHAR(160) NULL DEFAULT NULL AFTER `secondary_email_verified`');
            }
            if (!in_array('email_verified', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `email_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `account_status`');
                $addedEmailVerified = true;
            }
            if (!in_array('verify_code_hash', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `verify_code_hash` VARCHAR(255) NULL AFTER `email_verified`');
            }
            if (!in_array('verify_expires_at', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `verify_expires_at` BIGINT UNSIGNED NULL AFTER `verify_code_hash`');
            }
            if (!in_array('verify_sent_at', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `verify_sent_at` BIGINT UNSIGNED NULL AFTER `verify_expires_at`');
            }
            if (!in_array('verify_attempts', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `verify_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `verify_sent_at`');
            }
            if (!in_array('otp_purpose', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `otp_purpose` VARCHAR(40) NULL DEFAULT NULL AFTER `verify_attempts`');
            }
            if (!in_array('anomaly_ignored_before_id', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `anomaly_ignored_before_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `otp_purpose`');
            }
            if (!in_array('anomaly_ignored_at', $userColNames, true)) {
                $pdo->exec('ALTER TABLE `users` ADD COLUMN `anomaly_ignored_at` DATETIME NULL DEFAULT NULL AFTER `anomaly_ignored_before_id`');
            }
            if ($addedEmailVerified) {
                $pdo->exec("UPDATE `users` SET `email_verified` = 1 WHERE `account_status` = 'active'");
            }
            if ($addedSplitNames) {
                backfill_split_names($pdo);
            }
        }

        // Ensure studies.extraction_method exists on older MySQL/TiDB deployments
        $studyStmt = $pdo->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'studies'"
        );
        $studyStmt->execute();
        $studyColNames = $studyStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($studyColNames) && !in_array('extraction_method', $studyColNames, true)) {
            $pdo->exec("ALTER TABLE `studies` ADD COLUMN `extraction_method` ENUM('digital','ocr','manual','none') NOT NULL DEFAULT 'manual' AFTER `extracted_text`");
        }

        // Ensure audit_logs telemetry columns exist
        $auditStmt = $pdo->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs'"
        );
        $auditStmt->execute();
        $auditColNames = $auditStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($auditColNames)) {
            if (!in_array('location', $auditColNames, true)) {
                $pdo->exec("ALTER TABLE `audit_logs` ADD COLUMN `location` VARCHAR(120) NOT NULL DEFAULT 'Unknown' AFTER `ip_address`");
            }
            if (!in_array('device_info', $auditColNames, true)) {
                $pdo->exec("ALTER TABLE `audit_logs` ADD COLUMN `device_info` VARCHAR(180) NOT NULL DEFAULT 'Unknown Device' AFTER `location`");
            }
            if (!in_array('user_agent', $auditColNames, true)) {
                $pdo->exec("ALTER TABLE `audit_logs` ADD COLUMN `user_agent` VARCHAR(255) NOT NULL DEFAULT '' AFTER `device_info`");
            }
        }

        // Ensure auxiliary tables exist
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `role_change_logs` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT UNSIGNED NOT NULL,
                `changed_by` INT UNSIGNED NULL,
                `old_role` VARCHAR(32) NOT NULL,
                `new_role` VARCHAR(32) NOT NULL,
                `reason` VARCHAR(500) NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_role_change_user` (`user_id`, `created_at`),
                CONSTRAINT `fk_role_log_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_role_log_actor` FOREIGN KEY (`changed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `study_vectors` (
                `study_id` INT UNSIGNED NOT NULL,
                `token_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `tf_json` LONGTEXT NOT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`study_id`),
                CONSTRAINT `fk_vec_study` FOREIGN KEY (`study_id`) REFERENCES `studies` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `corpus_idf` (
                `token` VARCHAR(128) NOT NULL,
                `df` INT UNSIGNED NOT NULL DEFAULT 0,
                `idf` DOUBLE NOT NULL DEFAULT 1.0,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`token`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `rate_limits` (
                `bucket_key` VARCHAR(128) NOT NULL,
                `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                `window_start` INT UNSIGNED NOT NULL,
                PRIMARY KEY (`bucket_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS `profile_change_requests` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `user_id` INT UNSIGNED NOT NULL,
                `requested_first_name` VARCHAR(60) NOT NULL DEFAULT '',
                `requested_middle_name` VARCHAR(60) NOT NULL DEFAULT '',
                `requested_last_name` VARCHAR(60) NOT NULL DEFAULT '',
                `requested_student_id` VARCHAR(40) NOT NULL DEFAULT '',
                `requested_program` VARCHAR(20) NOT NULL DEFAULT '',
                `reason` VARCHAR(500) NOT NULL,
                `status` ENUM('pending','approved','denied') NOT NULL DEFAULT 'pending',
                `review_note` VARCHAR(500) NULL DEFAULT NULL,
                `reviewed_by` INT UNSIGNED NULL DEFAULT NULL,
                `reviewed_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_profile_req_user_status` (`user_id`, `status`),
                KEY `idx_profile_req_status` (`status`, `created_at`),
                CONSTRAINT `fk_profile_req_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_profile_req_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `ip_geo_cache` (
                `ip_address` VARCHAR(45) NOT NULL,
                `location` VARCHAR(120) NOT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`ip_address`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        // Widen studies.authors to VARCHAR(500) for multi-author capstone teams
        try {
            $pdo->exec("ALTER TABLE `studies` MODIFY COLUMN `authors` VARCHAR(500) NOT NULL");
        } catch (Throwable $ignore) {
            // Already widened or unsupported
        }

        // Ensure hot-query indexes exist on upgraded MySQL/TiDB databases (idempotent)
        $indexStatements = [
            'ALTER TABLE `users` ADD INDEX `idx_users_secondary_email` (`secondary_email`)',
            'ALTER TABLE `audit_logs` ADD INDEX `idx_audit_user_created` (`user_id`, `created_at`)',
            'ALTER TABLE `audit_logs` ADD INDEX `idx_audit_target` (`target_type`, `target_id`)',
            'ALTER TABLE `audit_logs` ADD INDEX `idx_audit_ip` (`ip_address`)',
        ];
        foreach ($indexStatements as $idxSql) {
            try {
                $pdo->exec($idxSql);
            } catch (Throwable $ignore) {
                // Index already exists
            }
        }

        // Ensure email_verification_required toggle exists in system_settings
        $pdo->exec(
            "INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `description`)
             VALUES ('email_verification_required', 'enabled', 'Require 6-digit PUP email OTP verification for new accounts')"
        );
        mark_schema_up_to_date($pdo);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal MySQL Migration] ' . $ex->getMessage());
    }
}

/**
 * Returns a singleton PDO database connection supporting MySQL/TiDB and SQLite.
 */
function get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    if (DB_DRIVER === 'sqlite') {
        $dir = dirname(SQLITE_PATH);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $needsInit = !file_exists(SQLITE_PATH) || filesize(SQLITE_PATH) === 0;
        $pdo = new PDO('sqlite:' . SQLITE_PATH, null, null, $options);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        try {
            $pdo->exec('PRAGMA journal_mode = WAL;');
            $pdo->exec('PRAGMA synchronous = NORMAL;');
        } catch (Throwable $ignore) {
            // Fallback silently if filesystem does not support WAL
        }
        if ($needsInit) {
            $schemaFile = dirname(__DIR__) . '/database/schema.sqlite.sql';
            if (is_file($schemaFile)) {
                $sql = file_get_contents($schemaFile);
                if ($sql !== false) {
                    $pdo->exec($sql);
                }
            }
        } else {
            ensure_sqlite_migrations($pdo);
        }
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $envSsl = strtolower((string) getenv('SCHOLARLOCAL_DB_SSL'));
    if (
        str_contains((string) DB_HOST, 'tidbcloud.com')
        || (string) DB_PORT === '4000'
        || in_array($envSsl, ['1', 'true', 'yes', 'on'], true)
    ) {
        if (defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $caPath = (string) (getenv('SCHOLARLOCAL_DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt');
            if (is_file($caPath)) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $caPath;
            }
        }
        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }
    }

    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    ensure_mysql_migrations($pdo);
    return $pdo;
}