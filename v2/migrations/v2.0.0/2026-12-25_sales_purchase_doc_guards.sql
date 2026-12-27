-- =====================================================================================
-- 2026-12-25: dokumen penjualan dan pembelian (CODE_REVIEW 2026-12-25)
--   BE-61 : metode pajak faktur penjualan disimpan di faktur (sales_invoice.tax_method).
--           Faktur lama diisi dari pengaturan perusahaan saat ini (sama seperti perilaku lama).
--   BE-80 : index induk-anak (company_id, purchase_order_id) dan (company_id, sales_order_id)
--           di tabel turunan, untuk validasi qty dan daftar dokumen.
--
-- Idempotent: setiap ADD COLUMN dan CREATE INDEX dijaga dengan information_schema, jadi aman
-- dijalankan ulang. Tidak mengubah data selain mengisi tax_method yang masih NULL.
--
-- BELUM DIJALANKAN. Migrasi prod diinstruksikan ulang oleh pemilik (D11).
-- Tidak menyentuh collation kolom app_user (BE-80 bagian collation): perlu cek data prod dulu.
-- =====================================================================================

-- ── BE-61: kolom tax_method di sales_invoice ─────────────────────────────────────────
SET @col_exists := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_invoice' AND COLUMN_NAME = 'tax_method');
SET @sql := IF(@col_exists = 0,
    "ALTER TABLE sales_invoice ADD COLUMN tax_method VARCHAR(32) NULL DEFAULT NULL AFTER kurs",
    "SELECT 1");
PREPARE stmt_tax_method FROM @sql;
EXECUTE stmt_tax_method;
DEALLOCATE PREPARE stmt_tax_method;

-- Faktur yang belum punya metode diisi dari pengaturan perusahaan. Baris yang sudah terisi tidak disentuh.
UPDATE sales_invoice si
    LEFT JOIN sales_company_setting scs ON scs.company_id = si.company_id
SET si.tax_method = COALESCE(scs.sales_invoice_tax_method, 'item_tax')
WHERE si.tax_method IS NULL;

-- ── BE-80: index induk-anak ──────────────────────────────────────────────────────────
SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_receive' AND INDEX_NAME = 'idx_purchase_receive_company_po');
SET @sql := IF(@idx_exists = 0,
    "CREATE INDEX idx_purchase_receive_company_po ON purchase_receive (company_id, purchase_order_id)",
    "SELECT 1");
PREPARE stmt_idx FROM @sql; EXECUTE stmt_idx; DEALLOCATE PREPARE stmt_idx;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice' AND INDEX_NAME = 'idx_purchase_invoice_company_po');
SET @sql := IF(@idx_exists = 0,
    "CREATE INDEX idx_purchase_invoice_company_po ON purchase_invoice (company_id, purchase_order_id)",
    "SELECT 1");
PREPARE stmt_idx FROM @sql; EXECUTE stmt_idx; DEALLOCATE PREPARE stmt_idx;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_delivery' AND INDEX_NAME = 'idx_sales_delivery_company_so');
SET @sql := IF(@idx_exists = 0,
    "CREATE INDEX idx_sales_delivery_company_so ON sales_delivery (company_id, sales_order_id)",
    "SELECT 1");
PREPARE stmt_idx FROM @sql; EXECUTE stmt_idx; DEALLOCATE PREPARE stmt_idx;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_invoice' AND INDEX_NAME = 'idx_sales_invoice_company_so');
SET @sql := IF(@idx_exists = 0,
    "CREATE INDEX idx_sales_invoice_company_so ON sales_invoice (company_id, sales_order_id)",
    "SELECT 1");
PREPARE stmt_idx FROM @sql; EXECUTE stmt_idx; DEALLOCATE PREPARE stmt_idx;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_sppb' AND INDEX_NAME = 'idx_sales_sppb_company_so');
SET @sql := IF(@idx_exists = 0,
    "CREATE INDEX idx_sales_sppb_company_so ON sales_sppb (company_id, sales_order_id)",
    "SELECT 1");
PREPARE stmt_idx FROM @sql; EXECUTE stmt_idx; DEALLOCATE PREPARE stmt_idx;

SET @idx_exists := (SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_profit' AND INDEX_NAME = 'idx_sales_profit_company_so');
SET @sql := IF(@idx_exists = 0,
    "CREATE INDEX idx_sales_profit_company_so ON sales_profit (company_id, sales_order_id)",
    "SELECT 1");
PREPARE stmt_idx FROM @sql; EXECUTE stmt_idx; DEALLOCATE PREPARE stmt_idx;
