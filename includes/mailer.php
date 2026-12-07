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
        return isset($local[$localKey]) ? trim((string) $local[$localKey]) : $default;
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
 * Check if either the HTTPS webhook or SMTP transport is configured.
 */
function is_mailer_configured(): bool
{
    $cfg = get_mailer_config();

    if ($cfg['webhook_url'] !== '' && $cfg['webhook_secret'] !== '') {
        return true;
    }

    return $cfg['host'] !== ''
        && $cfg['username'] !== ''
        && $cfg['password'] !== ''
        && $cfg['from_address'] !== '';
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

    $payload = [
        'secret'   => $cfg['webhook_secret'],
        'to'       => $toEmail,
        'subject'  => $subject,
        'html'     => $htmlBody,
        'text'     => $textBody !== '' ? $textBody : strip_tags($htmlBody),
        'fromName' => $cfg['from_name'],
    ];

    $ch = curl_init($cfg['webhook_url']);
    if ($ch === false) {
        error_log('ScholarLocal Mail Webhook error: failed to initialize cURL.');
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 12,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $response = curl_exec($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    $decoded = is_string($response) ? json_decode($response, true) : null;
    if ($response === false || $status < 200 || $status >= 300 || empty($decoded['ok'])) {
        error_log("ScholarLocal Mail Webhook error (HTTP {$status}): " . ($curlErr ?: (string) $response));
        return false;
    }

    return true;
}

/**
 * Send an email using the HTTPS webhook if configured, otherwise PHPMailer SMTP.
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
        return send_via_gmail_webhook($toEmail, $subject, $htmlBody, $textBody);
    }

    if (!is_mailer_configured() || !class_exists(PHPMailer::class)) {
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