<?php
declare(strict_types=1);

/**
 * Local SMTP Mail Configuration Template for ScholarLocal
 *
 * For Render / Docker / production deployments, configure SMTP via environment
 * variables instead of committing secrets:
 *   MAIL_HOST          (e.g. smtp.gmail.com)
 *   MAIL_PORT          (e.g. 587 for STARTTLS or 465 for SMTPS)
 *   MAIL_ENCRYPTION    (tls | ssl | none; defaults to tls)
 *   MAIL_USERNAME      (SMTP account username / email)
 *   MAIL_PASSWORD      (SMTP app password)
 *   MAIL_FROM_ADDRESS  (Sender email address)
 *   MAIL_FROM_NAME     (Sender display name, default: ScholarLocal)
 *
 * For local XAMPP / Laragon testing without environment variables, copy this
 * file to `config/mail.local.php` (gitignored) and fill in your credentials.
 */

define('MAIL_HOST', 'smtp.gmail.com');
define('MAIL_PORT', 587);
define('MAIL_ENCRYPTION', 'tls');
define('MAIL_USERNAME', 'your-email@gmail.com');
define('MAIL_PASSWORD', 'your-16-char-app-password');
define('MAIL_FROM_ADDRESS', 'your-email@gmail.com');
define('MAIL_FROM_NAME', 'ScholarLocal');