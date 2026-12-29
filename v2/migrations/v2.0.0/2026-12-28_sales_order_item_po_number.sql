-- =====================================================================================
-- 2026-12-28: Nomor PO manual pada item Sales Order
--   Kolom po_number di sales_order_item. Dipakai saat PO sumber tidak dipilih lewat
--   "Import dari PO" (purchase_order_id NULL), sehingga user bisa mengetik nomor PO
--   pelanggan secara bebas. Untuk item yang berasal dari PO, kolom ini dikosongkan dan
--   nomor diambil dari purchase_order.po_display_number seperti sebelumnya.
--
-- Kolom NULL. Baris lama tetap NULL, jadi tidak ada data yang berubah. Idempotent (dijaga
-- information_schema).
--
-- Urutan deploy: jalankan migrasi ini DULU, baru kode (sales/sales-order/*.php membaca dan
-- menulis kolom ini).
-- BELUM DIJALANKAN. Migrasi dijalankan bareng nanti (sesuai catatan pemilik).
-- =====================================================================================

SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE sales_order_item ADD COLUMN po_number VARCHAR(100) NULL AFTER purchase_order_id',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_order_item' AND COLUMN_NAME = 'po_number');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
