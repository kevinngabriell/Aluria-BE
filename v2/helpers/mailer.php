<?php

// SMTP sender, same implementation as Raki (raki_api/notification/email.php), without its HTTP endpoint.
// Only internal callers use it, with fixed content built on the server.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../../vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailException;

/**
 * @return array{success: bool, error?: string}
 */
function sendEmail(string $to, string $subject, string $body, string $altBody = ''): array {
    $mail = new PHPMailer(true);

    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS; // SSL, port 465
        $mail->Port       = SMTP_PORT;
        $mail->CharSet    = 'UTF-8';
        // A slow SMTP server must not hold a PHP-FPM worker for minutes (PHPMailer default is 300 s, R2-BE-43).
        $mail->Timeout    = 10;

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($to);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $body;
        $mail->AltBody = $altBody ?: strip_tags($body);

        $mail->send();
        return ['success' => true];
    } catch (MailException $e) {
        return ['success' => false, 'error' => $mail->ErrorInfo];
    }
}
