-- =====================================================================================
-- 2026-12-25: tautan Surat Jalan ke SPPB (CODE_REVIEW 2026-12-25, R2-BE-77).
--   Opsional: Surat Jalan boleh mengacu ke SPPB, tidak wajib, dan qty-nya tidak dibatasi qty SPPB.
--   Validasi di aplikasi: SPPB harus milik company yang sama, mengacu ke SO yang sama, customer sama,
--   dan tidak Rejected/Voided. Kolom ini NULL untuk Surat Jalan lama dan yang tidak ditautkan.
--
-- Idempotent: ADD COLUMN dan ADD INDEX dijaga dengan information_schema, jadi aman dijalankan ulang.
-- Tidak mengubah data. Tanpa foreign key, validasi ada di aplikasi (sama seperti kolom tautan lain di modul ini).
-- BELUM DIJALANKAN di prod. Migrasi prod diinstruksikan ulang oleh pemilik (D11).
-- =====================================================================================

SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_delivery' AND COLUMN_NAME = 'sales_sppb_id');
SET @sql := IF(@col_exists = 0,
    "ALTER TABLE sales_delivery ADD COLUMN sales_sppb_id VARCHAR(50) NULL DEFAULT NULL AFTER eta_date",
    "SELECT 1");
PREPARE stmt_sppb_col FROM @sql;
EXECUTE stmt_sppb_col;
DEALLOCATE PREPARE stmt_sppb_col;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_delivery' AND INDEX_NAME = 'idx_sales_delivery_sppb');
SET @sql := IF(@idx_exists = 0,
    "ALTER TABLE sales_delivery ADD INDEX idx_sales_delivery_sppb (sales_sppb_id)",
    "SELECT 1");
PREPARE stmt_sppb_idx FROM @sql;
EXECUTE stmt_sppb_idx;
DEALLOCATE PREPARE stmt_sppb_idx;
