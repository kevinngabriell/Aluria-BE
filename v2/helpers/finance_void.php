<?php
// BE-33 (D16): pembatalan voucher kas/bank dan pembayaran yang sudah posted.
//
// Alur (sama polanya dengan approval dan dengan pembatalan faktur):
//   1. request  : pengaju mengisi alasan wajib. Dokumen tetap 'posted' dan saldonya belum berubah.
//   2. approve  : dua tanda tangan (owner dan treasury), dengan MFA step-up dan maker-checker seperti
//                 applyDualApproval(). Tanda tangan pertama membuat void_status 'partially_approved'.
//   3. final    : tanda tangan kedua mengubah transaction_status menjadi 'voided' dan membalik semua
//                 jurnal posted dokumen lewat reverseJournalForDocument(). Jurnal lama tidak diubah.
//   reject      : approver menolak permintaan; dokumen kembali tanpa permintaan void aktif.
//
// Semua fungsi yang menulis wajib dipanggil di dalam txBegin()/txCommit() milik pemanggil.
// Kolom void_* dan status 'voided' ada di migrasi 2026-12-25_finance_void_and_fixes.sql.

require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/invoice_void.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/permission.php';
require_once __DIR__ . '/dual_approval.php';
require_once __DIR__ . '/cash_balance_snapshot.php'; // R2-BE-94

const FINANCE_VOID_REASON_MAX = 500;

/** Alasan pembatalan wajib diisi dan dibatasi panjangnya. Melempar BusinessRuleException (400). */
function financeVoidReason(array $input): string {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        throw new BusinessRuleException('Alasan pembatalan wajib diisi', 400);
    }
    if (mb_strlen($reason) > FINANCE_VOID_REASON_MAX) {
        throw new BusinessRuleException('Alasan pembatalan maksimal ' . FINANCE_VOID_REASON_MAX . ' karakter', 400);
    }
    return $reason;
}

/** Mengunci dokumen (FOR UPDATE) untuk pembatalan. Null kalau tidak ada. */
function lockFinanceVoidDocument($conn, string $table, string $id, string $company_id): ?array {
    return dbOne($conn, "SELECT * FROM $table WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
        [$id, $company_id]);
}

/**
 * Mengajukan pembatalan. Dokumen harus posted, belum punya permintaan void aktif, dan bukan baris
 * baseline (pembayaran dengan payment_date NULL berasal dari tagihan invoice, bukan pembayaran).
 * Mengembalikan ['code', 'message'] bila ditolak, atau null bila berhasil.
 */
function requestFinanceVoid($conn, string $table, string $id, string $company_id, string $username, string $reason): ?array {
    $doc = lockFinanceVoidDocument($conn, $table, $id, $company_id);
    if (!$doc) {
        return ['code' => 404, 'message' => 'Dokumen tidak ditemukan'];
    }
    if ($doc['transaction_status'] !== 'posted') {
        return ['code' => 409, 'message' => "Hanya dokumen berstatus posted yang bisa dibatalkan (status sekarang: {$doc['transaction_status']})"];
    }
    if (array_key_exists('payment_date', $doc) && $doc['payment_date'] === null) {
        return ['code' => 409, 'message' => 'Baris tagihan invoice tidak bisa dibatalkan lewat pembatalan pembayaran'];
    }
    if (!empty($doc['void_status'])) {
        return ['code' => 409, 'message' => 'Pembatalan untuk dokumen ini sudah diajukan dan menunggu persetujuan'];
    }

    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE $table SET void_status = 'requested', void_reason = ?, void_requested_by = ?, void_requested_at = ?,
            void_approved_by_owner_id = NULL, void_approved_by_owner_at = NULL,
            void_approved_by_treasury_id = NULL, void_approved_by_treasury_at = NULL,
            updated_by = ?, updated_at = ?
        WHERE id = ? AND company_id = ?",
        [$reason, $username, $now, $username, $now, $id, $company_id]);
    return null;
}

/**
 * Menandatangani pembatalan. Mengembalikan ['code', 'message', 'slot', 'void_status'] (code 200 bila berhasil).
 * Saat tanda tangan kedua masuk, dokumen menjadi 'voided' dan jurnalnya dibalik di transaksi yang sama.
 * $source_module = source_module jurnal asli ('finance_transaction' atau 'finance_payment').
 */
function approveFinanceVoid($conn, string $table, string $source_module, string $id, string $company_id,
                            string $username, ?string $app_role_id): array {
    $doc = lockFinanceVoidDocument($conn, $table, $id, $company_id);
    if (!$doc) {
        return ['code' => 404, 'message' => 'Dokumen tidak ditemukan'];
    }
    if ($doc['transaction_status'] !== 'posted' || empty($doc['void_status'])) {
        return ['code' => 409, 'message' => 'Tidak ada permintaan pembatalan yang menunggu persetujuan'];
    }

    // Maker-checker: pengaju pembatalan tidak boleh menyetujuinya, apa pun perannya.
    if (SOD_MAKER_CHECKER_ENABLED && ($doc['void_requested_by'] ?? null) === $username) {
        return ['code' => 403, 'message' => 'Pengaju pembatalan tidak boleh menyetujui pembatalannya sendiri'];
    }

    $is_owner_open           = $doc['void_approved_by_owner_id'] === null;
    $is_treasury_open        = $doc['void_approved_by_treasury_id'] === null;
    $has_owner_permission    = userHasPermission($conn, $app_role_id, 'keuangan.approve_owner');
    $has_treasury_permission = userHasPermission($conn, $app_role_id, 'keuangan.approve_treasury');

    if ($is_owner_open && $has_owner_permission && $doc['void_approved_by_treasury_id'] !== $username) {
        $slot = 'owner';
    } elseif ($is_treasury_open && $has_treasury_permission && $doc['void_approved_by_owner_id'] !== $username) {
        $slot = 'treasury';
    } elseif ((!$is_owner_open && $doc['void_approved_by_owner_id'] === $username)
           || (!$is_treasury_open && $doc['void_approved_by_treasury_id'] === $username)) {
        return ['code' => 409, 'message' => 'Anda sudah menandatangani pembatalan ini'];
    } else {
        return ['code' => 403, 'message' => 'Anda tidak punya izin menyetujui pembatalan ini'];
    }

    $now          = date('Y-m-d H:i:s');
    $other_signed = $slot === 'owner' ? !$is_treasury_open : !$is_owner_open;
    $slot_column  = $slot === 'owner' ? 'void_approved_by_owner' : 'void_approved_by_treasury';

    if (!$other_signed) {
        dbExec($conn, "UPDATE $table SET {$slot_column}_id = ?, {$slot_column}_at = ?, void_status = 'partially_approved',
                updated_by = ?, updated_at = ?
            WHERE id = ? AND company_id = ?",
            [$username, $now, $username, $now, $id, $company_id]);
        return ['code' => 200, 'message' => 'Pembatalan disetujui, menunggu persetujuan kedua', 'slot' => $slot, 'void_status' => 'partially_approved'];
    }

    // Tanda tangan kedua: dokumen dibatalkan. Kondisi status dicek lagi di UPDATE sebagai lapisan kedua.
    $affected = dbExec($conn, "UPDATE $table SET {$slot_column}_id = ?, {$slot_column}_at = ?,
            transaction_status = 'voided', void_status = NULL, voided_by = ?, voided_at = ?,
            updated_by = ?, updated_at = ?
        WHERE id = ? AND company_id = ? AND transaction_status = 'posted' AND void_status IS NOT NULL",
        [$username, $now, $username, $now, $username, $now, $id, $company_id]);
    if ($affected !== 1) {
        return ['code' => 409, 'message' => 'Dokumen sudah berubah, muat ulang lalu coba lagi'];
    }

    cashBalanceSyncTable($conn, $table, $company_id, $id); // R2-BE-94: dokumen voided keluar dari saldo kas
    reverseJournalForDocument($conn, $company_id, $source_module, $id, $username);
    return ['code' => 200, 'message' => 'Dokumen dibatalkan dan jurnal pembalik dibuat', 'slot' => $slot, 'void_status' => 'voided'];
}

/**
 * Menolak permintaan pembatalan. Dokumen tetap posted. Mengembalikan ['code', 'message'].
 */
function rejectFinanceVoid($conn, string $table, string $id, string $company_id, string $username, ?string $app_role_id): array {
    $doc = lockFinanceVoidDocument($conn, $table, $id, $company_id);
    if (!$doc) {
        return ['code' => 404, 'message' => 'Dokumen tidak ditemukan'];
    }
    if ($doc['transaction_status'] !== 'posted' || empty($doc['void_status'])) {
        return ['code' => 409, 'message' => 'Tidak ada permintaan pembatalan yang menunggu persetujuan'];
    }
    if (!userHasPermission($conn, $app_role_id, 'keuangan.approve_owner') && !userHasPermission($conn, $app_role_id, 'keuangan.approve_treasury')) {
        return ['code' => 403, 'message' => 'Anda tidak punya izin menolak pembatalan ini'];
    }

    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE $table SET void_status = NULL, void_reason = NULL, void_requested_by = NULL, void_requested_at = NULL,
            void_approved_by_owner_id = NULL, void_approved_by_owner_at = NULL,
            void_approved_by_treasury_id = NULL, void_approved_by_treasury_at = NULL,
            updated_by = ?, updated_at = ?
        WHERE id = ? AND company_id = ?",
        [$username, $now, $id, $company_id]);
    return ['code' => 200, 'message' => 'Permintaan pembatalan ditolak'];
}
