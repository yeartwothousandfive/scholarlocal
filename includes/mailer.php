<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$localMailConfig = dirname(__DIR__) . '/config/mail.local.php';
if (is_file($localMailConfig)) {
    require_once $localMailConfig;
}

/**
 * Resolves SMTP configuration from environment variables (Render/Docker)
 * with optional fallback to local config/mail.local.php constants.
 *
 * @return array{
 *   host: string,
 *   port: int,
 *   encryption: string,
 *   username: string,
 *   password: string,
 *   from_address: string,
 *   from_name: string
 * }
 */
function get_mail_config(): array
{
    $env = static function (string $primary, string $alias = '', string $constName = '', string $default = ''): string {
        $v = getenv($primary);
        if ($v !== false && trim($v) !== '') {
            return trim($v);
        }
        if ($alias !== '') {
            $a = getenv($alias);
            if ($a !== false && trim($a) !== '') {
                return trim($a);
            }
        }
        if ($constName !== '' && defined($constName)) {
            return trim((string) constant($constName));
        }
        return $default;
    };

    $host = $env('MAIL_HOST', 'SCHOLARLOCAL_MAIL_HOST', 'MAIL_HOST', '');
    $portRaw = $env('MAIL_PORT', 'SCHOLARLOCAL_MAIL_PORT', 'MAIL_PORT', '587');
    $port = (int) $portRaw;
    if ($port <= 0) {
        $port = 587;
    }
    $encryption = strtolower($env('MAIL_ENCRYPTION', 'SCHOLARLOCAL_MAIL_ENCRYPTION', 'MAIL_ENCRYPTION', $port === 465 ? 'ssl' : 'tls'));
    $username = $env('MAIL_USERNAME', 'SCHOLARLOCAL_MAIL_USERNAME', 'MAIL_USERNAME', '');
    $password = $env('MAIL_PASSWORD', 'SCHOLARLOCAL_MAIL_PASSWORD', 'MAIL_PASSWORD', '');
    $fromAddress = $env('MAIL_FROM_ADDRESS', 'SCHOLARLOCAL_MAIL_FROM_ADDRESS', 'MAIL_FROM_ADDRESS', $username);
    $fromName = $env('MAIL_FROM_NAME', 'SCHOLARLOCAL_MAIL_FROM_NAME', 'MAIL_FROM_NAME', 'ScholarLocal');

    return [
        'host'         => $host,
        'port'         => $port,
        'encryption'   => $encryption,
        'username'     => $username,
        'password'     => $password,
        'from_address' => $fromAddress,
        'from_name'    => $fromName,
    ];
}

/**
 * Returns true when minimum SMTP credentials are present.
 */
function is_mailer_configured(): bool
{
    $cfg = get_mail_config();
    return $cfg['host'] !== ''
        && $cfg['username'] !== ''
        && $cfg['password'] !== ''
        && $cfg['from_address'] !== '';
}

function sendVerificationEmail(
    string $recipientEmail,
    string $recipientName,
    string $verificationCode
): bool {
    if (!is_mailer_configured()) {
        error_log('ScholarLocal email error: SMTP environment variables (MAIL_HOST, MAIL_USERNAME, MAIL_PASSWORD) are not configured.');
        return false;
    }

    $cfg = get_mail_config();
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->CharSet   = 'UTF-8';
        $mail->Timeout   = 12;
        $mail->Host      = $cfg['host'];
        $mail->SMTPAuth  = true;
        $mail->Username  = $cfg['username'];
        $mail->Password  = $cfg['password'];
        $mail->Port      = $cfg['port'];

        if ($cfg['encryption'] === 'ssl' || $cfg['encryption'] === 'smtps') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($cfg['encryption'] === 'none') {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        } else {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->setFrom($cfg['from_address'], $cfg['from_name']);
        $mail->addAddress($recipientEmail, $recipientName);

        $safeName = htmlspecialchars($recipientName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeCode = htmlspecialchars($verificationCode, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $mail->isHTML(true);
        $mail->Subject = 'Your ScholarLocal Verification Code';
        $mail->Body = '
            <div style="font-family:Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#1d1d20;border:1px solid #e6dfd1;border-top:4px solid #800000;border-radius:8px;">
                <h2 style="margin:0 0 12px;color:#800000;">Verify your ScholarLocal account</h2>
                <p>Hello ' . $safeName . ',</p>
                <p>Use the 6-digit verification code below to activate your PUP Institute of Technology repository account:</p>
                <p style="font-size:32px;font-weight:700;letter-spacing:8px;color:#800000;background:#fdfbf6;padding:16px;text-align:center;border-radius:6px;border:1px solid #e6dfd1;">' . $safeCode . '</p>
                <p>This code expires in 10 minutes. Never share this code with anyone.</p>
                <p style="font-size:12px;color:#6b6b76;">If you did not create this account, you can safely ignore this email.</p>
            </div>
        ';
        $mail->AltBody = "Your ScholarLocal verification code is: {$verificationCode}. It expires in 10 minutes.";

        return $mail->send();
    } catch (Exception $e) {
        error_log('ScholarLocal email error: ' . ($mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage()));
        return false;
    }
}