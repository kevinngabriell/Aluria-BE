<?php

// Email ownership check (BE-CORE-06). A user must enter a 6-digit code sent to their email
// before login, owner checkout or the free trial is allowed. Codes live in otp_codes with
// purpose = 'verify_email', identifier = email.
require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/mailer.php';

// True while the account has not proven ownership of its email yet.
function emailVerificationPending(array $user_row): bool {
    return empty($user_row['email_verified_at']);
}

function countRecentEmailVerificationCodes($conn, string $email): int {
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS cnt FROM " . CORE_SCHEMA . ".otp_codes
         WHERE identifier = ? AND purpose = 'verify_email'
           AND created_at > DATE_SUB(NOW(), INTERVAL 60 MINUTE)"
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $cnt = (int)($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    $stmt->close();
    return $cnt;
}

// Invalidates older unused codes for this email, stores a new one and emails it.
// Returns false only when the mail could not be sent; the caller decides what to tell the user.
function issueEmailVerificationCode($conn, string $email, string $language, string $ip): bool {
    $now = date('Y-m-d H:i:s');

    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".otp_codes SET used_at = ?
         WHERE identifier = ? AND purpose = 'verify_email' AND used_at IS NULL"
    );
    $stmt->bind_param('ss', $now, $email);
    $stmt->execute();
    $stmt->close();

    $otp_id    = 'otp_' . bin2hex(random_bytes(10));
    $otp_code  = generateOtpCode();
    $otp_hash  = hash_hmac('sha256', $otp_code, OTP_PEPPER);
    $expire_at = date('Y-m-d H:i:s', strtotime('+10 minutes'));

    $stmt = $conn->prepare(
        "INSERT INTO " . CORE_SCHEMA . ".otp_codes (otp_id, identifier, otp_hash, purpose, expire_at, ip_address, created_at)
         VALUES (?, ?, ?, 'verify_email', ?, ?, ?)"
    );
    $stmt->bind_param('ssssss', $otp_id, $email, $otp_hash, $expire_at, $ip, $now);
    $stmt->execute();
    $stmt->close();

    // Dev default OTP (see helpers/otp.php): nothing to deliver.
    if (devDefaultOtp() !== null) {
        return true;
    }

    if ($language === 'en') {
        $subject = 'Your Aluria email verification code';
        $body    = "Your Aluria email verification code is: <b>{$otp_code}</b><br><br>"
                 . "This code expires in 10 minutes. If you didn't create an Aluria account, you can ignore this email.";
    } else {
        $subject = 'Kode verifikasi email Aluria';
        $body    = "Kode verifikasi email Aluria Anda: <b>{$otp_code}</b><br><br>"
                 . "Kode ini berlaku 10 menit. Jika Anda tidak merasa membuat akun Aluria, abaikan email ini.";
    }

    $result = sendEmail($email, $subject, $body);
    if (!$result['success']) {
        error_log('Email verification send failed for ' . $email . ': ' . ($result['error'] ?? 'unknown'));
        return false;
    }
    return true;
}
