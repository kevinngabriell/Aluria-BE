<?php
// Atomic OTP attempt counting and single-use consumption (BE-CORE-08).
// Every statement is a conditional UPDATE, and the caller checks affected_rows, so parallel
// requests cannot both pass a check that only one of them should pass.

require_once __DIR__ . '/../config.php';

// Thrown inside a transaction when the OTP was consumed by a parallel request.
class OtpUnavailableException extends RuntimeException {}

/**
 * Counts one attempt against an OTP BEFORE its hash is compared.
 * Returns FALSE when the OTP is already used, expired, or has reached $max attempts.
 */
function consumeOtpAttempt($conn, string $otp_id, int $max = 5): bool {
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".otp_codes
            SET attempt_count = attempt_count + 1
          WHERE otp_id = ? AND used_at IS NULL AND expire_at > NOW() AND attempt_count < ?"
    );
    $stmt->bind_param('si', $otp_id, $max);
    $stmt->execute();
    $ok = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

/**
 * Marks the OTP as used. Call inside the transaction that creates the account or resets the password.
 * Returns FALSE when another request already used it; the caller must roll back.
 */
function markOtpUsed($conn, string $otp_id, string $now): bool {
    $stmt = $conn->prepare(
        "UPDATE " . CORE_SCHEMA . ".otp_codes SET used_at = ? WHERE otp_id = ? AND used_at IS NULL"
    );
    $stmt->bind_param('ss', $now, $otp_id);
    $stmt->execute();
    $ok = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}
