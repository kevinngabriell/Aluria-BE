-- =====================================================================================
-- Asal domestik pada master origin.
--
-- Isi:
--   1. origin.is_domestic: 1 = asal dalam negeri (Indonesia), 0 = luar negeri.
--      Supplier dengan asal luar negeri wajib punya mata uang (validasi BE dan FE).
--   2. Menandai origin bernama 'Indonesia' sebagai domestik.
--
-- Aman dijalankan ulang: kolom dicek lewat information_schema, UPDATE idempotent.
-- JANGAN dijalankan sebelum pemilik memberi instruksi (D11). Migrasi hanya ke aluria_dev (K4 dan aturan migrasi).
-- =====================================================================================

-- 1. Kolom is_domestic
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE origin ADD COLUMN is_domestic TINYINT(1) NOT NULL DEFAULT 0 AFTER is_free_trade',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'origin' AND column_name = 'is_domestic');
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Tandai origin Indonesia sebagai domestik
UPDATE origin SET is_domestic = 1 WHERE origin_name = 'Indonesia' AND deleted_at IS NULL;
