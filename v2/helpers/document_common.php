<?php
// Helper bersama untuk modul purchase/sales/finance (BE-TRX-23, BE-TRX-24, BE-TRX-22).
//
// Dulu definisi yang sama di-copy ke banyak file: getPurchaseStatusIdByName dan getSalesStatusIdByName
// (8 file), getCompanyCode (5 file), dan array bulan romawi (5 file). Sekarang satu definisi di sini.
//
// Status dokumen (BE-TRX-24): kode status yang stabil ada di kolom status_code (DRAFT, APPROVED,
// REJECTED). Kode PHP memakai label logis ('Draft', 'Approved', 'Rejected') dan memetakannya ke kode.
// Label di kolom status_name boleh diganti admin lewat master status tanpa mematahkan approve. Sebelumnya
// lookup memakai status_name, sehingga rename label membuat approve gagal dengan "not configured".
// Migrasi kolom: scripts/apply_document_status_code.php (wajib dijalankan sebelum deploy).

require_once __DIR__ . '/db.php';

const DOCUMENT_STATUS_CODES = [
    'Draft'    => 'DRAFT',
    'Menunggu Approval' => 'PENDING_APPROVAL', // Sales order yang sudah dikirim dan menunggu approve/reject
    'Approved' => 'APPROVED',
    'Rejected' => 'REJECTED',
    'Voided'   => 'VOIDED', // BE-TRX-21: dokumen approved yang dibatalkan lewat jurnal pembalik (v72)
    'Closed'   => 'CLOSED', // R2-BE-76: PO/SO yang ditutup dan tidak akan dikirim/diterima lagi
];

// BE-NIT-06: status PO yang dipakai widget dashboard. Hanya ada di purchase_status, tidak di sales_status.
const PURCHASE_ONLY_STATUS_CODES = [
    'Received' => 'RECEIVED',
    'Invoiced' => 'INVOICED',
];

const DOCUMENT_STATUS_TABLE_PURCHASE = 'purchase_status';
const DOCUMENT_STATUS_TABLE_SALES    = 'sales_status';

// Kode yang berlaku untuk tabel tertentu (dipakai skrip migrasi kode status).
function statusCodesForTable(string $status_table): array {
    return $status_table === DOCUMENT_STATUS_TABLE_PURCHASE
        ? array_merge(DOCUMENT_STATUS_CODES, PURCHASE_ONLY_STATUS_CODES)
        : DOCUMENT_STATUS_CODES;
}

// BE-73: qty dokumen dengan desimal sebenarnya (tidak dibulatkan), pemisah ribuan koma, tanpa nol di belakang.
// Dipakai semua ekspor dokumen supaya qty di Word/Excel sama dengan qty di API.
function documentQtyString($quantity): string {
    $str = rtrim(rtrim(bcadd((string)$quantity, '0', 3), '0'), '.');
    [$int, $frac] = array_pad(explode('.', $str, 2), 2, '');
    $grouped = strrev(implode(',', str_split(strrev($int), 3)));
    return $grouped . ($frac !== '' ? '.' . $frac : '');
}

// Label logis -> kode stabil. Label yang tidak dikenal adalah bug pemanggil, jadi dilempar keras.
function documentStatusCode(string $label): string {
    if (isset(DOCUMENT_STATUS_CODES[$label])) {
        return DOCUMENT_STATUS_CODES[$label];
    }
    if (isset(PURCHASE_ONLY_STATUS_CODES[$label])) {
        return PURCHASE_ONLY_STATUS_CODES[$label];
    }
    throw new InvalidArgumentException("Unknown document status label: $label");
}

// Id baris status untuk label logis. Di-cache per request (static), jadi satu lookup per kombinasi
// tabel + kode, bukan satu query per pemanggilan. Null kalau baris status dengan kode itu belum ada.
function getDocumentStatusId($conn, string $status_table, string $label): ?string {
    static $cache = [];
    $code = documentStatusCode($label);
    $key  = $status_table . '|' . $code;
    if (!array_key_exists($key, $cache)) {
        $row        = dbOne($conn, "SELECT id FROM $status_table WHERE status_code = ? AND deleted_at IS NULL LIMIT 1", [$code]);
        $cache[$key] = $row['id'] ?? null;
    }
    return $cache[$key];
}

function getPurchaseStatusIdByName($conn, $status_name) {
    return getDocumentStatusId($conn, APP_SCHEMA . '.' . DOCUMENT_STATUS_TABLE_PURCHASE, (string)$status_name);
}

function getSalesStatusIdByName($conn, $status_name) {
    return getDocumentStatusId($conn, APP_SCHEMA . '.' . DOCUMENT_STATUS_TABLE_SALES, (string)$status_name);
}

// Kode perusahaan (mis. "ALR") dari app_company. Di-cache per request.
function getCompanyCode($conn, $company_id) {
    static $cache = [];
    $key = (string)$company_id;
    if (!array_key_exists($key, $cache)) {
        $row         = dbOne($conn, "SELECT company_code FROM " . CORE_SCHEMA . ".app_company WHERE company_id = ? LIMIT 1", [$key]);
        $cache[$key] = $row ? strtoupper((string)$row['company_code']) : null;
    }
    return $cache[$key];
}

// BE-TRX-22: nama produk aktif untuk semua product_id sebuah dokumen, dalam satu query (IN). Dulu
// validasi dan pengambilan nama dilakukan per item, sehingga 100 item = 200 query. Kunci hasilnya
// id dalam huruf kecil, dan item harus dicocokkan dengan strtolower(trim(product_id)).
function loadProductNamesByIds($conn, string $company_id, array $product_ids): array {
    $ids = [];
    foreach ($product_ids as $pid) {
        $pid = strtolower(trim((string)$pid));
        if ($pid !== '') {
            $ids[$pid] = $pid;
        }
    }
    if (!$ids) {
        return [];
    }
    $ids          = array_values($ids);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = dbAll($conn,
        "SELECT id, product_name FROM " . APP_SCHEMA . ".product
         WHERE company_id = ? AND deleted_at IS NULL AND id IN ($placeholders)",
        array_merge([$company_id], $ids));
    $map = [];
    foreach ($rows as $row) {
        $map[strtolower((string)$row['id'])] = (string)$row['product_name'];
    }
    return $map;
}

// Bulan romawi untuk template nomor dokumen. $month 1..12.
function romanMonthLabel(int $month): string {
    static $romans = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'];
    return $romans[$month - 1];
}

/**
 * BE-73: label nomor lot per baris item Surat Jalan dari alokasi stok keluar.
 * $items : baris item dokumen (product_id, quantity), urut sesuai tampilan.
 * $lots  : baris alokasi (product_id, quantity, lot_number), urut FIFO/tanggal lot.
 * Lot dibagikan berurutan per produk: qty item diisi dari lot pertama yang masih bersisa.
 * Hasil: array label per index item (string, kosong bila tidak ada lot).
 */
function documentLotLabelsForItems(array $items, array $lots): array {
    $queues = [];
    foreach ($lots as $lot) {
        $pid = strtolower(trim((string)($lot['product_id'] ?? '')));
        $qty = bcadd((string)($lot['quantity'] ?? '0'), '0', 3);
        if (bccomp($qty, '0', 3) <= 0) continue;
        $queues[$pid][] = ['lot' => trim((string)($lot['lot_number'] ?? '')), 'left' => $qty];
    }

    $labels = [];
    foreach ($items as $idx => $item) {
        $pid  = strtolower(trim((string)($item['product_id'] ?? '')));
        $need = bcadd((string)($item['quantity'] ?? '0'), '0', 3);
        $used = [];
        foreach ($queues[$pid] ?? [] as $k => $slot) {
            if (bccomp($need, '0', 3) <= 0) break;
            if (bccomp($slot['left'], '0', 3) <= 0) continue;
            $take = bccomp($slot['left'], $need, 3) <= 0 ? $slot['left'] : $need;
            $queues[$pid][$k]['left'] = bcsub($slot['left'], $take, 3);
            $need = bcsub($need, $take, 3);
            $used[] = $slot['lot'] !== '' ? $slot['lot'] : '-';
        }
        $labels[$idx] = implode(', ', array_values(array_unique($used)));
    }
    return $labels;
}
