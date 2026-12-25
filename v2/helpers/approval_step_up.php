<?php
// Step-up verification for financial approvals (MFA for owner/treasury approvers).
//
// Approving a finance document needs a one-time code, sent to the approver's own phone by WhatsApp.
// If WhatsApp fails, the code goes to the approver's email instead. The code is:
//   - bound to one approver AND one record (another approver's code, or a code for another
//     record, is rejected),
//   - single-use, expires after 10 minutes, and locks after 5 wrong guesses (helpers/otp.php),
//   - resent at most once per 60 seconds.
//
// Flow: the approve call without `approval_otp` sends a code and answers 428. The approver repeats
// the call with `approval_otp`. Nothing is approved on the first call.

require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/permission.php';

const APPROVAL_OTP_PURPOSE        = 'approval_step_up';
const APPROVAL_OTP_RESEND_SECONDS = 60;

function approvalOtpIdentifier(string $userId, string $table, string $entityId): string {
    // Hashed so the identifier stays short and never stores the record id in plain text.
    return hash('sha256', $userId . '|' . $table . '|' . $entityId);
}

/**
 * Send the code: WhatsApp first, email if WhatsApp fails. Returns the channel that accepted the
 * message, or null if neither did. $senders lets tests replace the real senders.
 *
 * @param ?array{whatsapp: callable(string,string): bool, email: callable(string,string,string): bool} $senders
 */
function deliverApprovalOtp(string $code, ?string $phone, ?string $email, ?array $senders = null): ?string {
    $senders ??= [
        'whatsapp' => static function (string $chatId, string $text): bool {
            $result = sendWhatsAppText($chatId, $text);
            return (bool)($result['success'] ?? false);
        },
        'email' => static function (string $to, string $subject, string $body): bool {
            $result = sendEmail($to, $subject, $body);
            return (bool)($result['success'] ?? false);
        },
    ];

    if ($phone !== null && trim($phone) !== '') {
        $text = "Your Aluria approval code is: {$code}\n\nUse it to approve this finance document. It expires in 10 minutes. "
              . "Never share this code. If you did not request it, tell your company administrator.";
        if ($senders['whatsapp'](buildWhatsAppChatId($phone), $text)) {
            return 'whatsapp';
        }
    }

    if ($email !== null && trim($email) !== '') {
        $body = "Your Aluria approval code is <b>{$code}</b>.<br><br>Use it to approve this finance document. "
              . "It expires in 10 minutes. Never share this code. If you did not request it, tell your company administrator.";
        if ($senders['email']($email, 'Aluria: approval verification code', $body)) {
            return 'email';
        }
    }

    return null;
}

/**
 * Marks the code used. Conditional on used_at IS NULL, so two parallel approve calls with the same
 * code cannot both pass. Returns false if the code was already used.
 */
function consumeApprovalOtp($conn, string $otpId): bool {
    $now  = date('Y-m-d H:i:s');
    $stmt = $conn->prepare("UPDATE " . CORE_SCHEMA . ".otp_codes SET used_at = ? WHERE otp_id = ? AND used_at IS NULL");
    $stmt->bind_param('ss', $now, $otpId);
    $stmt->execute();
    $ok = $stmt->affected_rows === 1;
    $stmt->close();
    return $ok;
}

/** Phone and email on file for the approver. */
function approverContact($conn, string $userId): array {
    $appId = APP_ID;
    $stmt  = $conn->prepare("SELECT phone_number, email FROM " . CORE_SCHEMA . ".app_user WHERE user_id = ? AND app_id = ? LIMIT 1");
    $stmt->bind_param('ss', $userId, $appId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return ['phone' => $row['phone_number'] ?? null, 'email' => $row['email'] ?? null];
}

function approvalOtpSentRecently($conn, string $identifier): bool {
    $seconds = APPROVAL_OTP_RESEND_SECONDS;
    $stmt = $conn->prepare(
        "SELECT COUNT(*) FROM " . CORE_SCHEMA . ".otp_codes
         WHERE identifier = ? AND purpose = ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND)"
    );
    $purpose = APPROVAL_OTP_PURPOSE;
    $stmt->bind_param('ssi', $identifier, $purpose, $seconds);
    $stmt->execute();
    $count = (int)$stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $count > 0;
}

/**
 * Gate in front of an approve call. Returns null when the approver may proceed to applyDualApproval().
 * Otherwise returns the response to send: ['code', 'message', 'error', 'channel'?].
 *
 * @param ?array $contact   Phone/email; looked up from app_user when null.
 * @param ?array $senders   Test seam, see deliverApprovalOtp().
 */
function requireApprovalStepUp($conn, string $userId, ?string $appRoleId, string $table, string $entityId,
                               array $input, string $ip, ?array $contact = null, ?array $senders = null): ?array {
    // No approve permission: say so before any code is sent to this user.
    if (!userHasPermission($conn, $appRoleId, 'keuangan.approve_owner')
        && !userHasPermission($conn, $appRoleId, 'keuangan.approve_treasury')) {
        return ['code' => 403, 'message' => 'You do not have permission to approve this record', 'error' => 'APPROVAL_FORBIDDEN'];
    }

    $identifier = approvalOtpIdentifier($userId, $table, $entityId);
    $code       = trim((string)($input['approval_otp'] ?? ''));

    if ($code !== '') {
        // Atomic attempt count (verifyAndConsumeOtp), then single-use consumption below (R2-BE-49).
        $otp = verifyAndConsumeOtp($conn, $identifier, APPROVAL_OTP_PURPOSE, $code);
        if ($otp->status !== OtpResult::OK || !consumeApprovalOtp($conn, $otp->otp_id)) {
            return ['code' => 403, 'message' => 'Invalid or expired verification code', 'error' => 'APPROVAL_OTP_INVALID'];
        }
        return null;
    }

    if (approvalOtpSentRecently($conn, $identifier)) {
        return ['code' => 428, 'message' => 'A verification code was sent a moment ago. Enter it to approve.', 'error' => 'APPROVAL_OTP_REQUIRED'];
    }

    $contact ??= approverContact($conn, $userId);
    $otp = issueOtp($conn, $identifier, APPROVAL_OTP_PURPOSE, $ip);

    // Dev default OTP (helpers/otp.php): nothing is delivered, the fixed code is accepted as-is.
    $channel = devDefaultOtp() !== null ? 'dev' : deliverApprovalOtp($otp, $contact['phone'], $contact['email'], $senders);
    if ($channel === null) {
        // Fail closed: a code nobody received must not let the approval through.
        return ['code' => 503, 'message' => 'Could not send the verification code. Please try again later.', 'error' => 'APPROVAL_OTP_UNAVAILABLE'];
    }

    return ['code' => 428, 'message' => "Verification code sent via $channel. Enter it to approve.",
            'error' => 'APPROVAL_OTP_REQUIRED', 'channel' => $channel];
}
