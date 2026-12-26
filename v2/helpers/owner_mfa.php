<?php
// Second factor for the Business Owner at password login (D16).
//
// Flow: login with the right password for a Business Owner answers mfa_required with a challenge id
// (the otp_codes.otp_id, purpose 'login_mfa'). The code goes to the owner's WhatsApp, or to email when
// WhatsApp fails. auth/verify-login-otp.php takes challenge id + code and starts the session.
// Nothing is signed in before the code is checked. The code is single-use, expires after 10 minutes,
// and locks after 5 wrong guesses (helpers/otp.php, helpers/otp_guard.php).

require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/mailer.php';

const OWNER_MFA_PURPOSE         = 'login_mfa';
const OWNER_MFA_TTL_SECONDS     = 600;
const OWNER_MFA_ROLE_NAME       = 'Business Owner';

/** True for the owner role that must pass the OTP step. */
function isOwnerMfaRole(?string $role_name): bool {
    return $role_name !== null && strcasecmp(trim($role_name), OWNER_MFA_ROLE_NAME) === 0;
}

/**
 * Creates the challenge and delivers the code. Returns ['challenge_id', 'channel', 'expires_in'],
 * or null when no channel accepted the message (fail closed: nobody gets a session then).
 * $senders lets tests replace the real senders.
 *
 * @param ?array{whatsapp: callable(string,string): bool, email: callable(string,string,string): bool} $senders
 */
function startOwnerMfaChallenge($conn, array $user_row, string $ip, ?array $senders = null): ?array {
    $user_id = (string)$user_row['user_id'];
    $phone   = trim((string)($user_row['phone_number'] ?? ''));
    $email   = trim((string)($user_row['email'] ?? ''));
    $target  = $phone !== '' ? normalizeIndonesianPhone($phone) : $email;

    $issued = issueOtpRecord($conn, $user_id, OWNER_MFA_PURPOSE, $ip, $target);
    $code   = $issued['code'];

    // Dev default OTP (helpers/otp.php): nothing is delivered, the fixed code is accepted as-is.
    if (devDefaultOtp() !== null) {
        return ['challenge_id' => $issued['otp_id'], 'channel' => 'dev', 'destination' => maskOtpDestination($phone, $email), 'expires_in' => OWNER_MFA_TTL_SECONDS];
    }

    $senders ??= [
        'whatsapp' => static function (string $chat_id, string $text): bool {
            $result = sendWhatsAppText($chat_id, $text);
            return (bool)($result['success'] ?? false);
        },
        'email' => static function (string $to, string $subject, string $body): bool {
            $result = sendEmail($to, $subject, $body);
            return (bool)($result['success'] ?? false);
        },
    ];

    $language = ($user_row['language'] ?? 'id') === 'en' ? 'en' : 'id';
    $channel  = null;

    if ($phone !== '') {
        $text = $language === 'en'
            ? "Your Aluria sign-in code is: {$code}\n\nThis code expires in 10 minutes. Never share it. If you did not try to sign in, change your password right away."
            : "Kode masuk Aluria Anda: {$code}\n\nKode ini berlaku 10 menit. Jangan bagikan kode ini. Jika Anda tidak sedang masuk, segera ganti password Anda.";
        if ($senders['whatsapp'](buildWhatsAppChatId($phone), $text)) {
            $channel = 'whatsapp';
        }
    }

    if ($channel === null && $email !== '') {
        if ($language === 'en') {
            $subject = 'Aluria: your sign-in code';
            $body    = "Your Aluria sign-in code is <b>{$code}</b>.<br><br>This code expires in 10 minutes. Never share it. If you did not try to sign in, change your password right away.";
        } else {
            $subject = 'Aluria: kode masuk Anda';
            $body    = "Kode masuk Aluria Anda: <b>{$code}</b><br><br>Kode ini berlaku 10 menit. Jangan bagikan kode ini. Jika Anda tidak sedang masuk, segera ganti password Anda.";
        }
        if ($senders['email']($email, $subject, $body)) {
            $channel = 'email';
        }
    }

    if ($channel === null) {
        return null;
    }
    $destination = $channel === 'whatsapp' ? maskOtpDestination($phone, '') : maskOtpDestination('', $email);
    return ['challenge_id' => $issued['otp_id'], 'channel' => $channel, 'destination' => $destination, 'expires_in' => OWNER_MFA_TTL_SECONDS];
}

/**
 * Tujuan kirim kode untuk ditampilkan ke user, disamarkan: nomor 0812****678, email t***2@aluria.com.
 * Isi salah satu: $phone (kanal WhatsApp) atau $email (kanal email).
 */
function maskOtpDestination(string $phone, string $email): string {
    if ($phone !== '') {
        $digits = preg_replace('/\D/', '', $phone);
        $len = strlen($digits);
        if ($len <= 7) {
            return str_repeat('*', $len);
        }
        return substr($digits, 0, 4) . str_repeat('*', $len - 7) . substr($digits, -3);
    }
    if ($email !== '' && str_contains($email, '@')) {
        [$local, $domain] = explode('@', $email, 2);
        $masked = strlen($local) <= 2 ? $local[0] . '***' : $local[0] . '***' . substr($local, -1);
        return $masked . '@' . $domain;
    }
    return '';
}

/** The account a challenge belongs to, or null when the challenge is unknown, used, or expired. */
function ownerMfaChallengeUserId($conn, string $challenge_id): ?string {
    $stmt = $conn->prepare(
        "SELECT identifier FROM " . CORE_SCHEMA . ".otp_codes
         WHERE otp_id = ? AND purpose = ? AND used_at IS NULL AND expire_at > NOW()
         LIMIT 1"
    );
    $purpose = OWNER_MFA_PURPOSE;
    $stmt->bind_param('ss', $challenge_id, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? (string)$row['identifier'] : null;
}
