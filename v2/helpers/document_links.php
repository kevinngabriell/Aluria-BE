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
// Pencocokan produk memakai nama yang sudah dinormalisasi (LOWER(TRIM)). Nama item di dokumen
// turunan disalin dari master produk saat product_id diisi (P0-6), jadi nama itu konsisten
// dengan induk. Baris lama tanpa product_id tetap bisa dicocokkan lewat nama.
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
    $key_sql = documentLineKeySql('pi');
    $result = mysqli_query($conn, "SELECT $key_sql AS k, MIN(pi.product_name) AS name, SUM(pi.quantity) AS qty
        FROM $schema.{$cfg['parent_item']} pi
        WHERE pi.{$cfg['parent_fk']} = '$pid_sql' AND pi.deleted_at IS NULL
        GROUP BY $key_sql FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $parent_totals[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    $child_totals = documentChildTotals($conn, $company_id, $cfg, $parent_id, true, 'product');

    foreach ($child_totals as $k => $child) {
        $allowed = $parent_totals[$k]['qty'] ?? '0';
        if (bccomp($child['qty'], $allowed, 4) > 0) {
            $where = isset($parent_totals[$k])
                ? "melebihi {$cfg['parent_label']} (dipesan {$allowed}, tercatat {$child['qty']} termasuk dokumen ini)"
                : "tidak ada di {$cfg['parent_label']}";
            throw new BusinessRuleException("Produk {$child['name']} $where", 409);
        }
    }
}

/**
 * R2-BE-56: kunci pencocokan satu baris item. Dengan product_id (v60) kuncinya id produk, sehingga
 * ganti nama di master tidak memutus induk-anak. Baris lama tanpa product_id memakai nama yang dinormalisasi.
 * Kunci ini harus sama di induk dan di anak.
 */
function documentLineKeySql(string $alias): string {
    return "COALESCE(CONCAT('p:', $alias.product_id), CONCAT('n:', LOWER(TRIM($alias.product_name))))";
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
    $key_sql = $key_mode === 'product' ? documentLineKeySql('ci') : 'LOWER(TRIM(ci.product_name))';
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
    $key_sql = documentLineKeySql('di');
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

    $key_sql = documentLineKeySql('ii');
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

    $received = [];
    $result = mysqli_query($conn, "SELECT LOWER(TRIM(ri.product_name)) AS k, MIN(ri.product_name) AS name, SUM(ri.quantity) AS qty
        FROM $schema.purchase_receive_item ri
        JOIN $schema.purchase_receive r ON r.id = ri.purchase_receive_id
        JOIN $schema.purchase_status rs ON rs.id = r.status_id
        WHERE r.purchase_order_id = '$pid_sql' AND r.company_id = '$cid_sql' AND r.deleted_at IS NULL
          AND ri.deleted_at IS NULL AND rs.status_code = '$approved'
        GROUP BY LOWER(TRIM(ri.product_name)) FOR SHARE");
    while ($result && ($row = mysqli_fetch_assoc($result))) {
        $received[$row['k']] = ['name' => $row['name'], 'qty' => (string)$row['qty']];
    }

    $invoiced = [];
    $result = mysqli_query($conn, "SELECT LOWER(TRIM(ii.product_name)) AS k, MIN(ii.product_name) AS name, SUM(ii.quantity) AS qty
        FROM $schema.purchase_invoice_item ii
        JOIN $schema.purchase_invoice i ON i.id = ii.purchase_invoice_id
        LEFT JOIN $schema.purchase_status st ON st.id = i.status_id
        WHERE i.purchase_order_id = '$pid_sql' AND i.company_id = '$cid_sql' AND i.deleted_at IS NULL
          AND ii.deleted_at IS NULL AND COALESCE(st.status_code, '') NOT IN ($excluded)
        GROUP BY LOWER(TRIM(ii.product_name)) FOR SHARE");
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
