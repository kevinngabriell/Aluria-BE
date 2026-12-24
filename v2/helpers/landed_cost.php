<?php
// BE-TRX-21 (landed cost): metode HPP per perusahaan, disimpan di sales_company_setting.landed_cost_method.
//
//   manual  (default, perilaku lama): landed_cost diisi user di Sales Profit.
//   fifo    : harga lot tertua yang dikeluarkan saat Surat Jalan di-approve.
//   average : rata-rata tertimbang saldo lot yang ada sebelum Surat Jalan dikeluarkan.
//
// Harga per lot (warehouse_lot.unit_cost) diisi saat Penerimaan barang (PR) di-approve, dari
// unit_price item PR. Harga itu dalam mata uang PO; konversi valas belum dilakukan (lihat catatan v75).
// Hasil per item Surat Jalan disimpan di sales_delivery_item.unit_cost_fifo / unit_cost_average,
// sehingga Sales Profit dan Retur Penjualan bisa memakainya tanpa menghitung ulang.
//
// Wajib dipanggil di dalam transaksi approve (sebelum/sesudah stock_out sesuai fungsinya).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/warehouse_stock.php';
require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/tax_accounts.php';

const LANDED_COST_METHODS = ['manual', 'fifo', 'average'];

/**
 * Jurnal pergerakan persediaan (model persediaan): Dr $debit_role / Cr $credit_role sebesar $amount.
 *   barang keluar (HPP) : debit 'cogs',      kredit 'inventory'
 *   retur penjualan      : debit 'inventory', kredit 'cogs'
 * Akun dibuat otomatis kalau belum ada. Nilai nol tidak dijurnal.
 */
function postInventoryMovementJournal($conn, string $company_id, string $date, string $memo, string $source_module,
        string $source_id, string $amount, string $debit_role, string $credit_role, string $username): void {
    if (bccomp($amount, '0', MONEY_SCALE) <= 0) {
        return;
    }
    $debit_acc  = ensureAccountByRole($conn, $company_id, $debit_role, $username);
    $credit_acc = ensureAccountByRole($conn, $company_id, $credit_role, $username);
    postGeneralJournalEntry($conn, $company_id, substr($date, 0, 10), $memo, $source_module, $source_id, [
        journalDebitLine($conn, $company_id, $debit_acc['id'], $amount),
        journalDebitLine($conn, $company_id, $credit_acc['id'], bcmul($amount, '-1', MONEY_SCALE)),
    ], $username);
}

/**
 * Jurnal saat Purchase Receive di-approve (model persediaan): Dr Persediaan / Cr Penerimaan barang belum ditagih
 * sebesar qty x harga PO per item. Nilai di IDR. Valas belum didukung: PR tidak punya kurs.
 */
function postGoodsReceiptJournal($conn, string $company_id, string $purchase_receive_id, string $receiving_date,
        string $po_display_number, string $username): void {
    $cur = dbOne($conn, "SELECT cur.currency_name AS currency_code FROM " . APP_SCHEMA . ".purchase_receive pr
        JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
        WHERE pr.id = ? AND pr.company_id = ? LIMIT 1", [$purchase_receive_id, $company_id]);
    $code = strtoupper((string)($cur['currency_code'] ?? 'IDR'));
    if ($code !== '' && $code !== 'IDR') {
        throw new BusinessRuleException("Penerimaan PO valas ($code) belum bisa dijurnal dalam model persediaan. Pakai metode manual, atau tunggu dukungan kurs penerimaan", 422);
    }

    $value = bcadd('0', '0', MONEY_SCALE);
    foreach (dbAll($conn, "SELECT quantity, unit_price FROM " . APP_SCHEMA . ".purchase_receive_item
            WHERE purchase_receive_id = ? AND deleted_at IS NULL", [$purchase_receive_id]) as $row) {
        $value = bcadd($value, roundMoneyHalfUp(bcmul((string)$row['quantity'], (string)$row['unit_price'], 6), MONEY_SCALE), MONEY_SCALE);
    }
    postInventoryMovementJournal($conn, $company_id, $receiving_date,
        "Penerimaan barang - PO $po_display_number", 'purchase_receive', $purchase_receive_id,
        $value, 'inventory', 'grni', $username);
}

/**
 * Jurnal pergerakan stok MANUAL (input Stock In, Stock Out, Adjustment di gudang), nilai dari harga lot.
 *   stock_in   : Dr Persediaan / Cr Selisih persediaan
 *   stock_out  : Dr HPP / Cr Persediaan
 *   adjustment : qty positif seperti stock_in; qty negatif dibalik
 * Transfer tidak mengubah nilai dan tidak dijurnal. Lot tanpa unit_cost menolak (409).
 * Pergerakan dari dokumen (PR, SD, retur) punya jurnal sendiri dan tidak lewat sini.
 */
function postManualStockMovementJournal($conn, string $company_id, string $date, string $transaction_type, array $items,
        string $warehouse_transaction_id, string $username): void {
    if (!in_array($transaction_type, ['stock_in', 'stock_out', 'adjustment'], true) || empty($items)) {
        return;
    }
    $lot_ids = array_values(array_unique(array_column($items, 'warehouse_lot_id')));
    $ph = implode(',', array_fill(0, count($lot_ids), '?'));
    $cost = [];
    foreach (dbAll($conn, "SELECT id, product_id, unit_cost FROM " . APP_SCHEMA . ".warehouse_lot WHERE id IN ($ph)", $lot_ids) as $row) {
        $cost[$row['id']] = $row;
    }

    $value = bcadd('0', '0', MONEY_SCALE);
    foreach ($items as $item) {
        $lot = $cost[$item['warehouse_lot_id']] ?? null;
        if (!$lot || $lot['unit_cost'] === null) {
            throw new WarehouseStockException('Harga lot belum diketahui (lot tanpa harga beli). Input stok manual butuh lot yang punya harga, atau pakai metode manual', 409);
        }
        $qty = (string)$item['quantity'];
        if ($transaction_type !== 'adjustment') {
            $qty = ltrim($qty, '-');
        }
        $value = bcadd($value, roundMoneyHalfUp(bcmul($qty, (string)$lot['unit_cost'], 6), MONEY_SCALE), MONEY_SCALE);
    }
    if (bccomp($value, '0', MONEY_SCALE) === 0) {
        return;
    }

    $memo = "Stok manual ($transaction_type) - transaksi $warehouse_transaction_id";
    if ($transaction_type === 'stock_out') {
        postInventoryMovementJournal($conn, $company_id, $date, $memo, 'warehouse_transaction', $warehouse_transaction_id,
            $value, 'cogs', 'inventory', $username);
    } elseif (bccomp($value, '0', MONEY_SCALE) > 0) {
        postInventoryMovementJournal($conn, $company_id, $date, $memo, 'warehouse_transaction', $warehouse_transaction_id,
            $value, 'inventory', 'stock_adjustment', $username);
    } else {
        postInventoryMovementJournal($conn, $company_id, $date, $memo, 'warehouse_transaction', $warehouse_transaction_id,
            bcmul($value, '-1', MONEY_SCALE), 'stock_adjustment', 'inventory', $username);
    }
}

/**
 * BE-TRX-21 (persediaan): metode average/fifo mengaktifkan model persediaan. Barang dibeli masuk
 * Persediaan dan HPP dijurnal saat barang keluar. 'manual' tetap pencatatan lama (beban langsung).
 */
function isInventoryCostingEnabled($conn, string $company_id): bool {
    return in_array(getLandedCostMethod($conn, $company_id), ['average', 'fifo'], true);
}

function getLandedCostMethod($conn, string $company_id): string {
    static $cache = [];
    if (!array_key_exists($company_id, $cache)) {
        $row = dbOne($conn, "SELECT landed_cost_method FROM " . APP_SCHEMA . ".sales_company_setting
            WHERE company_id = ? LIMIT 1", [$company_id]);
        $method = (string)($row['landed_cost_method'] ?? 'manual');
        $cache[$company_id] = in_array($method, LANDED_COST_METHODS, true) ? $method : 'manual';
    }
    return $cache[$company_id];
}

function setWarehouseLotUnitCost($conn, string $warehouse_lot_id, string $company_id, $unit_price): void {
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET unit_cost = ?
        WHERE id = ? AND company_id = ?", [bcadd((string)$unit_price, '0', 4), $warehouse_lot_id, $company_id]);
}

/**
 * Rata-rata tertimbang saldo lot (QC passed, saldo > 0) per produk, sebelum stock_out.
 * Null untuk produk yang punya lot tanpa unit_cost, karena rata-ratanya tidak bisa dihitung jujur.
 */
function averageUnitCostByProduct($conn, string $company_id, array $product_ids, ?string $location_id): array {
    $out = [];
    foreach (array_unique(array_filter(array_map('strval', $product_ids))) as $pid) {
        $sql    = "SELECT end_balance, unit_cost FROM " . APP_SCHEMA . ".warehouse_lot
            WHERE company_id = ? AND product_id = ? AND qc_status = 'passed' AND end_balance > 0 AND deleted_at IS NULL";
        $params = [$company_id, $pid];
        if ($location_id !== null && trim($location_id) !== '') {
            $sql .= " AND location_id = ?";
            $params[] = $location_id;
        }
        $rows = dbAll($conn, $sql, $params);

        $qty = '0'; $value = '0'; $unknown = false;
        foreach ($rows as $r) {
            if ($r['unit_cost'] === null) { $unknown = true; break; }
            $qty   = bcadd($qty, (string)$r['end_balance'], 3);
            $value = bcadd($value, bcmul((string)$r['end_balance'], (string)$r['unit_cost'], 6), 6);
        }
        $out[$pid] = (!$unknown && bccomp($qty, '0', 3) > 0) ? bcdiv($value, $qty, 4) : null;
    }
    return $out;
}

/**
 * Harga FIFO per produk dari hasil alokasi (allocateWarehouseStockOutFifo). Null bila ada lot yang
 * dikeluarkan tanpa unit_cost.
 */
function fifoUnitCostByProduct($conn, array $alloc_items): array {
    $lot_ids = array_values(array_unique(array_column($alloc_items, 'warehouse_lot_id')));
    if (empty($lot_ids)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($lot_ids), '?'));
    $cost_by_lot  = [];
    foreach (dbAll($conn, "SELECT id, unit_cost FROM " . APP_SCHEMA . ".warehouse_lot WHERE id IN ($placeholders)", $lot_ids) as $row) {
        $cost_by_lot[$row['id']] = $row['unit_cost'];
    }

    $sum = []; $qty = []; $unknown = [];
    foreach ($alloc_items as $it) {
        $pid = (string)$it['product_id'];
        $uc  = $cost_by_lot[$it['warehouse_lot_id']] ?? null;
        if ($uc === null) { $unknown[$pid] = true; continue; }
        $sum[$pid] = bcadd($sum[$pid] ?? '0', bcmul((string)$it['quantity'], (string)$uc, 6), 6);
        $qty[$pid] = bcadd($qty[$pid] ?? '0', (string)$it['quantity'], 3);
    }

    $out = [];
    foreach ($qty as $pid => $q) {
        $out[$pid] = isset($unknown[$pid]) || bccomp($q, '0', 3) <= 0 ? null : bcdiv($sum[$pid], $q, 4);
    }
    return $out;
}

/**
 * Landed cost satu baris Sales Profit saat metode bukan manual: rata-rata tertimbang dari harga
 * yang tersimpan di Surat Jalan untuk SO dan produk yang sama. Null bila belum ada Surat Jalan.
 */
function deliveredUnitCostForSalesOrder($conn, string $company_id, string $sales_order_id, string $product_id, string $method): ?string {
    $column = $method === 'fifo' ? 'unit_cost_fifo' : 'unit_cost_average';
    $row = dbOne($conn, "SELECT SUM(dli.quantity * dli.$column) / SUM(dli.quantity) AS cost
        FROM " . APP_SCHEMA . ".sales_delivery_item dli
        JOIN " . APP_SCHEMA . ".sales_delivery sd ON sd.id = dli.sales_delivery_id
        WHERE sd.company_id = ? AND sd.sales_order_id = ? AND dli.product_id = ?
          AND sd.deleted_at IS NULL AND dli.deleted_at IS NULL AND dli.$column IS NOT NULL
          AND dli.quantity > 0", [$company_id, $sales_order_id, $product_id]);
    return $row && $row['cost'] !== null ? bcadd((string)$row['cost'], '0', 4) : null;
}

/**
 * Landed cost satu item Sales Profit. Metode manual memakai nilai input (perilaku lama). Metode lain
 * mengabaikan input dan memakai harga dari Surat Jalan; input landed_cost tidak dipakai.
 */
function resolveProfitItemLandedCost($conn, string $company_id, ?string $sales_order_id, string $sales_profit_id, array $item, string $method): string {
    if ($method === 'manual') {
        return sqlDecimal($item['landed_cost'], 'landed_cost');
    }

    $so = $sales_order_id;
    if ($so === null || trim($so) === '') {
        $row = dbOne($conn, "SELECT sales_order_id FROM " . APP_SCHEMA . ".sales_profit WHERE id = ? AND company_id = ? LIMIT 1",
            [$sales_profit_id, $company_id]);
        $so  = $row['sales_order_id'] ?? null;
    }
    $product_id = trim((string)($item['product_id'] ?? ''));
    if ($product_id === '') {
        $product_id = (string)(findProductIdByName($conn, $company_id, $item['product_name']) ?? '');
    }
    if (!$so || $product_id === '') {
        throw new BusinessRuleException("Landed cost ($method) tidak bisa dihitung: sales order atau produk {$item['product_name']} tidak dikenali", 422);
    }

    $cost = deliveredUnitCostForSalesOrder($conn, $company_id, (string)$so, $product_id, $method);
    if ($cost === null) {
        throw new BusinessRuleException("Landed cost ($method) untuk {$item['product_name']} belum ada: Surat Jalan produk ini belum di-approve", 422);
    }
    return $cost;
}
