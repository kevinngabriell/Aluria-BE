-- =====================================================================================
-- 2026-12-25: gudang, HPP (average/fifo), penerimaan, dan persediaan (CODE_REVIEW_2026-12-25).
--
-- Isi:
--   1. Tabel warehouse_stock_valuation: saldo nilai berjalan per produk dan lokasi (R2-BE-16).
--      Dasar rata-rata bergerak. Diisi ulang dari saldo lot yang ada (backfill di bawah).
--   2. warehouse_transaction_item.unit_cost_fifo / unit_cost_average: harga per item keluar/masuk (R2-BE-70, R2-BE-19).
--   3. warehouse_lot.expired_at: tanggal kedaluwarsa per lot (R2-BE-103, bagian aman).
--   4. account_code.account_role + backfill dari nama akun (R2-BE-75). Akun dicari lewat role, bukan nama.
--   5. reorder_point: unik per produk dan lokasi untuk baris aktif (R2-BE-102).
--   6. sales_company_setting.landed_cost_method_effective_at: tanggal berlaku metode HPP (R2-BE-60).
--
-- Aman dijalankan ulang: setiap kolom/indeks dicek dulu lewat information_schema, dan backfill memakai
-- INSERT IGNORE. Tidak menghapus atau mengubah baris data yang sudah ada selain backfill yang ditandai.
-- JANGAN dijalankan di prod sebelum diinstruksikan pemilik (D11). Jalankan sebelum deploy kode baru.
-- =====================================================================================

-- 1. Saldo nilai persediaan per produk dan lokasi
CREATE TABLE IF NOT EXISTS warehouse_stock_valuation (
    company_id    VARCHAR(50)  NOT NULL,
    product_id    VARCHAR(50)  NOT NULL,
    location_key  VARCHAR(50)  NOT NULL DEFAULT '' COMMENT 'warehouse_location.id, atau kosong untuk lot tanpa lokasi',
    qty           DECIMAL(15,3) NOT NULL DEFAULT 0.000,
    value         DECIMAL(20,6) NOT NULL DEFAULT 0.000000 COMMENT 'nilai persediaan berjalan; rata-rata = value / qty',
    is_complete   TINYINT(1)   NOT NULL DEFAULT 1 COMMENT '0 bila ada saldo yang lot-nya belum punya harga beli',
    created_by    VARCHAR(50)  NOT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by    VARCHAR(50)  DEFAULT NULL,
    updated_at    DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (company_id, product_id, location_key),
    KEY idx_stock_valuation_incomplete (company_id, is_complete)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Backfill dari saldo lot yang ada. Lot tanpa unit_cost tidak ikut nilainya dan membuat is_complete = 0.
INSERT IGNORE INTO warehouse_stock_valuation
    (company_id, product_id, location_key, qty, value, is_complete, created_by, created_at)
SELECT l.company_id,
       l.product_id,
       COALESCE(l.location_id, ''),
       SUM(l.end_balance),
       SUM(CASE WHEN l.unit_cost IS NULL THEN 0 ELSE l.end_balance * l.unit_cost END),
       CASE WHEN SUM(CASE WHEN l.unit_cost IS NULL AND l.end_balance <> 0 THEN 1 ELSE 0 END) = 0 THEN 1 ELSE 0 END,
       'migration_2026_12_25',
       NOW()
FROM warehouse_lot l
WHERE l.deleted_at IS NULL
GROUP BY l.company_id, l.product_id, COALESCE(l.location_id, '');

-- 2. Harga per item transaksi gudang
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE warehouse_transaction_item ADD COLUMN unit_cost_fifo DECIMAL(18,4) NULL, ADD COLUMN unit_cost_average DECIMAL(18,4) NULL',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'warehouse_transaction_item' AND column_name = 'unit_cost_fifo');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Tanggal kedaluwarsa per lot
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE warehouse_lot ADD COLUMN expired_at DATE NULL AFTER lot_date',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'warehouse_lot' AND column_name = 'expired_at');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. Peran akun pajak dan selisih (R2-BE-75)
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE account_code ADD COLUMN account_role VARCHAR(32) NULL AFTER account_type',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'account_code' AND column_name = 'account_role');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill peran dari nama akun yang sudah ada (hanya baris yang belum punya peran).
UPDATE account_code SET account_role = 'ppn_input'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'PPN MASUKAN';
UPDATE account_code SET account_role = 'ppn_output'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'PPN KELUARAN';
UPDATE account_code SET account_role = 'purchase_price_variance'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'SELISIH HARGA PEMBELIAN';
UPDATE account_code SET account_role = 'inventory'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'PERSEDIAAN BARANG DAGANG';
UPDATE account_code SET account_role = 'cogs'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'HARGA POKOK PENJUALAN';
UPDATE account_code SET account_role = 'grni'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'PENERIMAAN BARANG BELUM DITAGIH';
UPDATE account_code SET account_role = 'stock_adjustment'
  WHERE account_role IS NULL AND UPPER(TRIM(account_code_name)) = 'SELISIH PERSEDIAAN';

-- 5. Titik pemesanan ulang unik per produk dan lokasi (baris aktif saja).
-- Gagal bila ada duplikat aktif: cek dulu dengan
--   SELECT company_id, product_id, location_id, COUNT(*) FROM reorder_point
--   WHERE deleted_at IS NULL GROUP BY 1,2,3 HAVING COUNT(*) > 1;
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE reorder_point ADD COLUMN active_key TINYINT GENERATED ALWAYS AS (IF(deleted_at IS NULL, 1, NULL)) STORED, ADD UNIQUE KEY uq_reorder_point_active (company_id, product_id, location_id, active_key)',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'reorder_point' AND column_name = 'active_key');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 6. Tanggal berlaku metode HPP
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE sales_company_setting ADD COLUMN landed_cost_method_effective_at DATETIME NULL AFTER landed_cost_method',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'sales_company_setting' AND column_name = 'landed_cost_method_effective_at');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;
