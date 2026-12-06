<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/config.php';

/**
 * Ensures incremental schema additions exist on existing SQLite databases.
 */
function ensure_sqlite_migrations(PDO $pdo): void
{
    try {
        $cols = $pdo->query("PRAGMA table_info('studies')")->fetchAll();
        $hasMethod = false;
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === 'extraction_method') {
                $hasMethod = true;
                break;
            }
        }
        if (!$hasMethod) {
            $pdo->exec("ALTER TABLE studies ADD COLUMN extraction_method TEXT NOT NULL DEFAULT 'manual'");
        }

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
    } catch (Throwable $ex) {
        // Non-fatal migration check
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
    return $pdo;
}