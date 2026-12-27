-- =====================================================================================
-- R2-BE-113: data produk dan dokumen yang masih minim.
--   product:         product_category (kategori), base_uom_id (satuan dasar, unit_of_measure),
--                    reference_price (harga acuan, 2 desimal)
--   document_center: file_object_id (id file_object hasil upload, supaya file bisa dihapus dari penyimpanan)
--
-- Semua kolom baru NULL, jadi baris yang ada tidak berubah. Setiap ALTER dicek dulu di
-- information_schema, jadi file ini aman dijalankan ulang.
--
-- Jalankan di schema APP (APP_SCHEMA di .env, mis. aluria_dev / aluria). Bukan di movira_core.
-- Urutan deploy: migrasi ini DULU, baru kode (master/product, master/document-center) karena
-- INSERT/UPDATE produk dan dokumen sekarang menyebut kolom-kolom ini.
--
-- JANGAN dijalankan sebelum pemilik memberi instruksi migrasi (D11). File ini hanya ditulis.
-- =====================================================================================

-- product.product_category
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE product ADD COLUMN product_category VARCHAR(100) NULL AFTER hs_code',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product' AND COLUMN_NAME = 'product_category');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- product.base_uom_id
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE product ADD COLUMN base_uom_id VARCHAR(36) NULL AFTER product_category',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product' AND COLUMN_NAME = 'base_uom_id');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- product.reference_price
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE product ADD COLUMN reference_price DECIMAL(18,2) NULL AFTER base_uom_id',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product' AND COLUMN_NAME = 'reference_price');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- document_center.file_object_id
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE document_center ADD COLUMN file_object_id VARCHAR(36) NULL',
    'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_center' AND COLUMN_NAME = 'file_object_id');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- R2-BE-113: satu file upload hanya boleh dipakai satu dokumen. UNIQUE, bukan INDEX biasa.
-- MySQL mengizinkan banyak NULL pada kolom UNIQUE, jadi dokumen lama tanpa file tidak bermasalah.
-- Bila ALTER ini gagal karena ada file_object_id ganda, cari dengan:
--   SELECT file_object_id, COUNT(*) FROM document_center WHERE file_object_id IS NOT NULL GROUP BY file_object_id HAVING COUNT(*) > 1;
SET @sql := (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE document_center ADD UNIQUE INDEX uq_document_center_file_object (file_object_id)',
    'SELECT 1')
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_center' AND INDEX_NAME = 'uq_document_center_file_object');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
