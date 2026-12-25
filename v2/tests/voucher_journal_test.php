<?php
// Unit check for buildVoucherJournalLines() and financeTransactionRateSql() (D, C).
// Run: php tests/voucher_journal_test.php   (exit 0 = all passed)
// Only pure functions are covered; postFinanceTransactionJournal() needs a database.

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/finance_transaction_journal.php';

$failures = 0;
$total    = 0;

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
    } catch (VoucherJournalException $e) {
        echo "ok:   $name" . PHP_EOL;
    }
}

function amounts(array $lines): array {
    return array_map(fn($l) => [$l['account_code_id'], $l['amount']], $lines);
}

function sum_debit_equiv(array $lines, array $types): string {
    $sum = '0';
    foreach ($lines as $l) {
        $debit_normal = in_array($types[$l['account_code_id']], ['asset', 'expense'], true);
        $sum = bcadd($sum, $debit_normal ? $l['amount'] : bcmul($l['amount'], '-1', 2), 2);
    }
    return $sum;
}

// ── Rekening IDR ─────────────────────────────────────────────────────────────
$types = ['BANK' => 'asset', 'BIAYA' => 'expense', 'PIUTANG' => 'asset', 'PENDAPATAN' => 'revenue'];

// Kas keluar 1.000.000 dibagi dua akun beban.
$lines = buildVoucherJournalLines('BANK', '1000000', '1', 'credit', [
    ['account_code_id' => 'BIAYA', 'amount' => '600000', 'account_type' => 'expense'],
    ['account_code_id' => 'BIAYA', 'amount' => '400000', 'account_type' => 'expense'],
]);
check_eq('IDR kas keluar: sisi bank negatif', $lines[0]['amount'], '-1000000.00', $failures, $total);
check_eq('IDR kas keluar: sum debit-equiv = 0', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// Kas masuk (debit) dari pendapatan.
$lines = buildVoucherJournalLines('BANK', '250000', '1', 'debit', [
    ['account_code_id' => 'PENDAPATAN', 'amount' => '250000', 'account_type' => 'revenue'],
]);
check_eq('IDR kas masuk: sisi bank positif', $lines[0]['amount'], '250000.00', $failures, $total);
check_eq('IDR kas masuk: sum = 0', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// ── Rekening valas (USD @ 15.500) ───────────────────────────────────────────
// 100 USD = 1.550.000 IDR. Dibagi 33,33 + 33,33 + 33,34 USD (dalam IDR: 516.615 + 516.615 + 516.770).
$lines = buildVoucherJournalLines('BANK', '100', '15500', 'credit', [
    ['account_code_id' => 'BIAYA', 'amount' => '33.33', 'account_type' => 'expense'],
    ['account_code_id' => 'BIAYA', 'amount' => '33.33', 'account_type' => 'expense'],
    ['account_code_id' => 'BIAYA', 'amount' => '33.34', 'account_type' => 'expense'],
]);
check_eq('USD kas keluar: sisi bank = -1550000.00', $lines[0]['amount'], '-1550000.00', $failures, $total);
check_eq('USD: sum debit-equiv = 0 (setelah pembulatan)', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// Selisih pembulatan masuk ke sisi lawan terbesar, bukan akun selisih.
$lines = buildVoucherJournalLines('BANK', '1', '0.333333', 'credit', [
    ['account_code_id' => 'BIAYA', 'amount' => '1', 'account_type' => 'expense'],
]);
check_eq('pembulatan: bank = -0.33', $lines[0]['amount'], '-0.33', $failures, $total);
check_eq('pembulatan: lawan menyerap selisih', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// Selisih nyata: bank 3 x 0,333333 = 1,00; tiga lawan masing-masing 0,33 = 0,99. Selisih 0,01 masuk ke lawan pertama (terbesar, seri).
$lines = buildVoucherJournalLines('BANK', '3', '0.333333', 'credit', [
    ['account_code_id' => 'BIAYA', 'amount' => '1', 'account_type' => 'expense'],
    ['account_code_id' => 'BIAYA', 'amount' => '1', 'account_type' => 'expense'],
    ['account_code_id' => 'BIAYA', 'amount' => '1', 'account_type' => 'expense'],
]);
check_eq('residual: bank = -1.00', $lines[0]['amount'], '-1.00', $failures, $total);
check_eq('residual: lawan pertama menyerap 0,01', $lines[1]['amount'], '0.34', $failures, $total);
check_eq('residual: lawan lain tetap 0,33', $lines[2]['amount'], '0.33', $failures, $total);
check_eq('residual: sum = 0', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// Akun aset lawan (debit-normal) juga seimbang.
$lines = buildVoucherJournalLines('BANK', '50', '15500', 'debit', [
    ['account_code_id' => 'PIUTANG', 'amount' => '50', 'account_type' => 'asset'],
]);
check_eq('aset lawan: sum = 0', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// ── Campuran akun per baris (R2-BE-04) ──────────────────────────────────────
// Kas keluar 10 jt: beban gaji 6 jt + setoran hutang PPh 21 4 jt. Hutang didebit (-4 jt), bukan dikredit.
$types['HUTANG'] = 'liability';
$lines = buildVoucherJournalLines('BANK', '10000000', '1', 'credit', [
    ['account_code_id' => 'BIAYA', 'amount' => '6000000', 'account_type' => 'expense'],
    ['account_code_id' => 'HUTANG', 'amount' => '4000000', 'account_type' => 'liability'],
]);
check_eq('campuran: bank = -10.000.000', $lines[0]['amount'], '-10000000.00', $failures, $total);
check_eq('campuran: beban = +6.000.000', $lines[1]['amount'], '6000000.00', $failures, $total);
check_eq('campuran: hutang = -4.000.000 (debit)', $lines[2]['amount'], '-4000000.00', $failures, $total);
check_eq('campuran: sum debit-equiv = 0', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// Kas masuk 1 jt dari pendapatan dan penerimaan hutang 0,5 jt: pendapatan dikredit (-), hutang dikredit (+).
$lines = buildVoucherJournalLines('BANK', '1500000', '1', 'debit', [
    ['account_code_id' => 'PENDAPATAN', 'amount' => '1000000', 'account_type' => 'revenue'],
    ['account_code_id' => 'HUTANG', 'amount' => '500000', 'account_type' => 'liability'],
]);
check_eq('campuran masuk: pendapatan = +1.000.000 (kredit, tanda sama dengan kas masuk)', $lines[1]['amount'], '1000000.00', $failures, $total);
check_eq('campuran masuk: hutang = +500.000 (kredit)', $lines[2]['amount'], '500000.00', $failures, $total);
check_eq('campuran masuk: sum debit-equiv = 0', sum_debit_equiv($lines, $types), '0.00', $failures, $total);

// ── Validasi input ──────────────────────────────────────────────────────────
check_throws('kurs nol ditolak', fn() => buildVoucherJournalLines('BANK', '1', '0', 'debit', [
    ['account_code_id' => 'PENDAPATAN', 'amount' => '1', 'account_type' => 'revenue'],
]), $failures, $total);
check_throws('category_type tidak dikenal ditolak', fn() => buildVoucherJournalLines('BANK', '1', '1', 'x', [
    ['account_code_id' => 'PENDAPATAN', 'amount' => '1', 'account_type' => 'revenue'],
]), $failures, $total);
check_throws('tanpa detail ditolak', fn() => buildVoucherJournalLines('BANK', '1', '1', 'debit', []), $failures, $total);

// ── financeTransactionRateSql ───────────────────────────────────────────────
check_eq('rate: IDR selalu 1 walau input diisi', financeTransactionRateSql('IDR', '15000'), '1', $failures, $total);
check_eq('rate: rekening tanpa currency = 1', financeTransactionRateSql(null, null), '1', $failures, $total);
check_eq('rate: valas dengan kurs valid', financeTransactionRateSql('USD', '15500.5'), '15500.5', $failures, $total);
check_eq('rate: valas tanpa kurs = null', financeTransactionRateSql('USD', null), null, $failures, $total);
check_eq('rate: valas kurs nol = null', financeTransactionRateSql('USD', '0'), null, $failures, $total);
check_eq('rate: valas kurs tidak valid = null', financeTransactionRateSql('USD', '1; DROP'), null, $failures, $total);

// BE-96: transfer antar rekening (dua kaki seimbang) dan aturan jenis kategori voucher.
$tr = buildTransferJournalLines('acc-bank-a', 'acc-bank-b', '1500000.00', '1');
check_eq('transfer: dua kaki', count($tr), 2, $failures, $total);
check_eq('transfer: kaki keluar negatif', $tr[0]['amount'], '-1500000.00', $failures, $total);
check_eq('transfer: kaki masuk positif', $tr[1]['amount'], '1500000.00', $failures, $total);
check_eq('transfer: seimbang (jumlah 0)', bcadd($tr[0]['amount'], $tr[1]['amount'], 2), '0.00', $failures, $total);
$tr_valas = buildTransferJournalLines('acc-usd-a', 'acc-usd-b', '100.00', '15800.50');
check_eq('transfer valas: nilai IDR dibulatkan', $tr_valas[1]['amount'], '1580050.00', $failures, $total);
check_eq('transfer valas: tetap seimbang', bcadd($tr_valas[0]['amount'], $tr_valas[1]['amount'], 2), '0.00', $failures, $total);
check_throws('transfer: kurs nol ditolak', fn() => buildTransferJournalLines('a', 'b', '10.00', '0'), $failures, $total);

$kind_ok = true;
try { assertVoucherKindDetailTypes('advance', ['asset', 'asset']); assertVoucherKindDetailTypes('bank_fee', ['expense']); assertVoucherKindDetailTypes('standard', ['liability']); } catch (Throwable $e) { $kind_ok = false; }
check_eq('kind: tipe akun sesuai lolos', $kind_ok, true, $failures, $total);
$kind_bad = false;
try { assertVoucherKindDetailTypes('bank_fee', ['expense', 'asset']); } catch (BusinessRuleException $e) { $kind_bad = $e->getCode() === 400; }
check_eq('kind: biaya bank dengan akun aset ditolak (400)', $kind_bad, true, $failures, $total);

echo PHP_EOL . ($total - $failures) . "/$total passed" . PHP_EOL;
exit($failures === 0 ? 0 : 1);
