<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Hitungan murni (tanpa database) untuk dua skrip koreksi penjualan:
 *   - correct_sales_ppn_11_12.php   : faktur 11/12 yang terlanjur diposting dengan PPN 12% penuh.
 *   - reclass_customer_discount.php : diskon pelanggan dari akun beban ke Potongan Penjualan.
 * Tanda amount mengikuti postGeneralJournalEntry(): positif = menambah saldo normal akun.
 */

require_once __DIR__ . '/../helpers/ppn.php';
require_once __DIR__ . '/../helpers/sql_numeric.php';

/**
 * Kelebihan PPN satu faktur 11/12 yang diposting 12% penuh, setelah dikurangi retur yang sudah diposting.
 * $items   : [{quantity, unit_price, tax}] baris faktur
 * $returns : [{amount, ppn_amount}] baris retur yang sudah disetujui (PPN retur ikut 12%)
 * Total faktur dibulatkan sekali setelah semua baris dijumlah, sama dengan calculateSalesInvoiceTotal().
 * Hasil: dpp, total_posted (nilai faktur di jurnal), total_correct, ppn_posted, ppn_correct, return_ppn_excess, excess.
 */
function salesPpnExcess(array $items, array $returns, float $ppn_percentage, string $ppn_name): array {
    $sum = ['dpp' => '0.00', 'total_posted' => '0.00', 'total_correct' => '0.00', 'return_ppn_excess' => '0.00'];
    foreach ($items as $i) {
        $line = [(string)$i['quantity'], (string)$i['unit_price'], (string)$i['tax']];
        $sum['dpp']           = bcadd($sum['dpp'], roundMoneyHalfUp(bcmul($line[0], $line[1], 6), 2), 2);
        $sum['total_posted']  = bcadd($sum['total_posted'], salesInvoiceLineTotal(...[...$line, 'item_tax', $ppn_percentage, $ppn_name]), 6);
        $sum['total_correct'] = bcadd($sum['total_correct'], salesInvoiceLineTotal(...[...$line, 'ppn_master', $ppn_percentage, $ppn_name]), 6);
    }
    $sum['total_posted']  = roundMoneyHalfUp($sum['total_posted'], 2);
    $sum['total_correct'] = roundMoneyHalfUp($sum['total_correct'], 2);
    foreach ($returns as $r) {
        $correct = calculatePpnAmount((string)$r['amount'], $ppn_percentage, $ppn_name);
        $sum['return_ppn_excess'] = bcadd($sum['return_ppn_excess'], bcsub((string)$r['ppn_amount'], $correct, 2), 2);
    }
    $sum['ppn_posted']  = bcsub($sum['total_posted'], $sum['dpp'], 2);
    $sum['ppn_correct'] = bcsub($sum['total_correct'], $sum['dpp'], 2);
    $sum['excess']      = bcsub(bcsub($sum['ppn_posted'], $sum['ppn_correct'], 2), $sum['return_ppn_excess'], 2);
    return $sum;
}

/**
 * Pembagian kelebihan PPN: mengurangi piutang sampai sisa tagihan habis, sisanya menjadi utang ke pelanggan
 * (akun uang muka pelanggan) karena tagihannya sudah dibayar.
 */
function salesPpnExcessSplit(string $excess, string $outstanding): array {
    $open       = bccomp($outstanding, '0', 2) > 0 ? bcadd($outstanding, '0', 2) : '0.00';
    $receivable = bccomp($excess, $open, 2) > 0 ? $open : bcadd($excess, '0', 2);
    return ['receivable' => $receivable, 'customer_credit' => bcsub($excess, $receivable, 2)];
}

/** Dr PPN Keluaran / Cr Piutang dan Cr Uang Muka Pelanggan. */
function salesPpnCorrectionLines(array $split, string $ppn_account_id, string $receivable_account_id, ?string $credit_account_id): array {
    $excess = bcadd($split['receivable'], $split['customer_credit'], 2);
    $lines  = [['account_code_id' => $ppn_account_id, 'amount' => bcmul($excess, '-1', 2), 'memo' => 'Koreksi PPN 12% ke 11% (11/12)']];
    if (bccomp($split['receivable'], '0', 2) > 0) {
        $lines[] = ['account_code_id' => $receivable_account_id, 'amount' => bcmul($split['receivable'], '-1', 2), 'memo' => 'Pengurangan tagihan'];
    }
    if (bccomp($split['customer_credit'], '0', 2) > 0) {
        if ($credit_account_id === null) {
            throw new InvalidArgumentException('Akun uang muka pelanggan belum diatur');
        }
        $lines[] = ['account_code_id' => $credit_account_id, 'amount' => $split['customer_credit'], 'memo' => 'Kelebihan bayar pelanggan'];
    }
    return $lines;
}

/**
 * Nilai diskon yang masih ada di akun beban pada satu jurnal pelunasan pelanggan, dari sisi debit.
 * $amounts     : amount semua baris jurnal itu di akun diskon (beban)
 * $discount_idr: diskon pembayaran dalam IDR
 * $is_void     : jurnal pembalik (barisnya bertanda minus)
 * Hasil: string bertanda, '0.00' kalau diskon sudah tidak di beban, null kalau barisnya tidak ditemukan.
 */
function customerDiscountOnExpense(array $amounts, string $discount_idr, bool $is_void): ?string {
    $plus = $minus = 0;
    foreach ($amounts as $a) {
        $plus  += bccomp((string)$a, $discount_idr, 2) === 0 ? 1 : 0;
        $minus += bccomp((string)$a, bcmul($discount_idr, '-1', 2), 2) === 0 ? 1 : 0;
    }
    if (!$is_void) {
        return $plus > 0 ? bcadd($discount_idr, '0', 2) : null;
    }
    if ($minus === 0) {
        return null;
    }
    return $minus > $plus ? bcmul($discount_idr, '-1', 2) : '0.00'; // reklasifikasi asalnya sudah ikut dibalik
}

/** Dr Potongan Penjualan (tipe revenue) / Cr akun beban sebesar $debit. $debit negatif = arah sebaliknya. */
function customerDiscountReclassLines(string $debit, string $sales_discount_account_id, string $expense_account_id): array {
    $amount = bcmul($debit, '-1', 2);
    return [
        ['account_code_id' => $sales_discount_account_id, 'amount' => $amount, 'memo' => 'Diskon pelunasan pelanggan'],
        ['account_code_id' => $expense_account_id,        'amount' => $amount, 'memo' => 'Pindah ke Potongan Penjualan'],
    ];
}
