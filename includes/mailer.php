
<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/mail.local.php';

function sendVerificationEmail(
    string $recipientEmail,
    string $recipientName,
    string $verificationCode
): bool {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = MAIL_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = MAIL_USERNAME;
        $mail->Password   = MAIL_PASSWORD;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = MAIL_PORT;

        $mail->setFrom(MAIL_FROM_ADDRESS, MAIL_FROM_NAME);
        $mail->addAddress($recipientEmail, $recipientName);

        $mail->isHTML(true);
        $mail->Subject = 'Your ScholarLocal Verification Code';

        $mail->Body = '
            <div style="font-family:Arial,sans-serif;padding:20px;">
                <h2>Welcome to ScholarLocal!</h2>
                <p>Hello ' . htmlspecialchars($recipientName, ENT_QUOTES, 'UTF-8') . ',</p>
                <p>Use the verification code below to activate your account:</p>
                <h1 style="letter-spacing:8px;">' . htmlspecialchars($verificationCode, ENT_QUOTES, 'UTF-8') . '</h1>
                <p>This code expires in 10 minutes.</p>
                <p>If you did not create this account, you can ignore this email.</p>
            </div>
        ';

        $mail->AltBody = "Your ScholarLocal verification code is: "
            . $verificationCode . ". It expires in 10 minutes.";

        return $mail->send();

    } catch (Exception $e) {
        error_log('ScholarLocal email error: ' . $mail->ErrorInfo);
        return false;
    }
}
