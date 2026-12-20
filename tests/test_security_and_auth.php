<?php
declare(strict_types=1);

/**
 * Unit & integration tests for security, proxy IP resolution, auth helpers,
 * CSRF tokens, PDF viewer HMAC tokens, and OTP verification.
 */

function register_security_and_auth_tests(TestSuiteRunner $runner): void
{
    $runner->setSuite('Security & Auth');

    $runner->test('trusted proxy & client IP defeats spoofed X-Forwarded-For', static function (): void {
        $backup = $_SERVER;
        try {
            // Untrusted direct public IP must ignore forwarded headers
            $_SERVER['REMOTE_ADDR'] = '198.51.100.10';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
            $_SERVER['HTTP_CF_CONNECTING_IP'] = '203.0.113.88';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
            unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);

            TestSuiteRunner::assertFalse(scholarlocal_is_trusted_proxy(), 'Public IP should not be treated as trusted proxy.');
            TestSuiteRunner::assertSame('198.51.100.10', scholarlocal_client_ip(), 'Should ignore spoofed headers from public peer.');
            TestSuiteRunner::assertFalse(scholarlocal_is_https(), 'Should not trust X-Forwarded-Proto from untrusted peer.');

            // Trusted private reverse-proxy IP (e.g. Render/Cloudflare internal hop)
            $_SERVER['REMOTE_ADDR'] = '10.20.30.40';
            $_SERVER['HTTP_CF_CONNECTING_IP'] = '';
            $_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.1, 198.51.100.42, 10.0.0.5';
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';

            TestSuiteRunner::assertTrue(scholarlocal_is_trusted_proxy(), 'Private proxy IP should be trusted.');
            TestSuiteRunner::assertSame('198.51.100.42', scholarlocal_client_ip(), 'Should pick rightmost public IP in X-Forwarded-For.');
            TestSuiteRunner::assertTrue(scholarlocal_is_https(), 'Should honor X-Forwarded-Proto behind trusted proxy.');

            // Cloudflare edge header takes precedence behind trusted proxy
            $_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.77';
            TestSuiteRunner::assertSame('198.51.100.77', scholarlocal_client_ip(), 'Should trust CF-Connecting-IP behind trusted proxy.');
        } finally {
            $_SERVER = $backup;
        }
    });

    $runner->test('safe_redirect_path blocks open redirects and control chars', static function (): void {
        TestSuiteRunner::assertSame('browse.php?q=tfidf', safe_redirect_path('/browse.php?q=tfidf'));
        TestSuiteRunner::assertSame('study.php?id=1', safe_redirect_path('study.php?id=1'));
        TestSuiteRunner::assertSame('index.php', safe_redirect_path('https://evil.example/phish'));
        TestSuiteRunner::assertSame('index.php', safe_redirect_path('//evil.example/phish'));
        TestSuiteRunner::assertSame('index.php', safe_redirect_path('\\\\evil.example\\share'));
        TestSuiteRunner::assertSame('index.php', safe_redirect_path("browse.php\r\nSet-Cookie: a=1"));
        TestSuiteRunner::assertSame('login.php', safe_redirect_path('', 'login.php'));
    });

    $runner->test('role_label, format_full_name, and mask_email format cleanly', static function (): void {
        TestSuiteRunner::assertSame('Super Admin', role_label('super_admin'));
        TestSuiteRunner::assertSame('Librarian', role_label('admin'));
        TestSuiteRunner::assertSame('Faculty', role_label('faculty'));
        TestSuiteRunner::assertSame('Student', role_label('student'));

        TestSuiteRunner::assertSame('Juan M. Dela Cruz', format_full_name(' Juan ', 'M.', ' Dela Cruz '));
        TestSuiteRunner::assertSame('Angela Reyes', format_full_name('Angela', '', 'Reyes'));

        TestSuiteRunner::assertSame('ju***********@iskolarngbayan.pup.edu.ph', mask_email('juan.delacruz@iskolarngbayan.pup.edu.ph'));
        TestSuiteRunner::assertSame('***', mask_email('invalid-email'));
    });

    $runner->test('CSRF token generation, verification, and rotation', static function (): void {
        $token = csrf_token();
        TestSuiteRunner::assertSame(64, strlen($token), 'CSRF token should be 64 hex chars.');
        TestSuiteRunner::assertTrue(verify_csrf($token), 'Valid CSRF token should pass.');
        TestSuiteRunner::assertFalse(verify_csrf('invalid-token'), 'Invalid CSRF token should fail.');
        TestSuiteRunner::assertFalse(verify_csrf(null), 'Null CSRF token should fail.');

        $rotated = rotate_csrf_token();
        TestSuiteRunner::assertFalse($rotated === $token, 'Rotated CSRF token should differ from previous token.');
        TestSuiteRunner::assertFalse(verify_csrf($token), 'Previous CSRF token should fail after rotation.');
        TestSuiteRunner::assertTrue(verify_csrf($rotated), 'Rotated CSRF token should pass.');
    });

    $runner->test('PDF viewer HMAC token validates user, study, signature, and expiry', static function (): void {
        $token = create_pdf_viewer_token(42, 7);
        TestSuiteRunner::assertTrue(verify_pdf_viewer_token(42, 7, $token), 'Valid viewer token should pass.');
        TestSuiteRunner::assertFalse(verify_pdf_viewer_token(99, 7, $token), 'Wrong user ID should fail.');
        TestSuiteRunner::assertFalse(verify_pdf_viewer_token(42, 8, $token), 'Wrong study ID should fail.');
        TestSuiteRunner::assertFalse(verify_pdf_viewer_token(42, 7, $token . 'a'), 'Tampered token should fail.');

        // Expired token
        $expiredExp = time() - 10;
        $expiredSig = hash_hmac('sha256', "42|7|{$expiredExp}", (string) $_SESSION['_pdf_view_secret']);
        TestSuiteRunner::assertFalse(verify_pdf_viewer_token(42, 7, "{$expiredExp}.{$expiredSig}"), 'Expired token should fail.');
    });

    $runner->test('OTP delivery target and verification lifecycle (success, wrong, replay, lockout, expiry)', static function (): void {
        // Delivery target selection
        TestSuiteRunner::assertSame(
            'backup@gmail.com',
            get_otp_delivery_email([
                'email' => 'student@iskolarngbayan.pup.edu.ph',
                'secondary_email' => 'backup@gmail.com',
                'secondary_email_verified' => 1,
            ]),
            'Verified secondary email should be preferred for recovery OTP.'
        );
        TestSuiteRunner::assertSame(
            'student@iskolarngbayan.pup.edu.ph',
            get_otp_delivery_email([
                'email' => 'student@iskolarngbayan.pup.edu.ph',
                'secondary_email' => 'unverified@gmail.com',
                'secondary_email_verified' => 0,
            ]),
            'Unverified secondary email must not be used.'
        );

        $pdo = get_db();
        $email = 'otp.ci.' . bin2hex(random_bytes(4)) . '@iskolarngbayan.pup.edu.ph';
        $studentId = '2026-CI-' . bin2hex(random_bytes(3));
        $code = '482913';

        $pdo->prepare(
            "INSERT INTO users (first_name, middle_name, last_name, full_name, student_id, program, email, password_hash, role, account_status, email_verified, verify_code_hash, verify_expires_at, verify_sent_at, verify_attempts, otp_purpose)
             VALUES ('Test', '', 'Student', 'Test Student', ?, 'DIT', ?, ?, 'student', 'pending', 0, ?, ?, ?, 0, 'verify_email')"
        )->execute([
            $studentId,
            $email,
            password_hash('SecretPass123!', PASSWORD_BCRYPT),
            password_hash($code, PASSWORD_BCRYPT),
            time() + 300,
            time(),
        ]);
        $userId = (int) $pdo->lastInsertId();

        // Wrong purpose rejected
        TestSuiteRunner::assertSame('expired', verify_user_otp($pdo, $userId, $code, 'password_reset'));
        // Wrong code increments attempts
        TestSuiteRunner::assertSame('wrong', verify_user_otp($pdo, $userId, '000000', 'verify_email'));
        // Valid code activates account and consumes hash
        TestSuiteRunner::assertSame('ok', check_verification_code($pdo, $userId, $code));
        // Replay of consumed OTP fails
        TestSuiteRunner::assertSame('expired', verify_user_otp($pdo, $userId, $code, 'verify_email'));

        $row = $pdo->query("SELECT account_status, email_verified FROM users WHERE id = {$userId}")->fetch();
        TestSuiteRunner::assertSame('active', (string) ($row['account_status'] ?? ''));
        TestSuiteRunner::assertSame(1, (int) ($row['email_verified'] ?? 0));

        // Lockout at VERIFY_MAX_ATTEMPTS
        $pdo->prepare(
            'UPDATE users SET verify_code_hash = ?, verify_expires_at = ?, verify_attempts = ?, otp_purpose = ? WHERE id = ?'
        )->execute([password_hash('111222', PASSWORD_BCRYPT), time() + 300, VERIFY_MAX_ATTEMPTS, 'password_reset', $userId]);
        TestSuiteRunner::assertSame('locked', verify_user_otp($pdo, $userId, '111222', 'password_reset'));

        // Expired OTP rejected
        $pdo->prepare(
            'UPDATE users SET verify_code_hash = ?, verify_expires_at = ?, verify_attempts = 0, otp_purpose = ? WHERE id = ?'
        )->execute([password_hash('111222', PASSWORD_BCRYPT), time() - 5, 'password_reset', $userId]);
        TestSuiteRunner::assertSame('expired', verify_user_otp($pdo, $userId, '111222', 'password_reset'));

        // Suspended account rejected
        $pdo->prepare(
            "UPDATE users SET account_status = 'suspended', verify_code_hash = ?, verify_expires_at = ?, verify_attempts = 0, otp_purpose = ? WHERE id = ?"
        )->execute([password_hash('111222', PASSWORD_BCRYPT), time() + 300, 'password_reset', $userId]);
        TestSuiteRunner::assertSame('suspended', verify_user_otp($pdo, $userId, '111222', 'password_reset'));

        // Cleanup test row
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
    });
}
