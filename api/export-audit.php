<?php
declare(strict_types=1);

/**
 * Audit Logs Excel (.xlsx) Export Endpoint
 * Accessible to both Librarians (admin) and Super Administrators (super_admin).
 * Supports optional filtering by user_id, action, and date range (date_from / date_to).
 */

require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/rate_limit.php';
require_once dirname(__DIR__) . '/includes/xlsx_exporter.php';

scholarlocal_send_no_cache_headers();

$admin = require_admin();
enforce_rate_limit('export_audit', 10, 300, $admin, false);
$isSuper = is_super_admin($admin);
$pdo = get_db();

$filterUserId = (int) ($_GET['user_id'] ?? 0);
$filterAction = trim((string) ($_GET['action'] ?? ''));
$dateFrom = trim((string) ($_GET['date_from'] ?? ''));
$dateTo = trim((string) ($_GET['date_to'] ?? ''));

// Per-user audit log exports are strictly Super Admin only (RA 10173 RBAC)
if ($filterUserId > 0 && !$isSuper) {
    http_response_code(403);
    exit('Super Administrator access required to export individual user activity logs.');
}

$where = [];
$params = [];
$scopeParts = [];

if (!$isSuper) {
    $where[] = "a.target_type IN ('study', 'download_request')";
    $scopeParts[] = 'Repository & Download Events (Librarian Scope)';
}

if ($filterUserId > 0) {
    $where[] = "(a.user_id = ? OR (a.target_type = 'user' AND a.target_id = ?))";
    $params[] = $filterUserId;
    $params[] = $filterUserId;
    $uStmt = $pdo->prepare('SELECT full_name, student_id FROM users WHERE id = ? LIMIT 1');
    $uStmt->execute([$filterUserId]);
    $uRow = $uStmt->fetch();
    $scopeParts[] = $uRow ? ('User: ' . $uRow['full_name'] . ' (' . $uRow['student_id'] . ')') : ('User #' . $filterUserId);
}

if ($filterAction !== '') {
    $where[] = 'a.action = ?';
    $params[] = $filterAction;
    $scopeParts[] = 'Action: ' . $filterAction;
}

$manilaTz = new DateTimeZone('Asia/Manila');
$utcTz = new DateTimeZone('UTC');

if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    try {
        $fromUtc = (new DateTimeImmutable($dateFrom . ' 00:00:00', $manilaTz))->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $where[] = 'a.created_at >= ?';
        $params[] = $fromUtc;
        $scopeParts[] = 'From: ' . $dateFrom;
    } catch (Throwable $ignore) {
    }
}

if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    try {
        $toUtc = (new DateTimeImmutable($dateTo . ' 23:59:59', $manilaTz))->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $where[] = 'a.created_at <= ?';
        $params[] = $toUtc;
        $scopeParts[] = 'To: ' . $dateTo;
    } catch (Throwable $ignore) {
    }
}

$sql = 'SELECT a.id, a.created_at, a.user_id, u.full_name, u.email, u.role, a.action, a.target_type, a.target_id, a.details, a.ip_address, a.location, a.device_info
        FROM audit_logs a
        LEFT JOIN users u ON u.id = a.user_id';
if (!empty($where)) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY a.id DESC LIMIT 5000';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

// Enrich up to 4 unresolved public IPs in-memory (no DB write on GET)
if ($isSuper) {
    scholarlocal_enrich_log_locations($pdo, $logs, 4);
}

$rows = [];
$actionCounts = [];
$uniqueActors = [];

foreach ($logs as $log) {
    $formattedDate = scholarlocal_format_manila((string) ($log['created_at'] ?? ''), 'Y-m-d h:i:s A');
    $actor = !empty($log['full_name'])
        ? (string) $log['full_name']
        : (!empty($log['user_id']) ? 'User #' . (int) $log['user_id'] : 'System / Deleted User');
    $rawEmail = (string) ($log['email'] ?? '—');
    $email = $isSuper ? $rawEmail : ($rawEmail !== '—' ? mask_email($rawEmail) : '—');
    $role = !empty($log['role']) ? role_label((string) $log['role']) : 'System';
    $action = (string) ($log['action'] ?? '');
    $target = trim((string) ($log['target_type'] ?? ''));
    if ($target !== '' && !empty($log['target_id'])) {
        $target .= ' #' . (int) $log['target_id'];
    } elseif ($target === '') {
        $target = '—';
    }
    $details = trim((string) ($log['details'] ?? '')) !== '' ? (string) $log['details'] : '—';
    $ip = $isSuper ? (string) ($log['ip_address'] ?? '') : 'Restricted';
    $location = $isSuper
        ? (trim((string) ($log['location'] ?? '')) !== '' ? (string) $log['location'] : 'Unknown')
        : 'Restricted';
    $device = $isSuper
        ? (trim((string) ($log['device_info'] ?? '')) !== '' ? (string) $log['device_info'] : 'Unknown Device')
        : 'Restricted';

    $rows[] = [
        (int) $log['id'],
        $formattedDate,
        $actor,
        $email,
        $role,
        $action,
        $target,
        $details,
        $ip,
        $location,
        $device,
    ];

    $actionCounts[$action] = ($actionCounts[$action] ?? 0) + 1;
    $uniqueActors[$actor] = true;
}

arsort($actionCounts);
$scopeLabel = !empty($scopeParts) ? implode(' | ', $scopeParts) : 'All Audit Events (up to 5,000 most recent)';
$generatedAt = date('F j, Y g:i A') . ' (Asia/Manila)';
$subtitle = sprintf(
    'Generated by %s (%s) on %s | Scope: %s | Total Records: %d',
    (string) $admin['full_name'],
    role_label((string) $admin['role']),
    $generatedAt,
    $scopeLabel,
    count($rows)
);

$xlsx = new ScholarLocalXlsxBuilder();
$xlsx->addSheet(
    'Audit Logs',
    'ScholarLocal — Security & User Activity Audit Log Report',
    $subtitle,
    [
        'Log ID',
        'Date & Time',
        'Actor / User',
        'Institutional Email',
        'Role',
        'Action',
        'Target',
        'Details',
        'IP Address',
        'Approx. Location (City, Province)',
        'Device / Browser',
    ],
    $rows,
    [10, 22, 22, 28, 14, 24, 16, 38, 16, 26, 28]
);

$summaryRows = [
    ['Total Exported Events', count($rows)],
    ['Unique Users / Actors', count($uniqueActors)],
    ['Exported By', (string) $admin['full_name'] . ' (' . role_label((string) $admin['role']) . ')'],
    ['Generated At', $generatedAt],
    ['Filter Scope', $scopeLabel],
    ['', ''],
    ['Action Breakdown', 'Event Count'],
];
foreach ($actionCounts as $act => $cnt) {
    $summaryRows[] = [$act, $cnt];
}

$xlsx->addSheet(
    'Summary',
    'ScholarLocal — Audit Log Export Summary',
    'Overview and event distribution by action type',
    ['Metric / Action Type', 'Value / Count'],
    $summaryRows,
    [34, 24]
);

$binary = $xlsx->build();

log_audit(
    (int) $admin['id'],
    'AUDIT_LOGS_EXPORTED',
    'audit_logs',
    $filterUserId > 0 ? $filterUserId : null,
    sprintf('Exported %d audit records to Excel (.xlsx) [%s]', count($rows), $scopeLabel)
);

if (ob_get_level() > 0) {
    ob_end_clean();
}

$filenameSuffix = $filterUserId > 0 ? ('-user-' . $filterUserId) : '';
$filename = 'scholarlocal-audit-logs' . $filenameSuffix . '-' . date('Y-m-d') . '.xlsx';

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . (string) strlen($binary));
header('Cache-Control: private, no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

echo $binary;
exit;