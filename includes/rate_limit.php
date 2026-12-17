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
 * Enforce a per-user (authenticated) or per-IP (anonymous) sliding-window rate limit,
 * with optional extra discriminator (e.g. target email) for brute-force protection.
 * Uses atomic SQL upserts to eliminate race conditions and never keys by session_id().
 * Terminates with HTTP 429 when exceeded.
 */
function enforce_rate_limit(
    string $action,
    int $maxRequests,
    int $windowSeconds,
    ?array $user = null,
    bool $jsonResponse = false,
    string $extraScope = ''
): void {
    $now = time();
    $ip = function_exists('scholarlocal_client_ip')
        ? scholarlocal_client_ip()
        : (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');

    if ($extraScope !== '') {
        $scopeKey = 'scope:' . strtolower(trim($extraScope));
    } elseif ($user !== null && !empty($user['id'])) {
        $scopeKey = 'u' . (int) $user['id'];
    } else {
        $scopeKey = 'ip:' . $ip;
    }

    $bucketKey = hash('sha256', "{$action}|{$scopeKey}");
    $exceeded = false;
    $retryAfter = $windowSeconds;

    try {
        $pdo = get_db();

        $runAtomic = static function () use ($pdo, $bucketKey, $now, $windowSeconds): array {
            if (DB_DRIVER === 'sqlite') {
                $sql = 'INSERT INTO rate_limits (bucket_key, hits, window_start) VALUES (?, 1, ?)
                        ON CONFLICT(bucket_key) DO UPDATE SET
                            hits = CASE WHEN (? - rate_limits.window_start) >= ? THEN 1 ELSE rate_limits.hits + 1 END,
                            window_start = CASE WHEN (? - rate_limits.window_start) >= ? THEN ? ELSE rate_limits.window_start END';
                $pdo->prepare($sql)->execute([$bucketKey, $now, $now, $windowSeconds, $now, $windowSeconds, $now]);
            } else {
                $sql = 'INSERT INTO rate_limits (bucket_key, hits, window_start) VALUES (?, 1, ?)
                        ON DUPLICATE KEY UPDATE
                            hits = IF((? - window_start) >= ?, 1, hits + 1),
                            window_start = IF((? - window_start) >= ?, ?, window_start)';
                $pdo->prepare($sql)->execute([$bucketKey, $now, $now, $windowSeconds, $now, $windowSeconds, $now]);
            }
            $stmt = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE bucket_key = ? LIMIT 1');
            $stmt->execute([$bucketKey]);
            return $stmt->fetch() ?: ['hits' => 1, 'window_start' => $now];
        };

        try {
            $row = $runAtomic();
        } catch (Throwable $firstEx) {
            rate_limit_ensure_table($pdo);
            $row = $runAtomic();
        }

        $hits = (int) ($row['hits'] ?? 1);
        $windowStart = (int) ($row['window_start'] ?? $now);
        if ($hits > $maxRequests) {
            $exceeded = true;
            $retryAfter = max(1, $windowSeconds - ($now - $windowStart));
        }

        // Occasional lightweight pruning of expired buckets (older than 24h)
        if (random_int(1, 100) === 1) {
            try {
                $pdo->prepare('DELETE FROM rate_limits WHERE window_start < ?')->execute([$now - 86400]);
            } catch (Throwable $ignore) {
            }
        }
    } catch (Throwable $ex) {
        // Session fallback if DB is temporarily unreachable
        $sessBucket = $action . '|' . $scopeKey;
        if (!isset($_SESSION['_rate_limits'][$sessBucket]) || ($now - (int) $_SESSION['_rate_limits'][$sessBucket]['start']) >= $windowSeconds) {
            $_SESSION['_rate_limits'][$sessBucket] = ['start' => $now, 'hits' => 1];
        } else {
            $_SESSION['_rate_limits'][$sessBucket]['hits']++;
            if ($_SESSION['_rate_limits'][$sessBucket]['hits'] > $maxRequests) {
                $exceeded = true;
                $retryAfter = max(1, $windowSeconds - ($now - (int) $_SESSION['_rate_limits'][$sessBucket]['start']));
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