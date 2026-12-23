<?php

require_once __DIR__ . '/otp_guard.php';

// 6-digit registration / reset codes.
//
// Dev/staging shortcut: when OTP_DEFAULT_CODE is set in .env (exactly 6 digits, e.g. 123456) every
// OTP is that code and no WhatsApp message is sent, so testers on aluria-dev.getmovira.com don't need
// a real phone. It is driven ONLY by the server's own .env — never by request data such as the Origin
// header, which a client could forge — so production stays safe as long as the variable is unset there.
function devDefaultOtp(): ?string {
    static $code = false;
    if ($code === false) {
        // Hard guard: never active in production, even if a stray OTP_DEFAULT_CODE sits in its .env
        // (config.php logs a warning for that case). Otherwise every OTP would be the same static code.
        if (APP_ENV === 'production') {
            $code = null;
        } else {
            $raw  = trim((string)($_ENV['OTP_DEFAULT_CODE'] ?? getenv('OTP_DEFAULT_CODE') ?: ''));
            $code = preg_match('/^[0-9]{6}$/', $raw) ? $raw : null;
        }
    }
    return $code;
}

function generateOtpCode(): string {
    return devDefaultOtp() ?? str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

// Canonical form of an Indonesian mobile number: digits only, national format (08...).
// "+62 812…", "62812…" and "0812…" all become "0812…", so the same phone always matches
// itself across send-otp and register. Call only after the phone has passed format validation.
function normalizeIndonesianPhone(string $raw): string {
    $digits = preg_replace('/[^0-9]/', '', $raw);
    if (str_starts_with($digits, '62')) {
        $digits = '0' . substr($digits, 2);
    }
    return $digits;
}

// Create a new OTP for (identifier, purpose) and return the plain code for delivery.
// Older unused codes for the same pair are invalidated so only the newest one works.
function issueOtp(mysqli $conn, string $identifier, string $purpose, string $ip): string {
    $now = date('Y-m-d H:i:s');

    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".otp_codes SET used_at = ?
         WHERE identifier = ? AND purpose = ? AND used_at IS NULL"
    );
    $stmt->bind_param('sss', $now, $identifier, $purpose);
    $stmt->execute();
    $stmt->close();

    $otp_id    = 'otp_' . bin2hex(random_bytes(10));
    $otp_code  = generateOtpCode();
    $otp_hash  = hash_hmac('sha256', $otp_code, OTP_PEPPER);
    $expire_at = date('Y-m-d H:i:s', strtotime('+10 minutes'));

    $stmt = $conn->prepare(
        "INSERT INTO " . CORE_SCHEMA . ".otp_codes (otp_id, identifier, otp_hash, purpose, expire_at, ip_address, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param('sssssss', $otp_id, $identifier, $otp_hash, $purpose, $expire_at, $ip, $now);
    $stmt->execute();
    $stmt->close();

    return $otp_code;
}

// Check a code against the newest unused, unexpired OTP for (identifier, purpose).
// Returns the otp_id when the code matches, otherwise null. Wrong guesses count toward
// the 5-attempt cap. The caller must call markOtpUsed() once the guarded action commits.
function verifyOtp(mysqli $conn, string $identifier, string $purpose, string $otp_code): ?string {
    $stmt = $conn->prepare(
        "SELECT otp_id, otp_hash, attempt_count
         FROM " . CORE_SCHEMA . ".otp_codes
         WHERE identifier = ? AND purpose = ? AND used_at IS NULL AND expire_at > NOW()
         ORDER BY created_at DESC
         LIMIT 1"
    );
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || (int)$row['attempt_count'] >= 5) {
        return null;
    }

    if (!hash_equals((string)$row['otp_hash'], hash_hmac('sha256', $otp_code, OTP_PEPPER))) {
        $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".otp_codes SET attempt_count = attempt_count + 1 WHERE otp_id = ?");
        $stmt->bind_param('s', $row['otp_id']);
        $stmt->execute();
        $stmt->close();
        return null;
    }

    return $row['otp_id'];
}


/**
 * Outcome of verifyAndConsumeOtp(). Each caller maps it to its own message and error code
 * (e.g. REG_004/REG_005 for registration, PWD_002/PWD_003 for password reset).
 */
final class OtpResult {
    public const OK           = 'ok';
    public const INVALID      = 'invalid';       // no live code for this identifier, or the code is wrong
    public const RATE_LIMITED = 'rate_limited';  // this code has used up its attempts

    public function __construct(public string $status, public ?string $otp_id = null) {}
}

/**
 * Shared OTP check for the auth flows (BE-CORE-28; the three copies it replaces had drifted,
 * e.g. only one of them ordered by created_at DESC).
 *
 * Looks up the newest live code for (identifier, purpose), optionally bound to a channel target
 * such as the phone number. The attempt is counted atomically BEFORE the hash is compared
 * (consumeOtpAttempt, BE-CORE-08). The code is NOT marked used here: the caller calls
 * markOtpUsed() once the guarded action has committed.
 */
function verifyAndConsumeOtp(mysqli $conn, string $identifier, string $purpose, string $otp_code, ?string $channel_target = null): OtpResult {
    $sql = "SELECT otp_id, otp_hash
            FROM " . CORE_SCHEMA . ".otp_codes
            WHERE identifier = ? AND purpose = ? AND used_at IS NULL AND expire_at > NOW()";
    if ($channel_target !== null) {
        $sql .= " AND channel_target = ?";
    }
    $sql .= " ORDER BY created_at DESC LIMIT 1";

    $stmt = $conn->prepare($sql);
    if ($channel_target !== null) {
        $stmt->bind_param('sss', $identifier, $purpose, $channel_target);
    } else {
        $stmt->bind_param('ss', $identifier, $purpose);
    }
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row) {
        return new OtpResult(OtpResult::INVALID);
    }
    // Count the attempt BEFORE comparing, so parallel guesses cannot exceed the cap in total.
    if (!consumeOtpAttempt($conn, $row['otp_id'])) {
        return new OtpResult(OtpResult::RATE_LIMITED);
    }
    if (!hash_equals((string)$row['otp_hash'], hash_hmac('sha256', $otp_code, OTP_PEPPER))) {
        return new OtpResult(OtpResult::INVALID);
    }
    return new OtpResult(OtpResult::OK, $row['otp_id']);
}
