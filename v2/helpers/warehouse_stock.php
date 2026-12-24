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
    $result = mysqli_query($conn, "SELECT qc_hold_enabled, fifo_enabled, auto_stock_in_enabled, shortfall_policy
        FROM " . APP_SCHEMA . ".warehouse_company_setting WHERE company_id = '$company_id' LIMIT 1");
    $row = $result && mysqli_num_rows($result) > 0 ? mysqli_fetch_assoc($result) : null;
    $policy = $row['shortfall_policy'] ?? 'block';
    return [
        'qc_hold_enabled'       => $row ? (bool)(int)$row['qc_hold_enabled'] : true,
        'fifo_enabled'          => $row ? (bool)(int)$row['fifo_enabled'] : true,
        'auto_stock_in_enabled' => $row ? (bool)(int)($row['auto_stock_in_enabled'] ?? 1) : true,
        'shortfall_policy'      => in_array($policy, WAREHOUSE_SHORTFALL_POLICIES, true) ? $policy : 'block',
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
    $lot_result  = mysqli_query($conn, "SELECT id, product_id, location_id, qc_status FROM " . APP_SCHEMA . ".warehouse_lot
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
    }

    if ($transaction_type === 'transfer') {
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
    validateWarehouseMovementItems($conn, $company_id, $transaction_type, $items);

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

    $touched_lot_pairs = [];

    foreach ($items as $item) {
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

        $item_sql = "INSERT INTO " . APP_SCHEMA . ".warehouse_transaction_item
                     (id, warehouse_transaction_id, warehouse_lot_id, product_id, quantity, uom_id, conversion_factor, expired_at, notes, created_by, created_at)
                     VALUES ('$item_id', '$warehouse_transaction_id', '$warehouse_lot_id', '$product_id', $quantity, $uom_id_sql, $conversion_factor_sql, $expired_at_sql, $item_notes_sql, '$username', '$now')";
        if (!mysqli_query($conn, $item_sql)) {
            throw new Exception(mysqli_error($conn));
        }

        $delta = warehouseLotDelta($transaction_type, $quantity);
        $lot   = applyWarehouseLotDelta($conn, $warehouse_lot_id, $delta, $username, $company_id, (string)$item['product_id']);
        if ($lot) {
            $touched_lot_pairs[$lot['product_id'] . '|' . $lot['location_id']] = $lot;
        }
    }

    foreach ($touched_lot_pairs as $lot) {
        checkReorderPointAndNotify($conn, $company_id, $lot['product_id'], $lot['location_id'], $username);
    }

    // Model persediaan: input stok manual (stock in, stock out, adjustment) dijurnal dari harga lot.
    // Pembalikan dijurnal lewat deleteWarehouseTransaction (reverseJournalForDocument).
    if ($source_module === null && isInventoryCostingEnabled($conn, (string)$company_id)) {
        postManualStockMovementJournal($conn, (string)$company_id, (string)$transaction_date, $transaction_type,
            $items, (string)$warehouse_transaction_id, $username);
    }

    return $warehouse_transaction_id;
}

// Membatalkan transaksi stok manual dengan transaksi pembalikan (BE-TRX-09). Transaksi asli tidak
// diubah dan tidak dihapus, jadi histori dan laporan stok tetap bisa ditelusuri. Pembalikan:
//   stock_in  -> stock_out  (qty sama, arah berlawanan)
//   stock_out -> stock_in
//   adjustment / transfer -> jenis sama dengan qty dinegasikan (transfer tetap seimbang)
// Transaksi otomatis dari dokumen (source_module terisi) tidak bisa dibatalkan di sini: batalkan
// dokumen sumbernya, supaya status dokumen dan stoknya tidak berbeda.
// Dipanggil di dalam transaksi caller. Mengembalikan id transaksi pembalikan.
function reverseWarehouseTransaction($conn, $company_id, $username, string $warehouse_transaction_id): string {
    $original = dbOne($conn, "SELECT id, transaction_type, source_module FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$warehouse_transaction_id, $company_id]);
    if (!$original) {
        throw new WarehouseStockException('Warehouse transaction not found', 404);
    }
    if ($original['source_module'] !== null) {
        throw new WarehouseStockException("Transaksi otomatis dari {$original['source_module']} tidak bisa dibatalkan langsung. Batalkan dokumen sumbernya.", 409);
    }

    $already = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE company_id = ? AND source_module = 'warehouse_reversal' AND source_document_id = ? AND deleted_at IS NULL LIMIT 1",
        [$company_id, $warehouse_transaction_id]);
    if ($already) {
        throw new WarehouseStockException('Transaksi ini sudah dibatalkan', 409);
    }

    $items = dbAll($conn, "SELECT warehouse_lot_id, product_id, quantity FROM " . APP_SCHEMA . ".warehouse_transaction_item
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
            'warehouse_lot_id' => $item['warehouse_lot_id'],
            'product_id'       => $item['product_id'],
            'quantity'         => $reverse_quantity,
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
function allocateWarehouseStockOutFifo($conn, $company_id, array $lines, ?string $location_id = null): array {
    $company_sql  = mysqli_real_escape_string($conn, $company_id);
    $location_sql = $location_id !== null && trim($location_id) !== ''
        ? " AND location_id = '" . mysqli_real_escape_string($conn, $location_id) . "'"
        : '';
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
