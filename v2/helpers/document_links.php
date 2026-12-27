<?php
// BE-TRX-16: validasi dokumen turunan terhadap dokumen induknya.
//
//   Penerimaan barang (PR) dan Faktur pembelian (PI)   -> induk: Purchase Order
//   Surat jalan (DO), Faktur penjualan (SI), SPPB       -> induk: Sales Order
//
// Aturan yang ditegakkan:
//   1. Induk harus berstatus Approved saat dokumen turunan dibuat, diubah, dan di-approve.
//   2. supplier_id (PR/PI) atau customer_id (DO/SI/SPPB) harus sama dengan induk.
//   3. Total qty per produk dari semua dokumen turunan aktif (tidak Rejected, tidak dihapus)
//      tidak boleh melebihi qty induk. Produk di dokumen turunan yang tidak ada di induk ditolak.
//
// Pencocokan produk memakai product_id (lihat documentLineKeySql). Nama hanya cadangan untuk baris
// lama yang belum punya product_id. Nama item disalin dari master produk setiap kali product_id ditulis,
// jadi id dan nama tidak pernah berbeda di satu baris.
//
// Urutan pemakaian di dalam transaksi (wajib):
//   lockApprovedParent()  -> SELECT ... FOR UPDATE pada induk. Ini menyerialisasi semua penulis
//                            dokumen turunan untuk induk yang sama.
//   (tulis header + item)
//   assertChildWithinParent() -> menjumlahkan ulang setelah tulis, termasuk baris dokumen ini.
//
// Dua tahap ini dipanggil di dalam transaksi yang sama. Bila gagal, caller rollback. Exception
// BusinessRuleException dibalas dengan kode HTTP-nya (bukan 500); lihat withDocumentLock().

require_once __DIR__ . '/general_journal.php';
require_once __DIR__ . '/business_rule.php';
require_once __DIR__ . '/document_common.php';

/**
 * Konfigurasi relasi induk-anak per dokumen turunan. Nama tabel tanpa skema.
 */
function documentLinkConfig(string $child): array {
    $configs = [
        'purchase_receive' => [
            'parent' => 'purchase_order', 'parent_item' => 'purchase_order_item', 'parent_fk' => 'purchase_order_id',
            'parent_status' => 'purchase_status', 'parent_label' => 'Purchase order', 'party' => 'supplier_id', 'party_label' => 'supplier',
            'child' => 'purchase_receive', 'child_item' => 'purchase_receive_item', 'child_item_fk' => 'purchase_receive_id',
            'child_status' => 'purchase_status', 'child_label' => 'Penerimaan barang',
        ],
        'purchase_invoice' => [
            'parent' => 'purchase_order', 'parent_item' => 'purchase_order_item', 'parent_fk' => 'purchase_order_id',
            'parent_status' => 'purchase_status', 'parent_label' => 'Purchase order', 'party' => 'supplier_id', 'party_label' => 'supplier',
            'child' => 'purchase_invoice', 'child_item' => 'purchase_invoice_item', 'child_item_fk' => 'purchase_invoice_id',
            'child_status' => 'purchase_status', 'child_label' => 'Faktur pembelian',
        ],
        'sales_delivery' => [
            'parent' => 'sales_order', 'parent_item' => 'sales_order_item', 'parent_fk' => 'sales_order_id',
            'parent_status' => 'sales_status', 'parent_label' => 'Sales order', 'party' => 'customer_id', 'party_label' => 'customer',
            'child' => 'sales_delivery', 'child_item' => 'sales_delivery_item', 'child_item_fk' => 'sales_delivery_id',
            'child_status' => 'sales_status', 'child_label' => 'Surat jalan',
        ],
        'sales_invoice' => [
            'parent' => 'sales_order', 'parent_item' => 'sales_order_item', 'parent_fk' => 'sales_order_id',
            'parent_status' => 'sales_status', 'parent_label' => 'Sales order', 'party' => 'customer_id', 'party_label' => 'customer',
            'child' => 'sales_invoice', 'child_item' => 'sales_invoice_item', 'child_item_fk' => 'sales_invoice_id',
            'child_status' => 'sales_status', 'child_label' => 'Faktur penjualan',
        ],
        'sales_sppb' => [
            'parent' => 'sales_order', 'parent_item' => 'sales_order_item', 'parent_fk' => 'sales_order_id',
            'parent_status' => 'sales_status', 'parent_label' => 'Sales order', 'party' => 'customer_id', 'party_label' => 'customer',
            'child' => 'sales_sppb', 'child_item' => 'sales_sppb_item', 'child_item_fk' => 'sales_sppb_id',
            'child_status' => 'sales_status', 'child_label' => 'SPPB',
        ],
        'sales_profit' => [
            'parent' => 'sales_order', 'parent_item' => 'sales_order_item', 'parent_fk' => 'sales_order_id',
            'parent_status' => 'sales_status', 'parent_label' => 'Sales order', 'party' => 'customer_id', 'party_label' => 'customer',
            'child' => 'sales_profit', 'child_item' => 'sales_profit_item', 'child_item_fk' => 'sales_profit_id',
            'child_status' => 'sales_status', 'child_label' => 'Sales profit',
        ],
    ];
    if (!isset($configs[$child])) {
        throw new InvalidArgumentException("Unknown document link: $child");
    }
    return $configs[$child];
}

/**
 * Kunci baris induk (FOR UPDATE), pastikan milik company, belum dihapus, dan berstatus Approved.
 * Mengembalikan baris induk (termasuk supplier_id/customer_id dan po/so display number).
 * Wajib dipanggil di dalam transaksi.
 */
function lockApprovedParent($conn, string $company_id, array $cfg, string $parent_id): array {
    $pid_sql = mysqli_real_escape_string($conn, $parent_id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    // R2-BE-62: status dicek lewat status_code (stabil), bukan status_name (label yang bisa diganti di master).
    $result = mysqli_query($conn, "SELECT p.*, st.status_name AS parent_status_name, st.status_code AS parent_status_code
        FROM " . APP_SCHEMA . ".{$cfg['parent']} p
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['parent_status']} st ON st.id = p.status_id
        WHERE p.id = '$pid_sql' AND p.company_id = '$cid_sql' AND p.deleted_at IS NULL
        LIMIT 1 FOR UPDATE OF p"); // R2-BE-57: hanya baris induk yang dikunci, bukan baris status global
    $row = $result ? mysqli_fetch_assoc($result) : null;
    if (!$row) {
        throw new BusinessRuleException("{$cfg['parent_label']} not found", 404);
    }
    $status = (string)($row['parent_status_name'] ?? '');
    if (($row['parent_status_code'] ?? null) !== documentStatusCode('Approved')) {
        $current = $status === '' ? 'unknown' : $status;
        throw new BusinessRuleException("{$cfg['parent_label']} harus Approved sebelum {$cfg['child_label']} diproses (status saat ini: $current)");
    }
    return $row;
}

/**
 * Supplier/customer dokumen turunan harus sama dengan induk.
 */
function assertSameParty(array $cfg, array $parent_row, $party_id): void {
    if ((string)$party_id !== (string)($parent_row[$cfg['party']] ?? '')) {
        throw new BusinessRuleException("{$cfg['party_label']} tidak sama dengan {$cfg['parent_label']}", 400);
    }
}

/**
 * Jumlahkan qty per produk dari induk dan dari semua dokumen turunan aktif, lalu tolak bila
 * ada produk yang melebihi induk. Wajib dipanggil setelah lockApprovedParent() di transaksi yang sama.
 */
function assertChildWithinParent($conn, string $company_id, array $cfg, string $parent_id): void {
    $pid_sql = mysqli_real_escape_string($conn, $parent_id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $schema  = APP_SCHEMA;

    $parent_totals = [];
    $key_sql = documentLineKeySql($conn, $company_id, 'pi');
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(pi.product_name) AS name, SUM(pi.quantity) AS qty
        FROM $schema.{$cfg['parent_item']} pi
        WHERE pi.{$cfg['parent_fk']} = '$pid_sql' AND pi.deleted_at IS NULL
        GROUP BY $key_sql FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $parent_totals[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    $child_totals = documentChildTotals($conn, $company_id, $cfg, $parent_id, true, 'product');

    // R2-BE-77: barang yang diretur pelanggan sudah kembali ke gudang, jadi qty terkirim bersih = Surat Jalan
    // dikurangi retur yang disetujui. Dengan begitu barang pengganti retur bisa dikirim dalam sisa SO yang sama.
    if ($cfg['child'] === 'sales_delivery') {
        foreach (salesReturnedTotalsForOrder($conn, $company_id, $parent_id) as $k => $returned) {
            if (isset($child_totals[$k])) {
                $child_totals[$k]['qty'] = bcsub($child_totals[$k]['qty'], $returned['qty'], 4);
            }
        }
    }

    foreach ($child_totals as $k => $child) {
        $allowed = $parent_totals[$k]['qty'] ?? '0';
        if (bccomp($child['qty'], $allowed, 4) > 0) {
            $where = isset($parent_totals[$k])
                ? "melebihi {$cfg['parent_label']} (dipesan {$allowed}, tercatat {$child['qty']} bersih retur termasuk dokumen ini)"
                : "tidak ada di {$cfg['parent_label']}";
            throw new BusinessRuleException("Produk {$child['name']} $where", 409);
        }
    }
}

/**
 * R2-BE-56 / R2-BE-17: kunci pencocokan satu baris item. Dengan product_id (v60) kuncinya id produk, sehingga
 * ganti nama di master tidak memutus induk-anak. Baris lama yang belum punya product_id dicocokkan lewat id
 * produk yang namanya sama di master company ini (cadangan nama). Bila produk itu tidak ada di master, kuncinya
 * nama yang dinormalisasi. Kunci ini harus sama di induk dan di anak, jadi baris lama dan baru bisa bertemu.
 */
function documentLineKeySql($conn, string $company_id, string $alias): string {
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $by_name = "(SELECT pm.id FROM " . APP_SCHEMA . ".product pm
        WHERE pm.company_id = '$cid_sql' AND pm.deleted_at IS NULL
          AND LOWER(TRIM(pm.product_name)) = LOWER(TRIM($alias.product_name))
        ORDER BY pm.id LIMIT 1)";
    return "COALESCE(CONCAT('p:', $alias.product_id), CONCAT('p:', $by_name), CONCAT('n:', LOWER(TRIM($alias.product_name))))";
}

/**
 * Total qty per produk dari semua dokumen turunan aktif (tidak Rejected/Voided, tidak dihapus) untuk satu
 * induk. Nilai = {name, qty}. $key_mode 'name' (default, dipakai detail PO) memakai nama yang dinormalisasi,
 * 'product' memakai documentLineKeySql() (dipakai validasi qty). $lock = FOR SHARE, dipakai saat validasi
 * di dalam transaksi; pembacaan biasa (detail induk) memakai $lock = false.
 */
function documentChildTotals($conn, string $company_id, array $cfg, string $parent_id, bool $lock = false, string $key_mode = 'name'): array {
    $pid_sql = mysqli_real_escape_string($conn, $parent_id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $schema  = APP_SCHEMA;
    $totals  = [];
    $key_sql = $key_mode === 'product' ? documentLineKeySql($conn, $company_id, 'ci') : 'LOWER(TRIM(ci.product_name))';
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(ci.product_name) AS name, SUM(ci.quantity) AS qty
        FROM $schema.{$cfg['child_item']} ci
        JOIN $schema.{$cfg['child']} c ON c.id = ci.{$cfg['child_item_fk']}
        LEFT JOIN $schema.{$cfg['child_status']} cs ON cs.id = c.status_id
        WHERE c.{$cfg['parent_fk']} = '$pid_sql' AND c.company_id = '$cid_sql'
          AND c.deleted_at IS NULL AND ci.deleted_at IS NULL
          AND COALESCE(cs.status_code, '') NOT IN ('REJECTED', 'VOIDED')
        GROUP BY $key_sql" . ($lock ? " FOR SHARE" : ""));
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $totals[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }
    return $totals;
}

/**
 * Validasi lengkap satu dokumen turunan terhadap induknya: kunci induk, cek status Approved,
 * cek pihak sama, lalu cek qty. Dipanggil di dalam transaksi SETELAH header dan item dokumen
 * ditulis, sehingga baris yang baru ditulis ikut terhitung.
 */
function assertDocumentLinks($conn, string $company_id, string $child_key, string $child_id): void {
    $cfg     = documentLinkConfig($child_key);
    $id_sql  = mysqli_real_escape_string($conn, $child_id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);

    // Locking read (bukan snapshot): supaya tidak membentuk consistent snapshot sebelum induk dikunci.
    $result = mysqli_query($conn, "SELECT {$cfg['parent_fk']} AS parent_id, {$cfg['party']} AS party
        FROM " . APP_SCHEMA . ".{$cfg['child']}
        WHERE id = '$id_sql' AND company_id = '$cid_sql' AND deleted_at IS NULL LIMIT 1 FOR SHARE");
    $header = $result ? mysqli_fetch_assoc($result) : null;
    if (!$header) {
        throw new BusinessRuleException("{$cfg['child_label']} not found", 404);
    }

    $parent = lockApprovedParent($conn, $company_id, $cfg, (string)$header['parent_id']);
    assertSameParty($cfg, $parent, $header['party']);
    assertChildWithinParent($conn, $company_id, $cfg, (string)$header['parent_id']);
    if ($child_key === 'purchase_invoice') {
        assertInvoiceWithinReceipts($conn, $company_id, (string)$header['parent_id']);
    }
    if ($child_key === 'sales_invoice') {
        assertInvoiceWithinDeliveries($conn, $company_id, (string)$header['parent_id']);
    }
}

/**
 * R2-FE-07: faktur penjualan tidak boleh menagih lebih dari yang sudah terkirim. Qty yang difakturkan per
 * produk (faktur aktif, tidak Rejected/Voided) tidak boleh melebihi qty Surat Jalan Approved untuk SO yang sama.
 *   - Produk yang belum pernah dikirim (tidak ada Surat Jalan Approved): ditolak 409.
 *   - Selisih kurang (terkirim > difakturkan): diizinkan, sisanya tetap terbuka untuk faktur berikutnya.
 * Dipanggil di dalam transaksi setelah lockApprovedParent() (SO sudah dikunci).
 */
function assertInvoiceWithinDeliveries($conn, string $company_id, string $so_id): void {
    $sid_sql    = mysqli_real_escape_string($conn, $so_id);
    $cid_sql    = mysqli_real_escape_string($conn, $company_id);
    $schema     = APP_SCHEMA;
    $approved   = documentStatusCode('Approved');
    $excluded   = "'" . documentStatusCode('Rejected') . "', '" . documentStatusCode('Voided') . "'";

    $delivered = [];
    $key_sql = documentLineKeySql($conn, $company_id, 'di');
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(di.product_name) AS name, SUM(di.quantity) AS qty
        FROM $schema.sales_delivery_item di
        JOIN $schema.sales_delivery d ON d.id = di.sales_delivery_id
        JOIN $schema.sales_status ds ON ds.id = d.status_id
        WHERE d.sales_order_id = '$sid_sql' AND d.company_id = '$cid_sql' AND d.deleted_at IS NULL
          AND di.deleted_at IS NULL AND ds.status_code = '$approved'
        GROUP BY $key_sql FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $delivered[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    $key_sql = documentLineKeySql($conn, $company_id, 'ii');
    $invoiced = [];
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(ii.product_name) AS name, SUM(ii.quantity) AS qty
        FROM $schema.sales_invoice_item ii
        JOIN $schema.sales_invoice i ON i.id = ii.sales_invoice_id
        LEFT JOIN $schema.sales_status st ON st.id = i.status_id
        WHERE i.sales_order_id = '$sid_sql' AND i.company_id = '$cid_sql' AND i.deleted_at IS NULL
          AND ii.deleted_at IS NULL AND COALESCE(st.status_code, '') NOT IN ($excluded)
        GROUP BY $key_sql FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $invoiced[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    foreach ($invoiced as $k => $inv) {
        $sent = $delivered[$k]['qty'] ?? '0';
        if (bccomp($inv['qty'], $sent, 4) > 0) {
            $why = isset($delivered[$k])
                ? "melebihi qty terkirim (terkirim $sent, difakturkan {$inv['qty']} termasuk faktur ini)"
                : "belum pernah dikirim (tidak ada Surat Jalan Approved)";
            throw new BusinessRuleException("Produk {$inv['name']} $why", 409);
        }
    }
}

/**
 * R2-BE-77: qty retur penjualan yang sudah disetujui, per produk, untuk satu SO. Retur menunjuk faktur
 * (sales_return.sales_invoice_id) dan faktur menunjuk SO, jadi SO didapat lewat faktur. Draft dan Rejected
 * tidak dihitung. Nilai = {name, qty}. Kuncinya sama dengan documentChildTotals(..., 'product').
 */
function salesReturnedTotalsForOrder($conn, string $company_id, string $so_id): array {
    $sid_sql  = mysqli_real_escape_string($conn, $so_id);
    $cid_sql  = mysqli_real_escape_string($conn, $company_id);
    $approved = documentStatusCode('Approved');
    $key_sql  = documentLineKeySql($conn, $company_id, 'sri');

    $totals = [];
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(sri.product_name) AS name, SUM(sri.quantity) AS qty
        FROM " . APP_SCHEMA . ".sales_return_item sri
        JOIN " . APP_SCHEMA . ".sales_return sr ON sr.id = sri.sales_return_id
        JOIN " . APP_SCHEMA . ".sales_invoice si ON si.id = sr.sales_invoice_id
        JOIN " . APP_SCHEMA . ".sales_status rs ON rs.id = sr.status_id
        WHERE si.sales_order_id = '$sid_sql' AND sr.company_id = '$cid_sql'
          AND sr.deleted_at IS NULL AND sri.deleted_at IS NULL AND rs.status_code = '$approved'
        GROUP BY $key_sql");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $totals[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }
    return $totals;
}

/**
 * R2-BE-77: qty terkirim bersih dan qty difakturkan untuk setiap baris SO.
 *   terkirim     = Surat Jalan Approved dikurangi retur Approved, per produk.
 *   difakturkan  = faktur aktif (tidak Rejected/Voided), per produk.
 * Surat Jalan dan faktur tidak menunjuk baris SO, jadi qty per produk dibagi ke baris SO berurutan
 * ($lines sudah diurutkan created_at), sampai habis. Dengan begitu dua baris produk yang sama tidak
 * menghitung qty yang sama dua kali.
 * $lines: baris sales_order_item dengan kolom id, quantity, dan line_key (documentLineKeySql alias soi).
 * Mengembalikan [item_id => ['delivered_quantity' => string, 'invoiced_quantity' => string]].
 */
function salesOrderLineQuantities($conn, string $company_id, string $so_id, array $lines): array {
    $sid_sql  = mysqli_real_escape_string($conn, $so_id);
    $cid_sql  = mysqli_real_escape_string($conn, $company_id);
    $approved = documentStatusCode('Approved');
    $excluded = "'" . documentStatusCode('Rejected') . "', '" . documentStatusCode('Voided') . "'";

    $pool_delivered = [];
    $key_sql = documentLineKeySql($conn, $company_id, 'di');
    $result = mysqli_query($conn, "SELECT $key_sql AS k, SUM(di.quantity) AS qty
        FROM " . APP_SCHEMA . ".sales_delivery_item di
        JOIN " . APP_SCHEMA . ".sales_delivery d ON d.id = di.sales_delivery_id
        JOIN " . APP_SCHEMA . ".sales_status ds ON ds.id = d.status_id
        WHERE d.sales_order_id = '$sid_sql' AND d.company_id = '$cid_sql' AND d.deleted_at IS NULL
          AND di.deleted_at IS NULL AND ds.status_code = '$approved'
        GROUP BY $key_sql");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $pool_delivered[$row['k']] = (string)$row['qty'];
    }
    foreach (salesReturnedTotalsForOrder($conn, $company_id, $so_id) as $k => $returned) {
        $pool_delivered[$k] = bcsub($pool_delivered[$k] ?? '0', $returned['qty'], 4);
    }

    $pool_invoiced = [];
    $key_sql = documentLineKeySql($conn, $company_id, 'ii');
    $result = mysqli_query($conn, "SELECT $key_sql AS k, SUM(ii.quantity) AS qty
        FROM " . APP_SCHEMA . ".sales_invoice_item ii
        JOIN " . APP_SCHEMA . ".sales_invoice i ON i.id = ii.sales_invoice_id
        LEFT JOIN " . APP_SCHEMA . ".sales_status st ON st.id = i.status_id
        WHERE i.sales_order_id = '$sid_sql' AND i.company_id = '$cid_sql' AND i.deleted_at IS NULL
          AND ii.deleted_at IS NULL AND COALESCE(st.status_code, '') NOT IN ($excluded)
        GROUP BY $key_sql");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $pool_invoiced[$row['k']] = (string)$row['qty'];
    }

    // Ambil dari sisa kolam per produk, paling banyak sebesar qty baris. Sisa yang negatif dianggap 0.
    $take = function (string $pool, string $want): array {
        $pool   = bccomp($pool, '0', 4) > 0 ? $pool : '0';
        $amount = bccomp($pool, $want, 4) < 0 ? $pool : $want;
        return [bcadd($amount, '0', 3), bcsub($pool, $amount, 4)]; // skala 3, sama dengan kolom qty
    };

    $out = [];
    foreach ($lines as $line) {
        $k    = (string)$line['line_key'];
        $want = (string)$line['quantity'];
        [$delivered, $pool_delivered[$k]] = $take($pool_delivered[$k] ?? '0', $want);
        [$invoiced, $pool_invoiced[$k]]   = $take($pool_invoiced[$k] ?? '0', $want);
        $out[(string)$line['id']] = ['delivered_quantity' => $delivered, 'invoiced_quantity' => $invoiced];
    }
    return $out;
}

/**
 * Three-way matching (PO - PR - PI). Qty yang difakturkan per produk (PI aktif, tidak Rejected/Voided)
 * tidak boleh melebihi qty yang sudah diterima (PR berstatus Approved, tidak dihapus) untuk PO yang sama.
 *   - Selisih lebih (difakturkan > diterima): ditolak 409.
 *   - Produk yang belum pernah diterima: ditolak 409.
 *   - Selisih kurang (diterima > difakturkan): diizinkan. Sisanya tetap terbuka untuk PI berikutnya.
 * Harga beda dengan PO tidak dicek di sini (belum diputuskan).
 */
function assertInvoiceWithinReceipts($conn, string $company_id, string $po_id): void {
    $pid_sql    = mysqli_real_escape_string($conn, $po_id);
    $cid_sql    = mysqli_real_escape_string($conn, $company_id);
    $schema     = APP_SCHEMA;
    $approved   = documentStatusCode('Approved');
    $excluded   = "'" . documentStatusCode('Rejected') . "', '" . documentStatusCode('Voided') . "'";

    $key_sql = documentLineKeySql($conn, $company_id, 'ri');
    $received = [];
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(ri.product_name) AS name, SUM(ri.quantity) AS qty
        FROM $schema.purchase_receive_item ri
        JOIN $schema.purchase_receive r ON r.id = ri.purchase_receive_id
        JOIN $schema.purchase_status rs ON rs.id = r.status_id
        WHERE r.purchase_order_id = '$pid_sql' AND r.company_id = '$cid_sql' AND r.deleted_at IS NULL
          AND ri.deleted_at IS NULL AND rs.status_code = '$approved'
        GROUP BY $key_sql FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $received[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    $key_sql = documentLineKeySql($conn, $company_id, 'ii');
    $invoiced = [];
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(ii.product_name) AS name, SUM(ii.quantity) AS qty
        FROM $schema.purchase_invoice_item ii
        JOIN $schema.purchase_invoice i ON i.id = ii.purchase_invoice_id
        LEFT JOIN $schema.purchase_status st ON st.id = i.status_id
        WHERE i.purchase_order_id = '$pid_sql' AND i.company_id = '$cid_sql' AND i.deleted_at IS NULL
          AND ii.deleted_at IS NULL AND COALESCE(st.status_code, '') NOT IN ($excluded)
        GROUP BY $key_sql FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $invoiced[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    foreach ($invoiced as $k => $inv) {
        $rec = $received[$k]['qty'] ?? '0';
        if (bccomp($inv['qty'], $rec, 4) > 0) {
            $why = isset($received[$k])
                ? "melebihi qty diterima (diterima $rec, difakturkan {$inv['qty']} termasuk dokumen ini)"
                : "belum pernah diterima (tidak ada Penerimaan barang Approved)";
            throw new BusinessRuleException("Produk {$inv['name']} $why", 409);
        }
    }
}

/**
 * BE-TRX-17: pajak per item harus 0 (tidak kena pajak) atau salah satu persentase yang ada di
 * master ppn_type. Angka pajak bebas tidak boleh masuk ke perhitungan piutang dan jurnal.
 */
function assertTaxPercentageAllowed($conn, string $tax): void {
    if (bccomp($tax, '0', 4) === 0) {
        return;
    }
    $row = dbOne($conn, "SELECT 1 AS ok FROM " . APP_SCHEMA . ".ppn_type
        WHERE deleted_at IS NULL AND ppn_percentage = ? LIMIT 1", [$tax]);
    if (!$row) {
        throw new BusinessRuleException("tax $tax tidak ada di master PPN (gunakan 0 atau persentase dari master ppn_type)", 400);
    }
}

/**
 * BE-71 (sisi penerimaan): baris PO yang dituju item penerimaan.
 * - $requested_id diisi: harus baris milik PO ini, selain itu 422.
 * - kosong: cocokkan lewat product_id (atau nama bila product_id kosong). Hanya bila tepat satu baris PO
 *   yang cocok. Kalau tidak, null (item lama tetap dicocokkan lewat nama di jalur fallback).
 * $po_items : baris purchase_order_item PO ini (id, product_id, product_name), dimuat pemanggil.
 */
function resolvePurchaseOrderItemIdForReceive(array $po_items, ?string $requested_id, ?string $product_id, string $product_name): ?string {
    $requested = trim((string)$requested_id);
    if ($requested !== '') {
        foreach ($po_items as $it) {
            if (strcasecmp((string)$it['id'], $requested) === 0) {
                return (string)$it['id'];
            }
        }
        throw new BusinessRuleException('purchase_order_item_id tidak termasuk dalam Purchase Order ini', 422);
    }

    $pid = strtolower(trim((string)$product_id));
    $name = strtolower(trim($product_name));
    $matches = [];
    foreach ($po_items as $it) {
        $hit = $pid !== ''
            ? strtolower(trim((string)($it['product_id'] ?? ''))) === $pid
            : strtolower(trim((string)$it['product_name'])) === $name;
        if ($hit) {
            $matches[] = (string)$it['id'];
        }
    }
    return count($matches) === 1 ? $matches[0] : null;
}

/** BE-71: baris PO aktif (id, product_id, product_name) untuk dipakai resolvePurchaseOrderItemIdForReceive(). */
function loadPurchaseOrderItemsForLink($conn, string $purchase_order_id): array {
    $result = mysqli_query($conn, "SELECT id, product_id, product_name FROM " . APP_SCHEMA . ".purchase_order_item
        WHERE purchase_order_id = '" . mysqli_real_escape_string($conn, $purchase_order_id) . "' AND deleted_at IS NULL");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

/**
 * Nomor SO aktif (belum Rejected/Voided, tidak dihapus) yang sudah memakai PO ini sebagai sumber item,
 * atau null kalau PO ini belum dipakai. $exclude_sales_order_id: SO yang sedang diubah, tidak dihitung.
 * Satu PO hanya boleh dipakai satu SO aktif (BE-79 tetap berlaku untuk banyak item dalam satu SO).
 */
function findActiveSalesOrderUsingPurchaseOrder($conn, string $company_id, string $purchase_order_id, ?string $exclude_sales_order_id = null): ?string {
    $cid     = mysqli_real_escape_string($conn, $company_id);
    $pid     = mysqli_real_escape_string($conn, $purchase_order_id);
    $exclude = $exclude_sales_order_id !== null && $exclude_sales_order_id !== ''
        ? " AND so.id <> '" . mysqli_real_escape_string($conn, $exclude_sales_order_id) . "'"
        : '';
    $result = mysqli_query($conn, "SELECT so.so_display_number
        FROM " . APP_SCHEMA . ".sales_order_item soi
        JOIN " . APP_SCHEMA . ".sales_order so ON so.id = soi.sales_order_id
        JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = so.status_id
        WHERE soi.purchase_order_id = '$pid' AND soi.deleted_at IS NULL
          AND so.company_id = '$cid' AND so.deleted_at IS NULL
          AND ss.status_name NOT IN ('Rejected', 'Voided')$exclude
        LIMIT 1");
    $row = $result ? mysqli_fetch_assoc($result) : null;
    return $row ? (string)$row['so_display_number'] : null;
}


/**
 * Daftar SO (semua status, termasuk Rejected/Voided) yang memakai PO ini sebagai sumber item.
 * Dipakai halaman detail PO. Baris SO yang dihapus tidak ikut.
 */
function listSalesOrdersUsingPurchaseOrder($conn, string $company_id, string $purchase_order_id): array {
    $s   = APP_SCHEMA;
    $cid = mysqli_real_escape_string($conn, $company_id);
    $pid = mysqli_real_escape_string($conn, $purchase_order_id);
    $result = mysqli_query($conn, "SELECT so.id, so.so_display_number, so.so_date, ss.status_name, c.customer_name,
            COUNT(soi.id) AS item_count
        FROM $s.sales_order_item soi
        JOIN $s.sales_order so ON so.id = soi.sales_order_id
        LEFT JOIN $s.sales_status ss ON ss.id = so.status_id
        LEFT JOIN $s.customer c ON c.id = so.customer_id AND c.company_id = so.company_id
        WHERE soi.purchase_order_id = '$pid' AND soi.deleted_at IS NULL
          AND so.company_id = '$cid' AND so.deleted_at IS NULL
        GROUP BY so.id, so.so_display_number, so.so_date, ss.status_name, c.customer_name
        ORDER BY so.so_date DESC, so.so_display_number DESC");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}
