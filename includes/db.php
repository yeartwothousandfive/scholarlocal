<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';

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

    try {
        // 1. Studies table incremental columns
        $cols = $pdo->query("PRAGMA table_info('studies')")->fetchAll();
        $studyColNames = array_column($cols, 'name');
        if (!in_array('extraction_method', $studyColNames, true)) {
            $pdo->exec("ALTER TABLE studies ADD COLUMN extraction_method TEXT NOT NULL DEFAULT 'manual'");
        }

        // 2. Users table email verification columns
        $userCols = $pdo->query("PRAGMA table_info('users')")->fetchAll();
        $userColNames = array_column($userCols, 'name');
        $addedEmailVerified = false;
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
        if ($addedEmailVerified) {
            // Preserve access for pre-existing active users when migrating
            $pdo->exec("UPDATE users SET email_verified = 1 WHERE account_status = 'active'");
        }

        // 3. Auxiliary tables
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

        // 4. Ensure email_verification_required setting exists
        $pdo->exec(
            "INSERT OR IGNORE INTO system_settings (setting_key, setting_value, description)
             VALUES ('email_verification_required', 'enabled', 'Require 6-digit PUP email OTP verification for new accounts')"
        );
    } catch (Throwable $ex) {
        error_log('[ScholarLocal SQLite Migration] ' . $ex->getMessage());
    }
}

/**
 * Ensures incremental schema additions (including email verification columns
 * and auxiliary search/rate-limit tables) exist on live MySQL / TiDB Cloud databases
 * without requiring manual SQL execution.
 */
function ensure_mysql_migrations(PDO $pdo): void
{
    static $migrated = false;
    if ($migrated) {
        return;
    }
    $migrated = true;

    try {
        $stmt = $pdo->prepare(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'"
        );
        $stmt->execute();
        $userColNames = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!empty($userColNames)) {
            $addedEmailVerified = false;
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
            if ($addedEmailVerified) {
                // Mark existing active accounts as verified so live users are never locked out
                $pdo->exec("UPDATE `users` SET `email_verified` = 1 WHERE `account_status` = 'active'");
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

        // Ensure auxiliary TF-IDF & rate-limit tables exist on older MySQL/TiDB deployments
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

        // Ensure email_verification_required toggle exists in system_settings
        $pdo->exec(
            "INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `description`)
             VALUES ('email_verification_required', 'enabled', 'Require 6-digit PUP email OTP verification for new accounts')"
        );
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