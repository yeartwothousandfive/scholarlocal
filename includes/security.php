<?php
declare(strict_types=1);

/**
 * ISO/IEC 25010:2023 Security & Safety Runtime Guard
 * - Emits hardened HTTP security headers (CSP, HSTS, COOP, Permissions-Policy, etc.)
 * - Installs fail-safe exception handling so live errors never leak stack traces
 */

function scholarlocal_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https')
        || ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443);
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
        "script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net",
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
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">'
            . '<title>Service Temporarily Unavailable · ScholarLocal</title>'
            . '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#fdfbf6;color:#1d1d20;display:grid;place-items:center;min-height:100vh;margin:0;padding:24px;}'
            . '.box{max-width:480px;background:#fff;border:1px solid #e6dfd1;border-top:4px solid #800000;border-radius:12px;padding:32px;box-shadow:0 12px 30px rgba(0,0,0,.06);}'
            . 'h1{margin:0 0 12px;font-size:1.35rem;color:#800000;}p{margin:0 0 18px;line-height:1.55;color:#4a4a52;}'
            . 'a{display:inline-block;background:#800000;color:#fff;text-decoration:none;padding:10px 18px;border-radius:8px;font-weight:600;}</style></head>'
            . '<body><main class="box"><h1>Service Temporarily Unavailable</h1>'
            . '<p>ScholarLocal encountered an unexpected issue while processing your request. No sensitive data was exposed. Please try again in a moment.</p>'
            . '<a href="/">Return to ScholarLocal</a></main></body></html>';
        exit;
    });
}

scholarlocal_send_security_headers();
scholarlocal_register_failsafe_handlers();