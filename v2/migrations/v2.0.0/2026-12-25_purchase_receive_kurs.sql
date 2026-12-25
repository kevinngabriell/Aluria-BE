-- =====================================================================================
-- 2026-12-25: kurs penerimaan barang (CODE_REVIEW 2026-12-25, R2-BE-78).
--   Penerimaan PO valas menyimpan kurs-nya sendiri (sama seperti purchase_invoice.kurs). Dipakai untuk
--   mengubah harga lot dan nilai persediaan ke IDR pada metode average/fifo. Penerimaan IDR dan penerimaan
--   lama tanpa kurs tetap NULL (dibaca sebagai 1).
--
-- Idempotent: ADD COLUMN dijaga dengan information_schema, jadi aman dijalankan ulang. Tidak mengubah data.
-- BELUM DIJALANKAN di prod. Migrasi prod diinstruksikan ulang oleh pemilik (D11).
-- =====================================================================================

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_receive' AND COLUMN_NAME = 'kurs');
SET @sql := IF(@col_exists = 0,
    "ALTER TABLE purchase_receive ADD COLUMN kurs DECIMAL(18,4) NULL DEFAULT NULL AFTER qc_hold",
    "SELECT 1");
PREPARE stmt_kurs FROM @sql;
EXECUTE stmt_kurs;
DEALLOCATE PREPARE stmt_kurs;
