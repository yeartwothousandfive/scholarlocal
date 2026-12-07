<?php
declare(strict_types=1);

/**
 * Per-authenticated-session & IP sliding-window rate limiter.
 * Protects controlled PDF viewing, downloads, search API, and login endpoints
 * against automated scraping and brute-force abuse.
 */

function rate_limit_ensure_table(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;
    try {
        if (DB_DRIVER === 'sqlite') {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS rate_limits (
                    bucket_key TEXT PRIMARY KEY,
                    hits INTEGER NOT NULL DEFAULT 0,
                    window_start INTEGER NOT NULL
                )'
            );
        } else {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS `rate_limits` (
                    `bucket_key` VARCHAR(128) NOT NULL,
                    `hits` INT UNSIGNED NOT NULL DEFAULT 0,
                    `window_start` INT UNSIGNED NOT NULL,
                    PRIMARY KEY (`bucket_key`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        }
    } catch (Throwable $ex) {
        // Fallback silently to session-only tracking if DDL is restricted
    }
}

/**
 * Enforce a per-session / per-user / per-IP rate limit.
 * Terminates with HTTP 429 when exceeded.
 */
function enforce_rate_limit(string $action, int $maxRequests, int $windowSeconds, ?array $user = null, bool $jsonResponse = false): void
{
    $now = time();
    $sessionPart = session_id() !== '' ? session_id() : 'nosess';
    $userPart = $user ? 'u' . (int) $user['id'] : 'anon';
    $ip = function_exists('scholarlocal_client_ip')
        ? scholarlocal_client_ip()
        : (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
    $bucketKey = hash('sha256', "{$action}|{$userPart}|{$sessionPart}|{$ip}");

    $exceeded = false;
    $retryAfter = $windowSeconds;

    try {
        $pdo = get_db();
        rate_limit_ensure_table($pdo);

        $stmt = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE bucket_key = ? LIMIT 1');
        $stmt->execute([$bucketKey]);
        $row = $stmt->fetch();

        if (!$row || ($now - (int) $row['window_start']) >= $windowSeconds) {
            $upsert = DB_DRIVER === 'sqlite'
                ? 'INSERT OR REPLACE INTO rate_limits (bucket_key, hits, window_start) VALUES (?, 1, ?)'
                : 'REPLACE INTO rate_limits (bucket_key, hits, window_start) VALUES (?, 1, ?)';
            $pdo->prepare($upsert)->execute([$bucketKey, $now]);
        } else {
            $hits = (int) $row['hits'] + 1;
            $windowStart = (int) $row['window_start'];
            $retryAfter = max(1, $windowSeconds - ($now - $windowStart));
            $pdo->prepare('UPDATE rate_limits SET hits = ? WHERE bucket_key = ?')->execute([$hits, $bucketKey]);
            if ($hits > $maxRequests) {
                $exceeded = true;
            }
        }
    } catch (Throwable $ex) {
        // Session fallback
        if (!isset($_SESSION['_rate_limits'][$action]) || ($now - (int) $_SESSION['_rate_limits'][$action]['start']) >= $windowSeconds) {
            $_SESSION['_rate_limits'][$action] = ['start' => $now, 'hits' => 1];
        } else {
            $_SESSION['_rate_limits'][$action]['hits']++;
            if ($_SESSION['_rate_limits'][$action]['hits'] > $maxRequests) {
                $exceeded = true;
                $retryAfter = max(1, $windowSeconds - ($now - (int) $_SESSION['_rate_limits'][$action]['start']));
            }
        }
    }

    if ($exceeded) {
        if ($user) {
            log_audit((int) $user['id'], 'RATE_LIMIT_EXCEEDED', 'security', null, "Bucket={$action}");
        }
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        if ($jsonResponse) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok'          => false,
                'error'       => 'Rate limit exceeded. Please wait before making more requests.',
                'retry_after' => $retryAfter,
            ]);
        } else {
            exit('Too many requests. Please wait ' . $retryAfter . ' seconds and try again.');
        }
        exit;
    }
}