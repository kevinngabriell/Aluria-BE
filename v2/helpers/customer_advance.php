<?php

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/finance_payment.php'; // FinanceRuleException

// ── Uang muka pelanggan (R2-BE-96) ────────────────────────────────────────────
// Penerimaan uang muka = voucher finance_category.voucher_kind 'customer_advance' yang sudah posted.
// Jurnalnya: Dr rekening bank, Cr akun default is_default_customer_advance (liabilitas).
// Pelunasan faktur dari uang muka = finance_payment dengan advance_transaction_id, tanpa rekening bank.
// Jurnalnya: Dr akun uang muka pelanggan, Cr piutang. Sisa uang muka = total posted − sudah dipakai.
// Hanya IDR yang bisa dipakai untuk pelunasan. Uang muka valas tetap bisa diterima, tetapi tidak bisa dilunasi.

const CUSTOMER_ADVANCE_FLAG = 'is_default_customer_advance';

// Total uang muka posted milik pelanggan, dalam IDR (amount × exchange_rate untuk rekening valas).
function customerAdvanceTotal($conn, string $company_id, string $customer_id): string {
    $row = dbOne($conn, "SELECT COALESCE(SUM(CASE WHEN COALESCE(cur.currency_name, 'IDR') = 'IDR' THEN ft.amount
                ELSE ft.amount * COALESCE(ft.exchange_rate, 0) END), 0) AS total
        FROM " . APP_SCHEMA . ".finance_transaction ft
        JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id AND fc.voucher_kind = 'customer_advance'
        JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        WHERE ft.company_id = ? AND ft.customer_id = ? AND ft.transaction_status = 'posted' AND ft.deleted_at IS NULL", [$company_id, $customer_id]);
    return bcadd((string)($row['total'] ?? '0'), '0', 2);
}

// Jumlah yang sudah dipakai dari satu uang muka: pelunasan yang belum ditolak atau dibatalkan.
function customerAdvanceApplied($conn, string $company_id, string $advance_id, ?string $exclude_payment_id = null): string {
    $sql = "SELECT COALESCE(SUM(paid_amount), 0) AS applied FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND advance_transaction_id = ? AND payment_date IS NOT NULL
          AND transaction_status NOT IN ('rejected', 'voided') AND deleted_at IS NULL";
    $params = [$company_id, $advance_id];
    if ($exclude_payment_id !== null) {
        $sql .= ' AND id <> ?';
        $params[] = $exclude_payment_id;
    }
    $row = dbOne($conn, $sql, $params);
    return bcadd((string)($row['applied'] ?? '0'), '0', 2);
}

// Memastikan satu uang muka cukup untuk pelunasan $amount. Dicek dalam transaksi pemanggil.
// Melempar FinanceRuleException bila tidak valid.
function assertCustomerAdvanceUsable($conn, string $company_id, string $advance_id, string $customer_id, string $amount, ?string $exclude_payment_id = null): void {
    $advance = dbOne($conn, "SELECT ft.customer_id, ft.transaction_status, fc.voucher_kind
        FROM " . APP_SCHEMA . ".finance_transaction ft
        LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
        WHERE ft.id = ? AND ft.company_id = ? AND ft.deleted_at IS NULL LIMIT 1", [$advance_id, $company_id]);
    if (!$advance || ($advance['voucher_kind'] ?? '') !== 'customer_advance') {
        throw new FinanceRuleException('Uang muka tidak ditemukan', 404);
    }
    if ($advance['transaction_status'] !== 'posted') {
        throw new FinanceRuleException('Uang muka harus sudah posted sebelum bisa dipakai', 409);
    }
    if ((string)$advance['customer_id'] !== $customer_id) {
        throw new FinanceRuleException('Uang muka ini milik pelanggan lain', 400);
    }
    $remaining = bcsub(customerAdvanceRemainingFor($conn, $company_id, $advance_id, $exclude_payment_id), '0', 2);
    if (bccomp($amount, $remaining, 2) > 0) {
        throw new FinanceRuleException('Jumlah pelunasan melebihi sisa uang muka. Sisa: ' . number_format(max(0, (float)$remaining), 2, '.', ','), 400);
    }
}

// Sisa satu uang muka dalam IDR. Dipakai untuk daftar dan validasi.
function customerAdvanceRemainingFor($conn, string $company_id, string $advance_id, ?string $exclude_payment_id = null): string {
    $row = dbOne($conn, "SELECT ft.amount, ft.exchange_rate, cur.currency_name
        FROM " . APP_SCHEMA . ".finance_transaction ft
        LEFT JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = ft.bank_account_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        WHERE ft.id = ? AND ft.company_id = ? LIMIT 1", [$advance_id, $company_id]);
    $is_idr = strtoupper((string)($row['currency_name'] ?? 'IDR')) === 'IDR';
    $total  = $row ? ($is_idr ? (string)$row['amount'] : bcmul((string)$row['amount'], (string)($row['exchange_rate'] ?? '0'), 2)) : '0';
    return bcsub(bcadd($total, '0', 2), customerAdvanceApplied($conn, $company_id, $advance_id, $exclude_payment_id), 2);
}

// Akun default uang muka pelanggan. Null kalau belum diatur.
function getCustomerAdvanceAccount($conn, string $company_id): ?array {
    return getDefaultAccountCode($conn, $company_id, CUSTOMER_ADVANCE_FLAG);
}
