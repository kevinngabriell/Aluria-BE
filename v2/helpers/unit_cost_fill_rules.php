<?php
// K1: aturan murni (tanpa DB) untuk pengisian harga lot. Dipisah supaya bisa diuji dari tests/ dengan CLI.
// Lihat helpers/unit_cost_fill.php untuk penerapan ke database.

require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';

const UNIT_COST_FILL_MODES = ['last_purchase', 'manual'];

/**
 * Validasi dan normalisasi body POST unit-cost-fill. Murni (tanpa DB), melempar BusinessRuleException 400.
 * Input: [['lot_id' => ..., 'mode' => 'last_purchase'|'manual', 'unit_cost' => ? (wajib bila manual)], ...]
 * Mengembalikan [['lot_id' => string, 'mode' => string, 'unit_cost' => ?string (null bila last_purchase)], ...].
 * unit_cost pada mode last_purchase diabaikan (harga diambil dari server, bukan dari klien).
 */
function normalizeUnitCostFillItems($items): array {
    if (!is_array($items) || count($items) === 0) {
        throw new BusinessRuleException('items harus berisi minimal satu lot', 400);
    }
    $seen = [];
    $out  = [];
    foreach ($items as $i => $item) {
        if (!is_array($item)) {
            throw new BusinessRuleException("items[$i] harus berupa objek", 400);
        }
        $lot_id = trim((string)($item['lot_id'] ?? ''));
        if ($lot_id === '') {
            throw new BusinessRuleException("items[$i].lot_id wajib diisi", 400);
        }
        if (isset($seen[$lot_id])) {
            throw new BusinessRuleException("lot_id $lot_id muncul lebih dari sekali", 400);
        }
        $seen[$lot_id] = true;

        $mode = (string)($item['mode'] ?? '');
        if (!in_array($mode, UNIT_COST_FILL_MODES, true)) {
            throw new BusinessRuleException("items[$i].mode harus salah satu dari: " . implode(', ', UNIT_COST_FILL_MODES), 400);
        }

        $unit_cost = null;
        if ($mode === 'manual') {
            $raw = $item['unit_cost'] ?? null;
            if (!isSqlDecimal($raw, false) || bccomp(trim((string)$raw), '0', 4) <= 0) {
                throw new BusinessRuleException("items[$i].unit_cost harus angka lebih dari 0", 400);
            }
            $unit_cost = bcadd(trim((string)$raw), '0', 4);
        }
        $out[] = ['lot_id' => $lot_id, 'mode' => $mode, 'unit_cost' => $unit_cost];
    }
    return $out;
}
