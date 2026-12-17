<?php
declare(strict_types=1);

require_once __DIR__ . '/security.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/activity.php';

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = scholarlocal_is_https();
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 8,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    $base = rtrim(BASE_URL, '/');
    $clean = ltrim($path, '/');
    return $clean === '' ? ($base ?: '/') : "{$base}/{$clean}";
}

/**
 * Human-readable display label for internal role values.
 * Maps 'admin' to 'Librarian' per institutional terminology.
 */
function role_label(string $role): string
{
    return match ($role) {
        'super_admin' => 'Super Admin',
        'admin'       => 'Librarian',
        'faculty'     => 'Faculty',
        'student'     => 'Student',
        default       => ucfirst(str_replace('_', ' ', $role)),
    };
}

/**
 * Formats separate First, Middle (optional), and Last names into a clean full name.
 */
function format_full_name(string $firstName, string $middleName, string $lastName): string
{
    $parts = array_filter([
        trim($firstName),
        trim($middleName),
        trim($lastName),
    ], static fn(string $v): bool => $v !== '');
    return mb_substr(implode(' ', $parts), 0, 160);
}

/**
 * Masks an email address for display (e.g. ju***@iskolarngbayan.pup.edu.ph).
 */
function mask_email(string $email): string
{
    $emailParts = explode('@', trim($email), 2);
    $local = $emailParts[0] ?? '';
    $domain = $emailParts[1] ?? '';
    if ($domain === '') {
        return '***';
    }
    $visiblePrefix = strlen($local) >= 2 ? substr($local, 0, 2) : substr($local, 0, 1);
    return $visiblePrefix . str_repeat('*', max(3, strlen($local) - strlen($visiblePrefix))) . '@' . $domain;
}

/**
 * Validates a relative internal redirect target to prevent open-redirect vulnerabilities.
 */
function safe_redirect_path(?string $target, string $fallback = 'index.php'): string
{
    $target = trim((string) $target);
    if ($target === '') {
        return $fallback;
    }
    if (
        str_contains($target, '://')
        || str_contains($target, '\\')
        || str_starts_with($target, '//')
        || preg_match('/[\x00-\x1F\x7F]/', $target)
    ) {
        return $fallback;
    }
    $clean = ltrim($target, '/');
    if ($clean === '' || str_starts_with($clean, '//')) {
        return $fallback;
    }
    $parsed = parse_url($clean);
    if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])) {
        return $fallback;
    }
    return $clean;
}

function rotate_csrf_token(): string
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

/**
 * Generates a short-lived HMAC token authorizing the current user's session to load
 * a specific study PDF inside the inline viewer.
 */
function create_pdf_viewer_token(int $userId, int $studyId): string
{
    if (empty($_SESSION['_pdf_view_secret'])) {
        $_SESSION['_pdf_view_secret'] = bin2hex(random_bytes(32));
    }
    $exp = time() + 1800; // 30 minutes
    $sig = hash_hmac('sha256', "{$userId}|{$studyId}|{$exp}", (string) $_SESSION['_pdf_view_secret']);
    return "{$exp}.{$sig}";
}

function verify_pdf_viewer_token(int $userId, int $studyId, string $token): bool
{
    $secret = (string) ($_SESSION['_pdf_view_secret'] ?? '');
    if ($secret === '' || !str_contains($token, '.')) {
        return false;
    }
    [$expStr, $sig] = explode('.', $token, 2);
    if (!ctype_digit($expStr) || $sig === '') {
        return false;
    }
    $exp = (int) $expStr;
    if ($exp < time()) {
        return false;
    }
    $expected = hash_hmac('sha256', "{$userId}|{$studyId}|{$exp}", $secret);
    return hash_equals($expected, $sig);
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function current_user(bool $refresh = false): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    static $cached = false;
    static $user = null;
    if ($cached && !$refresh) {
        return $user;
    }

    $pdo = get_db();
    $stmt = $pdo->prepare(
        'SELECT id, first_name, middle_name, last_name, full_name, student_id, program, email,
                secondary_email, secondary_email_verified, pending_secondary_email,
                role, account_status, email_verified, created_at
         FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([(int) $_SESSION['user_id']]);
    $row = $stmt->fetch();

    if (!$row || $row['account_status'] !== 'active') {
        unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['_pdf_view_secret']);
        $cached = true;
        $user = null;
        return null;
    }

    // Keep session role synchronized immediately if a Super Admin edited the user's role
    $_SESSION['user_role'] = $row['role'];

    $cached = true;
    $user = $row;
    return $user;
}

function is_admin(?array $user = null): bool
{
    $u = $user ?? current_user();
    return $u !== null && in_array($u['role'], ['admin', 'super_admin'], true);
}

function is_super_admin(?array $user = null): bool
{
    $u = $user ?? current_user();
    return $u !== null && $u['role'] === 'super_admin';
}

function require_login(string $redirectTo = 'login.php'): array
{
    $user = current_user();
    if (!$user) {
        header('Location: ' . url($redirectTo));
        exit;
    }
    return $user;
}

function require_admin(): array
{
    $user = current_user();
    if (!$user || !is_admin($user)) {
        header('Location: ' . url('admin/login.php'));
        exit;
    }
    return $user;
}

function is_valid_pup_email(string $email): bool
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    foreach (ALLOWED_EMAIL_DOMAINS as $domain) {
        if (str_ends_with($email, $domain)) {
            return true;
        }
    }
    return false;
}

function log_audit(?int $userId, string $action, string $targetType = '', ?int $targetId = null, string $details = ''): void
{
    try {
        $pdo = get_db();
        $ip = scholarlocal_client_ip();
        $location = scholarlocal_resolve_location($ip);
        $ua = mb_substr(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);
        $deviceInfo = scholarlocal_parse_device_info($ua);

        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, target_type, target_id, details, ip_address, location, device_info, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            substr($action, 0, 80),
            substr($targetType, 0, 40),
            $targetId,
            mb_substr($details, 0, 500),
            $ip,
            $location,
            $deviceInfo,
            $ua,
        ]);
    } catch (Throwable $ex) {
        error_log('[ScholarLocal Audit] ' . $ex->getMessage());
    }
}

/**
 * Verifies a password and automatically upgrades seeded placeholder hashes to BCRYPT on first login.
 * Runs a constant-time dummy verification when no user row exists to mitigate timing enumeration.
 */
function verify_user_password(PDO $pdo, array $userRow, string $plainPassword): bool
{
    if (strlen($plainPassword) > 72) {
        return false;
    }
    $stored = (string) ($userRow['password_hash'] ?? '');
    if (str_starts_with($stored, 'SEED:')) {
        $expected = substr($stored, 5);
        if (!hash_equals($expected, $plainPassword)) {
            return false;
        }
        $newHash = password_hash($plainPassword, PASSWORD_BCRYPT);
        $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $upd->execute([$newHash, (int) $userRow['id']]);
        return true;
    }
    return password_verify($plainPassword, $stored);
}

function dummy_password_verify(string $plainPassword): void
{
    static $dummyHash = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    password_verify(substr($plainPassword, 0, 72), $dummyHash);
}