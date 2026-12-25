<?php
// Unit check untuk buildFinancePaymentSettlementLines() (R2-BE-96: PPh dan biaya bank pada pelunasan).
// Run: php tests/finance_payment_settlement_test.php   (exit 0 = all passed)
// Hanya fungsi murni yang diuji; postFinancePaymentSettlement() butuh database.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/finance_payment_settlement.php';

$failures = 0;
$total    = 0;

// Tipe akun untuk setiap id di fixture. Menentukan arah debit/kredit (saldo normal) saat menguji keseimbangan.
const TEST_ACCOUNT_TYPES = [
    'ar'       => 'asset',     // piutang
    'ap'       => 'liability', // hutang
    'bank'     => 'asset',
    'disc'     => 'expense',   // diskon pelunasan
    'fee'      => 'expense',   // biaya bank
    'wh_ar'    => 'asset',     // PPh 23 dibayar dimuka
    'wh_ap'    => 'liability', // hutang PPh
    'fx_exp'   => 'expense',   // selisih kurs (beban)
    'fx_rev'   => 'revenue',   // selisih kurs (pendapatan)
    'adv'      => 'liability', // uang muka pelanggan
];

function check_eq(string $name, $actual, $expected, int &$failures, int &$total): void {
    $total++;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL: $name (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")" . PHP_EOL;
    } else {
        echo "ok:   $name" . PHP_EOL;
    }
}

function check_throws(string $name, callable $fn, int &$failures, int &$total): void {
    $total++;
    try {
        $fn();
        $failures++;
        echo "FAIL: $name (no exception)" . PHP_EOL;
    } catch (InvalidArgumentException $e) {
        echo "ok:   $name" . PHP_EOL;
    }
}

// Jumlah debit-equivalent semua baris. Harus nol kalau jurnal seimbang.
function debit_equivalent_sum(array $lines): string {
    $sum = '0.00';
    foreach ($lines as $line) {
        $type        = TEST_ACCOUNT_TYPES[$line['account_code_id']];
        $debit_normal = in_array($type, ['asset', 'expense'], true);
        $signed      = $debit_normal ? $line['amount'] : bcmul($line['amount'], '-1', 2);
        $sum         = bcadd($sum, $signed, 2);
    }
    return $sum;
}

// Input dasar. Tiap kasus menimpa field yang perlu.
function settlement_base(array $over = []): array {
    return array_merge([
        'is_customer'            => true,
        'paid'                   => '100.00',
        'discount'               => '0',
        'withholding'            => '0',
        'bank_fee'               => '0',
        'payment_kurs'           => '1.000000',
        'invoice_kurs'           => '1.000000',
        'bank_account_code_id'   => 'bank',
        'party_account_id'       => 'ar',
        'discount_account_id'    => 'disc',
        'withholding_account_id' => 'wh_ar',
        'bank_fee_account_id'    => 'fee',
        'fx_account_id'          => 'fx_exp',
        'fx_account_type'        => 'expense',
    ], $over);
}

function line_for(array $lines, string $account_id): ?string {
    foreach ($lines as $line) {
        if ($line['account_code_id'] === $account_id) return $line['amount'];
    }
    return null;
}

// 1. Pelanggan, IDR, tanpa potongan: piutang kredit 100, bank debit 100.
$r = buildFinancePaymentSettlementLines(settlement_base());
check_eq('pelanggan IDR: jumlah baris 2', count($r['lines']), 2, $failures, $total);
check_eq('pelanggan IDR: piutang -100', line_for($r['lines'], 'ar'), '-100.00', $failures, $total);
check_eq('pelanggan IDR: bank +100', line_for($r['lines'], 'bank'), '100.00', $failures, $total);
check_eq('pelanggan IDR: seimbang', debit_equivalent_sum($r['lines']), '0.00', $failures, $total);

// 2. Pelanggan dengan diskon 5, PPh 5, biaya bank 2. Piutang lunas 110, kas masuk 98.
$r = buildFinancePaymentSettlementLines(settlement_base([
    'paid' => '100.00', 'discount' => '5.00', 'withholding' => '5.00', 'bank_fee' => '2.00',
]));
check_eq('pelanggan + PPh + biaya: piutang -110 (paid+diskon+PPh)', line_for($r['lines'], 'ar'), '-110.00', $failures, $total);
check_eq('pelanggan + PPh + biaya: bank +98 (paid-biaya)', line_for($r['lines'], 'bank'), '98.00', $failures, $total);
check_eq('pelanggan + PPh + biaya: PPh dibayar dimuka +5', line_for($r['lines'], 'wh_ar'), '5.00', $failures, $total);
check_eq('pelanggan + PPh + biaya: beban biaya bank +2', line_for($r['lines'], 'fee'), '2.00', $failures, $total);
check_eq('pelanggan + PPh + biaya: diskon +5', line_for($r['lines'], 'disc'), '5.00', $failures, $total);
check_eq('pelanggan + PPh + biaya: seimbang', debit_equivalent_sum($r['lines']), '0.00', $failures, $total);

// 3. Supplier dengan diskon 5, PPh 5, biaya bank 2. Hutang lunas 110, kas keluar 92 (paid + biaya).
$r = buildFinancePaymentSettlementLines(settlement_base([
    'is_customer' => false, 'paid' => '100.00', 'discount' => '5.00', 'withholding' => '5.00', 'bank_fee' => '2.00',
    'party_account_id' => 'ap', 'withholding_account_id' => 'wh_ap', 'bank_fee_account_id' => 'fee',
]));
check_eq('supplier + PPh + biaya: hutang -110 (debit 110)', line_for($r['lines'], 'ap'), '-110.00', $failures, $total);
check_eq('supplier + PPh + biaya: bank -102 (paid+biaya)', line_for($r['lines'], 'bank'), '-102.00', $failures, $total);
check_eq('supplier + PPh + biaya: hutang PPh +5 (kredit)', line_for($r['lines'], 'wh_ap'), '5.00', $failures, $total);
check_eq('supplier + PPh + biaya: diskon -5 (kredit)', line_for($r['lines'], 'disc'), '-5.00', $failures, $total);
check_eq('supplier + PPh + biaya: seimbang', debit_equivalent_sum($r['lines']), '0.00', $failures, $total);

// 4. Valas, pelanggan: invoice kurs 15000, bayar kurs 16000. Rugi/laba kurs dibukukan ke selisih kurs.
$r = buildFinancePaymentSettlementLines(settlement_base([
    'paid' => '100.00', 'payment_kurs' => '16000.000000', 'invoice_kurs' => '15000.000000',
]));
check_eq('valas pelanggan: piutang -1.500.000 (kurs invoice)', line_for($r['lines'], 'ar'), '-1500000.00', $failures, $total);
check_eq('valas pelanggan: bank +1.600.000 (kurs bayar)', line_for($r['lines'], 'bank'), '1600000.00', $failures, $total);
check_eq('valas pelanggan: selisih kurs = laba (beban -100.000)', line_for($r['lines'], 'fx_exp'), '-100000.00', $failures, $total);
check_eq('valas pelanggan: seimbang', debit_equivalent_sum($r['lines']), '0.00', $failures, $total);

// 5. Valas, supplier, dengan PPh dan biaya: selisih kurs ke akun pendapatan (kredit normal).
$r = buildFinancePaymentSettlementLines(settlement_base([
    'is_customer' => false, 'paid' => '100.00', 'discount' => '0', 'withholding' => '10.00', 'bank_fee' => '1.00',
    'payment_kurs' => '16000.000000', 'invoice_kurs' => '15000.000000',
    'party_account_id' => 'ap', 'withholding_account_id' => 'wh_ap', 'fx_account_id' => 'fx_rev', 'fx_account_type' => 'revenue',
]));
check_eq('valas supplier + PPh: seimbang (akun pendapatan)', debit_equivalent_sum($r['lines']), '0.00', $failures, $total);

// 5b. Pelunasan dari uang muka pelanggan: kas = liabilitas uang muka (debit), dengan diskon dan PPh.
$r = buildFinancePaymentSettlementLines(settlement_base([
    'paid' => '100.00', 'discount' => '5.00', 'withholding' => '5.00', 'cash_is_liability' => true,
    'bank_account_code_id' => 'adv',
]));
check_eq('uang muka: liabilitas didebit 100', line_for($r['lines'], 'adv'), '-100.00', $failures, $total);
check_eq('uang muka: seimbang dengan diskon dan PPh', debit_equivalent_sum($r['lines']), '0.00', $failures, $total);

// 6. Selisih kurs ada tapi akun selisih kurs belum diatur: fx_pending, tidak ada baris selisih.
$r = buildFinancePaymentSettlementLines(settlement_base([
    'paid' => '100.00', 'payment_kurs' => '16000.000000', 'invoice_kurs' => '15000.000000', 'fx_account_id' => null, 'fx_account_type' => null,
]));
check_eq('fx belum diatur: fx_pending', $r['fx_pending'], true, $failures, $total);
check_eq('fx belum diatur: tanpa baris selisih', count($r['lines']), 2, $failures, $total);

// 7. Tanpa selisih kurs, fx_pending tidak aktif walau akun kosong.
$r = buildFinancePaymentSettlementLines(settlement_base(['fx_account_id' => null, 'fx_account_type' => null]));
check_eq('tanpa selisih kurs: fx_pending false', $r['fx_pending'], false, $failures, $total);

// 8. Input yang tidak lengkap ditolak.
check_throws('diskon > 0 tanpa akun diskon ditolak', fn() => buildFinancePaymentSettlementLines(settlement_base([
    'discount' => '5.00', 'discount_account_id' => null])), $failures, $total);
check_throws('PPh > 0 tanpa akun PPh ditolak', fn() => buildFinancePaymentSettlementLines(settlement_base([
    'withholding' => '5.00', 'withholding_account_id' => null])), $failures, $total);
check_throws('biaya bank > 0 tanpa akun biaya ditolak', fn() => buildFinancePaymentSettlementLines(settlement_base([
    'bank_fee' => '2.00', 'bank_fee_account_id' => null])), $failures, $total);
check_throws('nilai negatif ditolak', fn() => buildFinancePaymentSettlementLines(settlement_base([
    'withholding' => '-5.00'])), $failures, $total);
check_throws('akun bank kosong ditolak', fn() => buildFinancePaymentSettlementLines(settlement_base([
    'bank_account_code_id' => ''])), $failures, $total);

// 9. Uji acak: kombinasi nilai dua desimal dengan kurs apa pun harus selalu seimbang.
mt_srand(20261225);
$random_failures = 0;
$random_runs     = 2000;
for ($i = 0; $i < $random_runs; $i++) {
    $is_customer = (bool)mt_rand(0, 1);
    $foreign     = (bool)mt_rand(0, 1);
    $paid        = number_format(mt_rand(1, 500000) / 100, 2, '.', '');
    $discount    = mt_rand(0, 2) === 0 ? '0' : number_format(mt_rand(0, 50000) / 100, 2, '.', '');
    $withholding = mt_rand(0, 2) === 0 ? '0' : number_format(mt_rand(0, 50000) / 100, 2, '.', '');
    $bank_fee    = mt_rand(0, 2) === 0 ? '0' : number_format(mt_rand(0, min(99999, (int)$paid * 100)) / 100, 2, '.', '');
    $payment_kurs = $foreign ? number_format(mt_rand(10000, 17000) + mt_rand(0, 999999) / 1000000, 6, '.', '') : '1.000000';
    $invoice_kurs = $foreign ? number_format(mt_rand(10000, 17000) + mt_rand(0, 999999) / 1000000, 6, '.', '') : '1.000000';
    $r = buildFinancePaymentSettlementLines(settlement_base([
        'is_customer' => $is_customer,
        'paid' => $paid, 'discount' => $discount, 'withholding' => $withholding, 'bank_fee' => $bank_fee,
        'payment_kurs' => $payment_kurs, 'invoice_kurs' => $invoice_kurs,
        'party_account_id' => $is_customer ? 'ar' : 'ap',
        'withholding_account_id' => $is_customer ? 'wh_ar' : 'wh_ap',
        'fx_account_type' => 'expense',
    ]));
    if (debit_equivalent_sum($r['lines']) !== '0.00') {
        $random_failures++;
        if ($random_failures <= 3) {
            echo "FAIL: acak #$i tidak seimbang: paid=$paid disc=$discount wh=$withholding fee=$bank_fee kurs=$payment_kurs/$invoice_kurs" . PHP_EOL;
        }
    }
}
check_eq("acak $random_runs kombinasi seimbang", $random_failures, 0, $failures, $total);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
