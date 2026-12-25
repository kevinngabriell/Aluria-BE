<?php
/**
 * Regression test untuk R2-BE-16 (rata-rata bergerak) dan R2-BE-19 (harga lot tujuan transfer).
 * Run: php tests/warehouse_valuation_test.php
 * Tanpa DB: hanya fungsi murni di v2/helpers/inventory_valuation.php.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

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
$near = function (string $a, string $b, float $tolerance = 0.000001): bool {
    return abs((float)$a - (float)$b) <= $tolerance;
};

// R2-BE-16: beli 100 kg @8.000 dan 100 kg @10.000 (total 1.800.000), jual 100 kg dua kali.
// Dengan rata-rata bergerak, HPP total harus 1.800.000 (bukan 1.900.000) dan sisa persediaan nol.
$qty   = '0';
$value = '0';
$r     = movingAverageInflow($qty, $value, '100', '8000');
$qty   = $r['qty'];
$value = $r['value'];
$r     = movingAverageInflow($qty, $value, '100', '10000');
$qty   = $r['qty'];
$value = $r['value'];
$expect(bccomp($value, '1800000', 6) === 0, 'avg: nilai persediaan setelah beli 1.800.000');
$expect(bccomp($qty, '200', 3) === 0, 'avg: qty setelah beli 200');
$expect(movingAverageUnit($qty, $value) === '9000.000000', 'avg: rata-rata 9.000');

$o1 = movingAverageOutflow($qty, $value, '100');
$expect(bccomp($o1['cost'], '900000', 6) === 0, 'avg: HPP penjualan pertama 900.000');
$expect(bccomp($o1['value'], '900000', 6) === 0, 'avg: sisa nilai 900.000');
$expect(bccomp($o1['qty'], '100', 3) === 0, 'avg: sisa qty 100');
$expect($o1['unit'] === '9000.000000', 'avg: unit keluar sama dengan rata-rata (tidak berubah karena keluar)');

$o2 = movingAverageOutflow($o1['qty'], $o1['value'], '100');
$expect(bccomp($o2['cost'], '900000', 6) === 0, 'avg: HPP penjualan kedua 900.000');
$expect(bccomp($o2['value'], '0', 6) === 0 && bccomp($o2['qty'], '0', 3) === 0, 'avg: sisa persediaan nol');
$total_hpp = bcadd($o1['cost'], $o2['cost'], 6);
$expect(bccomp($total_hpp, '1800000', 6) === 0, 'avg: total HPP = pembelian 1.800.000 (bukan 1.900.000)');

// Keluar sebagian dengan pembulatan: sisa nilai tidak boleh tertinggal saat saldo habis.
$p1 = movingAverageOutflow('3', '10', '1');
$p2 = movingAverageOutflow($p1['qty'], $p1['value'], '2');
$expect(bccomp($p2['value'], '0', 6) === 0, 'avg: pembulatan tidak menyisakan nilai saat saldo habis');
$expect($near(bcadd($p1['cost'], $p2['cost'], 6), '10'), 'avg: pembulatan 3 qty / 10 = 10 total');

// Keluar lebih dari saldo ditolak.
$threw = false;
try {
    movingAverageOutflow('10', '100', '11');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
$expect($threw, 'avg: keluar melebihi saldo ditolak');

// Saldo kosong: rata-rata tidak ada.
$expect(movingAverageUnit('0', '0') === null, 'avg: saldo nol tidak punya rata-rata');

// R2-BE-19: lot tujuan 50 kg @12.000 menerima 100 kg @10.000 dari sumber.
// Harga lot gabungan = (50 x 12.000 + 100 x 10.000) / 150 = 10.666,67. Nilai total harus 1.600.000.
$unit = weightedLotUnitCost('12000', '50', '100', '10000');
$expect($near(bcmul('150', $unit, 2), '1600000', 0.5), 'transfer: lot gabungan bernilai 1.600.000, bukan 1.800.000');
$expect(weightedLotUnitCost(null, '0', '100', '10000') === '10000.0000', 'transfer: lot tujuan kosong memakai harga sumber');
$expect(weightedLotUnitCost('12000', '0', '100', '10000') === '10000.0000', 'transfer: lot tujuan tanpa saldo memakai harga sumber');

// Masuk ke saldo yang tidak lengkap menambah qty tetapi tidak menambah nilai (dicatat di kode pemanggil).
$inflow = movingAverageInflow('10', '100', '5', '20');
$expect(bccomp($inflow['value'], '200', 6) === 0 && bccomp($inflow['qty'], '15', 3) === 0, 'avg: masuk menambah qty dan nilai');

echo "PASS: $passes, FAIL: $failures\n";
exit($failures > 0 ? 1 : 0);
