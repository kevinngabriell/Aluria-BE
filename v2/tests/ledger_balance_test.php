<?php
// Unit check untuk helpers/ledger_balance.php (Buku Besar, Neraca Saldo, dan saldo per halaman rincian).
// Run: php tests/ledger_balance_test.php   (exit 0 = all passed)

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/ledger_balance.php';

$failures = 0;
$total    = 0;

function check_ok(string $name, $actual, $expected): void {
    global $failures, $total;
    $total++;
    if ($actual === $expected) {
        echo "ok   $name\n";
        return;
    }
    $failures++;
    echo "FAIL $name\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
}

function acct(string $code, string $type, string $opening, string $inc, string $dec, string $prior = '0'): array {
    return ['account_code_id' => "id-$code", 'account_code' => $code, 'account_code_name' => $code, 'account_type' => $type,
        'is_deleted' => 0, 'opening_net' => $opening, 'increase' => $inc, 'decrease' => $dec, 'prior_year_net' => $prior];
}

// ── Saldo akhir tidak bergantung pada halaman ────────────────────────────────
// Saldo awal 100, mutasi periode +50 -20 +70 = 100, dua baris per halaman.
$p1 = ledgerPageBalances('100.00', '100.00', '0', '30.00');
$p2 = ledgerPageBalances('100.00', '100.00', '30.00', '70.00');
check_ok('closing balance is the same on every page', [$p1['closing_balance'], $p2['closing_balance']], ['200.00', '200.00']);
check_ok('page 1 ends at the running balance of its last row', $p1['page_closing_balance'], '130.00');
check_ok('page 2 starts where page 1 ended', $p2['page_opening_balance'], $p1['page_closing_balance']);
check_ok('last page ends at the closing balance', $p2['page_closing_balance'], $p2['closing_balance']);
check_ok('empty period keeps the opening balance',
    ledgerPageBalances('-5.50', '0.00', '0', '0.00'),
    ['closing_balance' => '-5.50', 'page_opening_balance' => '-5.50', 'page_closing_balance' => '-5.50']);

// ── Mutasi kotor ─────────────────────────────────────────────────────────────
check_ok('asset: increase is debit, decrease is credit', trialBalanceGrossMovement('asset', '500', '-300'), ['debit' => '500.00', 'credit' => '300.00']);
check_ok('liability: increase is credit, decrease is debit', trialBalanceGrossMovement('liability', '500', '-300'), ['debit' => '300.00', 'credit' => '500.00']);
check_ok('expense follows asset, revenue follows liability',
    [trialBalanceGrossMovement('expense', '10', '0'), trialBalanceGrossMovement('revenue', '10', '0')],
    [['debit' => '10.00', 'credit' => '0.00'], ['debit' => '0.00', 'credit' => '10.00']]);

// ── Neraca Saldo: contoh dua tahun ───────────────────────────────────────────
// 2025: modal 1000 masuk kas, penjualan 400 tunai, beban 700 tunai  -> rugi 300.
// 2026: penjualan 900 tunai, beban 250 tunai, kas dipakai bayar 100 lalu kembali 100.
$rows_2026 = [
    acct('1-0001', 'asset',   '700', '1000', '-350'),
    acct('3-0001', 'equity',  '1000', '0', '0'),
    acct('4-0001', 'revenue', '0', '900', '0', '400'),
    acct('5-0001', 'expense', '0', '250', '0', '700'),
];
$tb = buildTrialBalanceRows($rows_2026);
$by = [];
foreach ($tb['rows'] as $r) { $by[$r['is_virtual'] ? 'RE' : $r['account_code']] = $r; }

check_ok('cash shows gross movement, not the net', [$by['1-0001']['debit'], $by['1-0001']['credit']], ['1000.00', '350.00']);
check_ok('revenue opens at zero on 1 January', $by['4-0001']['opening'], ['debit' => '0.00', 'credit' => '0.00']);
check_ok('revenue closing holds this year only', $by['4-0001']['closing'], ['debit' => '0.00', 'credit' => '900.00']);
check_ok('prior-year loss sits on the virtual equity row (debit)', $by['RE']['opening'], ['debit' => '300.00', 'credit' => '0.00']);
check_ok('virtual row has no account id and no movement',
    [$by['RE']['account_code_id'], $by['RE']['account_code_name'], $by['RE']['debit'], $by['RE']['credit']], [null, 'Laba Ditahan', '0.00', '0.00']);
foreach (['opening', 'movement', 'closing'] as $k) {
    check_ok("$k totals balance", $tb['totals'][$k]['debit'], $tb['totals'][$k]['credit']);
}
check_ok('closing cash = opening + movement', $by['1-0001']['closing']['debit'], '1350.00');

// Laba tahun lalu berada di sisi kredit.
$profit = buildTrialBalanceRows([acct('4-0001', 'revenue', '0', '0', '0', '900'), acct('5-0001', 'expense', '0', '0', '0', '100'), acct('1-0001', 'asset', '800', '0', '0')]);
check_ok('accounts with prior-year activity only are hidden, profit goes to credit',
    array_map(fn($r) => [$r['account_code_name'], $r['closing']['credit']], $profit['rows']), [['1-0001', '0.00'], ['Laba Ditahan', '800.00']]);

// Mutasi yang saling menutup tetap terlihat.
$wash = buildTrialBalanceRows([acct('1-0002', 'asset', '0', '75', '-75')]);
check_ok('offsetting movement is still listed', [$wash['rows'][0]['debit'], $wash['rows'][0]['credit'], $wash['rows'][0]['closing']['debit']], ['75.00', '75.00', '0.00']);

// Tahun lama yang sudah ditutup lewat jurnal penutup: tidak ada baris virtual.
check_ok('closed prior year leaves no virtual row',
    count(buildTrialBalanceRows([acct('4-0001', 'revenue', '0', '10', '0', '0'), acct('1-0001', 'asset', '0', '10', '0')])['rows']), 2);

// ── Kondisi tanggal: saldo awal dan Laba Ditahan membagi habis mutasi lama ────
check_ok('year start follows date_from', ledgerNominalYearStart('2026-07-15'), '2026-01-01');
check_ok('opening condition resets nominal accounts at 1 January',
    glOpeningCondition('t', 'd', '2026-07-15'), "d < '2026-07-15' AND (t NOT IN ('revenue', 'expense') OR d >= '2026-01-01')");
check_ok('prior-year condition is the part the opening leaves out',
    ledgerPriorYearCondition('t', 'd', '2026-07-15'), "t IN ('revenue', 'expense') AND d < '2026-01-01'");

echo "\n" . ($total - $failures) . "/$total passed\n";
exit($failures === 0 ? 0 : 1);
