-- =====================================================================================
-- 2026-12-26: status "Menunggu Approval" untuk Sales Order.
--
-- Alasan: SO baru langsung berstatus Draft padahal sudah dikirim ke approver (notifikasi
-- approval_pending), sehingga Draft dan "menunggu approval" tercampur. Sekarang:
--   - Create SO            -> Menunggu Approval (PENDING_APPROVAL), notifikasi approver.
--   - Approve / Reject     -> hanya dari Menunggu Approval.
--   - Edit (header/item)   -> hanya saat Rejected. Dari Rejected, "Kirim Ulang" -> Menunggu Approval.
--   - Hapus                -> Menunggu Approval atau Rejected.
-- Status Draft di sales_status tidak dipakai lagi oleh SO (tetap ada untuk dokumen lain).
--
-- Isi:
--   1. Baris status PENDING_APPROVAL di sales_status (hanya kalau belum ada).
--   2. SO yang masih Draft dan belum disetujui dipindah ke Menunggu Approval. SO seperti itu
--      sudah dikirim ke approver saat dibuat, jadi statusnya memang menunggu approval.
--
-- Aman dijalankan ulang: INSERT hanya kalau belum ada, UPDATE hanya menyentuh baris Draft.
-- Jalankan di skema aplikasi (APP_SCHEMA). JANGAN dijalankan sebelum pemilik memberi instruksi.
-- Urutan deploy: migrasi ini harus berjalan SEBELUM kode BE/FE baru dipakai.
-- =====================================================================================

-- 1. Status baru.
INSERT INTO sales_status (id, status_name, status_code, created_by, created_at)
SELECT UUID(), 'Menunggu Approval', 'PENDING_APPROVAL', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM sales_status WHERE status_code = 'PENDING_APPROVAL' AND deleted_at IS NULL);

-- 2. Pindahkan SO Draft yang belum disetujui. Hanya tabel sales_order; sales_status dipakai juga oleh
--    SPPB, surat jalan, profit, dan faktur, dan baris mereka tidak boleh berubah.
UPDATE sales_order so
JOIN sales_status old_st ON old_st.id = so.status_id AND old_st.status_code = 'DRAFT'
JOIN sales_status new_st ON new_st.status_code = 'PENDING_APPROVAL' AND new_st.deleted_at IS NULL
SET so.status_id = new_st.id
WHERE so.approved_by IS NULL
  AND so.deleted_at IS NULL;
