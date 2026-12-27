-- =====================================================================================
-- 2026-12-25: BE-71 (CODE_REVIEW 2026-12-25)
--   Kolom purchase_order_item_id di purchase_receive_item dan purchase_invoice_item. Item penerimaan
--   dan faktur bisa menunjuk baris PO tertentu, sehingga PO dengan produk sama tetapi harga berbeda
--   tidak lagi memblokir atau salah-hitung faktur (sebelumnya dicocokkan hanya lewat nama produk).
--
-- Kolom NULL. Baris lama tetap NULL dan tetap dicocokkan lewat nama produk (fallback), jadi tidak ada
-- data yang berubah. Idempotent: setiap ALTER dan CREATE INDEX dijaga information_schema.
--
-- Urutan deploy: jalankan migrasi ini DULU, baru kode (helpers/invoice_tax_split.php membaca kolom ini).
-- BELUM DIJALANKAN. Migrasi prod diinstruksikan ulang oleh pemilik (D11).
-- =====================================================================================

-- ── purchase_invoice_item.purchase_order_item_id ──────────────────────────────────────
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE purchase_invoice_item ADD COLUMN purchase_order_item_id VARCHAR(36) NULL AFTER product_id',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice_item' AND COLUMN_NAME = 'purchase_order_item_id');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
    'CREATE INDEX idx_purchase_invoice_item_po_item ON purchase_invoice_item (purchase_order_item_id)',
    'SELECT 1')
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_invoice_item' AND INDEX_NAME = 'idx_purchase_invoice_item_po_item');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── purchase_receive_item.purchase_order_item_id ──────────────────────────────────────
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE purchase_receive_item ADD COLUMN purchase_order_item_id VARCHAR(36) NULL AFTER product_id',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_receive_item' AND COLUMN_NAME = 'purchase_order_item_id');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := (SELECT IF(COUNT(*) = 0,
    'CREATE INDEX idx_purchase_receive_item_po_item ON purchase_receive_item (purchase_order_item_id)',
    'SELECT 1')
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_receive_item' AND INDEX_NAME = 'idx_purchase_receive_item_po_item');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
