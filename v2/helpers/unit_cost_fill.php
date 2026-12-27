<?php
// K1 (keputusan pemilik): lot bersaldo tanpa unit_cost (mis. hasil impor manual) harus diisi user.
// Dua opsi per lot:
//   last_purchase : harga pembelian terakhir per produk, dari penerimaan Approved terbaru yang punya produk itu
//                   (harga PO, sama dengan D7). Kalau produk belum pernah diterima, opsi ini tidak tersedia.
//   manual        : user mengisi harga sendiri (> 0).
// Setiap pengisian masuk audit log (mode, sumber, nilai lama dan baru), lalu saldo nilai produk/lokasi
// dihitung ulang dari lot (valuationFromLotRows). Pemanggil wajib membungkusnya dengan txBegin/txCommit.
//
// Average/FIFO hanya boleh diaktifkan bila tidak ada lot bersaldo tanpa unit_cost (lihat landed_cost.php).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/unit_cost_fill_rules.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/inventory_valuation.php';
require_once __DIR__ . '/warehouse_stock.php';

/**
 * Harga pembelian terakhir satu produk di perusahaan ini: penerimaan Approved terbaru yang memuat produk itu,
 * dengan harga PO untuk produk tersebut. Penerimaan yang harga POnya tidak bisa ditentukan dilewati.
 * Null bila tidak ada.
 * @return array|null ['unit_cost' => string, 'purchase_receive_id' => string, 'receiving_date' => 'Y-m-d']
 */
function lastPurchaseUnitCost($conn, string $company_id, string $product_id): ?array {
    $product = dbOne($conn, "SELECT product_name FROM " . APP_SCHEMA . ".product
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$product_id, $company_id]);
    if (!$product) {
        return null;
    }
    $rows = dbAll($conn, "SELECT pr.id, pr.purchase_order_id, pr.receiving_date, pri.product_name, pri.product_id
        FROM " . APP_SCHEMA . ".purchase_receive_item pri
        JOIN " . APP_SCHEMA . ".purchase_receive pr ON pr.id = pri.purchase_receive_id AND pr.company_id = ? AND pr.deleted_at IS NULL
        JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id AND ps.status_name = 'Approved'
        WHERE pri.deleted_at IS NULL
          AND (pri.product_id = ? OR (pri.product_id IS NULL AND LOWER(TRIM(pri.product_name)) = LOWER(TRIM(?))))
        ORDER BY pr.receiving_date DESC, pr.created_at DESC
        LIMIT 20", [$company_id, $product_id, (string)$product['product_name']]);

    foreach ($rows as $row) {
        try {
            $price = purchaseOrderUnitPriceByName($conn, (string)$row['purchase_order_id'], (string)$row['product_name'], $row['product_id'] !== null ? (string)$row['product_id'] : null);
        } catch (BusinessRuleException $e) {
            continue; // harga PO ganda: penerimaan ini tidak dipakai sebagai sumber
        }
        if ($price !== null && bccomp($price, '0', 4) > 0) {
            return [
                'unit_cost'           => $price,
                'purchase_receive_id' => (string)$row['id'],
                'receiving_date'      => substr((string)$row['receiving_date'], 0, 10),
            ];
        }
    }
    return null;
}

/** Jumlah lot bersaldo yang belum punya unit_cost. Dipakai untuk menolak aktivasi average/FIFO. */
function countUnitCostGapLots($conn, string $company_id): int {
    $row = dbOne($conn, "SELECT COUNT(*) AS c FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = ? AND deleted_at IS NULL AND unit_cost IS NULL AND end_balance > 0", [$company_id]);
    return (int)($row['c'] ?? 0);
}

/**
 * Daftar lot bersaldo tanpa unit_cost, dengan saran harga pembelian terakhir per produk.
 * Setiap baris: lot_id, product_id, product_name, location_id, lot_number, lot_date, end_balance, qc_status,
 * source_module, source_document_id, can_last_purchase (bool), suggestion (null atau harga + sumber).
 */
function unitCostGapLots($conn, string $company_id): array {
    $lots = dbAll($conn, "SELECT wl.id AS lot_id, wl.product_id, p.product_name, wl.location_id, wl.lot_number,
            wl.lot_date, wl.end_balance, wl.qc_status, wl.source_module, wl.source_document_id
        FROM " . APP_SCHEMA . ".warehouse_lot wl
        JOIN " . APP_SCHEMA . ".product p ON p.id = wl.product_id AND p.company_id = wl.company_id
        WHERE wl.company_id = ? AND wl.deleted_at IS NULL AND wl.unit_cost IS NULL AND wl.end_balance > 0
        ORDER BY p.product_name ASC, wl.lot_date ASC, wl.created_at ASC", [$company_id]);

    $last_by_product = [];
    foreach ($lots as $index => $lot) {
        $product_id = (string)$lot['product_id'];
        if (!array_key_exists($product_id, $last_by_product)) {
            $last_by_product[$product_id] = lastPurchaseUnitCost($conn, $company_id, $product_id);
        }
        $last = $last_by_product[$product_id];
        $lots[$index]['can_last_purchase'] = $last !== null;
        $lots[$index]['suggestion'] = $last === null ? null : [
            'mode'                => 'last_purchase',
            'unit_cost'           => $last['unit_cost'],
            'purchase_receive_id' => $last['purchase_receive_id'],
            'receiving_date'      => $last['receiving_date'],
        ];
    }
    return $lots;
}

/**
 * Mengisi unit_cost untuk lot yang sudah dinormalisasi (normalizeUnitCostFillItems). Pemanggil memegang transaksi.
 * Melempar BusinessRuleException bila lot tidak ditemukan, sudah berharga, tidak bersaldo, atau tidak ada
 * penerimaan Approved untuk opsi last_purchase. Satu kesalahan membatalkan seluruh daftar (rollback di pemanggil).
 * Mengembalikan daftar hasil [lot_id, product_id, mode, new_unit_cost, source_receive_id].
 */
function fillUnitCosts($conn, string $company_id, string $username, array $items): array {
    $results  = [];
    $touched  = [];
    $now      = date('Y-m-d H:i:s');

    foreach ($items as $item) {
        $lot = dbOne($conn, "SELECT id, product_id, location_id, end_balance, unit_cost FROM " . APP_SCHEMA . ".warehouse_lot
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$item['lot_id'], $company_id]);
        if (!$lot) {
            throw new BusinessRuleException("Lot {$item['lot_id']} tidak ditemukan", 404);
        }
        if ($lot['unit_cost'] !== null) {
            throw new BusinessRuleException("Lot {$item['lot_id']} sudah punya harga beli dan tidak diubah lewat pengisian ini", 409);
        }
        if (bccomp((string)$lot['end_balance'], '0', QTY_SCALE) <= 0) {
            throw new BusinessRuleException("Lot {$item['lot_id']} tidak bersaldo, harga tidak perlu diisi", 409);
        }

        $source_receive_id = null;
        if ($item['mode'] === 'last_purchase') {
            $last = lastPurchaseUnitCost($conn, $company_id, (string)$lot['product_id']);
            if ($last === null) {
                throw new BusinessRuleException("Produk untuk lot {$item['lot_id']} belum punya penerimaan Approved. Isi harga secara manual", 409);
            }
            $new_cost          = $last['unit_cost'];
            $source_receive_id = $last['purchase_receive_id'];
        } else {
            $new_cost = (string)$item['unit_cost'];
        }

        dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET unit_cost = ?, updated_by = ?, updated_at = ?
            WHERE id = ? AND company_id = ?", [$new_cost, $username, $now, $item['lot_id'], $company_id]);

        $note = 'Pengisian harga lot: mode ' . $item['mode'];
        if ($source_receive_id !== null) {
            $note .= ", sumber penerimaan $source_receive_id";
        }
        insertAuditLog($conn, $company_id, 'warehouse_lot', $item['lot_id'], 'unit_cost_filled', $username, $note,
            auditFieldDiff(['unit_cost' => null], ['unit_cost' => $new_cost]));

        $location_key = (string)($lot['location_id'] ?? '');
        $touched[(string)$lot['product_id'] . '|' . $location_key] = [(string)$lot['product_id'], $location_key];

        $results[] = [
            'lot_id'             => $item['lot_id'],
            'product_id'         => (string)$lot['product_id'],
            'mode'               => $item['mode'],
            'new_unit_cost'      => $new_cost,
            'source_receive_id'  => $source_receive_id,
        ];
    }

    foreach ($touched as [$product_id, $location_key]) {
        recalculateStockValuationFromLots($conn, $company_id, $product_id, $location_key, $username);
    }
    return $results;
}

/**
 * Menghitung ulang saldo nilai (warehouse_stock_valuation) satu produk dan lokasi dari seluruh lot aktifnya.
 * Dipakai setelah harga lot berubah. Qty dan nilai diambil dari lot, bukan dari saldo berjalan.
 */
function recalculateStockValuationFromLots($conn, string $company_id, string $product_id, string $location_key, string $username): array {
    lockStockValuation($conn, $company_id, $product_id, $location_key, $username);
    $rows = dbAll($conn, "SELECT end_balance, unit_cost FROM " . APP_SCHEMA . ".warehouse_lot
        WHERE company_id = ? AND product_id = ? AND COALESCE(location_id, '') = ? AND deleted_at IS NULL", [$company_id, $product_id, $location_key]);
    $state = valuationFromLotRows($rows);
    saveStockValuation($conn, $company_id, $product_id, $location_key, $state, $username);
    return $state;
}
