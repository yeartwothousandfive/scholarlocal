<?php
declare(strict_types=1);

/**
 * Local Mail Configuration Template for ScholarLocal
 *
 * For Render / Docker / production deployments, configure mail via environment
 * variables instead of committing secrets:
 *
 * Option A (Recommended on Render - HTTPS Webhook via Google Apps Script):
 *   MAIL_WEBHOOK_URL     (Apps Script Web App URL)
 *   MAIL_WEBHOOK_SECRET  (Shared secret validated by Apps Script)
 *   MAIL_FROM_NAME       (Sender display name, default: ScholarLocal)
 *
 * Option B (Direct SMTP via PHPMailer):
 *   MAIL_HOST            (e.g. smtp.gmail.com)
 *   MAIL_PORT            (e.g. 587 for STARTTLS or 465 for SMTPS)
 *   MAIL_ENCRYPTION      (tls | ssl | none; defaults to tls)
 *   MAIL_USERNAME        (SMTP account username / email)
 *   MAIL_PASSWORD        (SMTP app password)
 *   MAIL_FROM_ADDRESS    (Sender email address)
 *   MAIL_FROM_NAME       (Sender display name, default: ScholarLocal)
 *
 * For local XAMPP / Laragon testing without environment variables, copy this
 * file to `config/mail.local.php` (gitignored) and fill in your credentials.
 */

return [
    'webhook_url'    => '',
    'webhook_secret' => '',
    'host'           => 'smtp.gmail.com',
    'port'           => 587,
    'encryption'     => 'tls',
    'username'       => 'your-email@gmail.com',
    'password'       => 'your-16-char-app-password',
    'from_address'   => 'your-email@gmail.com',
    'from_name'      => 'ScholarLocal',
];