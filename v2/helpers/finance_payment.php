<?php

require_once __DIR__ . '/db.php';

// ── Tagihan dan pelunasan (BE-TRX-08) ─────────────────────────────────────────
// Satu-satunya definisi outstanding AR/AP. Semua query yang menghitung sisa tagihan
// (daftar outstanding, dashboard, digest, analytics, laporan, master, lookup) memakai
// konstanta ini. Jangan tulis ulang rumusnya di tempat lain.
//
//  - Tagihan = due_amount dari baris baseline (payment_date IS NULL, dibuat saat invoice di-approve).
//  - Yang mengurangi tagihan hanya pembayaran berstatus 'posted' (paid + diskon + PPh dipotong).
//    Biaya bank (bank_fee_amount) tidak mengurangi tagihan. Draft, partially_approved, dan rejected tidak mengurangi.
//
// Konstanta ini dipakai di dalam query yang sudah GROUP BY invoice_number.
const FINANCE_INVOICE_DUE_SQL         = "COALESCE(MAX(CASE WHEN fp.payment_date IS NULL THEN fp.due_amount END), MAX(fp.due_amount))";
const FINANCE_INVOICE_PAID_SQL        = "SUM(CASE WHEN fp.transaction_status = 'posted' THEN COALESCE(fp.paid_amount, 0) ELSE 0 END)";
const FINANCE_INVOICE_DISCOUNT_SQL    = "SUM(CASE WHEN fp.transaction_status = 'posted' THEN COALESCE(fp.discount_amount, 0) ELSE 0 END)";
const FINANCE_INVOICE_WITHHOLDING_SQL = "SUM(CASE WHEN fp.transaction_status = 'posted' THEN COALESCE(fp.withholding_tax_amount, 0) ELSE 0 END)";
const FINANCE_INVOICE_OUTSTANDING_SQL = "(" . FINANCE_INVOICE_DUE_SQL . " - " . FINANCE_INVOICE_PAID_SQL . " - " . FINANCE_INVOICE_DISCOUNT_SQL . " - " . FINANCE_INVOICE_WITHHOLDING_SQL . ")";

// Nilai pelunasan satu baris pembayaran yang mengurangi tagihan (paid + diskon + PPh). Dipakai di luar
// konstanta di atas (reserved, pratinjau, laporan) supaya rumusnya tetap satu.
const FINANCE_PAYMENT_SETTLEMENT_ROW_SQL = "(COALESCE(paid_amount, 0) + COALESCE(discount_amount, 0) + COALESCE(withholding_tax_amount, 0))";

// Flag akun default untuk potongan PPh dan biaya bank (R2-BE-96).
const FINANCE_PAYMENT_WITHHOLDING_RECEIVABLE_FLAG = 'is_default_withholding_receivable';
const FINANCE_PAYMENT_WITHHOLDING_PAYABLE_FLAG    = 'is_default_withholding_payable';
const FINANCE_PAYMENT_BANK_FEE_FLAG               = 'is_default_bank_fee';

// Jenis PPh yang boleh dicatat di pembayaran. NULL kalau tidak ada PPh.
const FINANCE_WITHHOLDING_TAX_TYPES = ['pph23', 'pph4_2'];

// Akun default untuk diskon pelunasan (v71). Harus bertipe 'expense' supaya tanda jurnal konsisten.
const FINANCE_PAYMENT_DISCOUNT_FLAG = 'is_default_payment_discount';

// Kesalahan aturan bisnis pembayaran. Pesannya aman ditampilkan ke user.
class FinanceRuleException extends Exception {}

// Kolom pihak untuk satu invoice: 'supplier_id' (AP) atau 'customer_id' (AR).
// Baseline dan pembayaran dicocokkan per pihak + nomor invoice (BE-TRX-07), sehingga dua pihak
// dengan nomor invoice yang sama tidak saling menimpa saldo.
function assertFinancePartyColumn(string $party_column): void {
    if (!in_array($party_column, ['customer_id', 'supplier_id'], true)) {
        throw new InvalidArgumentException("Unknown party column: $party_column");
    }
}

// Mengunci baris baseline invoice (FOR UPDATE) lalu mengembalikan tagihannya.
// Wajib dipanggil di dalam txBegin(). Null kalau invoice belum punya baseline (invoice lama).
function lockFinanceInvoiceDue($conn, string $company_id, string $party_column, string $party_id, string $invoice_number): ?string {
    assertFinancePartyColumn($party_column);
    $row = dbOne($conn, "SELECT due_amount FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NULL AND deleted_at IS NULL
        ORDER BY created_at ASC LIMIT 1 FOR UPDATE", [$company_id, $invoice_number, $party_id]);
    return $row && $row['due_amount'] !== null ? (string)$row['due_amount'] : null;
}

// Jumlah paid + diskon + PPh dari semua pembayaran pihak ini yang belum ditolak (termasuk yang menunggu approval).
function sumFinanceInvoiceReserved($conn, string $company_id, string $party_column, string $party_id, string $invoice_number, ?string $exclude_id = null): string {
    assertFinancePartyColumn($party_column);
    $sql    = "SELECT COALESCE(SUM(" . FINANCE_PAYMENT_SETTLEMENT_ROW_SQL . "), 0) AS reserved
        FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NOT NULL
          AND transaction_status NOT IN ('rejected', 'voided') AND deleted_at IS NULL";
    $params = [$company_id, $invoice_number, $party_id];
    if ($exclude_id !== null) {
        $sql      .= " AND id <> ?";
        $params[]  = $exclude_id;
    }
    $row = dbOne($conn, $sql, $params);
    return (string)($row['reserved'] ?? '0');
}

// Memastikan pembayaran (paid + diskon) tidak melewati tagihan. Dihitung dari semua pembayaran
// yang belum ditolak, sehingga dua pembayaran paralel tidak sama-sama lolos. Wajib di dalam txBegin().
// $amount = paid + diskon dari pembayaran yang sedang diproses (0 untuk cek ulang saat approve).
function assertFinancePaymentWithinDue($conn, string $company_id, string $party_column, string $party_id, string $invoice_number, string $amount, ?string $exclude_id = null, int $error_code = 400): void {
    $due = lockFinanceInvoiceDue($conn, $company_id, $party_column, $party_id, $invoice_number);
    if ($due === null) {
        throw new FinanceRuleException('Tagihan invoice belum tercatat. Approve ulang invoice sebelum mencatat pembayaran.', 409);
    }

    $reserved  = sumFinanceInvoiceReserved($conn, $company_id, $party_column, $party_id, $invoice_number, $exclude_id);
    $remaining = bcsub($due, $reserved, 2);
    if (bccomp($amount, $remaining, 2) > 0) {
        $shown = number_format(max(0, (float)$remaining), 2, '.', ',');
        throw new FinanceRuleException("Jumlah pembayaran (paid + diskon + PPh) melebihi sisa tagihan. Sisa tagihan: $shown", $error_code);
    }
}

// BE-85: validasi rekening bank untuk pembayaran. Dipakai create (prepare) dan update, supaya aturannya sama.
//  - Rekening harus aktif (tidak diarsipkan) dan milik perusahaan ini.
//  - Rekening valas hanya boleh dipakai untuk invoice dengan mata uang yang sama. Rekening IDR boleh dipakai
//    untuk invoice valas, dengan kurs bayar yang dicatat di pembayaran (lihat postFinancePaymentSettlement).
// $invoice_currency = kode ISO mata uang invoice, atau null untuk IDR.
function assertFinancePaymentBankAccount($conn, string $company_id, string $bank_account_id, ?string $invoice_currency): void {
    $bank = dbOne($conn, "SELECT ba.is_active, cur.currency_name FROM " . APP_SCHEMA . ".bank_account ba
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
            WHERE ba.id = ? AND ba.company_id = ? AND ba.deleted_at IS NULL LIMIT 1", [$bank_account_id, $company_id]);
    if (!$bank) {
        throw new FinanceRuleException('Bank account not found', 404);
    }
    if ((int)$bank['is_active'] !== 1) {
        throw new FinanceRuleException('Rekening bank nonaktif (diarsipkan) tidak bisa dipakai untuk pelunasan', 409);
    }
    $bank_currency = strtoupper((string)($bank['currency_name'] ?? '')) ?: 'IDR';
    $invoice_code  = strtoupper((string)($invoice_currency ?? '')) ?: 'IDR';
    if ($bank_currency !== 'IDR' && $bank_currency !== $invoice_code) {
        throw new FinanceRuleException("Rekening $bank_currency tidak bisa dipakai untuk pelunasan invoice $invoice_code. Pilih rekening dengan mata uang $invoice_code.", 400);
    }
}

// Mata uang selain IDR (atau null/kosong = IDR) dianggap valas. Dipakai pelunasan (finance-payment) dan
// pengakuan PI (purchase-invoice). Dulu hanya didefinisikan di purchase-invoice/index.php, sehingga
// approve pembayaran memanggil fungsi yang tidak ada (R2-BE-96).
function isForeignCurrencyCode(?string $currency_code): bool {
    return $currency_code !== null && $currency_code !== 'IDR';
}

// Akun default diskon pelunasan SUPPLIER, atau null kalau belum diatur / bukan tipe expense.
// Diskon ke pelanggan tidak memakai akun ini: lihat role 'sales_discount' di helpers/tax_accounts.php.
function getFinancePaymentDiscountAccount($conn, string $company_id): ?array {
    return dbOne($conn, "SELECT id, account_code, account_code_name, account_type FROM " . APP_SCHEMA . ".account_code
            WHERE company_id = ? AND " . FINANCE_PAYMENT_DISCOUNT_FLAG . " = 1 AND account_type = 'expense'
              AND is_active = 1 AND deleted_at IS NULL LIMIT 1", [$company_id]);
}

// Saldo per invoice untuk satu jenis pihak, satu baris per (pihak, nomor invoice).
// Kolom: party_id, invoice_number, due_amount, paid_amount, discount_amount, withholding_amount, outstanding.
// Dipakai sebagai subquery oleh daftar outstanding, master, dan lookup.
// Pemanggil wajib sudah meng-escape $company_id dan $party_id (atau memakai null untuk semua pihak).
// $party_column hanya boleh 'customer_id' atau 'supplier_id' (whitelist di sini).
// $party_ids (R2-BE-109): hanya pihak-pihak itu, mis. baris satu halaman lookup. Id yang tidak aman
// (di luar huruf, angka, _ dan -) dibuang, jadi tidak ada SQL dari input.
function financeInvoiceBalanceSql(string $party_column, string $company_id, ?string $party_id = null, ?array $party_ids = null): string {
    if (!in_array($party_column, ['customer_id', 'supplier_id'], true)) {
        throw new InvalidArgumentException("Unknown party column: $party_column");
    }
    if ($party_ids !== null) {
        $safe_ids     = array_values(array_filter(array_map('strval', $party_ids), fn($id) => preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1));
        $party_filter = $safe_ids ? "AND fp.$party_column IN ('" . implode("','", $safe_ids) . "')" : "AND 1 = 0";
    } else {
        $party_filter = $party_id !== null ? "AND fp.$party_column = '$party_id'" : "AND fp.$party_column IS NOT NULL";
    }
    return "SELECT fp.$party_column AS party_id, fp.invoice_number,
            " . FINANCE_INVOICE_DUE_SQL . " AS due_amount,
            " . FINANCE_INVOICE_PAID_SQL . " AS paid_amount,
            " . FINANCE_INVOICE_DISCOUNT_SQL . " AS discount_amount,
            " . FINANCE_INVOICE_WITHHOLDING_SQL . " AS withholding_amount,
            " . FINANCE_INVOICE_OUTSTANDING_SQL . " AS outstanding
            FROM " . APP_SCHEMA . ".finance_payment fp
            WHERE fp.company_id = '$company_id' AND fp.deleted_at IS NULL $party_filter
            GROUP BY fp.$party_column, fp.invoice_number";
}

// Membuat atau memperbarui baris baseline (tagihan) sebuah invoice saat di-approve.
// Baseline unik per (company, pihak, nomor invoice) — dijaga oleh uq_fp_baseline_active (v72).
// Pembayaran tidak pernah memakai baris ini; pembayaran adalah baris dengan payment_date.
function seedFinancePaymentBaseline($conn, $company_id, $invoice_number, $due_amount, $customer_id, $supplier_id, $username) {
    // BE-TRX-12: tetap string desimal (bcmath), tidak lewat float. Float di-bind ke DECIMAL
    // bisa kehilangan sen pada nilai besar. Nilai juga sudah tervalidasi sebagai desimal.
    $due_amount = bcadd((string)$due_amount, '0', MONEY_SCALE);
    $now        = date('Y-m-d H:i:s');

    $party_column = $supplier_id ? 'supplier_id' : 'customer_id';
    $party_id     = $supplier_id ?: $customer_id;
    if ($party_id === null || $party_id === '') {
        throw new InvalidArgumentException('Baseline finance_payment membutuhkan customer_id atau supplier_id');
    }

    $existing_row = dbOne($conn,
        "SELECT id FROM " . APP_SCHEMA . ".finance_payment
         WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NULL AND deleted_at IS NULL
         LIMIT 1",
        [$company_id, $invoice_number, $party_id]);

    if ($existing_row) {
        dbExec($conn,
            "UPDATE " . APP_SCHEMA . ".finance_payment
             SET due_amount = ?, updated_by = ?, updated_at = ?
             WHERE id = ?",
            [$due_amount, $username, $now, $existing_row['id']]);
        return;
    }

    $finance_payment_id = generateUUID();

    try {
        dbExec($conn,
            "INSERT INTO " . APP_SCHEMA . ".finance_payment
                (id, company_id, invoice_number, paid_amount, due_amount, customer_id, supplier_id, transaction_status, created_by, created_at)
             VALUES (?, ?, ?, 0, ?, ?, ?, 'posted', ?, ?)",
            [$finance_payment_id, $company_id, $invoice_number, $due_amount,
             $customer_id ?: null, $supplier_id ?: null, $username, $now]);
    } catch (mysqli_sql_exception $e) {
        // 1062 = baris baseline pihak ini dibuat paralel. Perbarui hanya baris milik pihak ini.
        if ($e->getCode() !== 1062) {
            throw $e;
        }
        dbExec($conn,
            "UPDATE " . APP_SCHEMA . ".finance_payment
             SET due_amount = ?, updated_by = ?, updated_at = ?
             WHERE company_id = ? AND invoice_number = ? AND $party_column = ? AND payment_date IS NULL AND deleted_at IS NULL",
            [$due_amount, $username, $now, $company_id, $invoice_number, $party_id]);
    }
}
