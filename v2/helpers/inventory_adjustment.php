<?php
// Penyesuaian persediaan akhir periode untuk perusahaan dengan metode HPP 'manual' (sistem periodik), dan
// jurnal pembuka saat perusahaan pindah ke metode average/fifo (sistem perpetual).
//
// Pada metode manual, faktur pembelian langsung didebit ke HPP. Tanpa penyesuaian, HPP = pembelian, bukan
// harga pokok barang yang terjual, dan persediaan tidak pernah muncul di Neraca. Penyesuaian ini membuat:
//
//   HPP = persediaan awal + barang diterima - persediaan akhir
//
// Rumus per tanggal akhir periode (as_of):
//   target_persediaan = Σ saldo lot per as_of × harga lot (IDR)
//   target_grni       = Σ per PO dan produk: (qty diterima - qty difakturkan) × harga
//                       positif = barang sudah diterima tapi belum difakturkan (hutang yang belum tercatat)
//                       negatif = sudah difakturkan tapi barang belum diterima (barang dalam perjalanan)
//   sesuai_persediaan = target_persediaan - saldo GL akun Persediaan
//   sesuai_grni       = target_grni       - saldo GL akun Penerimaan barang belum ditagih
//   HPP (debit)       = sesuai_grni - sesuai_persediaan
//
// Penyesuaian selalu dihitung ulang dari saldo GL, jadi tidak perlu jurnal pembalik dan aman dijalankan ulang:
// kalau tidak ada yang berubah, tidak ada jurnal baru.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/tax_accounts.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/uuid.php';
require_once __DIR__ . '/unit_cost_fill.php'; // recalculateStockValuationFromLots

const INVENTORY_ADJUSTMENT_SOURCE = 'inventory_adjustment';

// Arah qty gudang, sama dengan kartu stok: stock_in/stock_out disimpan positif, adjustment dan transfer bertanda.
const SQL_WAREHOUSE_ITEM_DELTA = "CASE WHEN wt.transaction_type = 'stock_in' THEN ABS(wti.quantity)
    WHEN wt.transaction_type = 'stock_out' THEN -ABS(wti.quantity) ELSE wti.quantity END";

/**
 * Harga lot dalam IDR beserta JOIN yang dibutuhkan (alias lot: wl).
 * Penerimaan PO valas yang disetujui tanpa kurs menyimpan harga lot dalam valas. Untuk lot itu harga dikali
 * kurs faktur pembelian PO yang sama. Kalau faktur berkurs juga belum ada, harganya NULL (tidak diketahui).
 */
function inventoryLotCostSql(): array {
    $s = APP_SCHEMA;
    $join = "LEFT JOIN $s.purchase_receive wl_pr ON wl.source_module = 'purchase_receive' AND wl_pr.id = wl.source_document_id
        LEFT JOIN $s.purchase_order wl_po ON wl_po.id = wl_pr.purchase_order_id
        LEFT JOIN $s.currency wl_cur ON wl_cur.id = wl_po.currency_id";
    $no_rate = "(wl_pr.id IS NOT NULL AND COALESCE(NULLIF(UPPER(TRIM(wl_cur.currency_name)), ''), 'IDR') <> 'IDR'
        AND COALESCE(wl_pr.kurs, 0) <= 0)";
    $cost = "CASE WHEN $no_rate THEN wl.unit_cost * (SELECT MAX(wl_pi.kurs) FROM $s.purchase_invoice wl_pi
            WHERE wl_pi.purchase_order_id = wl_pr.purchase_order_id AND wl_pi.deleted_at IS NULL AND wl_pi.kurs > 1)
        ELSE wl.unit_cost END";
    return ['cost' => $cost, 'join' => $join];
}

/** Harga rata-rata barang masuk per produk sampai $as_of, dipakai untuk lot tanpa harga (mis. lot retur penjualan). */
function inventoryAverageInboundCosts($conn, string $company_id, array $product_ids, string $as_of): array {
    if (!$product_ids) {
        return [];
    }
    $lot = inventoryLotCostSql();
    $in  = implode(',', array_fill(0, count($product_ids), '?'));
    $rows = dbAll($conn, "SELECT x.product_id, SUM(x.qty * x.cost) / SUM(x.qty) AS unit_cost FROM (
            SELECT wl.product_id, ABS(wti.quantity) AS qty, {$lot['cost']} AS cost
            FROM " . APP_SCHEMA . ".warehouse_transaction wt
            JOIN " . APP_SCHEMA . ".warehouse_transaction_item wti ON wti.warehouse_transaction_id = wt.id AND wti.deleted_at IS NULL
            JOIN " . APP_SCHEMA . ".warehouse_lot wl ON wl.id = wti.warehouse_lot_id
            {$lot['join']}
            WHERE wt.company_id = ? AND wt.deleted_at IS NULL AND wt.transaction_type = 'stock_in'
              AND wt.transaction_date < DATE_ADD(?, INTERVAL 1 DAY) AND wl.product_id IN ($in)
        ) x WHERE x.cost IS NOT NULL AND x.qty > 0 GROUP BY x.product_id", [$company_id, $as_of, ...$product_ids]);
    $costs = [];
    foreach ($rows as $r) {
        $costs[(string)$r['product_id']] = bcadd((string)$r['unit_cost'], '0', 6);
    }
    return $costs;
}

/**
 * Nilai persediaan per tanggal. Lot tanpa harga dinilai dengan rata-rata harga masuk produknya (estimated);
 * kalau produknya tidak punya harga sama sekali, masuk 'unpriced' dan penyesuaian ditolak.
 * ['value', 'has_stock_records', 'estimated' => [...], 'unpriced' => [...], 'negative_lots' => int]
 */
function inventoryPositionAsOf($conn, string $company_id, string $as_of): array {
    $lot  = inventoryLotCostSql();
    $rows = dbAll($conn, "SELECT x.product_id, MAX(p.product_name) AS product_name,
            SUM(CASE WHEN x.cost IS NULL THEN 0 ELSE x.qty * x.cost END) AS value,
            SUM(CASE WHEN x.cost IS NULL THEN x.qty ELSE 0 END) AS unpriced_qty,
            SUM(CASE WHEN x.qty < 0 THEN 1 ELSE 0 END) AS negative_lots
        FROM (SELECT wl.product_id, {$lot['cost']} AS cost,
                CASE WHEN COALESCE(wl.lot_date, DATE(wl.created_at)) <= ? THEN COALESCE(wl.beginning_balance, 0) ELSE 0 END + COALESCE(m.qty, 0) AS qty
            FROM " . APP_SCHEMA . ".warehouse_lot wl
            {$lot['join']}
            LEFT JOIN (SELECT wti.warehouse_lot_id, SUM(" . SQL_WAREHOUSE_ITEM_DELTA . ") AS qty
                FROM " . APP_SCHEMA . ".warehouse_transaction wt
                JOIN " . APP_SCHEMA . ".warehouse_transaction_item wti ON wti.warehouse_transaction_id = wt.id AND wti.deleted_at IS NULL
                WHERE wt.company_id = ? AND wt.deleted_at IS NULL AND wt.transaction_date < DATE_ADD(?, INTERVAL 1 DAY)
                GROUP BY wti.warehouse_lot_id) m ON m.warehouse_lot_id = wl.id
            WHERE wl.company_id = ? AND wl.deleted_at IS NULL) x
        LEFT JOIN " . APP_SCHEMA . ".product p ON p.id = x.product_id
        WHERE x.qty <> 0 GROUP BY x.product_id", [$as_of, $company_id, $as_of, $company_id]);

    $gaps = array_values(array_filter($rows, fn($r) => bccomp((string)$r['unpriced_qty'], '0', 3) !== 0));
    $avg  = inventoryAverageInboundCosts($conn, $company_id, array_map(fn($r) => (string)$r['product_id'], $gaps), $as_of);

    $value     = '0';
    $estimated = [];
    $unpriced  = [];
    $negative  = 0; // lot yang keluar sebelum tanggal terimanya; saldonya minus sampai penerimaannya bertanggal
    foreach ($rows as $r) {
        $value     = bcadd($value, (string)$r['value'], 6);
        $negative += (int)$r['negative_lots'];
        $qty   = (string)$r['unpriced_qty'];
        if (bccomp($qty, '0', 3) === 0) {
            continue;
        }
        $unit = $avg[(string)$r['product_id']] ?? null;
        $gap  = ['product_id' => $r['product_id'], 'product_name' => $r['product_name'], 'quantity' => bcadd($qty, '0', 3), 'unit_cost' => $unit];
        if ($unit === null) {
            $unpriced[] = $gap;
            continue;
        }
        $value       = bcadd($value, bcmul($qty, $unit, 6), 6);
        $estimated[] = $gap;
    }
    $any = dbOne($conn, "SELECT 1 AS n FROM " . APP_SCHEMA . ".warehouse_lot WHERE company_id = ? AND deleted_at IS NULL LIMIT 1", [$company_id]);
    return [
        'value'             => roundMoneyHalfUp($value, MONEY_SCALE),
        'has_stock_records' => $any !== null,
        'estimated'         => $estimated,
        'unpriced'          => $unpriced,
        'negative_lots'     => $negative,
    ];
}

/**
 * Bagian murni dari GRNI. Kunci kedua array: "po|produk", isi ['qty' => ..., 'value' => IDR].
 * Barang diterima lebih banyak dari faktur dinilai dengan harga penerimaan; faktur lebih banyak dari
 * penerimaan dinilai dengan harga faktur. PO yang qty-nya sudah cocok selalu nol, walau kursnya berbeda.
 */
function goodsNotInvoicedTotals(array $received, array $invoiced): array {
    $accrued = '0';
    $transit = '0';
    foreach (array_unique(array_merge(array_keys($received), array_keys($invoiced))) as $key) {
        $r    = $received[$key] ?? ['qty' => '0', 'value' => '0'];
        $i    = $invoiced[$key] ?? ['qty' => '0', 'value' => '0'];
        $diff = bcsub($r['qty'], $i['qty'], 3);
        $sign = bccomp($diff, '0', 3);
        if ($sign > 0) {
            $accrued = bcadd($accrued, bcdiv(bcmul($diff, $r['value'], 9), $r['qty'], 6), 6);
        } elseif ($sign < 0) {
            $transit = bcadd($transit, bcdiv(bcmul(bcmul($diff, '-1', 3), $i['value'], 9), $i['qty'], 6), 6);
        }
    }
    $accrued = roundMoneyHalfUp($accrued, MONEY_SCALE);
    $transit = roundMoneyHalfUp($transit, MONEY_SCALE);
    return ['accrued' => $accrued, 'in_transit' => $transit, 'net' => bcsub($accrued, $transit, MONEY_SCALE)];
}

/** Barang diterima tetapi belum difakturkan (dan sebaliknya) per tanggal, per PO dan produk. */
function goodsNotInvoicedAsOf($conn, string $company_id, string $as_of): array {
    $s   = APP_SCHEMA;
    $lot = inventoryLotCostSql();

    // Penerimaan dibaca dari mutasi stoknya, jadi nilainya sama dengan nilai persediaan. Void penerimaan
    // (warehouse_reversal) mengurangi di tanggal void.
    $receipts = dbAll($conn, "SELECT pr.purchase_order_id AS po, wti.product_id, SUM(x.sign * ABS(wti.quantity)) AS qty,
            SUM(x.sign * ABS(wti.quantity) * COALESCE({$lot['cost']}, 0)) AS value
        FROM (SELECT wt.id AS tx_id, wt.source_document_id AS receive_id, 1 AS sign FROM $s.warehouse_transaction wt
                WHERE wt.company_id = ? AND wt.source_module = 'purchase_receive' AND wt.deleted_at IS NULL
                  AND wt.transaction_date < DATE_ADD(?, INTERVAL 1 DAY)
              UNION ALL
              SELECT rv.id, o.source_document_id, -1 FROM $s.warehouse_transaction rv
                JOIN $s.warehouse_transaction o ON o.id = rv.source_document_id AND o.source_module = 'purchase_receive'
                WHERE rv.company_id = ? AND rv.source_module = 'warehouse_reversal' AND rv.deleted_at IS NULL
                  AND rv.transaction_date < DATE_ADD(?, INTERVAL 1 DAY)) x
        JOIN $s.purchase_receive pr ON pr.id = x.receive_id
        JOIN $s.warehouse_transaction_item wti ON wti.warehouse_transaction_id = x.tx_id AND wti.deleted_at IS NULL
        JOIN $s.warehouse_lot wl ON wl.id = wti.warehouse_lot_id
        {$lot['join']}
        GROUP BY pr.purchase_order_id, wti.product_id", [$company_id, $as_of, $company_id, $as_of]);

    // Faktur dibaca lewat jurnalnya, supaya "sudah diakui per tanggal ini" sama dengan buku besar:
    // faktur yang di-void sesudah as_of masih dihitung. Harga memakai harga PO, sama dengan jurnal faktur.
    $po_price = "COALESCE((SELECT l.unit_price FROM $s.purchase_order_item l WHERE l.id = pii.purchase_order_item_id AND l.purchase_order_id = pi.purchase_order_id LIMIT 1),
        (SELECT n.unit_price FROM $s.purchase_order_item n WHERE n.purchase_order_id = pi.purchase_order_id AND n.deleted_at IS NULL
            AND LOWER(TRIM(n.product_name)) = LOWER(TRIM(pii.product_name)) ORDER BY n.created_at ASC, n.id ASC LIMIT 1))";
    $product = "COALESCE(NULLIF(pii.product_id, ''), (SELECT p.id FROM $s.product p WHERE p.company_id = pi.company_id AND p.deleted_at IS NULL
        AND LOWER(TRIM(p.product_name)) = LOWER(TRIM(pii.product_name)) LIMIT 1))";
    $invoices = dbAll($conn, "SELECT y.po, y.product_id, SUM(y.quantity) AS qty, SUM(y.quantity * y.po_price * y.kurs) AS value FROM (
            SELECT pi.purchase_order_id AS po, $product AS product_id, pii.quantity, $po_price AS po_price, COALESCE(NULLIF(pi.kurs, 0), 1) AS kurs
            FROM $s.general_journal gj
            JOIN $s.purchase_invoice pi ON pi.id = gj.source_document_id AND pi.company_id = gj.company_id
            JOIN $s.purchase_invoice_item pii ON pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL
            WHERE gj.company_id = ? AND gj.source_module = 'purchase_invoice' AND gj.transaction_status = 'posted' AND gj.deleted_at IS NULL
              AND gj.transaction_date <= ? AND pi.purchase_order_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM $s.general_journal v WHERE v.company_id = gj.company_id AND v.source_module = 'purchase_invoice_void'
                  AND v.source_document_id = gj.source_document_id AND v.transaction_status = 'posted' AND v.deleted_at IS NULL AND v.transaction_date <= ?)
        ) y WHERE y.po_price IS NOT NULL AND y.product_id IS NOT NULL GROUP BY y.po, y.product_id", [$company_id, $as_of, $as_of]);

    $index = function (array $rows): array {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['po'] . '|' . $r['product_id']] = ['qty' => bcadd((string)$r['qty'], '0', 3), 'value' => bcadd((string)$r['value'], '0', 6)];
        }
        return $out;
    };
    return goodsNotInvoicedTotals($index($receipts), $index($invoices));
}

/**
 * Harga beli per unit barang yang keluar lewat satu Surat Jalan (rata-rata tertimbang lotnya). Dipakai sebagai harga
 * lot retur penjualan pada metode manual. Null bila Surat Jalannya tidak punya mutasi stok atau lotnya tanpa harga.
 */
function deliveredLotUnitCost($conn, string $company_id, string $sales_delivery_id, string $product_id): ?string {
    $lot = inventoryLotCostSql();
    $row = dbOne($conn, "SELECT SUM(x.qty * x.cost) / NULLIF(SUM(x.qty), 0) AS unit_cost, SUM(x.cost IS NULL) AS missing
        FROM (SELECT ABS(wti.quantity) AS qty, {$lot['cost']} AS cost
            FROM " . APP_SCHEMA . ".warehouse_transaction wt
            JOIN " . APP_SCHEMA . ".warehouse_transaction_item wti ON wti.warehouse_transaction_id = wt.id AND wti.deleted_at IS NULL
            JOIN " . APP_SCHEMA . ".warehouse_lot wl ON wl.id = wti.warehouse_lot_id
            {$lot['join']}
            WHERE wt.company_id = ? AND wt.source_module = 'sales_delivery' AND wt.source_document_id = ? AND wt.deleted_at IS NULL
              AND wt.transaction_type = 'stock_out' AND wti.product_id = ?) x", [$company_id, $sales_delivery_id, $product_id]);
    return $row && $row['unit_cost'] !== null && (int)$row['missing'] === 0 ? bcadd((string)$row['unit_cost'], '0', 4) : null;
}

/** Saldo GL (saldo normal akun) sampai tanggal, hanya jurnal posted. */
function postedAccountBalance($conn, string $company_id, string $account_id, string $as_of): string {
    $row = dbOne($conn, "SELECT COALESCE(SUM(d.amount), 0) AS balance FROM " . APP_SCHEMA . ".general_journal_detail d
        JOIN " . APP_SCHEMA . ".general_journal j ON j.id = d.general_journal_id AND j.deleted_at IS NULL AND j.transaction_status = 'posted'
        WHERE d.deleted_at IS NULL AND d.account_code_id = ? AND j.company_id = ? AND j.transaction_date <= ?",
        [$account_id, $company_id, $as_of]);
    return bcadd((string)$row['balance'], '0', MONEY_SCALE);
}

/** HPP yang didebit = kenaikan GRNI - kenaikan persediaan. */
function inventoryAdjustmentCogs(string $adjust_inventory, string $adjust_grni): string {
    return bcsub($adjust_grni, $adjust_inventory, MONEY_SCALE);
}

/**
 * Hitung penyesuaian per tanggal tanpa menulis apa pun.
 * status: 'ok' (ada selisih, siap diposting), 'done' (sudah sama), 'skip' (tidak ada data gudang), 'error' (ada barang tanpa harga).
 */
function computeInventoryAdjustment($conn, string $company_id, string $as_of): array {
    $position = inventoryPositionAsOf($conn, $company_id, $as_of);
    $base = ['as_of' => $as_of, 'inventory_target' => $position['value'], 'estimated' => $position['estimated'],
        'unpriced' => $position['unpriced'], 'negative_lots' => $position['negative_lots']];
    if (!$position['has_stock_records']) {
        return $base + ['status' => 'skip', 'message' => 'Belum ada data gudang, jadi tidak ada persediaan yang disesuaikan'];
    }
    $grni = goodsNotInvoicedAsOf($conn, $company_id, $as_of);

    $inventory_acc = findAccountByRole($conn, $company_id, 'inventory');
    $grni_acc      = findAccountByRole($conn, $company_id, 'grni');
    $gl_inventory  = $inventory_acc ? postedAccountBalance($conn, $company_id, (string)$inventory_acc['id'], $as_of) : '0.00';
    $gl_grni       = $grni_acc ? postedAccountBalance($conn, $company_id, (string)$grni_acc['id'], $as_of) : '0.00';

    $adjust_inventory = bcsub($position['value'], $gl_inventory, MONEY_SCALE);
    $adjust_grni      = bcsub($grni['net'], $gl_grni, MONEY_SCALE);
    $base += [
        'inventory_ledger'  => $gl_inventory,
        'inventory_adjust'  => $adjust_inventory,
        'grni_target'       => $grni['net'],
        'grni_accrued'      => $grni['accrued'],
        'grni_in_transit'   => $grni['in_transit'],
        'grni_ledger'       => $gl_grni,
        'grni_adjust'       => $adjust_grni,
        'cogs_adjust'       => inventoryAdjustmentCogs($adjust_inventory, $adjust_grni),
    ];
    if ($position['unpriced']) {
        $names = implode(', ', array_slice(array_map(fn($u) => (string)$u['product_name'], $position['unpriced']), 0, 5));
        return $base + ['status' => 'error', 'message' => count($position['unpriced']) . " produk bersaldo belum punya harga beli atau kurs ($names). Isi harga lotnya dulu"];
    }
    if (bccomp($adjust_inventory, '0', MONEY_SCALE) === 0 && bccomp($adjust_grni, '0', MONEY_SCALE) === 0) {
        return $base + ['status' => 'done', 'message' => 'Persediaan di buku besar sudah sama dengan gudang'];
    }
    return $base + ['status' => 'ok', 'message' => ''];
}

/**
 * Posting penyesuaian per tanggal. Akun HPP memakai akun pembelian default, yaitu akun yang didebit faktur
 * pembelian pada metode manual, jadi HPP di Laba Rugi langsung menjadi harga pokok barang yang terjual.
 */
function postInventoryAdjustment($conn, string $company_id, string $as_of, string $username, string $label = 'Penyesuaian persediaan'): array {
    $expense = getDefaultAccountCode($conn, $company_id, 'is_default_purchase_expense');
    if (!$expense) {
        throw new BusinessRuleException('Akun default pembelian (is_default_purchase_expense) belum diatur', 422);
    }
    txBegin($conn);
    try {
        $inventory = ensureAccountByRole($conn, $company_id, 'inventory', $username);
        $grni      = ensureAccountByRole($conn, $company_id, 'grni', $username);
        // Dua posting bersamaan akan menghitung selisih yang sama dua kali; baris akun dikunci dulu.
        dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".account_code WHERE id = ? FOR UPDATE", [$inventory['id']]);

        $calc = computeInventoryAdjustment($conn, $company_id, $as_of);
        if ($calc['status'] !== 'ok') {
            txCommit($conn);
            return $calc;
        }
        $lines = [];
        foreach ([[$inventory['id'], $calc['inventory_adjust']], [$grni['id'], bcmul($calc['grni_adjust'], '-1', MONEY_SCALE)], [$expense['id'], $calc['cogs_adjust']]] as [$account_id, $debit]) {
            if (bccomp($debit, '0', MONEY_SCALE) !== 0) {
                $lines[] = journalDebitLine($conn, $company_id, (string)$account_id, $debit);
            }
        }
        $source_id  = generateUUID();
        $journal_id = postGeneralJournalEntry($conn, $company_id, $as_of,
            "$label per $as_of: persediaan {$calc['inventory_target']}, diterima belum difakturkan {$calc['grni_target']}",
            INVENTORY_ADJUSTMENT_SOURCE, $source_id, $lines, $username);
        insertAuditLog($conn, $company_id, 'general_journal', $journal_id, 'inventory_adjustment_posted', $username,
            "$label per $as_of: persediaan {$calc['inventory_adjust']}, belum difakturkan {$calc['grni_adjust']}, HPP {$calc['cogs_adjust']}");
        txCommit($conn);
        return array_merge($calc, ['status' => 'posted', 'general_journal_id' => $journal_id]);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
}

/** Akhir bulan, atau hari ini untuk bulan yang masih berjalan (jurnal tidak boleh bertanggal di depan). */
function inventoryAdjustmentDate(string $month, ?string $today = null): string {
    $today ??= date('Y-m-d');
    $end = date('Y-m-t', strtotime($month . '-01'));
    return $end > $today ? $today : $end;
}

/** Bulan-bulan dari $first sampai $last (YYYY-MM), inklusif. */
function monthRange(string $first, string $last): array {
    $months = [];
    for ($m = $first; $m <= $last; $m = date('Y-m', strtotime($m . '-01 +1 month'))) {
        $months[] = $m;
    }
    return $months;
}

/**
 * Posting penyesuaian berurutan sampai bulan $month. Bulan lama yang masih terbuka ikut disesuaikan, supaya
 * HPP tiap bulan memuat bagiannya sendiri dan tidak menumpuk di bulan yang dipilih. Bulan tertutup dilewati;
 * selisihnya terbawa ke bulan terbuka berikutnya dan dilaporkan di 'closed_months'.
 */
function postInventoryAdjustmentsThrough($conn, string $company_id, string $month, string $username): array {
    $first = dbOne($conn, "SELECT MIN(d) AS d FROM (
            SELECT MIN(transaction_date) AS d FROM " . APP_SCHEMA . ".warehouse_transaction WHERE company_id = ? AND deleted_at IS NULL
            UNION ALL
            SELECT MIN(transaction_date) FROM " . APP_SCHEMA . ".general_journal WHERE company_id = ? AND source_module = 'purchase_invoice' AND deleted_at IS NULL) x",
        [$company_id, $company_id]);
    $start  = $first && $first['d'] ? substr((string)$first['d'], 0, 7) : $month;
    $posted = [];
    $closed = [];
    foreach (monthRange(min($start, $month), $month) as $m) {
        $as_of = inventoryAdjustmentDate($m);
        if (isAccountingPeriodClosed($conn, $company_id, $as_of)) {
            $closed[] = $m;
            continue;
        }
        $res = postInventoryAdjustment($conn, $company_id, $as_of, $username);
        if ($res['status'] === 'error') {
            return ['status' => 'error', 'message' => "Bulan $m: {$res['message']}", 'posted' => $posted, 'closed_months' => $closed];
        }
        if ($res['status'] === 'posted') {
            $posted[] = ['month' => $m, 'as_of' => $as_of, 'cogs_adjust' => $res['cogs_adjust'],
                'inventory_target' => $res['inventory_target'], 'grni_target' => $res['grni_target'], 'general_journal_id' => $res['general_journal_id']];
        }
    }
    return ['status' => 'ok', 'message' => '', 'posted' => $posted, 'closed_months' => $closed];
}

/** Tanggal penyesuaian persediaan terakhir sampai $as_of, atau null. Dipakai keterangan HPP di Laba Rugi. */
function lastInventoryAdjustmentDate($conn, string $company_id, string $as_of): ?string {
    $row = dbOne($conn, "SELECT MAX(transaction_date) AS d FROM " . APP_SCHEMA . ".general_journal
        WHERE company_id = ? AND source_module = ? AND transaction_status = 'posted' AND deleted_at IS NULL AND transaction_date <= ?",
        [$company_id, INVENTORY_ADJUSTMENT_SOURCE, $as_of]);
    return $row && $row['d'] ? substr((string)$row['d'], 0, 10) : null;
}

/**
 * Harga lot dari penerimaan valas yang dulu disetujui tanpa kurs masih dalam valas. Sebelum pindah ke average/fifo
 * harganya diubah ke IDR dengan kurs faktur PO yang sama, dan kurs itu dicatat di penerimaannya.
 * Penerimaan yang faktur berkursnya belum ada membuat perpindahan ditolak.
 */
function convertForeignLotCosts($conn, string $company_id, string $username): int {
    $s = APP_SCHEMA;
    $receives = dbAll($conn, "SELECT pr.id, po.po_display_number, cur.currency_name AS currency,
            (SELECT MAX(pi.kurs) FROM $s.purchase_invoice pi WHERE pi.purchase_order_id = pr.purchase_order_id AND pi.deleted_at IS NULL AND pi.kurs > 1) AS rate
        FROM $s.purchase_receive pr
        JOIN $s.purchase_order po ON po.id = pr.purchase_order_id
        JOIN $s.currency cur ON cur.id = po.currency_id AND UPPER(TRIM(cur.currency_name)) <> 'IDR'
        WHERE pr.company_id = ? AND COALESCE(pr.kurs, 0) <= 0
          AND EXISTS (SELECT 1 FROM $s.warehouse_lot wl WHERE wl.source_module = 'purchase_receive' AND wl.source_document_id = pr.id
              AND wl.company_id = pr.company_id AND wl.deleted_at IS NULL)", [$company_id]);
    foreach ($receives as $r) {
        if ($r['rate'] === null) {
            throw new BusinessRuleException("Penerimaan {$r['currency']} untuk {$r['po_display_number']} belum punya kurs dan belum difakturkan. Buat faktur berkursnya dulu, supaya harga stoknya bisa diubah ke rupiah", 409);
        }
        dbExec($conn, "UPDATE $s.warehouse_lot SET unit_cost = ROUND(unit_cost * ?, 4)
            WHERE source_module = 'purchase_receive' AND source_document_id = ? AND company_id = ? AND deleted_at IS NULL AND unit_cost IS NOT NULL",
            [$r['rate'], $r['id'], $company_id]);
        dbExec($conn, "UPDATE $s.purchase_receive SET kurs = ? WHERE id = ? AND company_id = ?", [$r['rate'], $r['id'], $company_id]);
        insertAuditLog($conn, $company_id, 'purchase_receive', (string)$r['id'], 'exchange_rate_filled', $username,
            "Kurs {$r['currency']} {$r['rate']} diambil dari faktur PO yang sama; harga lot diubah ke IDR");
    }
    return count($receives);
}

/**
 * Pindah dari metode manual ke average/fifo: buku besar harus dimulai dengan nilai persediaan yang ada di gudang,
 * karena sesudahnya setiap barang keluar mengurangi akun Persediaan. Dipanggil di dalam transaksi pemanggil,
 * sebelum metodenya diganti.
 */
function openPerpetualInventory($conn, string $company_id, string $username): array {
    $converted = convertForeignLotCosts($conn, $company_id, $username);
    foreach (dbAll($conn, "SELECT product_id, location_key FROM " . APP_SCHEMA . ".warehouse_stock_valuation WHERE company_id = ?", [$company_id]) as $row) {
        recalculateStockValuationFromLots($conn, $company_id, (string)$row['product_id'], (string)$row['location_key'], $username);
    }
    $result = postInventoryAdjustmentsThrough($conn, $company_id, date('Y-m'), $username);
    if ($result['status'] === 'error') {
        throw new BusinessRuleException("Saldo awal persediaan belum bisa dibentuk. {$result['message']}", 409);
    }
    return $result + ['converted_receipts' => $converted];
}
