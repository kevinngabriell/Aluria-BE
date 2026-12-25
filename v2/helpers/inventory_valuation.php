<?php
// Nilai persediaan (R2-BE-16, R2-BE-19): perhitungan rata-rata bergerak per produk dan lokasi.
//
// File ini hanya berisi fungsi murni (tanpa koneksi DB) supaya bisa diuji dari tests/ dengan CLI.
// Saldo nilai yang dipakai helper gudang disimpan di tabel warehouse_stock_valuation:
//   qty      = qty persediaan berjalan per produk dan lokasi
//   value    = nilai persediaan berjalan (rata-rata bergerak = value / qty)
//   is_complete = 0 kalau ada qty bersaldo yang lot-nya belum punya harga beli (nilainya tidak bisa dihitung jujur)
//
// Aturan: keluar (stok keluar, transfer keluar) memakai rata-rata saat itu dan tidak mengubah rata-rata.
// Masuk menambah nilai sebesar qty x harga masuk.

require_once __DIR__ . '/sql_numeric.php';

const VALUATION_QTY_SCALE   = 3;
const VALUATION_VALUE_SCALE = 6;
const VALUATION_UNIT_SCALE  = 6;

/**
 * Rata-rata bergerak dari saldo (qty, value). Null bila qty nol (rata-rata tidak ada).
 */
function movingAverageUnit(string $qty, string $value): ?string {
    if (bccomp($qty, '0', VALUATION_QTY_SCALE) <= 0) {
        return null;
    }
    return bcdiv($value, $qty, VALUATION_UNIT_SCALE);
}

/**
 * Keluar $out_qty dari saldo (qty, value) dengan rata-rata bergerak.
 * Mengembalikan ['unit' => rata-rata, 'cost' => nilai keluar, 'qty' => saldo qty baru, 'value' => saldo nilai baru].
 * Keluar seluruh saldo mengambil seluruh nilai (sisa pembulatan tidak tertinggal di saldo).
 */
function movingAverageOutflow(string $qty, string $value, string $out_qty): array {
    if (bccomp($out_qty, '0', VALUATION_QTY_SCALE) <= 0) {
        throw new InvalidArgumentException('Qty keluar harus lebih dari 0');
    }
    $unit = movingAverageUnit($qty, $value);
    if ($unit === null) {
        throw new InvalidArgumentException('Saldo kosong, rata-rata tidak bisa dihitung');
    }
    if (bccomp($out_qty, $qty, VALUATION_QTY_SCALE) > 0) {
        throw new InvalidArgumentException('Qty keluar melebihi saldo');
    }
    $new_qty = bcsub($qty, $out_qty, VALUATION_QTY_SCALE);
    if (bccomp($new_qty, '0', VALUATION_QTY_SCALE) === 0) {
        $cost      = $value;
        $new_value = '0';
    } else {
        $cost      = bcmul($out_qty, $unit, VALUATION_VALUE_SCALE);
        $new_value = bcsub($value, $cost, VALUATION_VALUE_SCALE);
    }
    return ['unit' => $unit, 'cost' => $cost, 'qty' => $new_qty, 'value' => $new_value];
}

/**
 * Masuk $in_qty dengan harga satuan $in_unit ke saldo (qty, value). Mengembalikan saldo baru.
 */
function movingAverageInflow(string $qty, string $value, string $in_qty, string $in_unit): array {
    if (bccomp($in_qty, '0', VALUATION_QTY_SCALE) <= 0) {
        throw new InvalidArgumentException('Qty masuk harus lebih dari 0');
    }
    return [
        'qty'   => bcadd($qty, $in_qty, VALUATION_QTY_SCALE),
        'value' => bcadd($value, bcmul($in_qty, $in_unit, VALUATION_VALUE_SCALE), VALUATION_VALUE_SCALE),
    ];
}

/**
 * Harga satuan lot setelah digabung dengan $in_qty berharga $in_unit (rata-rata tertimbang, BE-19).
 * Lot kosong atau tanpa harga memakai harga masuk langsung.
 */
function weightedLotUnitCost(?string $lot_unit, string $lot_qty, string $in_qty, string $in_unit): string {
    if ($lot_unit === null || bccomp($lot_qty, '0', VALUATION_QTY_SCALE) <= 0) {
        return bcadd($in_unit, '0', 4);
    }
    $total_qty   = bcadd($lot_qty, $in_qty, VALUATION_QTY_SCALE);
    $total_value = bcadd(bcmul($lot_qty, $lot_unit, VALUATION_VALUE_SCALE), bcmul($in_qty, $in_unit, VALUATION_VALUE_SCALE), VALUATION_VALUE_SCALE);
    return bcdiv($total_value, $total_qty, 4);
}
