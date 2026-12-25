<?php

require_once __DIR__ . '/landed_cost.php';
require_once __DIR__ . '/notification.php'; // checkReorderPointAndNotify() dipanggil dari createWarehouseStockMovement

// Shared stock-movement logic used both by the manual Warehouse Transaction
// endpoint (v2/warehouse/warehouse-transaction/index.php) and by the automatic
// hooks fired when a Purchase Receive or Sales Delivery is approved (P0-3 fix:
// "Gudang tidak tersambung ke Penerimaan Barang dan Surat Jalan").

const WAREHOUSE_TRANSACTION_TYPES = ['stock_in', 'stock_out', 'adjustment', 'transfer'];

// Per-company on/off switches (v58/v59). No row means every default is on, so
// a company's behavior never changes until it explicitly opts out.
// BE-TRX-27: shortfall_policy menentukan Surat Jalan yang stoknya kurang.
//   'block'           (default) approval ditolak dan tidak ada yang ditulis.
//   'allow_with_flag' approval tetap jalan, stok diambil sebisanya, selisih dicatat di audit log.
const WAREHOUSE_SHORTFALL_POLICIES = ['block', 'allow_with_flag'];

function getWarehouseCompanySetting($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT qc_hold_enabled, fifo_enabled, auto_stock_in_enabled, shortfall_policy, transfer_approval_enabled
        FROM " . APP_SCHEMA . ".warehouse_company_setting WHERE company_id = '$company_id' LIMIT 1");
    $row = $result && mysqli_num_rows($result) > 0 ? mysqli_fetch_assoc($result) : null;
    $policy = $row['shortfall_policy'] ?? 'block';
    return [
        'qc_hold_enabled'            => $row ? (bool)(int)$row['qc_hold_enabled'] : true,
        'fifo_enabled'               => $row ? (bool)(int)$row['fifo_enabled'] : true,
        'auto_stock_in_enabled'      => $row ? (bool)(int)($row['auto_stock_in_enabled'] ?? 1) : true,
        'shortfall_policy'           => in_array($policy, WAREHOUSE_SHORTFALL_POLICIES, true) ? $policy : 'block',
        // BE-103: approval transfer. Default mati (perilaku lama).
        'transfer_approval_enabled'  => $row ? (bool)(int)($row['transfer_approval_enabled'] ?? 0) : false,
    ];
}

// stock_in/stock_out apply a fixed sign to a positive quantity; adjustment/
// transfer apply the caller-supplied quantity as-is (already signed) — a
// transfer is just two items in one transaction, a negative entry at the
// source lot and a positive entry at the destination lot.
function warehouseLotDelta(string $transaction_type, string $quantity): string {
    // BE-TRX-11: skala QTY_SCALE (3), bukan 2, supaya stock_out tidak terpotong.
    return match ($transaction_type) {
        'stock_in'  => ltrim($quantity, '-'),
        'stock_out' => bcmul(ltrim($quantity, '-'), '-1', QTY_SCALE),
        default     => $quantity,
    };
}

// Kesalahan aturan stok (BE-TRX-09). Pesannya aman ditampilkan ke user; $code dipakai sebagai HTTP status.
class WarehouseStockException extends Exception {}

// Menerapkan satu delta ke saldo lot. Lot yang tidak ada, milik tenant lain, atau produknya
// tidak cocok dengan item akan melempar error (sebelumnya diabaikan diam-diam).
function applyWarehouseLotDelta($conn, $warehouse_lot_id, string $delta, $username, $company_id, string $expected_product_id) {
    // BE-TRX-01: $delta is interpolated unquoted into the UPDATE below, so it must be a plain decimal.
    if (!isSqlDecimal($delta)) {
        throw new InvalidArgumentException("Invalid stock delta");
    }
    $warehouse_lot_id_sql = mysqli_real_escape_string($conn, $warehouse_lot_id);
    $now                  = date('Y-m-d H:i:s');

    $lot_result = mysqli_query($conn, "SELECT product_id, location_id FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE id = '$warehouse_lot_id_sql' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $lot        = $lot_result ? mysqli_fetch_assoc($lot_result) : null;
    if (!$lot) {
        throw new WarehouseStockException("Warehouse lot not found: $warehouse_lot_id", 404);
    }
    if ((string)$lot['product_id'] !== $expected_product_id) {
        throw new WarehouseStockException('Product on the item does not match the product of its lot', 400);
    }

    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot
        SET end_balance = end_balance + ($delta), updated_by = '$username', updated_at = '$now'
        WHERE id = '$warehouse_lot_id_sql' AND company_id = '$company_id' AND end_balance + ($delta) >= 0");
    if (mysqli_affected_rows($conn) === 0) {
        throw new WarehouseStockException("Insufficient stock for lot $warehouse_lot_id", 409);
    }

    return $lot;
}

// Validasi item sebelum apa pun ditulis (BE-TRX-09). Mengunci baris lot (FOR UPDATE) sampai commit.
//  - stock_in / stock_out: qty harus positif (arah ditentukan jenisnya).
//  - adjustment: qty tidak boleh 0; tandanya menentukan arah.
//  - transfer: minimal dua item, tidak ada qty 0, jumlah qty = 0, semua lot produk sama,
//    lot tidak boleh sama, dan lokasi lot harus berbeda.
// Mengembalikan map lot_id => row lot (product_id, location_id, qc_status).
function validateWarehouseMovementItems($conn, $company_id, string $transaction_type, array $items): array {
    $lot_ids = array_values(array_unique(array_map(fn($item) => (string)$item['warehouse_lot_id'], $items)));
    $lot_ids_sql = implode(',', array_map(fn($id) => "'" . mysqli_real_escape_string($conn, $id) . "'", $lot_ids));
    $company_sql = mysqli_real_escape_string($conn, $company_id);
    $lot_result  = mysqli_query($conn, "SELECT id, product_id, location_id, qc_status, end_balance, unit_cost FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = '$company_sql' AND id IN ($lot_ids_sql) AND deleted_at IS NULL FOR UPDATE");
    $lots = [];
    foreach ($lot_result ? mysqli_fetch_all($lot_result, MYSQLI_ASSOC) : [] as $row) {
        $lots[$row['id']] = $row;
    }
    foreach ($lot_ids as $lot_id) {
        if (!isset($lots[$lot_id])) {
            throw new WarehouseStockException("Warehouse lot not found: $lot_id", 404);
        }
    }

    $sum = '0';
    foreach ($items as $item) {
        $quantity = (string)$item['quantity'];
        if (!isSqlDecimal($quantity, true)) {
            throw new WarehouseStockException('quantity must be a valid number', 400);
        }
        $is_negative = str_starts_with(trim($quantity), '-');
        $is_zero     = bccomp(ltrim($quantity, '-'), '0', 3) === 0;

        if (in_array($transaction_type, ['stock_in', 'stock_out'], true)) {
            if ($is_negative || $is_zero) {
                throw new WarehouseStockException("quantity must be greater than 0 for $transaction_type", 400);
            }
        } elseif ($is_zero) {
            throw new WarehouseStockException("quantity must not be 0 for $transaction_type", 400);
        }
        $sum = bcadd($sum, $quantity, 3);

        $lot = $lots[(string)$item['warehouse_lot_id']];
        if ((string)$lot['product_id'] !== (string)$item['product_id']) {
            throw new WarehouseStockException('Product on the item does not match the product of its lot', 400);
        }
        // R2-BE-99: faktor konversi belum dipakai di mutasi stok. Selain 1 ditolak supaya qty tidak salah dicatat.
        if (isset($item['conversion_factor']) && trim((string)$item['conversion_factor']) !== '' && (float)$item['conversion_factor'] !== 1.0) {
            throw new WarehouseStockException('Faktor konversi belum didukung. Isi 1 atau kosongkan, dan catat qty dalam satuan dasar', 400);
        }
    }

    if ($transaction_type === 'transfer') {
        // R2-BE-18: lot yang ditahan QC (hold/pending) tidak boleh dipindahkan. Lot tujuan harus berstatus sama (passed).
        foreach ($lot_ids as $lot_id) {
            if ($lots[$lot_id]['qc_status'] !== 'passed') {
                throw new WarehouseStockException("Lot $lot_id berstatus QC '{$lots[$lot_id]['qc_status']}' dan belum bisa dipindahkan", 409);
            }
        }
        if (count($items) < 2) {
            throw new WarehouseStockException('A transfer needs at least two items', 400);
        }
        if (bccomp($sum, '0', 3) !== 0) {
            throw new WarehouseStockException('Transfer quantities must sum to zero', 400);
        }
        if (count($lot_ids) !== count($items)) {
            throw new WarehouseStockException('Each transfer item must use a different lot', 400);
        }
        $products = array_unique(array_map(fn($item) => (string)$item['product_id'], $items));
        if (count($products) !== 1) {
            throw new WarehouseStockException('All transfer items must be the same product', 400);
        }
        $locations = array_map(fn($lot_id) => (string)($lots[$lot_id]['location_id'] ?? ''), $lot_ids);
        if (count(array_unique($locations)) !== count($locations) || in_array('', $locations, true)) {
            throw new WarehouseStockException('Each transfer lot must be at a different location', 400);
        }
    }

    return $lots;
}

// Manual stock-out hanya boleh mengambil lot yang sudah lolos QC (BE-TRX-09). Lot 'hold' atau 'pending'
// ditolak. Pembalikan tidak memakai fungsi ini: membatalkan stock-in tidak boleh terhalang QC.
function assertWarehouseLotsQcPassed($conn, $company_id, array $items): void {
    $lot_ids = array_values(array_unique(array_map(fn($item) => (string)$item['warehouse_lot_id'], $items)));
    if (!$lot_ids) return;
    $lot_ids_sql = implode(',', array_map(fn($id) => "'" . mysqli_real_escape_string($conn, $id) . "'", $lot_ids));
    $result = mysqli_query($conn, "SELECT id, qc_status FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = '" . mysqli_real_escape_string($conn, $company_id) . "' AND id IN ($lot_ids_sql) AND deleted_at IS NULL");
    foreach ($result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [] as $lot) {
        if ($lot['qc_status'] !== 'passed') {
            throw new WarehouseStockException("Lot {$lot['id']} berstatus QC '{$lot['qc_status']}' dan belum bisa dikeluarkan", 409);
        }
    }
}

// Generic "post a stock movement" used by both the manual endpoint and the
// automatic hooks below. $items: [['warehouse_lot_id', 'product_id', 'quantity'], ...].
// $source_module/$source_document_id tag auto-generated transactions (e.g.
// 'purchase_receive' / the receive id) so they're traceable and so a repeat
// approve() never double-posts (see assertNotAlreadySynced()).
function createWarehouseStockMovement($conn, $company_id, $username, $transaction_date, $transaction_type, $items, $source_module = null, $source_document_id = null, $notes = null, $customer_id = null) {
    if (!in_array($transaction_type, WAREHOUSE_TRANSACTION_TYPES, true)) {
        throw new Exception('transaction_type must be one of ' . implode(', ', WAREHOUSE_TRANSACTION_TYPES));
    }
    if (empty($items)) return null;

    // BE-TRX-09: semua aturan item dicek sebelum header atau saldo apa pun ditulis.
    $lots = validateWarehouseMovementItems($conn, $company_id, $transaction_type, $items);

    $transaction_date_sql   = mysqli_real_escape_string($conn, $transaction_date);
    $transaction_type_sql   = mysqli_real_escape_string($conn, $transaction_type);
    $source_module_sql      = $source_module !== null ? "'" . mysqli_real_escape_string($conn, $source_module) . "'" : 'NULL';
    $source_document_id_sql = $source_document_id !== null ? "'" . mysqli_real_escape_string($conn, $source_document_id) . "'" : 'NULL';
    $notes_sql               = $notes !== null && trim($notes) !== '' ? "'" . mysqli_real_escape_string($conn, $notes) . "'" : 'NULL';
    $customer_id_sql         = $customer_id !== null ? "'" . mysqli_real_escape_string($conn, $customer_id) . "'" : 'NULL';

    $warehouse_transaction_id = generateUUID();
    $now                      = date('Y-m-d H:i:s');

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_transaction
            (id, company_id, transaction_date, transaction_type, customer_id, notes, source_module, source_document_id, created_by, created_at)
            VALUES ('$warehouse_transaction_id', '$company_id', '$transaction_date_sql', '$transaction_type_sql', $customer_id_sql, $notes_sql, $source_module_sql, $source_document_id_sql, '$username', '$now')";
    if (!mysqli_query($conn, $sql)) {
        throw new Exception(mysqli_error($conn));
    }

    // Nilai tiap item (HPP FIFO dan rata-rata bergerak) dihitung dulu, sebelum saldo lot berubah (R2-BE-16, R2-BE-19).
    // Metode 'manual' tidak memakai nilai, tetapi nilainya tetap disimpan supaya saldo siap saat metode diganti.
    $method   = getLandedCostMethod($conn, (string)$company_id);
    $strict   = $method !== 'manual';
    $plan     = planWarehouseValuation($conn, (string)$company_id, $username, $transaction_type, $items, $lots,
        $method, $source_module === null);

    $touched_lot_pairs = [];

    foreach ($items as $index => $item) {
        $item_id          = generateUUID();
        $warehouse_lot_id = mysqli_real_escape_string($conn, $item['warehouse_lot_id']);
        $product_id       = mysqli_real_escape_string($conn, $item['product_id']);
        // BE-TRX-11: item dan delta lot memakai nilai yang sudah dinormalisasi ke QTY_SCALE yang sama.
        $quantity          = bcadd(sqlDecimal($item['quantity'], 'quantity'), '0', QTY_SCALE);
        // Kolom opsional dari input manual (satuan, konversi, kedaluwarsa, catatan item).
        $uom_id_sql            = isset($item['uom_id']) && trim((string)$item['uom_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['uom_id']) . "'" : 'NULL';
        $conversion_factor_sql = isset($item['conversion_factor']) && $item['conversion_factor'] !== '' ? sqlDecimal($item['conversion_factor'], 'conversion_factor') : 'NULL';
        $expired_at_sql        = isset($item['expired_at']) && trim((string)$item['expired_at']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['expired_at']) . "'" : 'NULL';
        $item_notes_sql        = isset($item['notes']) && trim((string)$item['notes']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['notes']) . "'" : 'NULL';
        $leg                   = $plan['items'][$index];
        $unit_fifo_sql         = $leg['unit_fifo'] !== null ? "'" . bcadd($leg['unit_fifo'], '0', 4) . "'" : 'NULL';
        $unit_average_sql      = $leg['unit_average'] !== null ? "'" . bcadd($leg['unit_average'], '0', 4) . "'" : 'NULL';

        $item_sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_transaction_item
                     (id, warehouse_transaction_id, warehouse_lot_id, product_id, quantity, uom_id, conversion_factor, expired_at, notes, unit_cost_fifo, unit_cost_average, created_by, created_at)
                     VALUES ('$item_id', '$warehouse_transaction_id', '$warehouse_lot_id', '$product_id', $quantity, $uom_id_sql, $conversion_factor_sql, $expired_at_sql, $item_notes_sql, $unit_fifo_sql, $unit_average_sql, '$username', '$now')";
        if (!mysqli_query($conn, $item_sql)) {
            throw new Exception(mysqli_error($conn));
        }

        $delta = warehouseLotDelta($transaction_type, $quantity);
        $lot   = applyWarehouseLotDelta($conn, $warehouse_lot_id, $delta, $username, $company_id, (string)$item['product_id']);
        if ($lot) {
            $touched_lot_pairs[$lot['product_id'] . '|' . $lot['location_id']] = $lot;
        }

        // BE-19: lot tujuan transfer membawa harga beli (digabung rata-rata tertimbang bila sudah punya saldo).
        if (isset($plan['lot_units'][(string)$item['warehouse_lot_id']])) {
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET unit_cost = ?, updated_by = ?, updated_at = ?
                WHERE id = ? AND company_id = ?",
                [bcadd($plan['lot_units'][(string)$item['warehouse_lot_id']], '0', 4), $username, $now, (string)$item['warehouse_lot_id'], (string)$company_id]);
        }
    }

    foreach ($touched_lot_pairs as $lot) {
        checkReorderPointAndNotify($conn, $company_id, $lot['product_id'], $lot['location_id'], $username);
    }

    foreach ($plan['valuation'] as $state) {
        saveStockValuation($conn, (string)$company_id, $state['product_id'], $state['location_key'], $state, $username);
    }

    // Model persediaan: input stok manual (stock in, stock out, adjustment) dijurnal dari nilai per item.
    // Pembalikan dijurnal lewat deleteWarehouseTransaction (reverseJournalForDocument).
    if ($source_module === null && $strict) {
        postManualStockMovementJournal($conn, (string)$company_id, (string)$transaction_date, $transaction_type,
            $plan['journal_value'], (string)$warehouse_transaction_id, $username);
    }

    return $warehouse_transaction_id;
}

// Arah satu item terhadap saldo: +1 menambah saldo lot, -1 mengurangi (stock_in/stock_out tetap, adjustment/transfer dari tanda qty).
function warehouseMovementDirection(string $transaction_type, string $quantity): int {
    if ($transaction_type === 'stock_in') return 1;
    if ($transaction_type === 'stock_out') return -1;
    return str_starts_with(trim($quantity), '-') ? -1 : 1;
}

// Saldo nilai per produk dan lokasi (warehouse_stock_valuation). Baris dikunci FOR UPDATE sampai commit.
// is_complete = 0 bila ada qty yang lot-nya belum punya harga beli.
function lockStockValuation($conn, string $company_id, string $product_id, string $location_key, string $username): array {
    dbExec($conn, "INSERT IGNORE INTO " . APP_SCHEMA . ".warehouse_stock_valuation
        (company_id, product_id, location_key, qty, value, is_complete, created_by, created_at)
        VALUES (?, ?, ?, 0, 0, 1, ?, NOW())", [$company_id, $product_id, $location_key, $username]);
    $row = dbOne($conn, "SELECT qty, value, is_complete FROM " . APP_SCHEMA . ".warehouse_stock_valuation
        WHERE company_id = ? AND product_id = ? AND location_key = ? FOR UPDATE", [$company_id, $product_id, $location_key]);
    return ['qty' => (string)$row['qty'], 'value' => (string)$row['value'], 'complete' => (int)$row['is_complete'] === 1];
}

// Menyimpan saldo nilai. Saldo qty nol selalu lengkap dan bernilai nol (membuang sisa pembulatan).
function saveStockValuation($conn, string $company_id, string $product_id, string $location_key, array $state, string $username): void {
    $qty      = bcadd($state['qty'], '0', 3);
    $zero     = bccomp($qty, '0', 3) === 0;
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_stock_valuation
        SET qty = ?, value = ?, is_complete = ?, updated_by = ?, updated_at = NOW()
        WHERE company_id = ? AND product_id = ? AND location_key = ?",
        [$qty, $zero ? '0' : bcadd($state['value'], '0', 6), ($zero || $state['complete']) ? 1 : 0, $username, $company_id, $product_id, $location_key]);
}

// Muat saldo nilai satu produk dan lokasi ke $valuation (dikunci sekali per movement). Mengembalikan kuncinya.
function valuationLoad(array &$valuation, $conn, string $company_id, string $username, string $product_id, ?string $location_id): string {
    $location_key = (string)($location_id ?? '');
    $key = $product_id . '|' . $location_key;
    if (!isset($valuation[$key])) {
        $valuation[$key] = lockStockValuation($conn, $company_id, $product_id, $location_key, $username)
            + ['product_id' => $product_id, 'location_key' => $location_key];
    }
    return $key;
}

/**
 * Menghitung nilai tiap item satu movement, lalu memperbarui saldo nilai di memori. Dipanggil sebelum saldo lot berubah.
 *   Keluar  : rata-rata bergerak (average) dan harga lot (fifo). Rata-rata keluar tidak mengubah rata-rata.
 *   Masuk   : harga lot (lot.unit_cost). Lot tujuan transfer memakai harga sumber dan digabung rata-rata tertimbang.
 *   Transfer: nilai keluar dari sumber dipindahkan ke tujuan (nilai total tidak berubah).
 * Metode fifo/average menolak keluar yang harganya belum lengkap (409). Input manual juga menolak barang masuk tanpa harga.
 * Mengembalikan:
 *   items      => index item => ['unit_fifo', 'unit_average', 'cost_fifo', 'cost_average'] (cost null = belum lengkap)
 *   lot_units  => lot_id => harga lot baru (lot tujuan transfer)
 *   valuation  => "produk|lokasi" => saldo nilai untuk disimpan
 *   journal_value => perubahan nilai persediaan dengan tanda (masuk +, keluar -) menurut metode perusahaan
 */
function planWarehouseValuation($conn, string $company_id, string $username, string $transaction_type, array $items, array $lots,
        string $method, bool $manual_source): array {
    $strict    = $method !== 'manual';
    $transfer  = $transaction_type === 'transfer';
    $valuation = [];
    $lot_state = [];
    foreach ($lots as $lot_id => $lot) {
        $lot_state[$lot_id] = [
            'end'  => (string)$lot['end_balance'],
            'unit' => $lot['unit_cost'] !== null ? bcadd((string)$lot['unit_cost'], '0', 4) : null,
        ];
    }

    $legs = [];
    $transfer_out = ['qty' => '0', 'avg' => '0', 'fifo' => '0', 'avg_known' => true, 'fifo_known' => true];
    $transfer_in_qty = '0';

    // Tahap 1: barang keluar (termasuk sisi sumber transfer).
    foreach ($items as $i => $item) {
        $quantity = bcadd(sqlDecimal($item['quantity'], 'quantity'), '0', QTY_SCALE);
        if (warehouseMovementDirection($transaction_type, $quantity) > 0) {
            if ($transfer) {
                $transfer_in_qty = bcadd($transfer_in_qty, ltrim($quantity, '-'), QTY_SCALE);
            }
            continue;
        }
        $lot_id = (string)$item['warehouse_lot_id'];
        $lot    = $lots[$lot_id];
        $mag    = ltrim($quantity, '-');
        $key    = valuationLoad($valuation, $conn, $company_id, $username, (string)$lot['product_id'], $lot['location_id'] ?? null);
        $v      = $valuation[$key];
        if (bccomp($mag, $v['qty'], QTY_SCALE) > 0) {
            throw new BusinessRuleException("Saldo nilai produk {$lot['product_id']} tidak sinkron dengan lot. Hubungi admin", 409);
        }

        $avg      = $v['complete'] ? movingAverageUnit($v['qty'], $v['value']) : null;
        $fifo_unit = $lot_state[$lot_id]['unit'];
        if ($strict && $method === 'average' && $avg === null) {
            throw new BusinessRuleException("Harga persediaan belum lengkap untuk produk {$lot['product_id']}: ada lot bersaldo tanpa harga beli. Lengkapi harga lot dulu, atau pakai metode manual", 409);
        }
        if ($strict && $method === 'fifo' && $fifo_unit === null) {
            throw new BusinessRuleException("Harga beli lot $lot_id belum diketahui (lot tanpa harga beli). Isi harga lewat PR, atau pakai metode manual", 409);
        }

        if ($avg !== null) {
            $r = movingAverageOutflow($v['qty'], $v['value'], $mag);
            $valuation[$key]['qty']   = $r['qty'];
            $valuation[$key]['value'] = $r['value'];
            $cost_average = $r['cost'];
        } else {
            $valuation[$key]['qty']      = bcsub($v['qty'], $mag, QTY_SCALE);
            $valuation[$key]['complete'] = false;
            $cost_average = null;
        }
        $cost_fifo = $fifo_unit !== null ? bcmul($mag, $fifo_unit, VALUATION_VALUE_SCALE) : null;
        $legs[$i] = ['sign' => -1, 'qty' => $mag, 'unit_fifo' => $fifo_unit, 'unit_average' => $avg,
            'cost_fifo' => $cost_fifo, 'cost_average' => $cost_average];

        if ($transfer) {
            $transfer_out['qty'] = bcadd($transfer_out['qty'], $mag, QTY_SCALE);
            if ($cost_average === null) { $transfer_out['avg_known'] = false; } else { $transfer_out['avg'] = bcadd($transfer_out['avg'], $cost_average, VALUATION_VALUE_SCALE); }
            if ($cost_fifo === null) { $transfer_out['fifo_known'] = false; } else { $transfer_out['fifo'] = bcadd($transfer_out['fifo'], $cost_fifo, VALUATION_VALUE_SCALE); }
        }
    }

    // Tahap 2: barang masuk (termasuk sisi tujuan transfer).
    $lot_units = [];
    foreach ($items as $i => $item) {
        $quantity = bcadd(sqlDecimal($item['quantity'], 'quantity'), '0', QTY_SCALE);
        if (warehouseMovementDirection($transaction_type, $quantity) < 0) {
            continue;
        }
        $lot_id = (string)$item['warehouse_lot_id'];
        $lot    = $lots[$lot_id];
        $mag    = ltrim($quantity, '-');
        $key    = valuationLoad($valuation, $conn, $company_id, $username, (string)$lot['product_id'], $lot['location_id'] ?? null);

        if ($transfer) {
            $can_price = bccomp($transfer_in_qty, '0', QTY_SCALE) > 0;
            $unit_fifo = ($can_price && $transfer_out['fifo_known']) ? bcdiv($transfer_out['fifo'], $transfer_in_qty, VALUATION_UNIT_SCALE) : null;
            $unit_avg  = ($can_price && $transfer_out['avg_known']) ? bcdiv($transfer_out['avg'], $transfer_in_qty, VALUATION_UNIT_SCALE) : null;
            if ($unit_fifo !== null) {
                $new_unit = weightedLotUnitCost($lot_state[$lot_id]['unit'], $lot_state[$lot_id]['end'], $mag, $unit_fifo);
                $lot_units[$lot_id]        = $new_unit;
                $lot_state[$lot_id]['unit'] = $new_unit;
            }
        } else {
            // Pembalikan stok keluar membawa harga yang dulu keluar (unit_cost_*), supaya saldo kembali ke nilai semula.
            $unit_fifo = isset($item['unit_cost_fifo']) ? (string)$item['unit_cost_fifo'] : $lot_state[$lot_id]['unit'];
            $unit_avg  = isset($item['unit_cost_average']) ? (string)$item['unit_cost_average'] : $unit_fifo;
        }

        if ($unit_avg !== null && $valuation[$key]['complete']) {
            $r = movingAverageInflow($valuation[$key]['qty'], $valuation[$key]['value'], $mag, $unit_avg);
            $valuation[$key]['qty']   = $r['qty'];
            $valuation[$key]['value'] = $r['value'];
        } else {
            $valuation[$key]['qty']      = bcadd($valuation[$key]['qty'], $mag, QTY_SCALE);
            $valuation[$key]['complete'] = false;
        }
        $legs[$i] = ['sign' => 1, 'qty' => $mag, 'unit_fifo' => $unit_fifo, 'unit_average' => $unit_avg,
            'cost_fifo' => $unit_fifo !== null ? bcmul($mag, $unit_fifo, VALUATION_VALUE_SCALE) : null,
            'cost_average' => $unit_avg !== null ? bcmul($mag, $unit_avg, VALUATION_VALUE_SCALE) : null];
    }

    // Nilai jurnal untuk input manual (bukan transfer): keluar memakai metode perusahaan, masuk memakai harga lot.
    $journal_value = '0';
    if ($strict && $manual_source && !$transfer) {
        foreach ($legs as $leg) {
            $cost = $leg['sign'] > 0 ? $leg['cost_fifo'] : ($method === 'average' ? $leg['cost_average'] : $leg['cost_fifo']);
            if ($cost === null) {
                throw new BusinessRuleException('Harga lot belum diketahui (lot tanpa harga beli). Input stok manual butuh lot yang punya harga, atau pakai metode manual', 409);
            }
            $journal_value = $leg['sign'] > 0
                ? bcadd($journal_value, $cost, VALUATION_VALUE_SCALE)
                : bcsub($journal_value, $cost, VALUATION_VALUE_SCALE);
        }
    }

    return ['items' => $legs, 'lot_units' => $lot_units, 'valuation' => $valuation, 'journal_value' => $journal_value];
}

/**
 * Harga keluar per produk dari satu transaksi stok keluar (Surat Jalan). Untuk Sales Profit (unit_cost_fifo /
 * unit_cost_average di sales_delivery_item) dan jurnal HPP. Null bila ada item tanpa harga.
 *   ['by_product' => [product_id => ['fifo' => ?string, 'average' => ?string]], 'total' => ['fifo' => ?string, 'average' => ?string]]
 */
function warehouseOutflowCostByProduct($conn, string $warehouse_transaction_id): array {
    $rows  = dbAll($conn, "SELECT product_id, quantity, unit_cost_fifo, unit_cost_average FROM " . APP_SCHEMA . ".warehouse_transaction_item
        WHERE warehouse_transaction_id = ? AND deleted_at IS NULL", [$warehouse_transaction_id]);
    $by    = [];
    $total = ['qty' => '0', 'fifo' => '0', 'average' => '0', 'fifo_ok' => true, 'average_ok' => true];
    foreach ($rows as $r) {
        $pid = (string)$r['product_id'];
        $qty = ltrim((string)$r['quantity'], '-');
        if (!isset($by[$pid])) {
            $by[$pid] = ['qty' => '0', 'fifo' => '0', 'average' => '0', 'fifo_ok' => true, 'average_ok' => true];
        }
        $by[$pid]['qty'] = bcadd($by[$pid]['qty'], $qty, QTY_SCALE);
        $total['qty']   = bcadd($total['qty'], $qty, QTY_SCALE);
        foreach (['fifo', 'average'] as $m) {
            $unit = $r['unit_cost_' . $m];
            if ($unit === null) {
                $by[$pid][$m . '_ok'] = false;
                $total[$m . '_ok']    = false;
                continue;
            }
            $cost = bcmul($qty, (string)$unit, VALUATION_VALUE_SCALE);
            $by[$pid][$m] = bcadd($by[$pid][$m], $cost, VALUATION_VALUE_SCALE);
            $total[$m]    = bcadd($total[$m], $cost, VALUATION_VALUE_SCALE);
        }
    }

    $out = ['by_product' => [], 'total' => ['fifo' => null, 'average' => null]];
    foreach ($by as $pid => $b) {
        $out['by_product'][$pid] = [
            'fifo'    => $b['fifo_ok'] && bccomp($b['qty'], '0', QTY_SCALE) > 0 ? bcdiv($b['fifo'], $b['qty'], VALUATION_UNIT_SCALE) : null,
            'average' => $b['average_ok'] && bccomp($b['qty'], '0', QTY_SCALE) > 0 ? bcdiv($b['average'], $b['qty'], VALUATION_UNIT_SCALE) : null,
        ];
    }
    if ($total['fifo_ok'] && bccomp($total['qty'], '0', QTY_SCALE) > 0) {
        $out['total']['fifo'] = $total['fifo'];
    }
    if ($total['average_ok'] && bccomp($total['qty'], '0', QTY_SCALE) > 0) {
        $out['total']['average'] = $total['average'];
    }
    return $out;
}

// Membatalkan transaksi stok manual dengan transaksi pembalikan (BE-TRX-09). Transaksi asli tidak
// diubah dan tidak dihapus, jadi histori dan laporan stok tetap bisa ditelusuri. Pembalikan:
//   stock_in  -> stock_out  (qty sama, arah berlawanan)
//   stock_out -> stock_in
//   adjustment / transfer -> jenis sama dengan qty dinegasikan (transfer tetap seimbang)
// Transaksi otomatis dari dokumen (source_module terisi) tidak bisa dibatalkan di sini: batalkan
// dokumen sumbernya, supaya status dokumen dan stoknya tidak berbeda.
// Dipanggil di dalam transaksi caller. Mengembalikan id transaksi pembalikan.
// R2-BE-76: $allow_document_source = true hanya dipakai void dokumen (voidDocumentWarehouseStock) yang
// membalik mutasi otomatis dari dokumen yang sedang dibatalkan. Jalur manual tidak pernah mengirim true.
function reverseWarehouseTransaction($conn, $company_id, $username, string $warehouse_transaction_id, bool $allow_document_source = false): string {
    $original = dbOne($conn, "SELECT id, transaction_type, source_module FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$warehouse_transaction_id, $company_id]);
    if (!$original) {
        throw new WarehouseStockException('Warehouse transaction not found', 404);
    }
    if ($original['source_module'] !== null && !$allow_document_source) {
        throw new WarehouseStockException("Transaksi otomatis dari {$original['source_module']} tidak bisa dibatalkan langsung. Batalkan dokumen sumbernya.", 409);
    }

    $already = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE company_id = ? AND source_module = 'warehouse_reversal' AND source_document_id = ? AND deleted_at IS NULL LIMIT 1",
        [$company_id, $warehouse_transaction_id]);
    if ($already) {
        throw new WarehouseStockException('Transaksi ini sudah dibatalkan', 409);
    }

    $items = dbAll($conn, "SELECT warehouse_lot_id, product_id, quantity, unit_cost_fifo, unit_cost_average FROM " . APP_SCHEMA . ".warehouse_transaction_item
        WHERE warehouse_transaction_id = ? AND deleted_at IS NULL", [$warehouse_transaction_id]);
    if (!$items) {
        throw new WarehouseStockException('Transaksi ini tidak punya item untuk dibatalkan', 409);
    }

    $type = $original['transaction_type'];
    $reverse_type = match ($type) {
        'stock_in'  => 'stock_out',
        'stock_out' => 'stock_in',
        default     => $type,
    };

    $reverse_items = [];
    foreach ($items as $item) {
        $quantity = (string)$item['quantity'];
        // Qty stock_in/stock_out disimpan positif dan arahnya ditentukan jenisnya; adjustment/transfer sudah bertanda.
        $reverse_quantity = in_array($type, ['stock_in', 'stock_out'], true)
            ? ltrim($quantity, '-')
            : bcmul($quantity, '-1', QTY_SCALE);
        $reverse_items[] = [
            'warehouse_lot_id'   => $item['warehouse_lot_id'],
            'product_id'         => $item['product_id'],
            'quantity'           => $reverse_quantity,
            // Harga yang dulu keluar (atau masuk) ikut dibalik, supaya saldo nilai kembali ke posisi semula.
            'unit_cost_fifo'     => $item['unit_cost_fifo'],
            'unit_cost_average'  => $item['unit_cost_average'],
        ];
    }

    $reversal_id = createWarehouseStockMovement($conn, $company_id, $username, date('Y-m-d'), $reverse_type, $reverse_items,
        'warehouse_reversal', $warehouse_transaction_id, "Pembalikan transaksi $warehouse_transaction_id");
    return $reversal_id;
}

// Best-effort match: items on PO/SO-derived documents are still free-text
// product_name (P0-6, not fixed here), so this is the closest we can get
// without that refactor. Exact (trimmed, case-insensitive) match within the
// company's product master.
// BE-TRX-22: cached per request. Approving a receive with many items used to run this lookup once per
// item, and items with the same name repeated the query. Null results are cached too.
function findProductIdByName($conn, $company_id, $product_name) {
    static $cache = [];
    $key = $company_id . '|' . strtolower(trim((string)$product_name));
    if (array_key_exists($key, $cache)) return $cache[$key];

    $name_sql = mysqli_real_escape_string($conn, trim($product_name));
    if ($name_sql === '') return null;
    $result = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".product
        WHERE company_id = '$company_id' AND LOWER(TRIM(product_name)) = LOWER('$name_sql') AND deleted_at IS NULL LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    $cache[$key] = $row ? $row['id'] : null;
    return $cache[$key];
}

// R2-BE-17: produk satu baris dokumen ditentukan sekali dari product_id (diutamakan) atau dari nama.
// Nama selalu diambil dari master, sehingga product_id dan product_name tidak bisa berbeda. Dipakai semua
// endpoint yang menulis item dokumen gudang (penerimaan, surat jalan) saat dibuat atau direvisi.
// Mengembalikan ['product_id' => ?string, 'product_name' => string]. Null bila product_id bukan milik perusahaan ini.
// product_id null berarti nama tidak ada di master: stok dokumen itu tidak akan bergerak.
function resolveDocumentItemProduct($conn, $company_id, ?string $product_id, ?string $product_name): ?array {
    $product_id = trim((string)$product_id);
    if ($product_id !== '') {
        $row = dbOne($conn, "SELECT id, product_name FROM " . APP_SCHEMA . ".product
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$product_id, $company_id]);
        return $row ? ['product_id' => (string)$row['id'], 'product_name' => (string)$row['product_name']] : null;
    }
    $name = trim((string)$product_name);
    $found_id = $name !== '' ? findProductIdByName($conn, $company_id, $name) : null;
    if ($found_id === null) {
        return ['product_id' => null, 'product_name' => $name];
    }
    $row = dbOne($conn, "SELECT product_name FROM " . APP_SCHEMA . ".product WHERE id = ? LIMIT 1", [$found_id]);
    return ['product_id' => (string)$found_id, 'product_name' => (string)($row['product_name'] ?? $name)];
}

// A document can only be approved once in the happy path, but approve*() has
// no "already approved" guard today — without this, re-approving would post
// the stock movement twice. Call before flipping status to Approved.
function assertWarehouseSyncNotAlreadyApplied($conn, $company_id, $source_module, $source_document_id) {
    $source_module_sql      = mysqli_real_escape_string($conn, $source_module);
    $source_document_id_sql = mysqli_real_escape_string($conn, $source_document_id);
    $result = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE company_id = '$company_id' AND source_module = '$source_module_sql' AND source_document_id = '$source_document_id_sql' AND deleted_at IS NULL LIMIT 1");
    return !($result && mysqli_num_rows($result) > 0);
}

// Opens a brand-new, empty (0-balance) lot at the given location — on its own,
// not yet posted as any stock movement. Split out from receiveWarehouseStockIn()
// so a document with several LOT rows (several of these) can still post exactly
// ONE warehouse_transaction for all of them together — warehouse_transaction has
// a UNIQUE(company_id, source_module, source_document_id), so one source
// document can only ever own a single transaction row, no matter how many LOTs
// it opens. $qc_status: 'passed' makes the stock immediately available; 'hold'
// quarantines it until released via PATCH /warehouse-lot/{id}/release-qc
// (warehouse.qc.release).
function createWarehouseLotRecord($conn, $company_id, $username, $product_id, $location_id, $lot_date, $qc_status, $source_module, $source_document_id, $lot_number = null) {
    $warehouse_lot_id = generateUUID();
    $now              = date('Y-m-d H:i:s');
    $location_id_sql  = $location_id ? "'" . mysqli_real_escape_string($conn, $location_id) . "'" : 'NULL';
    $product_id_sql   = mysqli_real_escape_string($conn, $product_id);
    $lot_date_sql      = mysqli_real_escape_string($conn, $lot_date);
    $qc_status_sql     = mysqli_real_escape_string($conn, $qc_status);
    $lot_number_sql    = ($lot_number !== null && trim((string)$lot_number) !== '') ? "'" . mysqli_real_escape_string($conn, trim((string)$lot_number)) . "'" : 'NULL';

    $sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_lot
            (id, company_id, location_id, product_id, lot_number, lot_date, beginning_balance, end_balance, qc_status, source_module, source_document_id, created_by, created_at)
            VALUES ('$warehouse_lot_id', '$company_id', $location_id_sql, '$product_id_sql', $lot_number_sql, '$lot_date_sql', 0, 0, '$qc_status_sql', '" . mysqli_real_escape_string($conn, $source_module) . "', '" . mysqli_real_escape_string($conn, $source_document_id) . "', '$username', '$now')";
    if (!mysqli_query($conn, $sql)) {
        throw new Exception(mysqli_error($conn));
    }

    return $warehouse_lot_id;
}

// Convenience wrapper for the single-lot case: opens one lot and immediately
// posts a stock_in for it as its own transaction. Do NOT call this more than
// once for the same $source_module/$source_document_id (see the UNIQUE
// constraint note above) — for multiple LOTs on one document, call
// createWarehouseLotRecord() per LOT instead and post them together with a
// single createWarehouseStockMovement() call.
function receiveWarehouseStockIn($conn, $company_id, $username, $product_id, $location_id, $quantity, $lot_date, $qc_status, $source_module, $source_document_id, $notes = null, $lot_number = null) {
    if ((float)$quantity <= 0) return null;

    $warehouse_lot_id = createWarehouseLotRecord($conn, $company_id, $username, $product_id, $location_id, $lot_date, $qc_status, $source_module, $source_document_id, $lot_number);

    createWarehouseStockMovement(
        $conn, $company_id, $username, $lot_date, 'stock_in',
        [['warehouse_lot_id' => $warehouse_lot_id, 'product_id' => $product_id, 'quantity' => $quantity]],
        $source_module, $source_document_id, $notes
    );

    return $warehouse_lot_id;
}

// FIFO consumption across existing, QC-passed lots for ALL lines of one document
// (BE-TRX-06). Dipanggil di dalam transaksi caller (withDocumentLock) sehingga lot
// yang dibaca di sini dikunci (FOR UPDATE) sampai commit.
//
// Dua tahap supaya satu dokumen = satu warehouse_transaction (UNIQUE source):
//   1. Alokasi: semua baris dihitung dulu dengan saldo lot di memori. Dua baris dengan
//      produk yang sama berbagi saldo lot yang sama, jadi tidak ada lot yang over-consumed.
//   2. Posting: hasil alokasi digabung per lot dan dikirim ke createWarehouseStockMovement()
//      SEKALI oleh caller.
//
// $lines: list of ['product_id' => string, 'quantity' => decimal string]
// Returns:
//   'items'      => list of ['warehouse_lot_id', 'product_id', 'quantity'] siap diposting (kosong jika tidak ada stok)
//   'shortfalls' => list of decimal string skala QTY_SCALE, index sama dengan $lines (sisa yang tidak terpenuhi)
//
// BE-TRX-12: seluruh hitungan memakai bcmath pada skala QTY_SCALE (float menghasilkan sisa
// seperti 0.000000001 yang salah dianggap shortfall).
// BE-TRX-27: $location_id membatasi lot ke satu gudang (Surat Jalan dikirim dari gudang tertentu).
// null = semua lokasi (perilaku lama, hanya untuk dokumen tanpa lokasi).
// Lot dikunci FOR UPDATE di dalam transaksi pemanggil, jadi dua approval paralel tidak bisa
// mengambil qty yang sama.
// BE-69: $source_document_ids (opsional) membatasi lot ke penerimaan asal (source_module purchase_receive).
// Kosong = perilaku lama (FIFO dari semua lot).
function allocateWarehouseStockOutFifo($conn, $company_id, array $lines, ?string $location_id = null, array $source_document_ids = []): array {
    $company_sql  = mysqli_real_escape_string($conn, $company_id);
    $location_sql = $location_id !== null && trim($location_id) !== ''
        ? " AND location_id = '" . mysqli_real_escape_string($conn, $location_id) . "'"
        : '';
    if (!empty($source_document_ids)) {
        $source_sql = implode(',', array_map(fn($id) => "'" . mysqli_real_escape_string($conn, (string)$id) . "'", $source_document_ids));
        $location_sql .= " AND source_module = 'purchase_receive' AND source_document_id IN ($source_sql)";
    }
    $lots_by_product = [];   // product_id => list of ['id', 'available'] (decimal string)
    $consumed_by_lot = [];   // warehouse_lot_id => ['product_id', 'quantity'] (decimal string)
    $shortfalls      = [];

    foreach ($lines as $idx => $line) {
        $product_id = (string)$line['product_id'];
        $remaining  = bcadd((string)$line['quantity'], '0', QTY_SCALE);
        $shortfalls[$idx] = bcadd('0', '0', QTY_SCALE);
        if (bccomp($remaining, '0', QTY_SCALE) <= 0) continue;

        if (!isset($lots_by_product[$product_id])) {
            $product_sql = mysqli_real_escape_string($conn, $product_id);
            $lots_result = mysqli_query($conn, "SELECT id, end_balance FROM " . APP_SCHEMA . ".warehouse_lot
                WHERE company_id = '$company_sql' AND product_id = '$product_sql' AND qc_status = 'passed' AND end_balance > 0 AND deleted_at IS NULL$location_sql
                ORDER BY lot_date ASC, created_at ASC FOR UPDATE");
            $rows = $lots_result ? mysqli_fetch_all($lots_result, MYSQLI_ASSOC) : [];
            $lots_by_product[$product_id] = array_map(fn($r) => ['id' => $r['id'], 'available' => bcadd((string)$r['end_balance'], '0', QTY_SCALE)], $rows);
        }

        foreach ($lots_by_product[$product_id] as &$lot) {
            if (bccomp($remaining, '0', QTY_SCALE) <= 0) break;
            if (bccomp($lot['available'], '0', QTY_SCALE) <= 0) continue;
            $take = bccomp($lot['available'], $remaining, QTY_SCALE) < 0 ? $lot['available'] : $remaining;
            $lot['available'] = bcsub($lot['available'], $take, QTY_SCALE);
            $remaining        = bcsub($remaining, $take, QTY_SCALE);

            if (!isset($consumed_by_lot[$lot['id']])) {
                $consumed_by_lot[$lot['id']] = ['product_id' => $product_id, 'quantity' => bcadd('0', '0', QTY_SCALE)];
            }
            $consumed_by_lot[$lot['id']]['quantity'] = bcadd($consumed_by_lot[$lot['id']]['quantity'], $take, QTY_SCALE);
        }
        unset($lot);

        $shortfalls[$idx] = bccomp($remaining, '0', QTY_SCALE) > 0 ? $remaining : bcadd('0', '0', QTY_SCALE);
    }

    $items = [];
    foreach ($consumed_by_lot as $lot_id => $row) {
        $items[] = ['warehouse_lot_id' => $lot_id, 'product_id' => $row['product_id'], 'quantity' => $row['quantity']];
    }

    return ['items' => $items, 'shortfalls' => $shortfalls];
}
