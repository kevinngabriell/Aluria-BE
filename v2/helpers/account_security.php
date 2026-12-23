<?php
// Shared pieces for sensitive account changes (BE-CORE-09): changing the phone number
// (the only reset-password channel) and changing the password while logged in.

// Callers must also load helpers/whatsapp.php (sendWhatsAppText, buildWhatsAppChatId).
// Kept out of here so the pure helpers stay testable without the app config.
require_once __DIR__ . '/otp.php';

/**
 * True when the requested phone number is a different number from the stored one.
 * Both sides are normalised first, so "+62812…" and "0812…" count as the same number.
 * Call only after the requested phone has passed format validation.
 */
function isPhoneChanged(?string $stored_phone, string $requested_phone): bool {
    $stored_norm    = $stored_phone === null ? '' : normalizeIndonesianPhone($stored_phone);
    $requested_norm = normalizeIndonesianPhone($requested_phone);
    return $stored_norm !== $requested_norm;
}

/**
 * Send a security notice to a phone number on file. Delivery failure is logged and never
 * fails the caller: the change itself has already been committed at this point.
 */
function sendSecurityNotice(?string $phone, string $text): void {
    if ($phone === null || trim($phone) === '') {
        return;
    }
    $result = sendWhatsAppText(buildWhatsAppChatId($phone), $text);
    if (!($result['success'] ?? false)) {
        error_log('Security notice WhatsApp send failed: ' . json_encode($result));
    }
}
