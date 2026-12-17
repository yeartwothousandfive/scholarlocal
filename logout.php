<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

scholarlocal_send_no_cache_headers();

$user = current_user();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$token = (string) ($isPost ? ($_POST['csrf_token'] ?? '') : ($_GET['token'] ?? ''));

if (!verify_csrf($token)) {
    header('Location: ' . url('index.php'));
    exit;
}

if ($user) {
    log_audit((int) $user['id'], 'USER_LOGOUT', 'user', (int) $user['id'], 'Signed out');
}

$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => 'Lax',
    ]);
}
session_destroy();

header('Location: ' . url('index.php'));
exit;