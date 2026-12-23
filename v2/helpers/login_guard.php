<?php
/**
 * Satu-satunya tempat aturan "boleh masuk atau tidak" untuk password login dan SSO (BE-CORE-14).
 *
 * Dipanggil setelah user sudah dikenali (password benar, atau SSO code sudah ditukar dan
 * app_user ditemukan). Fungsi ini TIDAK mengirim respons; pemanggil yang memutuskan bentuk
 * respons dan log, supaya kode HTTP tiap endpoint tetap sesuai kontraknya.
 *
 * @return array|null null jika boleh masuk. Jika tidak:
 *   'http'      => int      kode HTTP yang dikembalikan
 *   'error_code'=> ?string  kode error untuk FE
 *   'message'   => string   pesan untuk user
 *   'log_event' => ?string  event audit tambahan (null jika tidak perlu)
 */
require_once __DIR__ . '/email_verification.php';
require_once __DIR__ . '/subscription.php';

function loginBlockReason($conn, array $row): ?array {
    // Kepemilikan email harus dibuktikan dulu (BE-CORE-06).
    if (emailVerificationPending($row)) {
        return ['http' => 403, 'error_code' => 'EMAIL_001', 'message' => 'Please verify your email address first.', 'log_event' => null];
    }

    $account_status = $row['account_status'];
    if ($account_status === 'pending') {
        return ['http' => 401, 'error_code' => 'AUTH_002', 'message' => 'Account is not verified yet', 'log_event' => null];
    }
    if ($account_status === 'waiting_payment') {
        return ['http' => 401, 'error_code' => 'AUTH_003', 'message' => 'Account is pending payment verification', 'log_event' => null];
    }
    if ($account_status === 'suspended') {
        return ['http' => 403, 'error_code' => 'AUTH_004', 'message' => 'Account has been suspended. Contact your administrator.', 'log_event' => null];
    }
    if ($account_status === 'disabled') {
        return ['http' => 403, 'error_code' => 'AUTH_005', 'message' => 'Account has been disabled.', 'log_event' => null];
    }
    if ($account_status !== 'verified') {
        return ['http' => 403, 'error_code' => null, 'message' => 'Account is not active.', 'log_event' => null];
    }

    // Allow-list (BE-CORE-05): same rule as isAuthStateValid(), so login and per-request checks agree.
    if (($row['company_status'] ?? null) !== 'active') {
        return ['http' => 403, 'error_code' => 'AUTH_006', 'message' => 'Your company account is not active.', 'log_event' => null];
    }

    // Trial habis dan belum dibayar: blokir sampai owner membayar (POST /subscription/owner-checkout).
    if (isTrialLapsed($conn, (string)$row['company_id'])) {
        return [
            'http'       => 403,
            'error_code' => 'AUTH_007',
            'message'    => 'The free trial has ended. The account owner must pay to continue.',
            'log_event'  => 'login_trial_expired',
        ];
    }

    return null;
}
