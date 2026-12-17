<?php
declare(strict_types=1);

/**
 * User Activity Telemetry, IP Geolocation (City, Province) & Unusual Activity Detection Engine
 * ISO/IEC 25010:2023 Security (Accountability & Non-repudiation)
 *
 * Captures client IP, approximate City & Province location (with DB caching), and parsed
 * device/browser metadata, and evaluates per-user activity logs for anomalous patterns.
 */

/**
 * Parses a User-Agent string into a concise human-readable device summary,
 * e.g. "Chrome · Windows 10/11 (Desktop)" or "Safari · iPhone (Mobile)".
 */
function scholarlocal_parse_device_info(?string $userAgent = null): string
{
    $ua = trim((string) ($userAgent ?? ($_SERVER['HTTP_USER_AGENT'] ?? '')));
    if ($ua === '') {
        return 'Unknown Device';
    }

    // Device form factor
    $deviceType = 'Desktop';
    if (preg_match('/iPad|Tablet|PlayBook|Silk/i', $ua) || (preg_match('/Android/i', $ua) && !preg_match('/Mobile/i', $ua))) {
        $deviceType = 'Tablet';
    } elseif (preg_match('/Mobile|iPhone|iPod|Android.*Mobile|Windows Phone|BlackBerry/i', $ua)) {
        $deviceType = 'Mobile';
    } elseif (preg_match('/bot|crawl|spider|curl|wget|python-requests/i', $ua)) {
        $deviceType = 'Automated';
    }

    // Operating System
    $os = 'Unknown OS';
    if (preg_match('/iPhone|iPad|iPod/i', $ua)) {
        $os = str_contains($ua, 'iPad') ? 'iPadOS' : 'iOS';
    } elseif (preg_match('/Android\s?([0-9.]*)/i', $ua, $m)) {
        $os = 'Android' . (!empty($m[1]) ? ' ' . explode('.', $m[1])[0] : '');
    } elseif (preg_match('/Windows NT 10\.0/i', $ua)) {
        $os = 'Windows 10/11';
    } elseif (preg_match('/Windows NT/i', $ua)) {
        $os = 'Windows';
    } elseif (preg_match('/Mac OS X/i', $ua)) {
        $os = 'macOS';
    } elseif (preg_match('/CrOS/i', $ua)) {
        $os = 'ChromeOS';
    } elseif (preg_match('/Linux/i', $ua)) {
        $os = 'Linux';
    }

    // Browser
    $browser = 'Browser';
    if (preg_match('/EdgA?\/([0-9]+)/i', $ua)) {
        $browser = 'Edge';
    } elseif (preg_match('/OPR\/|Opera/i', $ua)) {
        $browser = 'Opera';
    } elseif (preg_match('/Firefox\/([0-9]+)/i', $ua)) {
        $browser = 'Firefox';
    } elseif (preg_match('/SamsungBrowser/i', $ua)) {
        $browser = 'Samsung Internet';
    } elseif (preg_match('/Chrome\/([0-9]+)/i', $ua) && !preg_match('/Chromium/i', $ua)) {
        $browser = 'Chrome';
    } elseif (preg_match('/Safari\/([0-9]+)/i', $ua) && !preg_match('/Chrome|Chromium/i', $ua)) {
        $browser = 'Safari';
    } elseif (preg_match('/curl|wget|python/i', $ua)) {
        $browser = 'CLI/Script';
    }

    return mb_substr("{$browser} · {$os} ({$deviceType})", 0, 180);
}

/**
 * Parses a database UTC timestamp string (from SQLite or TiDB/MySQL CURRENT_TIMESTAMP)
 * into a Unix epoch integer, independent of PHP's Asia/Manila display timezone.
 */
function scholarlocal_db_timestamp_to_epoch(?string $ts): int
{
    $raw = trim((string) $ts);
    if ($raw === '') {
        return 0;
    }
    try {
        $dt = new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        return $dt->getTimestamp();
    } catch (Throwable $ex) {
        return strtotime($raw) ?: 0;
    }
}

/**
 * Formats a database UTC timestamp string into Asia/Manila local time.
 */
function scholarlocal_format_manila(?string $ts, string $format = 'Y-m-d h:i:s A'): string
{
    $epoch = scholarlocal_db_timestamp_to_epoch($ts);
    if ($epoch <= 0) {
        return (string) $ts;
    }
    try {
        $dt = (new DateTimeImmutable('@' . $epoch))->setTimezone(new DateTimeZone('Asia/Manila'));
        return $dt->format($format);
    } catch (Throwable $ex) {
        return date($format, $epoch);
    }
}

/**
 * Fast, HTTPS-only HTTP GET helper for IP geolocation lookup (1.5s strict timeout).
 */
function scholarlocal_geo_http_get(string $url): ?array
{
    if (!str_starts_with(strtolower($url), 'https://')) {
        return null;
    }

    $raw = false;
    if (function_exists('curl_init')) {
        $ch = @curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER  => true,
                CURLOPT_FOLLOWLOCATION  => true,
                CURLOPT_MAXREDIRS       => 2,
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT_MS => 1000,
                CURLOPT_TIMEOUT_MS      => 1500,
                CURLOPT_USERAGENT       => 'ScholarLocal/1.3 (PUP-ITECH)',
                CURLOPT_HTTPHEADER      => ['Accept: application/json'],
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_SSL_VERIFYHOST  => 2,
            ]);
            $raw = @curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code < 200 || $code >= 300) {
                $raw = false;
            }
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'          => 'GET',
                'timeout'         => 1.5,
                'follow_location' => 1,
                'max_redirects'   => 2,
                'header'          => "User-Agent: ScholarLocal/1.3 (PUP-ITECH)\r\nAccept: application/json\r\n",
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $ctx);
    }

    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Formats City and Province/Region into a clean approximate location string.
 */
function scholarlocal_format_city_province(string $city, string $province, string $country = ''): string
{
    $clean = static function (string $val): string {
        $val = trim(urldecode($val));
        if ($val === '' || in_array(strtoupper($val), ['XX', 'T1', 'UNKNOWN', 'N/A', 'NULL'], true)) {
            return '';
        }
        return $val;
    };

    $c = $clean($city);
    $p = $clean($province);
    $co = $clean($country);

    if ($c !== '' && $p !== '') {
        if (mb_strtolower($c) === mb_strtolower($p)) {
            return mb_substr($co !== '' ? "{$c}, {$co}" : $c, 0, 120);
        }
        return mb_substr("{$c}, {$p}", 0, 120);
    }
    if ($c !== '' && $co !== '') {
        return mb_substr("{$c}, {$co}", 0, 120);
    }
    if ($p !== '' && $co !== '') {
        return mb_substr("{$p}, {$co}", 0, 120);
    }
    if ($c !== '') {
        return mb_substr($c, 0, 120);
    }
    if ($p !== '') {
        return mb_substr($p, 0, 120);
    }
    if ($co !== '') {
        return mb_substr($co, 0, 120);
    }
    return '';
}

/**
 * Returns true if a stored location is missing City/Province (e.g., empty, "Unknown",
 * "External Network", a 2-letter ISO country code like "PH", or a country-only name).
 */
function scholarlocal_is_incomplete_location(string $location): bool
{
    $loc = trim($location);
    if ($loc === '' || in_array($loc, ['Unknown', 'External Network'], true)) {
        return true;
    }
    if (in_array($loc, ['Localhost (Loopback)', 'Private / Campus LAN'], true)) {
        return false;
    }
    // 2- or 3-letter ISO country code (e.g. "PH", "US", "SG")
    if (preg_match('/^[A-Za-z]{2,3}$/', $loc)) {
        return true;
    }
    // Single-part value with no comma (country-only like "Philippines")
    if (!str_contains($loc, ',')) {
        return true;
    }
    return false;
}

/**
 * Looks up approximate "City, Province" for a public IP address with DB caching (7-day TTL).
 * Queries multiple free HTTPS/HTTP geolocation providers until City & Province are resolved.
 */
function scholarlocal_lookup_ip_geo(string $ip): string
{
    static $memCache = [];
    if (isset($memCache[$ip])) {
        return $memCache[$ip];
    }

    // Respect optional opt-out env var (e.g., for offline air-gapped deployments)
    $geoDisabled = strtolower(trim((string) getenv('SCHOLARLOCAL_GEO_LOOKUP')));
    if (in_array($geoDisabled, ['0', 'false', 'off', 'disabled'], true)) {
        return 'External Network';
    }

    // 1. Check DB cache (ip_geo_cache) — skip incomplete/country-only cached entries
    $pdo = null;
    try {
        if (function_exists('get_db')) {
            $pdo = get_db();
            $stmt = $pdo->prepare('SELECT location, updated_at FROM ip_geo_cache WHERE ip_address = ? LIMIT 1');
            $stmt->execute([$ip]);
            $cached = $stmt->fetch();
            if ($cached && !empty($cached['location'])) {
                $cachedLoc = (string) $cached['location'];
                $age = time() - scholarlocal_db_timestamp_to_epoch((string) $cached['updated_at']);
                if ($age < 86400 * 7 && !scholarlocal_is_incomplete_location($cachedLoc)) {
                    $memCache[$ip] = $cachedLoc;
                    return $memCache[$ip];
                }
            }
        }
    } catch (Throwable $ex) {
        // Cache table unavailable; proceed gracefully
    }

    // 2. Query geolocation providers until a full "City, Province" is resolved
    $resolved = '';
    $fallbackLoc = '';
    $encodedIp = rawurlencode($ip);

    $acceptCandidate = static function (string $cand) use (&$resolved, &$fallbackLoc): bool {
        if ($cand === '') {
            return false;
        }
        if (!scholarlocal_is_incomplete_location($cand)) {
            $resolved = $cand;
            return true;
        }
        if ($fallbackLoc === '') {
            $fallbackLoc = $cand;
        }
        return false;
    };

    // Optional ipinfo.io token if configured on Render (HTTPS)
    $ipinfoToken = trim((string) getenv('IPINFO_TOKEN'));
    if ($ipinfoToken !== '') {
        $data = scholarlocal_geo_http_get("https://ipinfo.io/{$encodedIp}?token=" . rawurlencode($ipinfoToken));
        if (is_array($data) && empty($data['bogon'])) {
            $cand = scholarlocal_format_city_province(
                (string) ($data['city'] ?? ''),
                (string) ($data['region'] ?? ''),
                (string) ($data['country'] ?? '')
            );
            $acceptCandidate($cand);
        }
    }

    // Provider 1: ipwho.is (HTTPS, keyless, returns city + region/province)
    if ($resolved === '') {
        $data = scholarlocal_geo_http_get("https://ipwho.is/{$encodedIp}");
        if (is_array($data) && !empty($data['success'])) {
            $cand = scholarlocal_format_city_province(
                (string) ($data['city'] ?? ''),
                (string) ($data['region'] ?? ''),
                (string) ($data['country'] ?? '')
            );
            $acceptCandidate($cand);
        }
    }

    // Provider 2: get.geojs.io (HTTPS, keyless fallback, returns city + region)
    if ($resolved === '') {
        $data = scholarlocal_geo_http_get("https://get.geojs.io/v1/ip/geo/{$encodedIp}.json");
        if (is_array($data) && (!empty($data['city']) || !empty($data['region']))) {
            $cand = scholarlocal_format_city_province(
                (string) ($data['city'] ?? ''),
                (string) ($data['region'] ?? ''),
                (string) ($data['country'] ?? '')
            );
            $acceptCandidate($cand);
        }
    }

    if ($resolved === '') {
        $resolved = $fallbackLoc !== '' ? $fallbackLoc : 'External Network';
    }

    $memCache[$ip] = $resolved;

    // 3. Persist resolved "City, Province" in DB cache (avoid caching country-only values)
    if ($pdo instanceof PDO && !scholarlocal_is_incomplete_location($resolved)) {
        try {
            $sql = DB_DRIVER === 'sqlite'
                ? 'INSERT OR REPLACE INTO ip_geo_cache (ip_address, location, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)'
                : 'REPLACE INTO ip_geo_cache (ip_address, location, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)';
            $pdo->prepare($sql)->execute([$ip, $resolved]);
        } catch (Throwable $ex) {
            // Non-fatal cache write error
        }
    }

    return $resolved;
}

/**
 * Resolves an approximate "City, Province" location string from reverse-proxy geolocation
 * headers (only when City & Province/Region are present) or cached IP geolocation lookup.
 * Prevents Cloudflare's country-only CF-IPCountry header from shadowing City, Province lookup.
 */
function scholarlocal_resolve_location(?string $ip = null, bool $allowRemoteLookup = true): string
{
    $ip = trim((string) ($ip ?? (function_exists('scholarlocal_client_ip') ? scholarlocal_client_ip() : '127.0.0.1')));

    $headerFallbackCountry = '';

    // Check reverse-proxy geolocation headers first ONLY when behind a trusted proxy (Render/Cloudflare)
    $currentIp = function_exists('scholarlocal_client_ip') ? scholarlocal_client_ip() : '127.0.0.1';
    $trustedProxy = function_exists('scholarlocal_is_trusted_proxy') ? scholarlocal_is_trusted_proxy() : false;
    if ($trustedProxy && $ip === $currentIp) {
        $city = trim((string) (
            $_SERVER['HTTP_CF_IPCITY']
            ?? $_SERVER['HTTP_X_VERCEL_IP_CITY']
            ?? $_SERVER['HTTP_CLOUDFRONT_VIEWER_CITY']
            ?? ''
        ));
        $region = trim((string) (
            $_SERVER['HTTP_CF_REGION']
            ?? $_SERVER['HTTP_X_VERCEL_IP_COUNTRY_REGION']
            ?? $_SERVER['HTTP_CLOUDFRONT_VIEWER_COUNTRY_REGION_NAME']
            ?? ''
        ));
        $country = trim((string) (
            $_SERVER['HTTP_CF_IPCOUNTRY']
            ?? $_SERVER['HTTP_X_VERCEL_IP_COUNTRY']
            ?? $_SERVER['HTTP_CLOUDFRONT_VIEWER_COUNTRY_NAME']
            ?? $_SERVER['HTTP_CLOUDFRONT_VIEWER_COUNTRY']
            ?? ''
        ));

        // Only short-circuit when reverse-proxy headers actually supply City + Region/Province
        if ($city !== '' && $region !== '') {
            $headerLoc = scholarlocal_format_city_province($city, $region, $country);
            if ($headerLoc !== '' && !scholarlocal_is_incomplete_location($headerLoc)) {
                return $headerLoc;
            }
        }
        // Keep country/partial header strictly as a last-resort fallback if remote IP geo fails
        $headerFallbackCountry = scholarlocal_format_city_province($city, $region, $country);
    }

    if ($ip === '127.0.0.1' || $ip === '::1') {
        return 'Localhost (Loopback)';
    }

    if (
        filter_var($ip, FILTER_VALIDATE_IP) !== false
        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
    ) {
        return 'Private / Campus LAN';
    }

    if ($allowRemoteLookup && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
        $geo = scholarlocal_lookup_ip_geo($ip);
        if ($geo !== '' && $geo !== 'External Network') {
            return $geo;
        }
    }

    return $headerFallbackCountry !== '' ? $headerFallbackCountry : 'External Network';
}

/**
 * Enriches incomplete audit_logs locations in-memory for display/export (capped so
 * requests never block) without mutating immutable historical audit_logs rows.
 *
 * @param array<int, array<string, mixed>> $logs
 */
function scholarlocal_enrich_log_locations(PDO $pdo, array &$logs, int $maxRemoteLookups = 4): void
{
    $maxRemoteLookups = max(0, min(4, $maxRemoteLookups));
    $lookups = 0;
    $resolvedByIp = [];

    foreach ($logs as &$log) {
        $loc = trim((string) ($log['location'] ?? ''));
        $ip = trim((string) ($log['ip_address'] ?? ''));
        if ($ip === '' || !scholarlocal_is_incomplete_location($loc)) {
            continue;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            continue;
        }

        if (!isset($resolvedByIp[$ip])) {
            if ($lookups >= $maxRemoteLookups) {
                continue;
            }
            $lookups++;
            $resolvedByIp[$ip] = scholarlocal_lookup_ip_geo($ip);
        }

        $newLoc = $resolvedByIp[$ip];
        if ($newLoc !== '' && $newLoc !== 'External Network' && !scholarlocal_is_incomplete_location($newLoc)) {
            $log['location'] = $newLoc;
        }
    }
    unset($log);
}

/**
 * Analyzes a user's activity logs to detect unusual or suspicious patterns.
 *
 * @param array<int, array<string, mixed>> $logs Ordered newest-first
 * @return array{
 *   risk_level: string,
 *   score: int,
 *   alerts: array<int, array{severity: string, code: string, title: string, detail: string}>,
 *   flagged_log_ids: array<int, string>
 * }
 */
function analyze_user_unusual_activity(array $logs, int $targetUserId = 0, int $ignoredBeforeId = 0): array
{
    $alerts = [];
    $flaggedLogIds = [];
    $score = 0;
    $ignoredCount = 0;

    // Exclude admin-initiated actions targeting this user (their IP/location belongs to the admin, not the user)
    // and exclude events at or before the Super Admin's "Ignore Reports" watermark.
    $filteredLogs = [];
    foreach ($logs as $log) {
        $id = (int) ($log['id'] ?? 0);
        $logUserId = (int) ($log['user_id'] ?? 0);
        if ($targetUserId > 0 && $logUserId > 0 && $logUserId !== $targetUserId) {
            continue;
        }
        if ($ignoredBeforeId > 0 && $id > 0 && $id <= $ignoredBeforeId) {
            $ignoredCount++;
            continue;
        }
        $filteredLogs[] = $log;
    }

    if (empty($filteredLogs)) {
        return [
            'risk_level'      => 'normal',
            'score'           => 0,
            'alerts'          => [],
            'flagged_log_ids' => [],
            'ignored_count'   => $ignoredCount,
        ];
    }
    $logs = $filteredLogs;

    $now = time();
    $last24h = $now - 86400;
    $last7d = $now - (86400 * 7);
    $last1h = $now - 3600;

    $failedLoginsRecent = [];
    $ips24h = [];
    $locations24h = [];
    $devices24h = [];
    $rateLimitHits7d = [];
    $pdfEvents1h = [];
    $offHoursNewIp = [];

    // Collect historical baseline (>24h ago) IPs to detect brand-new IPs
    $knownIps = [];
    foreach ($logs as $log) {
        $ts = scholarlocal_db_timestamp_to_epoch((string) ($log['created_at'] ?? ''));
        $ip = (string) ($log['ip_address'] ?? '');
        if ($ts > 0 && $ts < $last24h && $ip !== '') {
            $knownIps[$ip] = true;
        }
    }

    $prevTs = null;
    $prevIp = null;
    $rapidIpSwitchDetected = false;
    $manilaTz = new DateTimeZone('Asia/Manila');

    foreach ($logs as $log) {
        $id = (int) ($log['id'] ?? 0);
        $logUserId = (int) ($log['user_id'] ?? 0);
        $action = strtoupper((string) ($log['action'] ?? ''));
        $ip = (string) ($log['ip_address'] ?? '');
        $loc = (string) ($log['location'] ?? 'Unknown');
        $dev = (string) ($log['device_info'] ?? 'Unknown Device');
        $ts = scholarlocal_db_timestamp_to_epoch((string) ($log['created_at'] ?? ''));
        $isUnauthFailure = in_array($action, ['LOGIN_FAILED', 'ADMIN_LOGIN_FAILED', 'OTP_FAILED'], true);

        if ($ts >= $last7d && $action === 'RATE_LIMIT_EXCEEDED') {
            $rateLimitHits7d[] = $id;
            $flaggedLogIds[$id] = 'Rate limit exceeded';
        }

        if ($ts >= $last24h) {
            if ($isUnauthFailure) {
                $failedLoginsRecent[] = ['id' => $id, 'ts' => $ts];
                $flaggedLogIds[$id] = 'Failed authentication attempt';
            }

            // Exclude unauthenticated failed-login probes from IP/location/device velocity rules
            // so external attackers cannot false-flag a user as Suspicious via rapid probes.
            if (!$isUnauthFailure && ($targetUserId === 0 || $logUserId === $targetUserId)) {
                if ($ip !== '' && $ip !== '127.0.0.1' && $ip !== '::1') {
                    $ips24h[$ip] = true;
                }

                if (
                    $loc !== ''
                    && !in_array($loc, ['Unknown', 'External Network', 'Localhost (Loopback)', 'Private / Campus LAN'], true)
                ) {
                    $locations24h[$loc] = true;
                }

                if ($dev !== '' && $dev !== 'Unknown Device') {
                    $devices24h[$dev] = true;
                }

                // Detect rapid IP switch within 10 minutes
                if ($prevTs !== null && $prevIp !== null && $ip !== '' && $ip !== $prevIp && abs($prevTs - $ts) <= 600) {
                    $rapidIpSwitchDetected = true;
                    $flaggedLogIds[$id] = 'Rapid IP change within 10 minutes';
                }
                if ($ip !== '') {
                    $prevTs = $ts;
                    $prevIp = $ip;
                }
            }

            // Off-hours login/security action (01:00 - 04:59 Asia/Manila) from an unrecognized IP
            $hour = $ts > 0 ? (int) (new DateTimeImmutable('@' . $ts))->setTimezone($manilaTz)->format('G') : -1;
            if (
                $hour >= 1 && $hour <= 4
                && in_array($action, ['USER_LOGIN', 'ADMIN_LOGIN', 'PASSWORD_RESET', 'PASSWORD_CHANGED', 'SECONDARY_EMAIL_UPDATED'], true)
                && !empty($knownIps)
                && $ip !== ''
                && !isset($knownIps[$ip])
            ) {
                $offHoursNewIp[] = $id;
                $flaggedLogIds[$id] = 'Off-hours activity from new IP';
            }
        }

        if ($ts >= $last1h && in_array($action, ['PDF_VIEWED', 'PDF_DOWNLOADED'], true)) {
            $pdfEvents1h[] = $id;
        }
    }

    // Rule 1: Brute-force / repeated failed logins (>= 3 within 15 minutes, or >= 5 in 24h)
    $burstFailed = 0;
    foreach ($failedLoginsRecent as $f) {
        if (($now - $f['ts']) <= 900) {
            $burstFailed++;
        }
    }
    if ($burstFailed >= 3 || count($failedLoginsRecent) >= 5) {
        $score += 45;
        $alerts[] = [
            'severity' => 'high',
            'code'     => 'REPEATED_AUTH_FAILURES',
            'title'    => 'Repeated Failed Login / OTP Attempts',
            'detail'   => sprintf('%d failed attempt(s) in the last 15 minutes (%d in the last 24 hours).', $burstFailed, count($failedLoginsRecent)),
        ];
    }

    // Rule 2: Rapid IP switch within 10 minutes
    if ($rapidIpSwitchDetected) {
        $score += 35;
        $alerts[] = [
            'severity' => 'high',
            'code'     => 'RAPID_IP_SWITCH',
            'title'    => 'Rapid IP Address Switch Detected',
            'detail'   => 'Account activity switched between different IP addresses within 10 minutes.',
        ];
    }

    // Rule 3: Multiple distinct IP addresses in 24 hours (>= 3)
    if (count($ips24h) >= 3) {
        $score += 25;
        $alerts[] = [
            'severity' => 'medium',
            'code'     => 'MULTIPLE_IPS',
            'title'    => 'Multiple IP Addresses in 24 Hours',
            'detail'   => sprintf('Accessed from %d distinct IP addresses in the past 24 hours.', count($ips24h)),
        ];
    }

    // Rule 4: Multiple geographic locations in 24 hours (>= 2)
    if (count($locations24h) >= 2) {
        $score += 30;
        $alerts[] = [
            'severity' => 'high',
            'code'     => 'MULTIPLE_LOCATIONS',
            'title'    => 'Multiple Locations Detected',
            'detail'   => 'Activity observed from multiple locations within 24 hours: ' . implode(' · ', array_keys($locations24h)) . '.',
        ];
    }

    // Rule 5: Multiple distinct devices in 24 hours (>= 3)
    if (count($devices24h) >= 3) {
        $score += 20;
        $alerts[] = [
            'severity' => 'medium',
            'code'     => 'MULTIPLE_DEVICES',
            'title'    => 'Multiple Devices / Browsers in 24 Hours',
            'detail'   => sprintf('Account used across %d distinct device/browser profiles in 24 hours.', count($devices24h)),
        ];
    }

    // Rule 6: Rate-limit triggered
    if (!empty($rateLimitHits7d)) {
        $score += 30;
        $alerts[] = [
            'severity' => 'high',
            'code'     => 'RATE_LIMIT_TRIGGERED',
            'title'    => 'Rate Limit Protection Triggered',
            'detail'   => sprintf('Account triggered rate limiting %d time(s) in the past 7 days.', count($rateLimitHits7d)),
        ];
    }

    // Rule 7: High-volume PDF access (>= 20 in 1 hour)
    if (count($pdfEvents1h) >= 20) {
        $score += 25;
        foreach ($pdfEvents1h as $pid) {
            $flaggedLogIds[$pid] = 'High-volume PDF access';
        }
        $alerts[] = [
            'severity' => 'medium',
            'code'     => 'HIGH_VOLUME_PDF',
            'title'    => 'Unusually High PDF Access Volume',
            'detail'   => sprintf('%d PDF views/downloads recorded within the last hour (possible automated scraping).', count($pdfEvents1h)),
        ];
    }

    // Rule 8: Off-hours sensitive activity from a new IP
    if (!empty($offHoursNewIp)) {
        $score += 15;
        $alerts[] = [
            'severity' => 'low',
            'code'     => 'OFF_HOURS_NEW_IP',
            'title'    => 'Off-Hours Activity from Unrecognized IP',
            'detail'   => 'Sensitive account activity occurred between 1:00 AM and 5:00 AM from an IP address not seen previously.',
        ];
    }

    $riskLevel = 'normal';
    if ($score >= 40) {
        $riskLevel = 'suspicious';
    } elseif ($score >= 15) {
        $riskLevel = 'advisory';
    }

    return [
        'risk_level'      => $riskLevel,
        'score'           => min(100, $score),
        'alerts'          => $alerts,
        'flagged_log_ids' => $flaggedLogIds,
        'ignored_count'   => $ignoredCount,
    ];
}

/**
 * Fetches recent activity logs for a user (including actions targeting the user like failed logins).
 *
 * @return array<int, array<string, mixed>>
 */
function fetch_user_activity_logs(PDO $pdo, int $userId, int $limit = 100): array
{
    $stmt = $pdo->prepare(
        "SELECT id, user_id, action, target_type, target_id, details, ip_address, location, device_info, user_agent, created_at
         FROM audit_logs
         WHERE user_id = ? OR (target_type = 'user' AND target_id = ?)
         ORDER BY id DESC
         LIMIT ?"
    );
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $userId, PDO::PARAM_INT);
    $stmt->bindValue(3, max(1, min(300, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * Computes a lightweight risk summary map [user_id => risk_level] for the Super Admin users directory.
 *
 * @param int[] $userIds
 * @return array<int, array{risk_level: string, alert_count: int}>
 */
function batch_user_risk_summaries(PDO $pdo, array $userIds): array
{
    $result = [];
    foreach ($userIds as $uid) {
        $result[(int) $uid] = ['risk_level' => 'normal', 'alert_count' => 0];
    }
    if (empty($userIds)) {
        return $result;
    }

    // DB created_at is stored in UTC
    $cutoff = gmdate('Y-m-d H:i:s', time() - (86400 * 7));
    $grouped = [];
    $ignoredMap = [];

    // Chunk userIds in batches of 200 so SQLite/MySQL parameter limits are never exceeded
    foreach (array_chunk(array_values(array_map('intval', $userIds)), 200) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $sql = "SELECT id, user_id, action, target_type, target_id, details, ip_address, location, device_info, created_at
                FROM audit_logs
                WHERE created_at >= ?
                  AND (user_id IN ({$placeholders}) OR (target_type = 'user' AND target_id IN ({$placeholders})))
                ORDER BY id DESC";
        $params = array_merge([$cutoff], $chunk, $chunk);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $row) {
            $uid = (int) ($row['user_id'] ?? 0);
            $tid = ((string) ($row['target_type'] ?? '') === 'user') ? (int) ($row['target_id'] ?? 0) : 0;
            if ($uid > 0 && isset($result[$uid])) {
                $grouped[$uid][] = $row;
            } elseif ($uid === 0 && $tid > 0 && isset($result[$tid])) {
                $grouped[$tid][] = $row;
            }
        }

        try {
            $ignStmt = $pdo->prepare("SELECT id, anomaly_ignored_before_id FROM users WHERE id IN ({$placeholders})");
            $ignStmt->execute($chunk);
            foreach ($ignStmt->fetchAll() as $iRow) {
                $ignoredMap[(int) $iRow['id']] = (int) ($iRow['anomaly_ignored_before_id'] ?? 0);
            }
        } catch (Throwable $ex) {
            // Column not migrated yet; default to 0
        }
    }

    foreach ($grouped as $uid => $userLogs) {
        $analysis = analyze_user_unusual_activity($userLogs, (int) $uid, $ignoredMap[(int) $uid] ?? 0);
        $result[$uid] = [
            'risk_level'  => $analysis['risk_level'],
            'alert_count' => count($analysis['alerts']),
        ];
    }

    return $result;
}