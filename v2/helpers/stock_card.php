<?php

// Kartu stok (FE-69): riwayat satu produk, atau satu lot, dengan saldo berjalan yang dihitung di SQL.
// Saldo dihitung atas seluruh riwayat lebih dulu, baru dipaging. Jadi halaman ke-N tetap benar walaupun
// riwayatnya lebih dari 5.000 baris. Batas limit=all di list lain tidak dipakai di sini.
//
// Arah qty: stock_in dan stock_out disimpan positif (arahnya ditentukan jenisnya). adjustment dan transfer
// sudah bertanda: transfer menyimpan kaki negatif di lot sumber dan kaki positif di lot tujuan.
// Item yang dihapus (deleted_at) dan transaksi yang dihapus tidak ikut dihitung.

const STOCK_CARD_DEFAULT_PAGE_SIZE = 50;
const STOCK_CARD_MAX_PAGE_SIZE     = 500;

// Paging kartu stok. limit=all tidak didukung: diperlakukan sebagai ukuran halaman maksimum.
function stockCardPaging(array $params): array {
    $limit = $params['limit'] ?? STOCK_CARD_DEFAULT_PAGE_SIZE;
    if (strtolower(trim((string)$limit)) === 'all') {
        $limit = STOCK_CARD_MAX_PAGE_SIZE;
    }
    return resolveListPaging(['page' => $params['page'] ?? 1, 'limit' => $limit], STOCK_CARD_MAX_PAGE_SIZE);
}

// Mengembalikan:
//   rows     : baris halaman ini (urut tanggal, lalu urutan input), dengan masuk, keluar, dan saldo berjalan
//   summary  : saldo awal, total masuk, total keluar, dan saldo akhir untuk SELURUH riwayat (bukan halaman ini)
//   total    : jumlah baris item dalam cakupan
// $schema diisi APP_SCHEMA di produksi, dan skema *_test di tes.
function fetchStockCard($conn, string $schema, string $company_id, string $product_id, ?string $lot_id, array $paging): array {
    $c = mysqli_real_escape_string($conn, $company_id);
    $p = mysqli_real_escape_string($conn, $product_id);
    $lot_sql = ($lot_id !== null && $lot_id !== '') ? mysqli_real_escape_string($conn, $lot_id) : null;
    $lot_item_clause = $lot_sql !== null ? " AND wti.warehouse_lot_id = '$lot_sql'" : '';
    $lot_row_clause  = $lot_sql !== null ? " AND wl.id = '$lot_sql'" : '';

    $delta = "CASE WHEN wt.transaction_type = 'stock_in' THEN ABS(wti.quantity)
                   WHEN wt.transaction_type = 'stock_out' THEN -ABS(wti.quantity)
                   ELSE wti.quantity END";
    $from = "FROM $schema.warehouse_transaction_item wti
             JOIN $schema.warehouse_transaction wt ON wt.id = wti.warehouse_transaction_id
             WHERE wt.company_id = '$c' AND wt.deleted_at IS NULL AND wti.deleted_at IS NULL
               AND wti.product_id = '$p'$lot_item_clause";

    // Saldo awal: jumlah saldo awal semua lot dalam cakupan.
    $start_result = mysqli_query($conn, "SELECT COALESCE(SUM(wl.beginning_balance), 0) AS start_balance
        FROM $schema.warehouse_lot wl
        WHERE wl.company_id = '$c' AND wl.product_id = '$p' AND wl.deleted_at IS NULL$lot_row_clause");
    if ($start_result === false) {
        throw new RuntimeException('Stock card starting balance failed: ' . mysqli_error($conn));
    }
    $starting = (string)mysqli_fetch_assoc($start_result)['start_balance'];
    if (!preg_match('/^-?\d+(\.\d+)?$/', $starting)) {
        $starting = '0';
    }

    // Ringkasan atas seluruh riwayat.
    $sum_result = mysqli_query($conn, "SELECT COUNT(*) AS total_rows,
            COALESCE(SUM(GREATEST(s.delta, 0)), 0)  AS total_masuk,
            COALESCE(SUM(GREATEST(-s.delta, 0)), 0) AS total_keluar,
            COALESCE(SUM(s.delta), 0)               AS net
        FROM (SELECT $delta AS delta $from) s");
    if ($sum_result === false) {
        throw new RuntimeException('Stock card summary failed: ' . mysqli_error($conn));
    }
    $sum = mysqli_fetch_assoc($sum_result);

    // Baris halaman ini. Saldo berjalan dihitung dari seluruh baris sebelum LIMIT/OFFSET diterapkan.
    $order = 'x.transaction_date, x.tx_created_at, x.transaction_id, x.item_created_at, x.item_id';
    $rows_result = mysqli_query($conn, "SELECT x.transaction_id, x.transaction_date, x.transaction_type,
            x.warehouse_lot_id, x.item_notes, x.header_notes,
            GREATEST(x.delta, 0)  AS masuk,
            GREATEST(-x.delta, 0) AS keluar,
            CAST('$starting' AS DECIMAL(18,3)) + SUM(x.delta) OVER (ORDER BY $order ROWS UNBOUNDED PRECEDING) AS saldo
        FROM (SELECT wt.id AS transaction_id, wt.transaction_date, wt.transaction_type, wti.warehouse_lot_id,
                     wti.notes AS item_notes, wt.notes AS header_notes, wt.created_at AS tx_created_at,
                     wti.created_at AS item_created_at, wti.id AS item_id, $delta AS delta
              $from) x
        ORDER BY $order
        LIMIT {$paging['limit']} OFFSET {$paging['offset']}");
    if ($rows_result === false) {
        throw new RuntimeException('Stock card rows failed: ' . mysqli_error($conn));
    }
    $rows = mysqli_fetch_all($rows_result, MYSQLI_ASSOC);

    return [
        'rows'    => $rows,
        'summary' => [
            'starting_balance' => bcadd($starting, '0', 3),
            'total_masuk'      => bcadd((string)$sum['total_masuk'], '0', 3),
            'total_keluar'     => bcadd((string)$sum['total_keluar'], '0', 3),
            'closing_balance'  => bcadd($starting, (string)$sum['net'], 3),
        ],
        'total'   => (int)$sum['total_rows'],
    ];
}
