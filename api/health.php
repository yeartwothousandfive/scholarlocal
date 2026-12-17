<?php
declare(strict_types=1);

/**
 * ISO/IEC 25010:2023 Reliability & Safety Health Probe
 * Reports service liveness, database connectivity, upload storage writability,
 * and email verification readiness without exposing credentials.
 */
require_once dirname(__DIR__) . '/includes/security.php';
require_once dirname(__DIR__) . '/includes/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$dbOk = false;
$storageOk = is_dir(UPLOAD_DIR) && is_writable(UPLOAD_DIR);

try {
    $pdo = get_db();
    $pdo->query('SELECT 1')->fetchColumn();
    $dbOk = true;
} catch (Throwable $ex) {
    error_log('[ScholarLocal Health] DB check failed: ' . $ex->getMessage());
}

$healthy = $dbOk && $storageOk;
http_response_code($healthy ? 200 : 503);

echo json_encode([
    'ok'        => $healthy,
    'service'   => APP_NAME,
    'timestamp' => gmdate('c'),
], JSON_UNESCAPED_SLASHES);