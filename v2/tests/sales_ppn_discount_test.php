<?php
// Unit check: PPN 11/12 selalu efektif 11% pada faktur penjualan, diskon pelunasan pelanggan sebagai kontra
// pendapatan, dan hitungan skrip koreksinya.
// Run: php tests/sales_ppn_discount_test.php   (exit 0 = all passed)
// Hanya fungsi murni yang diuji; tidak ada koneksi database.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/ppn.php';
require_once __DIR__ . '/../helpers/finance_payment_settlement.php';
require_once __DIR__ . '/../helpers/tax_accounts.php';
require_once __DIR__ . '/../helpers/invoice_void.php';
require_once __DIR__ . '/../scripts/sales_correction_lib.php';

$failures = 0;
$total    = 0;

function check(string $name, $actual, $expected): void {
    global $failures, $total;
    $total++;
    if ($actual === $expected) {
        echo "ok:   $name" . PHP_EOL;
        return;
    }
    $failures++;
    echo "FAIL: $name (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")" . PHP_EOL;
}

// Tipe akun fixture; menentukan sisi debit/kredit saat menguji keseimbangan.
const ACCOUNT_TYPES = ['ar' => 'asset', 'ap' => 'liability', 'bank' => 'asset', 'sales_disc' => 'revenue', 'exp_disc' => 'expense',
    'fx' => 'expense', 'ppn_out' => 'liability', 'adv' => 'liability', 'wh_ar' => 'asset', 'wh_ap' => 'liability', 'fee' => 'expense'];

function debit_sum(array $lines): string {
    $sum = '0.00';
    foreach ($lines as $l) {
        $debit_normal = in_array(ACCOUNT_TYPES[$l['account_code_id']], ['asset', 'expense'], true);
        $sum = bcadd($sum, $debit_normal ? $l['amount'] : bcmul($l['amount'], '-1', 2), 2);
    }
    return $sum;
}

function amount_of(array $lines, string $account): ?string {
    foreach ($lines as $l) {
        if ($l['account_code_id'] === $account) return bcadd($l['amount'], '0', 2);
    }
    return null;
}

const N1112 = 'PPN 12% (11/12)';

// ── 1. Metode pajak faktur ───────────────────────────────────────────────────
check('11/12 memakai ppn_master walau perusahaan item_tax', salesInvoiceTaxMethodFor('item_tax', 12.0, N1112), 'ppn_master');
check('11/12 memakai ppn_master saat perusahaan ppn_master', salesInvoiceTaxMethodFor('ppn_master', 12.0, N1112), 'ppn_master');
check('12% biasa mengikuti perusahaan (item_tax)', salesInvoiceTaxMethodFor('item_tax', 12.0, 'PPN 12%'), 'item_tax');
check('11% biasa mengikuti perusahaan', salesInvoiceTaxMethodFor('item_tax', 11.0, 'PPN 11%'), 'item_tax');
check('tanpa PPN di SO mengikuti perusahaan', salesInvoiceTaxMethodFor('item_tax', null, null), 'item_tax');

// ── 2. Pengenalan nama 11/12 ─────────────────────────────────────────────────
foreach (['PPN 11/12', '11 / 12', 'DPP 11 /12', 'PPN 12% (11/ 12)'] as $name) {
    check("'$name' dikenali 11/12", ppnIsElevenTwelfths(12.0, $name), true);
}
foreach (['PPN 12%', 'PPN 111/12', 'PPN 11/120', ''] as $name) {
    check("'$name' bukan 11/12", ppnIsElevenTwelfths(12.0, $name), false);
}
check('tarif 11 bernama 11/12 tidak dipotong dua kali', calculatePpnAmount('1000000', 11.0, N1112), '110000.00');

// ── 3. Total baris: 11% di kedua pengaturan perusahaan, faktur lama tetap 12% ────
foreach (SALES_INVOICE_TAX_METHODS as $company_method) {
    $m = salesInvoiceTaxMethodFor($company_method, 12.0, N1112);
    check("total baris 11/12 = DPP x 1,11 ($company_method)", bcadd(salesInvoiceLineTotal('10', '100000', '12.00', $m, 12.0, N1112), '0', 2), '1110000.00');
    check("tarif efektif tampil 11 ($company_method)", salesInvoiceLineEffectiveTax('12.00', $m, 12.0, N1112), '11');
}
check('faktur lama yang sudah diposting tetap 12%', bcadd(salesInvoiceLineTotal('10', '100000', '12.00', 'item_tax', 12.0, N1112), '0', 2), '1120000.00');
check('faktur lama tampil 12', salesInvoiceLineEffectiveTax('12.00', 'item_tax', 12.0, N1112), '12');
check('PPN 12% biasa tetap 12% di ppn_master', bcadd(salesInvoiceLineTotal('10', '100000', '12.00', 'ppn_master', 12.0, 'PPN 12%'), '0', 2), '1120000.00');
check('tarif pecahan tampil tanpa nol di belakang', salesInvoiceLineEffectiveTax('1.10', 'item_tax', 1.1, 'PPN 1,1%'), '1.1');
check('tarif 0 dan 10 tidak kehilangan digit', [salesInvoiceLineEffectiveTax('0', 'item_tax', null, null), salesInvoiceLineEffectiveTax('10.00', 'item_tax', 10.0, '')], ['0', '10']);

// ── 4. Diskon pelunasan: pelanggan = kontra pendapatan, supplier = beban ─────────
$base = ['is_customer' => true, 'is_advance' => false, 'paid' => '900.00', 'discount' => '100.00', 'withholding' => '0', 'bank_fee' => '0',
    'payment_kurs' => '1', 'invoice_kurs' => '1', 'bank_account_code_id' => 'bank', 'cash_is_liability' => false, 'party_account_id' => 'ar',
    'discount_account_id' => 'sales_disc', 'discount_account_type' => 'revenue', 'withholding_account_id' => 'wh_ar',
    'bank_fee_account_id' => 'fee', 'fx_account_id' => 'fx', 'fx_account_type' => 'expense'];
$supplier = ['is_customer' => false, 'party_account_id' => 'ap', 'discount_account_id' => 'exp_disc', 'discount_account_type' => 'expense', 'withholding_account_id' => 'wh_ap'];

$cust = buildFinancePaymentSettlementLines($base)['lines'];
check('diskon pelanggan mengurangi pendapatan (saldo debit)', amount_of($cust, 'sales_disc'), '-100.00');
check('piutang turun sebesar bayar + diskon', amount_of($cust, 'ar'), '-1000.00');
check('jurnal pelanggan seimbang', debit_sum($cust), '0.00');

$supp = buildFinancePaymentSettlementLines([...$base, ...$supplier])['lines'];
check('diskon supplier tetap mengurangi beban', amount_of($supp, 'exp_disc'), '-100.00');
check('jurnal supplier seimbang', debit_sum($supp), '0.00');
$no_type = [...$base, ...$supplier];
unset($no_type['discount_account_type']);
check('tanpa tipe akun, hasil sama dengan beban', buildFinancePaymentSettlementLines($no_type)['lines'], $supp);

$fx = buildFinancePaymentSettlementLines([...$base, 'payment_kurs' => '16250.5', 'invoice_kurs' => '15900'])['lines'];
check('diskon valas = diskon x kurs pembayaran', amount_of($fx, 'sales_disc'), '-1625050.00');
check('jurnal valas seimbang', debit_sum($fx), '0.00');

$void = array_map(fn($l) => [...$l, 'amount' => bcmul($l['amount'], '-1', 2)], $fx);
check('void mengembalikan penjualan', amount_of($void, 'sales_disc'), '1625050.00');
check('jurnal void seimbang', debit_sum($void), '0.00');

mt_srand(20261227);
$unbalanced = 0;
for ($i = 0; $i < 2000; $i++) {
    $foreign = (bool)mt_rand(0, 1);
    $kurs    = fn() => $foreign ? number_format(mt_rand(10000, 17000) + mt_rand(0, 999999) / 1000000, 6, '.', '') : '1';
    $money   = fn(int $max) => number_format(mt_rand(1, $max) / 100, 2, '.', '');
    $lines   = buildFinancePaymentSettlementLines([...$base, ...(mt_rand(0, 1) ? $supplier : []), 'paid' => $money(900000000),
        'discount' => $money(9000000), 'withholding' => mt_rand(0, 1) ? $money(9000000) : '0', 'payment_kurs' => $kurs(), 'invoice_kurs' => $kurs()])['lines'];
    $unbalanced += debit_sum($lines) === '0.00' ? 0 : 1;
}
check('2000 pelunasan acak dengan diskon seimbang', $unbalanced, 0);

$spec = taxAccountSpec('sales_discount');
check('akun Potongan Penjualan bertipe pendapatan', [$spec['type'], $spec['match_type']], ['revenue', true]);

// ── 5. Koreksi faktur 11/12 lama (angka faktur 180 dan 117 di dev) ────────────────
$x = salesPpnExcess([['quantity' => '1', 'unit_price' => '28348122.64', 'tax' => '12.00']], [['amount' => '562831.68', 'ppn_amount' => '67539.80']], 12.0, N1112);
check('PPN diposting dan PPN benar', [$x['ppn_posted'], $x['ppn_correct']], ['3401774.72', '3118293.49']);
check('kelebihan = 1% DPP yang tidak diretur', $x['excess'], '277852.91');
$items = [['quantity' => '626', 'unit_price' => '63368.24', 'tax' => '12'], ['quantity' => '44', 'unit_price' => '6598.02', 'tax' => '12'], ['quantity' => '106', 'unit_price' => '29686.44', 'tax' => '12']];
check('total diposting dibulatkan sekali di akhir, sama dengan jurnal', salesPpnExcess($items, [], 12.0, N1112)['total_posted'], '48278265.01');

check('belum dibayar: semua mengurangi piutang', salesPpnExcessSplit('100.00', '500.00'), ['receivable' => '100.00', 'customer_credit' => '0.00']);
check('lunas: semua dikembalikan', salesPpnExcessSplit('100.00', '0.00'), ['receivable' => '0.00', 'customer_credit' => '100.00']);
check('sisa kecil: piutang habis, selebihnya dikembalikan', salesPpnExcessSplit('100.00', '30.00'), ['receivable' => '30.00', 'customer_credit' => '70.00']);
check('sisa tagihan negatif dianggap nol', salesPpnExcessSplit('100.00', '-5.00'), ['receivable' => '0.00', 'customer_credit' => '100.00']);
foreach (['500.00', '30.00', '0.00'] as $outstanding) {
    $lines = salesPpnCorrectionLines(salesPpnExcessSplit('100.00', $outstanding), 'ppn_out', 'ar', 'adv');
    check("jurnal koreksi seimbang (sisa $outstanding)", [debit_sum($lines), amount_of($lines, 'ppn_out')], ['0.00', '-100.00']);
}

// ── 6. Reklasifikasi diskon lama ─────────────────────────────────────────────
check('diskon di jurnal asli', customerDiscountOnExpense(['100.00'], '100.00', false), '100.00');
check('biaya bank di akun yang sama tidak ikut dipindah', customerDiscountOnExpense(['25.00', '100.00'], '100.00', false), '100.00');
check('diskon di jurnal void', customerDiscountOnExpense(['-100.00'], '100.00', true), '-100.00');
check('void setelah reklasifikasi: tidak ada yang dipindah', customerDiscountOnExpense(['-100.00', '100.00'], '100.00', true), '0.00');
check('baris tidak ditemukan', [customerDiscountOnExpense([], '100.00', false), customerDiscountOnExpense(['99.00'], '100.00', true)], [null, null]);
foreach (['100.00', '-100.00'] as $debit) {
    $lines = customerDiscountReclassLines($debit, 'sales_disc', 'exp_disc');
    check("reklasifikasi $debit seimbang, beban dan pendapatan turun sama", [debit_sum($lines), amount_of($lines, 'exp_disc'), amount_of($lines, 'sales_disc')],
        ['0.00', bcmul($debit, '-1', 2), bcmul($debit, '-1', 2)]);
}
check('void faktur dan pembayaran ikut membalik jurnal koreksinya', JOURNAL_CORRECTION_MODULES,
    ['sales_invoice' => ['sales_invoice_tax_correction'], 'finance_payment' => ['finance_payment_discount_reclass']]);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
