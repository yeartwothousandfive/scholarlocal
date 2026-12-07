<?php
declare(strict_types=1);

require_once __DIR__ . '/mailer.php';

const VERIFY_CODE_TTL = 600;
const VERIFY_RESEND_COOLDOWN = 60;
const VERIFY_MAX_ATTEMPTS = 5;

/**
 * Generates a 6-digit OTP code, persists its hash, and emails it to the user.
 * Clears verify_sent_at on delivery failure so the user can retry immediately.
 */
function send_verification_code(PDO $pdo, array $user): bool
{
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $now = time();
    $userId = (int) $user['id'];

    $pdo->prepare(
        'UPDATE users SET
            verify_code_hash = ?,
            verify_expires_at = ?,
            verify_sent_at = ?,
            verify_attempts = 0
         WHERE id = ?'
    )->execute([
        password_hash($code, PASSWORD_BCRYPT),
        $now + VERIFY_CODE_TTL,
        $now,
        $userId,
    ]);

    $sent = send_verification_email(
        (string) $user['email'],
        (string) $user['full_name'],
        $code
    );

    if (!$sent) {
        // Do not lock the user in a 60s resend cooldown if delivery failed
        $pdo->prepare('UPDATE users SET verify_sent_at = NULL WHERE id = ?')->execute([$userId]);
    }

    return $sent;
}

/**
 * Validates a submitted 6-digit OTP code.
 * Returns: 'ok', 'wrong', 'expired', 'locked', or 'suspended'.
 */
function check_verification_code(PDO $pdo, int $userId, string $code): string
{
    $stmt = $pdo->prepare(
        'SELECT account_status, verify_code_hash, verify_expires_at, verify_attempts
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

    if ((int) $row['verify_attempts'] >= VERIFY_MAX_ATTEMPTS) {
        return 'locked';
    }

    if (time() > (int) $row['verify_expires_at']) {
        return 'expired';
    }

    if (!password_verify($code, (string) $row['verify_code_hash'])) {
        $pdo->prepare(
            'UPDATE users SET verify_attempts = verify_attempts + 1 WHERE id = ?'
        )->execute([$userId]);

        return 'wrong';
    }

    // Activate the account only if it has not been suspended by an administrator.
    $upd = $pdo->prepare(
        "UPDATE users SET
            email_verified = 1,
            account_status = 'active',
            verify_code_hash = NULL,
            verify_expires_at = NULL,
            verify_sent_at = NULL,
            verify_attempts = 0
         WHERE id = ? AND account_status != 'suspended'"
    );
    $upd->execute([$userId]);

    if ($upd->rowCount() === 0) {
        return 'suspended';
    }

    return 'ok';
}