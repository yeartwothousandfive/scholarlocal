<?php
declare(strict_types=1);

require_once __DIR__ . '/mailer.php';

const VERIFY_CODE_TTL = 600;
const VERIFY_RESEND_COOLDOWN = 60;
const VERIFY_MAX_ATTEMPTS = 5;

/**
 * Determines the best email address to receive security/recovery OTP codes for a user:
 * uses their verified secondary recovery email if set, otherwise their institutional email.
 */
function get_otp_delivery_email(array $user): string
{
    $secondary = trim((string) ($user['secondary_email'] ?? ''));
    $secondaryVerified = (int) ($user['secondary_email_verified'] ?? 0) === 1;
    if ($secondary !== '' && $secondaryVerified && filter_var($secondary, FILTER_VALIDATE_EMAIL)) {
        return strtolower($secondary);
    }
    return strtolower(trim((string) ($user['email'] ?? '')));
}

/**
 * Generates a 6-digit OTP code for a specific security purpose, persists its hash,
 * and sends it to the target email address.
 */
function issue_user_otp(PDO $pdo, array $user, string $purpose = 'verify_email', ?string $overrideEmail = null): bool
{
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $now = time();
    $userId = (int) $user['id'];
    $targetEmail = $overrideEmail !== null && trim($overrideEmail) !== ''
        ? strtolower(trim($overrideEmail))
        : ($purpose === 'verify_email' ? strtolower(trim((string) $user['email'])) : get_otp_delivery_email($user));

    $pdo->prepare(
        'UPDATE users SET
            verify_code_hash = ?,
            verify_expires_at = ?,
            verify_sent_at = ?,
            verify_attempts = 0,
            otp_purpose = ?
         WHERE id = ?'
    )->execute([
        password_hash($code, PASSWORD_BCRYPT),
        $now + VERIFY_CODE_TTL,
        $now,
        substr($purpose, 0, 40),
        $userId,
    ]);

    $sent = send_otp_email(
        $targetEmail,
        (string) ($user['full_name'] ?? 'Iskolar'),
        $code,
        $purpose
    );

    if (!$sent) {
        $pdo->prepare(
            'UPDATE users SET
                verify_code_hash = NULL,
                verify_expires_at = NULL,
                verify_sent_at = NULL,
                verify_attempts = 0,
                otp_purpose = NULL
             WHERE id = ?'
        )->execute([$userId]);
    }

    return $sent;
}

/**
 * Validates a 6-digit OTP code for a specific purpose without activating a pending account.
 * Clears OTP state on success.
 * Returns: 'ok', 'wrong', 'expired', 'locked', or 'suspended'.
 */
function verify_user_otp(PDO $pdo, int $userId, string $code, string $expectedPurpose): string
{
    $stmt = $pdo->prepare(
        'SELECT account_status, verify_code_hash, verify_expires_at, verify_attempts, otp_purpose
         FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();

    if (!$row) {
        return 'expired';
    }

    if ((string) ($row['account_status'] ?? '') === 'suspended') {
        return 'suspended';
    }

    if (empty($row['verify_code_hash'])) {
        return 'expired';
    }

    $storedPurpose = (string) ($row['otp_purpose'] ?? '');
    if ($storedPurpose === '' || $storedPurpose !== $expectedPurpose) {
        return 'expired';
    }

    if ((int) $row['verify_attempts'] >= VERIFY_MAX_ATTEMPTS) {
        return 'locked';
    }

    $now = time();
    if ($now > (int) $row['verify_expires_at']) {
        return 'expired';
    }

    $storedHash = (string) $row['verify_code_hash'];

    // Atomically reserve an attempt slot BEFORE running slow bcrypt verification
    // so concurrent requests cannot race past VERIFY_MAX_ATTEMPTS.
    $incStmt = $pdo->prepare(
        'UPDATE users
         SET verify_attempts = verify_attempts + 1
         WHERE id = ?
           AND verify_code_hash = ?
           AND otp_purpose = ?
           AND verify_attempts < ?
           AND verify_expires_at >= ?'
    );
    $incStmt->execute([$userId, $storedHash, $expectedPurpose, VERIFY_MAX_ATTEMPTS, $now]);
    if ($incStmt->rowCount() === 0) {
        // Re-check why reservation failed (locked vs expired)
        $recheck = $pdo->prepare('SELECT verify_code_hash, verify_expires_at, verify_attempts, otp_purpose FROM users WHERE id = ? LIMIT 1');
        $recheck->execute([$userId]);
        $r = $recheck->fetch();
        if ($r && (int) ($r['verify_attempts'] ?? 0) >= VERIFY_MAX_ATTEMPTS && (string) ($r['otp_purpose'] ?? '') === $expectedPurpose) {
            return 'locked';
        }
        return 'expired';
    }

    if (!password_verify($code, $storedHash)) {
        if (function_exists('log_audit')) {
            log_audit($userId, 'OTP_FAILED', 'user', $userId, "Invalid OTP for {$expectedPurpose}");
        }
        return 'wrong';
    }

    // Atomically consume the OTP matching the exact verified hash (prevents concurrent replay)
    $consumeStmt = $pdo->prepare(
        'UPDATE users SET
            verify_code_hash = NULL,
            verify_expires_at = NULL,
            verify_sent_at = NULL,
            verify_attempts = 0,
            otp_purpose = NULL
         WHERE id = ? AND verify_code_hash = ? AND otp_purpose = ?'
    );
    $consumeStmt->execute([$userId, $storedHash, $expectedPurpose]);
    if ($consumeStmt->rowCount() === 0) {
        return 'expired';
    }

    return 'ok';
}

/**
 * Generates a 6-digit OTP code for new account email verification.
 */
function send_verification_code(PDO $pdo, array $user): bool
{
    return issue_user_otp($pdo, $user, 'verify_email', (string) $user['email']);
}

/**
 * Validates a submitted 6-digit OTP code for new account activation.
 * Returns: 'ok', 'wrong', 'expired', 'locked', or 'suspended'.
 */
function check_verification_code(PDO $pdo, int $userId, string $code): string
{
    $result = verify_user_otp($pdo, $userId, $code, 'verify_email');
    if ($result !== 'ok') {
        return $result;
    }

    $upd = $pdo->prepare(
        "UPDATE users SET
            email_verified = 1,
            account_status = 'active'
         WHERE id = ? AND account_status != 'suspended'"
    );
    $upd->execute([$userId]);

    // Check actual status instead of rowCount() === 0 (MySQL returns 0 when already active)
    $stCheck = $pdo->prepare('SELECT account_status FROM users WHERE id = ? LIMIT 1');
    $stCheck->execute([$userId]);
    $status = (string) ($stCheck->fetchColumn() ?: '');
    if ($status === '' || $status === 'suspended') {
        return 'suspended';
    }

    return 'ok';
}