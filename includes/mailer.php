<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as MailerException;
use PHPMailer\PHPMailer\PHPMailer;

$autoloadPath = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoloadPath)) {
    require_once $autoloadPath;
}

/**
 * Load mail settings from environment variables with optional local file fallback.
 * Supports both array-returning `config/mail.local.php` and legacy `define('MAIL_*', ...)` constants.
 */
function get_mailer_config(): array
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $local = [];
    $localPath = __DIR__ . '/../config/mail.local.php';
    if (is_file($localPath)) {
        $loaded = require $localPath;
        if (is_array($loaded)) {
            $local = $loaded;
        }
    }

    $envOrLocal = static function (string $envKey, string $localKey, string $default = '') use ($local): string {
        $envVal = getenv($envKey);
        if ($envVal !== false && trim((string) $envVal) !== '') {
            return trim((string) $envVal);
        }
        if (isset($local[$localKey]) && trim((string) $local[$localKey]) !== '') {
            return trim((string) $local[$localKey]);
        }
        if (defined($envKey)) {
            $constVal = trim((string) constant($envKey));
            if ($constVal !== '') {
                return $constVal;
            }
        }
        return $default;
    };

    $cached = [
        'webhook_url'    => $envOrLocal('MAIL_WEBHOOK_URL', 'webhook_url'),
        'webhook_secret' => $envOrLocal('MAIL_WEBHOOK_SECRET', 'webhook_secret'),
        'host'           => $envOrLocal('MAIL_HOST', 'host'),
        'port'           => (int) $envOrLocal('MAIL_PORT', 'port', '587'),
        'encryption'     => strtolower($envOrLocal('MAIL_ENCRYPTION', 'encryption', 'tls')),
        'username'       => $envOrLocal('MAIL_USERNAME', 'username'),
        'password'       => $envOrLocal('MAIL_PASSWORD', 'password'),
        'from_address'   => $envOrLocal('MAIL_FROM_ADDRESS', 'from_address'),
        'from_name'      => $envOrLocal('MAIL_FROM_NAME', 'from_name', 'ScholarLocal'),
    ];

    return $cached;
}

/**
 * Returns the active mail transport: 'webhook', 'smtp', or 'none'.
 */
function get_mailer_transport(): string
{
    $cfg = get_mailer_config();

    if ($cfg['webhook_url'] !== '' && $cfg['webhook_secret'] !== '') {
        return 'webhook';
    }

    if (
        $cfg['host'] !== ''
        && $cfg['username'] !== ''
        && $cfg['password'] !== ''
        && $cfg['from_address'] !== ''
    ) {
        return 'smtp';
    }

    return 'none';
}

/**
 * Check if SMTP credentials are configured.
 */
function is_smtp_configured(): bool
{
    $cfg = get_mailer_config();
    return $cfg['host'] !== ''
        && $cfg['username'] !== ''
        && $cfg['password'] !== ''
        && $cfg['from_address'] !== '';
}

/**
 * Check if either the HTTPS webhook or SMTP transport is configured.
 */
function is_mailer_configured(): bool
{
    return get_mailer_transport() !== 'none';
}

/**
 * Send email over HTTPS via Google Apps Script Web App (bypasses Render SMTP port blocks).
 */
function send_via_gmail_webhook(
    string $toEmail,
    string $subject,
    string $htmlBody,
    string $textBody = ''
): bool {
    $cfg = get_mailer_config();
    if ($cfg['webhook_url'] === '' || $cfg['webhook_secret'] === '') {
        return false;
    }

    // Require HTTPS for webhook transport so webhook_secret and OTP codes never travel in cleartext
    if (!str_starts_with(strtolower($cfg['webhook_url']), 'https://')) {
        error_log('ScholarLocal Mail Webhook error: webhook_url must use https://.');
        return false;
    }

    $toEmail = trim(preg_replace('/[\r\n]+/', '', $toEmail) ?? '');
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        error_log('ScholarLocal Mail Webhook error: invalid recipient email.');
        return false;
    }
    $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? '');
    $fromName = trim(preg_replace('/[\r\n]+/', ' ', (string) $cfg['from_name']) ?? 'ScholarLocal');

    $payload = [
        'secret'   => $cfg['webhook_secret'],
        'to'       => $toEmail,
        'subject'  => $subject,
        'html'     => $htmlBody,
        'text'     => $textBody !== '' ? $textBody : strip_tags($htmlBody),
        'fromName' => $fromName,
    ];

    $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($jsonPayload === false) {
        error_log('ScholarLocal Mail Webhook error: failed to encode JSON payload.');
        return false;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($cfg['webhook_url']);
        if ($ch === false) {
            error_log('ScholarLocal Mail Webhook error: failed to initialize cURL.');
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST            => true,
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_FOLLOWLOCATION  => true,
            CURLOPT_MAXREDIRS       => 3,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_TIMEOUT         => 12,
            CURLOPT_HTTPHEADER      => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS      => $jsonPayload,
        ]);

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $decoded = is_string($response) ? json_decode($response, true) : null;
        if ($response === false || $status < 200 || $status >= 300 || empty($decoded['ok'])) {
            $errSnippet = $curlErr ?: substr((string) $response, 0, 200);
            error_log("ScholarLocal Mail Webhook error (HTTP {$status}): " . $errSnippet);
            return false;
        }

        return true;
    }

    // Fallback using PHP stream context if cURL extension is unavailable
    $context = stream_context_create([
        'http' => [
            'method'          => 'POST',
            'header'          => "Content-Type: application/json\r\nAccept: application/json\r\n",
            'content'         => $jsonPayload,
            'timeout'         => 12,
            'ignore_errors'   => true,
            'follow_location' => 1,
            'max_redirects'   => 3,
        ],
        'ssl' => [
            'verify_peer'      => true,
            'verify_peer_name' => true,
        ],
    ]);
    $response = @file_get_contents($cfg['webhook_url'], false, $context);
    $statusLine = (string) ($http_response_header[0] ?? '');
    $httpOk = (bool) preg_match('/\s2\d\d\b/', $statusLine);
    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($response === false || !$httpOk || empty($decoded['ok'])) {
        error_log('ScholarLocal Mail Webhook stream error: ' . (is_string($response) ? substr($response, 0, 200) : 'request failed'));
        return false;
    }

    return true;
}

/**
 * Send an email using the HTTPS webhook if configured, falling back to PHPMailer SMTP.
 */
function send_mail(
    string $toEmail,
    string $subject,
    string $htmlBody,
    string $textBody = '',
    string $toName = ''
): bool {
    $cfg = get_mailer_config();

    if ($cfg['webhook_url'] !== '' && $cfg['webhook_secret'] !== '') {
        if (send_via_gmail_webhook($toEmail, $subject, $htmlBody, $textBody)) {
            return true;
        }
        if (!is_smtp_configured()) {
            return false;
        }
        error_log('ScholarLocal Mailer: webhook delivery failed, falling back to SMTP.');
    }

    if (!is_smtp_configured() || !class_exists(PHPMailer::class)) {
        error_log('ScholarLocal Mailer error: mailer not configured or PHPMailer missing.');
        return false;
    }

    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = $cfg['host'];
        $mail->SMTPAuth   = true;
        $mail->Username   = $cfg['username'];
        $mail->Password   = $cfg['password'];
        $mail->Port       = $cfg['port'];
        $mail->Timeout    = 12;
        $mail->CharSet    = 'UTF-8';

        if ($cfg['encryption'] === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($cfg['encryption'] === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->setFrom($cfg['from_address'], $cfg['from_name']);
        $mail->addAddress($toEmail, $toName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $htmlBody;
        $mail->AltBody = $textBody !== '' ? $textBody : strip_tags($htmlBody);

        return $mail->send();
    } catch (MailerException $e) {
        error_log('ScholarLocal SMTP error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Sends a branded 6-digit OTP email tailored to the security action being performed.
 */
function send_otp_email(string $toEmail, string $fullName, string $code, string $purpose = 'verify_email'): bool
{
    $copy = match ($purpose) {
        'password_reset' => [
            'subject' => "{$code} is your ScholarLocal password reset code",
            'heading' => 'Reset your ScholarLocal password',
            'intro'   => 'Use the 6-digit security code below to reset your ScholarLocal account password:',
            'footer'  => 'If you did not request a password reset, please ignore this email and secure your account.',
        ],
        'change_password' => [
            'subject' => "{$code} is your ScholarLocal password change code",
            'heading' => 'Confirm your password change',
            'intro'   => 'Use the 6-digit security code below in Account Settings to authorize your password update:',
            'footer'  => 'If you did not request this password change, do not share this code and contact the repository office.',
        ],
        'secondary_email' => [
            'subject' => "{$code} is your ScholarLocal recovery email code",
            'heading' => 'Verify your secondary recovery email',
            'intro'   => 'Use the 6-digit verification code below to link this address as your ScholarLocal recovery email (for OTP codes and password recovery only):',
            'footer'  => 'Note: Secondary emails cannot be used to sign in. Only your PUP institutional email is used for login.',
        ],
        'remove_secondary_email' => [
            'subject' => "{$code} is your ScholarLocal security verification code",
            'heading' => 'Confirm recovery email removal',
            'intro'   => 'Use the 6-digit verification code below in Account Settings to confirm removing your secondary recovery email:',
            'footer'  => 'If you did not request this change, please secure your account immediately.',
        ],
        default => [
            'subject' => "{$code} is your ScholarLocal verification code",
            'heading' => 'Verify your ScholarLocal email',
            'intro'   => 'Use the 6-digit verification code below to activate your ScholarLocal research repository account:',
            'footer'  => 'If you did not create a ScholarLocal account, you may safely ignore this email.',
        ],
    };

    $safeName = htmlspecialchars($fullName !== '' ? $fullName : 'Iskolar', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeHeading = htmlspecialchars($copy['heading'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeIntro = htmlspecialchars($copy['intro'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeFooter = htmlspecialchars($copy['footer'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    $htmlBody = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:24px;background:#fdfbf6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1d1d20;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #e6dfd1;border-top:4px solid #800000;border-radius:10px;">
    <tr>
      <td style="padding:28px 28px 20px;">
        <p style="margin:0 0 6px;font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#800000;">PUP Institute of Technology</p>
        <h1 style="margin:0 0 14px;font-size:22px;color:#1d1d20;">{$safeHeading}</h1>
        <p style="margin:0 0 18px;font-size:15px;line-height:1.55;color:#4a4a52;">
          Hello {$safeName},<br><br>
          {$safeIntro}
        </p>
        <div style="margin:20px 0;padding:18px 20px;background:#fdf6e9;border:1px solid #ecd08a;border-radius:8px;text-align:center;">
          <span style="font-size:32px;font-weight:700;letter-spacing:8px;color:#800000;font-family:'Courier New',monospace;">{$safeCode}</span>
        </div>
        <p style="margin:0 0 10px;font-size:13px;line-height:1.5;color:#5d5d66;">
          This code expires in <strong>10 minutes</strong>. {$safeFooter}
        </p>
      </td>
    </tr>
    <tr>
      <td style="padding:14px 28px;background:#faf7f0;border-top:1px solid #eee7d9;font-size:12px;color:#6e6e78;border-radius:0 0 10px 10px;">
        ScholarLocal &middot; PUP Institute of Technology Research Repository
      </td>
    </tr>
  </table>
</body>
</html>
HTML;

    $textBody = "Hello {$fullName},\n\n"
        . "{$copy['intro']}\n\n"
        . "Code: {$code}\n\n"
        . "This code expires in 10 minutes.\n"
        . "{$copy['footer']}\n\n"
        . "ScholarLocal - PUP Institute of Technology Research Repository";

    return send_mail($toEmail, $copy['subject'], $htmlBody, $textBody, $fullName);
}

/**
 * Sends a branded 6-digit OTP verification email for ScholarLocal account activation.
 */
function send_verification_email(string $toEmail, string $fullName, string $code): bool
{
    return send_otp_email($toEmail, $fullName, $code, 'verify_email');
}

/**
 * Backward-compatible alias for send_verification_email().
 */
function sendVerificationEmail(string $toEmail, string $fullName, string $code): bool
{
    return send_verification_email($toEmail, $fullName, $code);
}