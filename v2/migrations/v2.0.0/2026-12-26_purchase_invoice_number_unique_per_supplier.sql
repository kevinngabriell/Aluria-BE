-- =====================================================================================
-- 2026-12-26: nomor faktur pembelian unik per supplier, bukan per company.
--
-- Alasan: purchase_invoice punya dua unique index yang bertentangan:
--   - uq_invoice_display_number (company_id, invoice_display_number): global per company,
--     ikut menghitung baris yang sudah dihapus. Membuat supplier berbeda tidak bisa memakai
--     nomor faktur yang sama.
--   - uq_pinv_display_active (company_id, supplier_id, invoice_display_number, deleted_flag):
--     aturan yang dimaksud, unik per supplier untuk baris aktif.
-- Index global dihapus. Aturan per supplier tetap dijaga oleh uq_pinv_display_active.
--
-- Aman dijalankan ulang: hanya menghapus index bila masih ada.
-- Jalankan di skema aplikasi (APP_SCHEMA).
-- =====================================================================================

SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice' AND INDEX_NAME = 'uq_invoice_display_number'
);
SET @sql := IF(@idx_exists > 0,
    'ALTER TABLE purchase_invoice DROP INDEX uq_invoice_display_number',
    'SELECT ''uq_invoice_display_number sudah tidak ada'' AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
