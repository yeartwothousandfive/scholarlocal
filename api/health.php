<?php
declare(strict_types=1);

/**
 * ISO/IEC 25010:2023 Reliability & Safety Health Probe
 * Reports service liveness, database connectivity, upload storage writability,
 * and email verification readiness without exposing credentials.
 */
require_once dirname(__DIR__) . '/includes/security.php';
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/mailer.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$mailTransport = get_mailer_transport();
$checks = [
    'database'        => false,
    'upload_storage'  => is_dir(UPLOAD_DIR) && is_writable(UPLOAD_DIR),
    'smtp_configured' => $mailTransport !== 'none',
    'mail_transport'  => $mailTransport,
];

try {
    $pdo = get_db();
    $pdo->query('SELECT 1')->fetchColumn();
    $checks['database'] = true;
} catch (Throwable $ex) {
    error_log('[ScholarLocal Health] DB check failed: ' . $ex->getMessage());
}

$healthy = $checks['database'] && $checks['upload_storage'];
http_response_code($healthy ? 200 : 503);

echo json_encode([
    'ok'        => $healthy,
    'service'   => APP_NAME,
    'version'   => APP_VERSION,
    'standard'  => 'ISO/IEC 25010:2023',
    'db_driver' => DB_DRIVER,
    'checks'    => $checks,
    'timestamp' => gmdate('c'),
], JSON_UNESCAPED_SLASHES);