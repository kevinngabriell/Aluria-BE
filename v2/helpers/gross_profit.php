<?php

require_once __DIR__ . '/sales_revenue.php';
require_once __DIR__ . '/landed_cost.php';
require_once __DIR__ . '/posted_ledger.php';
require_once __DIR__ . '/inventory_adjustment.php'; // inventoryLotCostSql, inventoryAverageInboundCosts

// ── Laba kotor per produk (satu sumber) ───────────────────────────────────────
// Dipakai laporan HPP, dashboard, dan analitik keuangan.
//   Pendapatan = baris omset (helpers/sales_revenue.php): faktur - void - retur, sebelum PPN, IDR.
//   HPP        = harga barang yang benar-benar keluar: Surat Jalan + , void Surat Jalan dan retur penjualan - ,
//                masing-masing di tanggal mutasi stoknya. Metode average/fifo memakai harga yang dikunci saat barang
//                keluar; metode manual memakai harga beli lot yang keluar.
// HPP ini sama dengan HPP di Laba Rugi begitu persediaannya sudah disesuaikan (atau metodenya average/fifo).
// Dokumen Sales Profit tidak dipakai: dokumen itu hanya ada untuk SO yang dibuatkan, jadi totalnya selalu kurang.

/** Margin laba kotor dalam persen. Pendapatan nol atau minus menghasilkan 0. */
function grossMarginPercent(string $revenue, string $gross_profit) {
    return bccomp($revenue, '0', 2) > 0 ? round((float)bcdiv($gross_profit, $revenue, 8) * 100, 2) : 0;
}

/** HPP barang keluar per produk dan bulan: [product_id, product_name, month, quantity, cogs]. */
function goodsSoldCostRows($conn, string $company_id, string $date_from, string $date_to): array {
    $s      = APP_SCHEMA;
    $method = getLandedCostMethod($conn, $company_id);
    $lot    = inventoryLotCostSql();
    $cost   = $method === 'manual' ? $lot['cost']
        : 'COALESCE(wti.' . ($method === 'fifo' ? 'unit_cost_fifo' : 'unit_cost_average') . ", {$lot['cost']})";
    $range  = 'BETWEEN ? AND ?';
    $rows = dbAll($conn, "SELECT y.product_id, MAX(p.product_name) AS product_name, y.month, SUM(y.qty) AS quantity,
            SUM(CASE WHEN y.cost IS NULL THEN 0 ELSE y.qty * y.cost END) AS cogs,
            SUM(CASE WHEN y.cost IS NULL THEN y.qty ELSE 0 END) AS unpriced_qty
        FROM (SELECT wti.product_id, DATE_FORMAT(x.moved_on, '%Y-%m') AS month, x.sign * ABS(wti.quantity) AS qty, $cost AS cost
            FROM (SELECT wt.id AS tx_id, DATE(wt.transaction_date) AS moved_on, CASE wt.source_module WHEN 'sales_delivery' THEN 1 ELSE -1 END AS sign
                    FROM $s.warehouse_transaction wt
                    WHERE wt.company_id = ? AND wt.source_module IN ('sales_delivery', 'sales_return') AND wt.deleted_at IS NULL
                      AND DATE(wt.transaction_date) $range
                  UNION ALL
                  SELECT rv.id, DATE(rv.transaction_date), CASE o.source_module WHEN 'sales_delivery' THEN -1 ELSE 1 END
                    FROM $s.warehouse_transaction rv
                    JOIN $s.warehouse_transaction o ON o.id = rv.source_document_id AND o.source_module IN ('sales_delivery', 'sales_return')
                    WHERE rv.company_id = ? AND rv.source_module = 'warehouse_reversal' AND rv.deleted_at IS NULL
                      AND DATE(rv.transaction_date) $range) x
            JOIN $s.warehouse_transaction_item wti ON wti.warehouse_transaction_id = x.tx_id AND wti.deleted_at IS NULL
            JOIN $s.warehouse_lot wl ON wl.id = wti.warehouse_lot_id
            {$lot['join']}) y
        LEFT JOIN $s.product p ON p.id = y.product_id
        GROUP BY y.product_id, y.month", [$company_id, $date_from, $date_to, $company_id, $date_from, $date_to]);

    // Lot tanpa harga dinilai dengan rata-rata harga masuk produknya, sama dengan nilai persediaan.
    $gaps = array_values(array_unique(array_map(fn($r) => (string)$r['product_id'],
        array_filter($rows, fn($r) => bccomp((string)$r['unpriced_qty'], '0', 3) !== 0))));
    $avg  = inventoryAverageInboundCosts($conn, $company_id, $gaps, $date_to);
    foreach ($rows as &$r) {
        $r['cogs'] = bcadd((string)$r['cogs'], bcmul((string)$r['unpriced_qty'], $avg[(string)$r['product_id']] ?? '0', 6), 6);
        unset($r['unpriced_qty']);
    }
    unset($r);
    return $rows;
}

/**
 * Bagian murni: gabungkan baris pendapatan dan HPP menurut $key_of (produk atau bulan).
 * Nilai dibulatkan per kelompok, dan totalnya dijumlahkan dari nilai yang tampil.
 */
function mergeGrossProfit(array $revenue_rows, array $cost_rows, callable $key_of): array {
    $groups = [];
    $add = function (array $row, string $value_field, string $quantity_field) use (&$groups, $key_of) {
        $key = $key_of($row);
        $groups[$key] ??= ['product_id' => null, 'product_name' => null, 'month' => $row['month'], 'quantity_sold' => '0', 'quantity_shipped' => '0', 'revenue' => '0', 'cogs' => '0'];
        $groups[$key]['product_id']   ??= $row['product_id'];
        $groups[$key]['product_name'] ??= $row['product_name'];
        $groups[$key][$quantity_field] = bcadd($groups[$key][$quantity_field], (string)$row['quantity'], 3);
        $groups[$key][$value_field]    = bcadd($groups[$key][$value_field], (string)$row[$value_field], 6);
    };
    foreach ($cost_rows as $row) $add($row, 'cogs', 'quantity_shipped');
    foreach ($revenue_rows as $row) $add($row, 'revenue', 'quantity_sold');
    foreach ($groups as &$g) {
        $g['revenue']        = roundMoneyHalfUp($g['revenue'], 2);
        $g['cogs']           = roundMoneyHalfUp($g['cogs'], 2);
        $g['gross_profit']   = bcsub($g['revenue'], $g['cogs'], 2);
        $g['margin_percent'] = grossMarginPercent($g['revenue'], $g['gross_profit']);
    }
    unset($g);
    return $groups;
}

/** Baris pendapatan dan HPP satu periode, dengan produk faktur lama (tanpa product_id) dicocokkan lewat nama. */
function grossProfitSourceRows($conn, string $company_id, string $date_from, string $date_to): array {
    $cid     = mysqli_real_escape_string($conn, $company_id);
    $revenue = dbAll($conn, "SELECT NULLIF(x.product_id, '') AS product_id, MAX(x.product_name) AS product_name, DATE_FORMAT(x.date, '%Y-%m') AS month,
            SUM(x.quantity) AS quantity, SUM(x.revenue) AS revenue
        FROM " . salesRevenueLinesSql($cid, $date_from, $date_to) . " x
        GROUP BY NULLIF(x.product_id, ''), CASE WHEN NULLIF(x.product_id, '') IS NULL THEN x.product_name END, DATE_FORMAT(x.date, '%Y-%m')");
    $names = [];
    if (array_filter($revenue, fn($r) => $r['product_id'] === null)) {
        foreach (dbAll($conn, "SELECT MIN(id) AS id, LOWER(TRIM(product_name)) AS name FROM " . APP_SCHEMA . ".product
            WHERE company_id = ? AND deleted_at IS NULL GROUP BY LOWER(TRIM(product_name)) HAVING COUNT(*) = 1", [$company_id]) as $p) {
            $names[$p['name']] = $p['id'];
        }
    }
    foreach ($revenue as &$r) {
        $r['product_id'] ??= $names[mb_strtolower(trim((string)$r['product_name']))] ?? null;
    }
    unset($r);
    return [$revenue, goodsSoldCostRows($conn, $company_id, $date_from, $date_to)];
}

/** Laba kotor per produk, pendapatan terbesar dulu. */
function grossProfitByProduct($conn, string $company_id, string $date_from, string $date_to): array {
    [$revenue, $cost] = grossProfitSourceRows($conn, $company_id, $date_from, $date_to);
    $rows = array_values(mergeGrossProfit($revenue, $cost, fn($r) => (string)($r['product_id'] ?? 'name:' . $r['product_name'])));
    usort($rows, fn($a, $b) => bccomp($b['revenue'], $a['revenue'], 2) ?: bccomp($b['cogs'], $a['cogs'], 2) ?: strcmp((string)$a['product_name'], (string)$b['product_name']));
    return $rows;
}

/** Laba kotor per bulan: ['YYYY-MM' => ['revenue', 'cogs', 'gross_profit', 'margin_percent']]. Bulan kosong tidak muncul. */
function grossProfitByMonth($conn, string $company_id, string $date_from, string $date_to): array {
    [$revenue, $cost] = grossProfitSourceRows($conn, $company_id, $date_from, $date_to);
    $months = mergeGrossProfit($revenue, $cost, fn($r) => (string)$r['month']);
    ksort($months);
    return array_map(fn($m) => array_intersect_key($m, array_flip(['revenue', 'cogs', 'gross_profit', 'margin_percent'])), $months);
}

/** Total dari baris yang tampil. */
function grossProfitTotals(array $rows): array {
    $revenue = '0.00';
    $cogs    = '0.00';
    foreach ($rows as $r) {
        $revenue = bcadd($revenue, $r['revenue'], 2);
        $cogs    = bcadd($cogs, $r['cogs'], 2);
    }
    $gross = bcsub($revenue, $cogs, 2);
    return ['revenue' => $revenue, 'cogs' => $cogs, 'gross_profit' => $gross, 'margin_percent' => grossMarginPercent($revenue, $gross)];
}

/** HPP di Laba Rugi (akun beban kelompok 'hpp') untuk periode yang sama. */
function ledgerCogsTotal($conn, string $company_id, string $date_from, string $date_to): string {
    $cid = mysqli_real_escape_string($conn, $company_id);
    $row = dbOne($conn, "SELECT COALESCE(SUM(l.amount), 0) AS total FROM " . APP_SCHEMA . ".account_code ac
        JOIN " . postedLedgerSubquery($cid, $date_from, $date_to) . " l ON l.account_code_id = ac.id
        WHERE ac.company_id = ? AND ac.account_type = 'expense' AND ac.report_group = 'hpp'", [$company_id]);
    return bcadd((string)$row['total'], '0', 2);
}

/**
 * Status penyesuaian persediaan untuk keterangan HPP di Laba Rugi dan laporan HPP.
 * purchase_based = true bila sebagian periode ini masih memakai pembelian sebagai HPP.
 */
function cogsBasis($conn, string $company_id, string $date_to): array {
    $method   = getLandedCostMethod($conn, $company_id);
    $adjusted = $method === 'manual' ? lastInventoryAdjustmentDate($conn, $company_id, $date_to) : null;
    return [
        'hpp_method'                 => $method,
        'inventory_adjusted_through' => $adjusted,
        'hpp_is_purchase_based'      => $method === 'manual' && ($adjusted === null || $adjusted < min($date_to, date('Y-m-d'))),
    ];
}
