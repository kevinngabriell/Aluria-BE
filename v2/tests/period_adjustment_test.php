<?php
// Rumus murni penyesuaian persediaan dan laba kotor. Jalankan: php v2/tests/period_adjustment_test.php
// Alur lengkap dengan database ada di tests/security/PeriodAdjustmentTest.php.
if (!defined('APP_SCHEMA')) define('APP_SCHEMA', 'test');
require_once __DIR__ . '/_env.php';
require_once __DIR__ . '/../helpers/inventory_adjustment.php';
require_once __DIR__ . '/../helpers/gross_profit.php';
require_once __DIR__ . '/../helpers/fx_subledger_revaluation.php';

$pass = 0;
$fail = 0;
function check(string $label, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; return; }
    $fail++;
    echo "GAGAL $label\n  dapat: " . json_encode($actual) . "\n  harus: " . json_encode($expected) . "\n";
}

// Barang diterima vs difakturkan, per PO dan produk.
$q = fn(string $qty, string $value) => ['qty' => $qty, 'value' => $value];
check('belum ada faktur', goodsNotInvoicedTotals(['po|a' => $q('10', '10000')], []), ['accrued' => '10000.00', 'in_transit' => '0.00', 'net' => '10000.00']);
check('faktur sebagian', goodsNotInvoicedTotals(['po|a' => $q('10', '10000')], ['po|a' => $q('4', '4000')])['net'], '6000.00');
check('faktur duluan', goodsNotInvoicedTotals([], ['po|a' => $q('5', '7500')]), ['accrued' => '0.00', 'in_transit' => '7500.00', 'net' => '-7500.00']);
check('qty cocok, kurs beda', goodsNotInvoicedTotals(['po|a' => $q('10', '160000')], ['po|a' => $q('10', '165000')])['net'], '0.00');
check('PO lain tidak saling menutup', goodsNotInvoicedTotals(['po1|a' => $q('10', '10000')], ['po2|a' => $q('10', '10000')]), ['accrued' => '10000.00', 'in_transit' => '10000.00', 'net' => '0.00']);

// HPP = kenaikan GRNI - kenaikan persediaan.
check('HPP penyesuaian', inventoryAdjustmentCogs('6000.00', '10000.00'), '4000.00');
check('HPP turun saat persediaan naik', inventoryAdjustmentCogs('6000.00', '0.00'), '-6000.00');

check('rentang bulan lintas tahun', monthRange('2025-11', '2026-02'), ['2025-11', '2025-12', '2026-01', '2026-02']);
check('akhir bulan lampau', inventoryAdjustmentDate('2026-02', '2026-12-27'), '2026-02-28');
check('bulan berjalan memakai hari ini', inventoryAdjustmentDate('2026-12', '2026-12-27'), '2026-12-27');

// Laba kotor: retur dan void sudah bertanda minus di barisnya.
$rev  = [['product_id' => 'a', 'product_name' => 'A', 'month' => '2026-10', 'quantity' => '4', 'revenue' => '6000'],
         ['product_id' => 'a', 'product_name' => 'A', 'month' => '2026-11', 'quantity' => '-1', 'revenue' => '-1500']];
$cost = [['product_id' => 'a', 'product_name' => 'A', 'month' => '2026-10', 'quantity' => '4', 'cogs' => '4000'],
         ['product_id' => 'a', 'product_name' => 'A', 'month' => '2026-11', 'quantity' => '-1', 'cogs' => '-1000'],
         ['product_id' => 'b', 'product_name' => 'B', 'month' => '2026-11', 'quantity' => '2', 'cogs' => '500']];
$by_product = mergeGrossProfit($rev, $cost, fn($r) => $r['product_id']);
check('per produk', [$by_product['a']['revenue'], $by_product['a']['cogs'], $by_product['a']['gross_profit'], $by_product['a']['margin_percent']], ['4500.00', '3000.00', '1500.00', 33.33]);
check('dikirim belum difakturkan', [$by_product['b']['revenue'], $by_product['b']['gross_profit'], $by_product['b']['margin_percent']], ['0.00', '-500.00', 0]);
$by_month = mergeGrossProfit($rev, $cost, fn($r) => $r['month']);
check('per bulan', [$by_month['2026-10']['gross_profit'], $by_month['2026-11']['gross_profit']], ['2000.00', '-1000.00']);
check('total produk = total bulan', grossProfitTotals($by_product), grossProfitTotals($by_month));

// Revaluasi: piutang naik = laba kurs, utang naik = rugi kurs.
$sum = fn(array $lines) => array_column($lines, 'amount');
check('piutang naik', $sum(buildSubledgerRevaluationLines('ar', 'asset', '50000', 'fx', 'revenue')), ['50000.00', '50000.00']);
check('utang naik', $sum(buildSubledgerRevaluationLines('ap', 'liability', '50000', 'fx', 'revenue')), ['50000.00', '-50000.00']);

echo "$pass lulus, $fail gagal\n";
exit($fail ? 1 : 0);
