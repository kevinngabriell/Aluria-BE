<?php
// BE-TRX-21 (landed cost): metode HPP per perusahaan, disimpan di sales_company_setting.landed_cost_method.
//
//   manual  (default, perilaku lama): landed_cost diisi user di Sales Profit.
//   fifo    : harga lot tertua yang dikeluarkan (harga per lot, warehouse_lot.unit_cost).
//   average : rata-rata bergerak per produk dan lokasi (warehouse_stock_valuation, R2-BE-16).
//
// Harga per lot diisi saat Penerimaan barang (PR) di-approve dari harga PO (R2-BE-58, D7).
// Selisih dengan harga kiriman klien diakui di faktur pembelian lewat akun selisih harga.
// Hasil per item Surat Jalan disimpan di sales_delivery_item.unit_cost_fifo / unit_cost_average,
// sehingga Sales Profit dan Retur Penjualan bisa memakainya tanpa menghitung ulang.
//
// Wajib dipanggil di dalam transaksi approve (sebelum/sesudah stock_out sesuai fungsinya).

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/inventory_valuation.php';
require_once __DIR__ . '/warehouse_stock.php';
require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/unit_cost_fill.php';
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
 * sebesar qty x harga PO per item ($receipt_value, sudah dihitung pemanggil). Nilai di IDR. Valas belum didukung.
 * Harga kiriman klien tidak dipakai di sini (R2-BE-58): selisihnya diakui di faktur pembelian (akun selisih harga).
 */
function postGoodsReceiptJournal($conn, string $company_id, string $purchase_receive_id, string $receiving_date,
        string $po_display_number, string $receipt_value, string $username): void {
    $cur = dbOne($conn, "SELECT cur.currency_name AS currency_code FROM " . APP_SCHEMA . ".purchase_receive pr
        JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
        WHERE pr.id = ? AND pr.company_id = ? LIMIT 1", [$purchase_receive_id, $company_id]);
    $code = strtoupper((string)($cur['currency_code'] ?? 'IDR'));
    if ($code !== '' && $code !== 'IDR') {
        throw new BusinessRuleException("Penerimaan PO valas ($code) belum bisa dijurnal dalam model persediaan. Pakai metode manual, atau tunggu dukungan kurs penerimaan", 422);
    }

    postInventoryMovementJournal($conn, $company_id, $receiving_date,
        "Penerimaan barang - PO $po_display_number", 'purchase_receive', $purchase_receive_id,
        roundMoneyHalfUp($receipt_value, MONEY_SCALE), 'inventory', 'grni', $username);
}

/**
 * Jurnal pergerakan stok MANUAL (input Stock In, Stock Out, Adjustment di gudang).
 * $signed_value = perubahan nilai persediaan: positif untuk barang masuk, negatif untuk barang keluar (HPP).
 *   stock_in   : Dr Persediaan / Cr Selisih persediaan
 *   stock_out  : Dr HPP / Cr Persediaan
 *   adjustment : nilai positif seperti stock_in; nilai negatif dibalik
 * Nilainya dihitung pemanggil (createWarehouseStockMovement) memakai metode HPP perusahaan.
 * Transfer tidak mengubah nilai dan tidak dijurnal. Pergerakan dari dokumen punya jurnal sendiri.
 */
function postManualStockMovementJournal($conn, string $company_id, string $date, string $transaction_type, string $signed_value,
        string $warehouse_transaction_id, string $username): void {
    if (!in_array($transaction_type, ['stock_in', 'stock_out', 'adjustment'], true)) {
        return;
    }
    $value = roundMoneyHalfUp($signed_value, MONEY_SCALE);
    if (bccomp($value, '0', MONEY_SCALE) === 0) {
        return;
    }

    $memo = "Stok manual ($transaction_type) - transaksi $warehouse_transaction_id";
    if ($transaction_type === 'stock_out') {
        postInventoryMovementJournal($conn, $company_id, $date, $memo, 'warehouse_transaction', $warehouse_transaction_id,
            bcmul($value, '-1', MONEY_SCALE), 'cogs', 'inventory', $username);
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

/**
 * Satu-satunya tempat membaca metode HPP perusahaan (D1). Tanpa cache, supaya perubahan metode
 * langsung terlihat di request yang sama.
 */
function getLandedCostMethod($conn, string $company_id): string {
    $row = dbOne($conn, "SELECT landed_cost_method FROM " . APP_SCHEMA . ".sales_company_setting
        WHERE company_id = ? LIMIT 1", [$company_id]);
    $method = (string)($row['landed_cost_method'] ?? 'manual');
    return in_array($method, LANDED_COST_METHODS, true) ? $method : 'manual';
}

/**
 * Harga satuan PO untuk satu produk (dicocokkan lewat nama, sama seperti pencocokan dokumen). Dipakai saat
 * Penerimaan disetujui: nilai persediaan memakai harga PO, bukan harga kiriman klien (R2-BE-58, D7).
 * Null bila produk tidak ada di PO. Melempar 409 bila PO punya dua harga berbeda untuk produk yang sama.
 */
function purchaseOrderUnitPriceByName($conn, string $purchase_order_id, string $product_name): ?string {
    $rows = dbAll($conn, "SELECT DISTINCT unit_price FROM " . APP_SCHEMA . ".purchase_order_item
        WHERE purchase_order_id = ? AND LOWER(TRIM(product_name)) = LOWER(TRIM(?)) AND deleted_at IS NULL", [$purchase_order_id, $product_name]);
    if (count($rows) === 0) {
        return null;
    }
    if (count($rows) > 1) {
        throw new BusinessRuleException("Produk $product_name punya lebih dari satu harga di PO; harga PO tidak bisa ditentukan", 409);
    }
    return bcadd((string)$rows[0]['unit_price'], '0', 4);
}

/**
 * Syarat mengganti metode HPP (R2-BE-60). Metode fifo butuh setiap lot bersaldo punya harga beli;
 * metode average butuh saldo nilai per produk dan lokasi yang lengkap. Manual tidak butuh syarat.
 */
function assertLandedCostMethodChangeAllowed($conn, string $company_id, string $new_method, string $username = 'system'): void {
    if ($new_method === 'manual') {
        return;
    }
    // K1: average dan fifo sama-sama butuh setiap lot bersaldo punya harga. Hitungan dari lot, bukan dari
    // saldo nilai, supaya tidak ada lot yang lolos karena saldo nilainya kebetulan lengkap.
    $count = countUnitCostGapLots($conn, $company_id);
    if ($count > 0) {
        $label = $new_method === 'fifo' ? 'fifo' : 'average';
        throw new BusinessRuleException("Metode $label belum bisa diaktifkan: $count lot bersaldo belum punya harga beli. Isi harga lot lewat daftar \"unit-cost-gaps\" (harga pembelian terakhir atau manual) dulu.", 409);
    }
    // Tidak ada lot yang kurang harga, jadi saldo nilai yang masih bertanda belum lengkap (sisa impor lama)
    // bisa dihitung ulang dari lot sekarang.
    if ($new_method === 'average') {
        $stale = dbAll($conn, "SELECT product_id, location_key FROM " . APP_SCHEMA . ".warehouse_stock_valuation
            WHERE company_id = ? AND is_complete = 0 AND qty <> 0", [$company_id]);
        foreach ($stale as $row) {
            recalculateStockValuationFromLots($conn, $company_id, (string)$row['product_id'], (string)$row['location_key'], $username);
        }
    }
}

function setWarehouseLotUnitCost($conn, string $warehouse_lot_id, string $company_id, $unit_price): void {
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".warehouse_lot SET unit_cost = ?
        WHERE id = ? AND company_id = ?", [bcadd((string)$unit_price, '0', 4), $warehouse_lot_id, $company_id]);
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
