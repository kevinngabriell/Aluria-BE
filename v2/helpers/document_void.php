<?php
// R2-BE-76: jalur pembatalan untuk dokumen yang sudah approved.
//
//   Void penerimaan barang (PR) dan Surat Jalan (DO): status Voided, stok dibalik lewat mutasi pembalik,
//   dan jurnal milik dokumen dibalik lewat reverseJournalForDocument(). Tidak ada baris yang dihapus.
//   Tutup PO/SO: status Closed. Hanya dari Approved, dan ditolak bila masih ada dokumen turunan yang
//   belum selesai (Draft atau menunggu approval). Setelah Closed, assertDocumentLinks() menolak dokumen
//   turunan baru karena induknya tidak lagi Approved.
//
// Urutan di dalam transaksi (dipanggil dari withDocumentLock):
//   1. Status diubah ke Voided, kolom voided_at/voided_by/void_reason diisi.
//   2. voidDocumentWarehouseStock()     -> mutasi stok otomatis dokumen dibalik (lot dan harga ikut).
//   3. reverseJournalForDocument()      -> jurnal posted milik dokumen dibalik.
//   4. assertInvoiceWithinDeliveries / assertInvoiceWithinReceipts -> faktur yang sudah terbit tidak
//      boleh melebihi qty yang tersisa setelah void. Bila melanggar, seluruh void dibatalkan (409).
//
// Stok yang sudah terpakai dokumen lain membuat pembalikan gagal (applyWarehouseLotDelta menolak qty
// negatif), jadi void ikut gagal dengan pesan 409. Itu disengaja: void tidak boleh membuat stok minus.

require_once __DIR__ . '/invoice_void.php';
require_once __DIR__ . '/warehouse_stock.php';
require_once __DIR__ . '/document_links.php';
require_once __DIR__ . '/document_state.php';

/**
 * Membalik semua mutasi stok otomatis milik satu dokumen (source_module + source_document_id).
 * Mutasi pembalikan sendiri memakai source 'warehouse_reversal', jadi tidak ikut terpilih di sini.
 * Mengembalikan jumlah transaksi yang dibalik (0 bila dokumen tidak memposting stok, mis. stok otomatis mati).
 */
function voidDocumentWarehouseStock($conn, string $company_id, string $source_module, string $source_document_id, string $username): int {
    $rows = dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".warehouse_transaction
        WHERE company_id = ? AND source_module = ? AND source_document_id = ? AND deleted_at IS NULL
        ORDER BY created_at ASC", [$company_id, $source_module, $source_document_id]);
    foreach ($rows as $row) {
        try {
            reverseWarehouseTransaction($conn, $company_id, $username, (string)$row['id'], true);
        } catch (WarehouseStockException $e) {
            // Stok lot sudah terpakai dokumen lain: ini aturan bisnis (409), bukan error server.
            throw new BusinessRuleException('Dokumen tidak bisa di-void: ' . $e->getMessage(), 409);
        }
    }
    return count($rows);
}

/**
 * Parent (PO/SO) tidak boleh ditutup selama masih ada dokumen turunan yang belum final. Dokumen turunan
 * dengan status Approved, Rejected, atau Voided tidak menghalangi. Selain itu (Draft, atau status tanpa
 * kode seperti 'Pending Approval') menghalangi.
 * $children: nama tabel dokumen turunan, mis. ['purchase_receive', 'purchase_invoice'].
 */
function assertNoPendingChildren($conn, string $company_id, string $parent_id, array $children, string $parent_label): void {
    $final = "'" . documentStatusCode('Approved') . "', '" . documentStatusCode('Rejected') . "', '" . documentStatusCode('Voided') . "'";
    foreach ($children as $child) {
        $cfg = documentLinkConfig($child);
        $row = dbOne($conn, "SELECT COUNT(*) AS n FROM " . APP_SCHEMA . ".{$cfg['child']} c
            LEFT JOIN " . APP_SCHEMA . ".{$cfg['child_status']} cs ON cs.id = c.status_id
            WHERE c.{$cfg['parent_fk']} = ? AND c.company_id = ? AND c.deleted_at IS NULL
              AND COALESCE(cs.status_code, '') NOT IN ($final)", [$parent_id, $company_id]);
        $n = (int)($row['n'] ?? 0);
        if ($n > 0) {
            throw new BusinessRuleException("$parent_label masih punya $n {$cfg['child_label']} yang belum final (draft atau menunggu approval). Selesaikan atau tolak dulu sebelum ditutup", 409);
        }
    }
}

/**
 * PO/SO yang sudah Closed dianggap final. Dokumen turunannya (PR/DO) tidak boleh di-void lagi, karena
 * itu akan membuka kembali qty pada dokumen yang sudah ditutup.
 */
function assertParentNotClosed($conn, string $company_id, string $child, string $parent_id): void {
    $cfg = documentLinkConfig($child);
    $row = dbOne($conn, "SELECT st.status_code AS code FROM " . APP_SCHEMA . ".{$cfg['parent']} p
        LEFT JOIN " . APP_SCHEMA . ".{$cfg['parent_status']} st ON st.id = p.status_id
        WHERE p.id = ? AND p.company_id = ? LIMIT 1", [$parent_id, $company_id]);
    if (($row['code'] ?? '') === documentStatusCode('Closed')) {
        throw new BusinessRuleException("{$cfg['parent_label']} sudah ditutup, jadi dokumen turunannya tidak bisa di-void", 409);
    }
}

/**
 * Kode status sudah diuji oleh pemanggil (withDocumentLock). Fungsi ini hanya mengubah status dan kolom void.
 */
function markDocumentVoided($conn, string $table, string $id, string $company_id, string $status_id, string $username, string $reason): void {
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".$table
        SET status_id = ?, voided_at = ?, voided_by = ?, void_reason = ?, updated_by = ?, updated_at = ?
        WHERE id = ? AND company_id = ?",
        [$status_id, $now, $username, $reason, $username, $now, $id, $company_id]);
}
