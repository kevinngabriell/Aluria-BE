<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Reklasifikasi diskon pelunasan pelanggan lama dari akun beban (is_default_payment_discount) ke akun kontra
 * pendapatan Potongan Penjualan. Laba tidak berubah: penjualan bersih dan beban turun dengan jumlah yang sama.
 *
 * Default = DRY-RUN: hanya SELECT. --apply: satu transaksi untuk semua jurnal yang siap.
 *
 * Satu jurnal reklasifikasi per jurnal asal, di tanggal jurnal asal: Dr Potongan Penjualan / Cr akun beban.
 * Pembayaran yang sudah di-void dipindah di kedua sisi (jurnal asal dan pembaliknya), masing-masing di tanggalnya.
 * Diskon dari supplier tidak disentuh.
 *
 * Periode tertutup: jurnalnya DITAHAN, tidak dipindah ke periode lain, supaya penjualan tahun berjalan tidak
 * menanggung diskon tahun lalu. Buka periodenya lalu jalankan ulang, atau pakai --closed-date=YYYY-MM-DD untuk
 * memposting semuanya di tanggal itu.
 * Aman diulang: jurnal asal yang sudah direklasifikasi dilewati.
 *
 * Usage:
 *   php v2/scripts/reclass_customer_discount.php --company=<company_id> [--closed-date=YYYY-MM-DD] [--apply] [--host=<db_host>]
 *
 * Exit code: 0 = semua siap/selesai, 2 = ada yang ditahan atau perlu diperiksa manual.
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php'; // fxConnect(), fxTargetLabel(), fxConfirmTarget()
require_once __DIR__ . '/sales_correction_lib.php';
require_once __DIR__ . '/../helpers/general_journal.php';
require_once __DIR__ . '/../helpers/finance_payment.php';
require_once __DIR__ . '/../helpers/tax_accounts.php';

const DISCOUNT_RECLASS_USERNAME = 'reclass-customer-discount';
// Modul jurnal asal => modul jurnal reklasifikasinya. Dibalik otomatis saat pembayaran di-void (invoice_void.php).
const DISCOUNT_RECLASS_MODULES = [
    'finance_payment'      => 'finance_payment_discount_reclass',
    'finance_payment_void' => 'finance_payment_discount_reclass_void',
];

$opts        = getopt('', ['company:', 'closed-date:', 'apply', 'host:']);
$company_id  = (string)($opts['company'] ?? '');
$closed_date = $opts['closed-date'] ?? null;
$apply       = array_key_exists('apply', $opts);
$parsed      = $closed_date !== null ? DateTime::createFromFormat('Y-m-d', $closed_date) : null;
if ($company_id === '' || ($closed_date !== null && (!$parsed || $parsed->format('Y-m-d') !== $closed_date))) {
    fwrite(STDERR, "Wajib --company=<company_id>. --closed-date harus YYYY-MM-DD yang valid.\n");
    exit(1);
}

$conn = fxConnect($opts['host'] ?? null);
echo 'Target DB: ' . fxTargetLabel($conn) . "\n";
echo 'Mode: ' . ($apply ? 'APPLY (menulis ke database)' : 'DRY-RUN (tanpa tulisan)') . "\n\n";
if ($apply) fxConfirmTarget($conn);

$expense = getFinancePaymentDiscountAccount($conn, $company_id);
if (!$expense) {
    echo "Akun default diskon pelunasan (beban) tidak ada; tidak ada yang bisa direklasifikasi.\n";
    exit(0);
}
if ($closed_date !== null && isAccountingPeriodClosed($conn, $company_id, $closed_date)) {
    fwrite(STDERR, "Periode --closed-date $closed_date juga sudah ditutup.\n");
    exit(1);
}

$app  = APP_SCHEMA;
$rows = dbAll($conn, "SELECT j.id, j.journal_number, j.source_module, j.transaction_date, fp.id AS payment_id, fp.invoice_number,
        fp.discount_amount, fp.exchange_rate, r.id AS reclass_id,
        (SELECT GROUP_CONCAT(d.amount) FROM $app.general_journal_detail d
            WHERE d.general_journal_id = j.id AND d.account_code_id = ? AND d.deleted_at IS NULL) AS expense_amounts
    FROM $app.finance_payment fp
    JOIN $app.general_journal j ON j.company_id = fp.company_id AND j.source_document_id = fp.id AND j.deleted_at IS NULL
        AND j.transaction_status = 'posted' AND j.source_module IN ('finance_payment', 'finance_payment_void')
    LEFT JOIN $app.general_journal r ON r.company_id = j.company_id AND r.source_document_id = fp.id AND r.deleted_at IS NULL
        AND r.source_module = IF(j.source_module = 'finance_payment', ?, ?)
    WHERE fp.company_id = ? AND fp.customer_id IS NOT NULL AND fp.supplier_id IS NULL AND fp.discount_amount > 0 AND fp.deleted_at IS NULL
    ORDER BY j.transaction_date, j.journal_number",
    [$expense['id'], ...array_values(DISCOUNT_RECLASS_MODULES), $company_id]);
$modern = findAccountByRole($conn, $company_id, 'sales_discount');
echo "Dari : {$expense['account_code']} {$expense['account_code_name']}\n";
echo 'Ke   : ' . ($modern ? "{$modern['account_code']} {$modern['account_code_name']}" : 'POTONGAN PENJUALAN (dibuat saat --apply)') . "\n\n";

$stat = ['ready' => [0, '0.00'], 'closed' => [0, '0.00'], 'done' => [0, '0.00'], 'manual' => [0, '0.00']];
if ($apply) txBegin($conn);
try {
    $target = $apply ? ensureAccountByRole($conn, $company_id, 'sales_discount', DISCOUNT_RECLASS_USERNAME) : $modern;
    foreach ($rows as $row) {
        $rate     = (string)($row['exchange_rate'] ?? '');
        $rate     = $rate !== '' && bccomp($rate, '0', 6) > 0 ? $rate : '1';
        $discount = roundMoneyHalfUp(bcmul((string)$row['discount_amount'], $rate, 8), 2);
        $is_void  = $row['source_module'] === 'finance_payment_void';
        $debit    = customerDiscountOnExpense($row['expense_amounts'] === null ? [] : explode(',', $row['expense_amounts']), $discount, $is_void);
        $origin   = substr((string)$row['transaction_date'], 0, 10);
        $closed   = isAccountingPeriodClosed($conn, $company_id, $origin);
        $date     = $closed && $closed_date !== null ? $closed_date : $origin;
        // Diskon yang tidak ada di akun beban = sudah diposting ke Potongan Penjualan, atau akun defaultnya pernah diganti.
        $on_sales = $debit === null && $modern && dbOne($conn, "SELECT id FROM $app.general_journal_detail
            WHERE general_journal_id = ? AND account_code_id = ? AND deleted_at IS NULL LIMIT 1", [$row['id'], $modern['id']]);

        [$key, $note] = match (true) {
            $row['reclass_id'] !== null || $debit === '0.00' || (bool)$on_sales => ['done', 'sudah di Potongan Penjualan'],
            $debit === null                  => ['manual', 'baris diskon tidak ditemukan di akun beban, periksa manual'],
            $closed && $closed_date === null => ['closed', 'periode tertutup, ditahan'],
            default                          => ['ready', $apply ? "diposting $date" : "siap $date"],
        };
        $value = $debit ?? $discount;
        $stat[$key] = [$stat[$key][0] + 1, bcadd($stat[$key][1], $value, 2)];
        printf("%s  %-22s  %-32s  %-8s  %15s  [%s]\n", $origin, $row['journal_number'], $row['invoice_number'], $is_void ? 'void' : 'asli', moneyFmt($value), $note);
        if ($apply && $key === 'ready') {
            postGeneralJournalEntry($conn, $company_id, $date, "Reklasifikasi diskon pelanggan faktur {$row['invoice_number']}",
                DISCOUNT_RECLASS_MODULES[$row['source_module']], $row['payment_id'],
                customerDiscountReclassLines($debit, $target['id'], $expense['id']), DISCOUNT_RECLASS_USERNAME);
        }
    }
    if ($apply) txCommit($conn);
} catch (Throwable $e) {
    if ($apply) txRollback($conn);
    fwrite(STDERR, "GAGAL, tidak ada yang tersimpan: {$e->getMessage()}\n");
    exit(1);
}

echo "\n";
foreach (['ready' => $apply ? 'Diposting' : 'Siap', 'closed' => 'Ditahan (periode tertutup)', 'done' => 'Sudah benar', 'manual' => 'Periksa manual'] as $key => $label) {
    printf("%-28s %3d jurnal, neto %15s\n", $label, $stat[$key][0], moneyFmt($stat[$key][1]));
}
exit($stat['closed'][0] || $stat['manual'][0] ? 2 : 0);
