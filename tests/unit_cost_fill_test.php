<?php
/**
 * K1: pengisian harga lot (unit-cost-fill) tanpa database.
 * Run: php tests/unit_cost_fill_test.php
 * Tercakup: validasi input untuk mode last_purchase dan manual, dan perhitungan saldo nilai dari lot.
 * Yang butuh MySQL (lastPurchaseUnitCost, fillUnitCosts, penolakan aktivasi) belum tercakup di sini.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/v2/helpers/unit_cost_fill_rules.php';
require_once dirname(__DIR__) . '/v2/helpers/inventory_valuation.php';

$failures = 0;
$passes   = 0;
$expect = function (bool $actual, string $label) use (&$failures, &$passes): void {
    if ($actual) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL: $label\n";
    }
};
$throws = function (callable $fn, int $code = 400): bool {
    try {
        $fn();
    } catch (BusinessRuleException $e) {
        return $e->getCode() === $code;
    }
    return false;
};

// Mode manual: unit_cost wajib angka > 0, disimpan dengan 4 desimal.
$items = normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => '12500.5']]);
$expect($items === [['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => '12500.5000']], 'manual: unit_cost dinormalisasi');
$expect($throws(fn() => normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'manual']])), 'manual: unit_cost kosong ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => '0']])), 'manual: unit_cost nol ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => '-5']])), 'manual: unit_cost negatif ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => 'abc']])), 'manual: unit_cost bukan angka ditolak');
$float_items = normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => 12000.25]]);
$expect($float_items[0]['unit_cost'] === '12000.2500', 'manual: unit_cost angka JSON diterima');

// Mode last_purchase: harga dari server, jadi unit_cost dari klien diabaikan.
$items = normalizeUnitCostFillItems([['lot_id' => 'L2', 'mode' => 'last_purchase', 'unit_cost' => '999']]);
$expect($items === [['lot_id' => 'L2', 'mode' => 'last_purchase', 'unit_cost' => null]], 'last_purchase: unit_cost klien diabaikan');
$items = normalizeUnitCostFillItems([['lot_id' => 'L2', 'mode' => 'last_purchase']]);
$expect($items[0]['mode'] === 'last_purchase' && $items[0]['unit_cost'] === null, 'last_purchase: tanpa unit_cost tetap valid');

// Mode tidak dikenal, lot_id kosong, lot ganda, dan daftar kosong ditolak.
$expect($throws(fn() => normalizeUnitCostFillItems([['lot_id' => 'L1', 'mode' => 'average', 'unit_cost' => '1']])), 'mode tidak dikenal ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems([['lot_id' => ' ', 'mode' => 'manual', 'unit_cost' => '1']])), 'lot_id kosong ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems([
    ['lot_id' => 'L1', 'mode' => 'last_purchase'],
    ['lot_id' => 'L1', 'mode' => 'manual', 'unit_cost' => '1'],
])), 'lot ganda ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems([])), 'daftar kosong ditolak');
$expect($throws(fn() => normalizeUnitCostFillItems(null)), 'items null ditolak');

// Saldo nilai dari lot: semua lot berharga -> lengkap dan nilai = sum(saldo x harga).
$v = valuationFromLotRows([
    ['end_balance' => '10.000', 'unit_cost' => '8000.0000'],
    ['end_balance' => '5.000', 'unit_cost' => '10000.0000'],
]);
$expect(bccomp($v['qty'], '15', 3) === 0, 'valuasi: qty sum lot');
$expect(bccomp($v['value'], '130000', 6) === 0, 'valuasi: nilai 10x8000 + 5x10000');
$expect($v['complete'] === true, 'valuasi: lengkap bila semua lot berharga');

// Lot bersaldo tanpa harga membuat saldo tidak lengkap; lot tanpa saldo tanpa harga tidak mengganggu.
$v = valuationFromLotRows([
    ['end_balance' => '10.000', 'unit_cost' => '8000.0000'],
    ['end_balance' => '4.000', 'unit_cost' => null],
    ['end_balance' => '0.000', 'unit_cost' => null],
]);
$expect($v['complete'] === false, 'valuasi: lot bersaldo tanpa harga = tidak lengkap');
$expect(bccomp($v['value'], '80000', 6) === 0, 'valuasi: lot tanpa harga tidak ikut nilai');
$v = valuationFromLotRows([['end_balance' => '0.000', 'unit_cost' => null]]);
$expect($v['complete'] === true && bccomp($v['qty'], '0', 3) === 0, 'valuasi: saldo nol selalu lengkap');

echo "PASS: $passes, FAIL: $failures\n";
exit($failures > 0 ? 1 : 0);
