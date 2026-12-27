<?php
// Unit check untuk rumus laporan: total Anggaran (budget_totals.php), DPP Rekap PPN (vat_detail.php),
// dan persen Perbandingan (period_compare.php).
// Run: php tests/report_formula_test.php   (exit 0 = all passed)

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../helpers/budget_totals.php';
require_once __DIR__ . '/../helpers/vat_detail.php';
require_once __DIR__ . '/../helpers/period_compare.php';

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

// ── Anggaran ─────────────────────────────────────────────────────────────────
$t = budgetProfitTotals([
    ['account_type' => 'revenue', 'budget' => '1000.00', 'actual' => '900.00'],
    ['account_type' => 'expense', 'budget' => '600.00',  'actual' => '650.00'],
    ['account_type' => 'expense', 'budget' => '100.00',  'actual' => '0.00'],
]);
check_ok('budget: revenue total', $t['revenue'], ['budget' => '1000.00', 'actual' => '900.00', 'variance' => '-100.00']);
check_ok('budget: expense total', $t['expense'], ['budget' => '700.00', 'actual' => '650.00', 'variance' => '-50.00']);
check_ok('budget: profit is revenue minus expense, not their sum', $t['profit'], ['budget' => '300.00', 'actual' => '250.00', 'variance' => '-50.00']);
check_ok('budget: actual loss is negative', budgetProfitTotals([['account_type' => 'expense', 'budget' => '0.00', 'actual' => '40.00']])['profit']['actual'], '-40.00');
check_ok('budget: no rows gives zeros', budgetProfitTotals([])['profit'], ['budget' => '0.00', 'actual' => '0.00', 'variance' => '0.00']);

// ── DPP bertanda ─────────────────────────────────────────────────────────────
check_ok('vat: issued invoice counts as plus', vatSignedDpp('100.00', false, 1, 0), '100.00');
check_ok('vat: void of an earlier invoice counts as minus in the void month', vatSignedDpp('100.00', false, 0, 1), '-100.00');
check_ok('vat: issued and voided in the same range is zero', vatSignedDpp('100.00', false, 1, 1), '0.00');
check_ok('vat: return counts as minus', vatSignedDpp('30.00', true, 1, 0), '-30.00');
check_ok('vat: cancelled return in a later range counts as plus', vatSignedDpp('30.00', true, 0, 1), '30.00');
$rows = [
    ['side' => 'output', 'dpp' => '100.00', 'ppn' => '11.00'],
    ['side' => 'output', 'dpp' => '-30.00', 'ppn' => '-3.30'],
    ['side' => 'input',  'dpp' => '40.00',  'ppn' => '4.40'],
];
check_ok('vat: side totals', [vatSideTotals($rows, 'output'), vatSideTotals($rows, 'input')],
    [['dpp' => '70.00', 'ppn' => '7.70'], ['dpp' => '40.00', 'ppn' => '4.40']]);

// ── Baris faktur penjualan ───────────────────────────────────────────────────
$line = ['quantity' => '10', 'unit_price' => '1000', 'rate' => '11', 'tax_method' => 'item_tax', 'so_ppn_percentage' => '11', 'so_ppn_name' => 'PPN 11%'];
check_ok('vat line: 11%', vatSalesLineAmounts($line), ['10000.00', '1100.00']);
check_ok('vat line: 11/12 method is effectively 11%',
    vatSalesLineAmounts(['rate' => '12', 'tax_method' => 'ppn_master', 'so_ppn_percentage' => '12', 'so_ppn_name' => 'PPN 12% (11/12)'] + $line), ['10000.00', '1100.00']);

// ── Kurs ─────────────────────────────────────────────────────────────────────
$usd = vatLineToIdr(['unit_price' => '10', 'dpp' => '100.00', 'ppn' => '11.00', 'kurs' => '15880.0000']);
check_ok('vat line: foreign invoice is converted to IDR', [$usd['dpp'], $usd['ppn']], ['1588000.00', '174680.00']);
check_ok('vat line: empty rate means IDR', vatLineToIdr(['unit_price' => '10', 'dpp' => '100.00', 'ppn' => '11.00', 'kurs' => null])['dpp'], '100.00');

// ── Persen perbandingan ──────────────────────────────────────────────────────
$pct = fn(string $a, string $b) => periodCompareLine('k', 'L', $a, $b)['pct'];
check_ok('compare: positive base', $pct('150.00', '100.00'), '50.00');
check_ok('compare: positive base turning into a loss', $pct('-50.00', '100.00'), '-150.00');
check_ok('compare: zero base has no percent', $pct('150.00', '0.00'), null);
check_ok('compare: negative base has no percent', $pct('4563522010.11', '-356539013.43'), null);
check_ok('compare: the difference is still shown for a negative base', periodCompareLine('k', 'L', '200.00', '-100.00')['delta'], '300.00');

echo "\n" . ($total - $failures) . "/$total passed\n";
exit($failures === 0 ? 0 : 1);
