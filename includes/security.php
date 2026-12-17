<?php
declare(strict_types=1);

/**
 * ISO/IEC 25010:2023 Security & Safety Runtime Guard
 * - Emits hardened HTTP security headers (CSP, HSTS, COOP, Permissions-Policy, etc.)
 * - Installs fail-safe exception handling so live errors never leak stack traces
 */

/**
 * Returns true if the direct TCP peer (REMOTE_ADDR) is a trusted reverse proxy
 * (e.g. Render / Cloudflare internal edge proxy, Docker bridge, localhost, or
 * explicit SCHOLARLOCAL_TRUSTED_PROXIES env list).
 */
function scholarlocal_is_trusted_proxy(): bool
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote === '' || filter_var($remote, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $configured = trim((string) getenv('SCHOLARLOCAL_TRUSTED_PROXIES'));
    if ($configured !== '') {
        foreach (explode(',', $configured) as $allowed) {
            $allowed = trim($allowed);
            if ($allowed !== '' && $allowed === $remote) {
                return true;
            }
        }
        return false;
    }

    // Default safe behavior for Render / Cloudflare / Docker / local proxy setups:
    // only trust forwarded headers when REMOTE_ADDR is a private or reserved/CGNAT proxy IP.
    $isPublic = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    return !$isPublic;
}

function scholarlocal_is_https(): bool
{
    if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443)) {
        return true;
    }
    if (scholarlocal_is_trusted_proxy()) {
        return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }
    return false;
}

/**
 * Resolves the real client IP safely behind Render / Cloudflare reverse proxies.
 * Only inspects proxy headers when REMOTE_ADDR is a trusted proxy, and reads
 * X-Forwarded-For right-to-left to defeat client-spoofed leftmost entries.
 */
function scholarlocal_client_ip(): string
{
    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $trustedProxy = scholarlocal_is_trusted_proxy();

    if ($trustedProxy) {
        // Cloudflare / Render edge header (overwritten by edge proxy, not client-appendable)
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP'] as $hdr) {
            if (!empty($_SERVER[$hdr])) {
                $ip = trim((string) $_SERVER[$hdr]);
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                    return substr($ip, 0, 45);
                }
            }
        }

        // X-Forwarded-For: traverse RIGHT-TO-LEFT to find the first public hop appended by the trusted proxy
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = array_reverse(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
            foreach ($parts as $part) {
                $ip = trim($part);
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                    return substr($ip, 0, 45);
                }
            }
        }

        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $ip = trim((string) $_SERVER['HTTP_X_REAL_IP']);
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return substr($ip, 0, 45);
            }
        }
    }

    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) !== false) {
        return substr($remote, 0, 45);
    }

    return '127.0.0.1';
}

/**
 * Prevents browsers and reverse proxies from caching sensitive dynamic pages
 * (admin dashboard, user management, login, verification, account).
 */
function scholarlocal_send_no_cache_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

function scholarlocal_send_security_headers(): void
{
    static $sent = false;
    if ($sent || PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    $sent = true;

    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');

    $csp = implode('; ', [
        "default-src 'self'",
        "script-src 'self' https://cdn.jsdelivr.net",
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net",
        "font-src 'self' https://fonts.gstatic.com data:",
        "img-src 'self' data: blob:",
        "worker-src 'self' blob: https://cdn.jsdelivr.net",
        "connect-src 'self' https://cdn.jsdelivr.net",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self'",
        "frame-ancestors 'self'",
    ]);
    header('Content-Security-Policy: ' . $csp);

    if (scholarlocal_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}

function scholarlocal_register_failsafe_handlers(): void
{
    static $registered = false;
    if ($registered || PHP_SAPI === 'cli') {
        return;
    }
    $registered = true;
    @ini_set('display_errors', '0');

    set_exception_handler(static function (Throwable $ex): void {
        error_log('[ScholarLocal Uncaught Exception] ' . $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine());

        if (!headers_sent()) {
            http_response_code(500);
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
        $wantsJson = str_contains($uri, '/api/') || str_contains($accept, 'application/json');

        if ($wantsJson) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'ok'    => false,
                'error' => 'A temporary server error occurred. Please try again shortly.',
            ]);
            exit;
        }

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        $homeUrl = function_exists('url') ? htmlspecialchars(url(''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '/';
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">'
            . '<title>Service Temporarily Unavailable · ScholarLocal</title>'
            . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#fdfbf6;color:#1d1d20;display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;}'
            . '.box{max-width:480px;background:#fff;border:1px solid #e6dfd1;border-top:4px solid #800000;border-radius:12px;padding:32px;box-shadow:0 12px 30px rgba(0,0,0,.06);}'
            . 'h1{margin:0 0 12px;font-size:1.35rem;color:#800000;}p{margin:0 0 18px;line-height:1.55;color:#4a4a52;}'
            . 'a{display:inline-block;background:#800000;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;}</style></head>'
            . '<body><main class="box"><h1>Service Temporarily Unavailable</h1>'
            . '<p>ScholarLocal encountered an unexpected issue while processing your request. No sensitive data was exposed. Please try again in a moment.</p>'
            . '<a href="' . $homeUrl . '">Return to ScholarLocal</a></main></body></html>';
        exit;
    });
}

scholarlocal_send_security_headers();
scholarlocal_register_failsafe_handlers();