-- =====================================================================================
-- R2-BE-103 (sisa): tolak QC, stok opname sederhana, dan approval transfer gudang.
--
-- Isi:
--   1. warehouse_lot.qc_status menerima nilai 'rejected' (lot ditolak QC, tidak bisa dijual/ditransfer).
--   2. warehouse_company_setting.transfer_approval_enabled: transfer butuh approval sebelum saldo berubah.
--   3. warehouse_stock_opname + warehouse_stock_opname_item: dokumen hitung fisik vs sistem.
--      Selisih disetujui menjadi penyesuaian stok lewat jalur adjustment yang sudah ada.
--   4. warehouse_transfer_request: transfer yang menunggu approval (saldo belum berubah).
--
-- Aman dijalankan ulang: kolom dicek lewat information_schema, tabel memakai IF NOT EXISTS,
-- dan MODIFY ENUM hanya dijalankan bila nilai 'rejected' belum ada.
-- JANGAN dijalankan sebelum pemilik memberi instruksi (D11). Migrasi hanya ke aluria_dev (K4 dan aturan migrasi).
-- =====================================================================================

-- 1. Status QC 'rejected'
SET @s = (SELECT IF(COUNT(*) = 0,
    "ALTER TABLE warehouse_lot MODIFY COLUMN qc_status ENUM('pending','passed','hold','rejected') NOT NULL DEFAULT 'passed'",
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'warehouse_lot' AND column_name = 'qc_status'
    AND column_type NOT LIKE '%rejected%');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Pengaturan approval transfer per perusahaan (0 = mati, perilaku lama)
SET @s = (SELECT IF(COUNT(*) = 0,
    'ALTER TABLE warehouse_company_setting ADD COLUMN transfer_approval_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER auto_stock_in_enabled',
    'DO 0')
  FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'warehouse_company_setting' AND column_name = 'transfer_approval_enabled');
PREPARE stmt FROM @s; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Stok opname (header dan baris). system_qty = saldo lot saat dokumen dibuat; dipakai untuk cek saldo saat approve.
CREATE TABLE IF NOT EXISTS warehouse_stock_opname (
    id               VARCHAR(50)  NOT NULL PRIMARY KEY,
    company_id       VARCHAR(50)  NOT NULL,
    location_id      VARCHAR(50)  NULL,
    opname_date      DATE         NOT NULL,
    status           ENUM('draft','approved') NOT NULL DEFAULT 'draft',
    notes            VARCHAR(500) NULL,
    approved_by      VARCHAR(50)  NULL,
    approved_at      DATETIME     NULL,
    created_by       VARCHAR(50)  NOT NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by       VARCHAR(50)  NULL,
    updated_at       DATETIME     NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    deleted_at       DATETIME     NULL,
    KEY idx_stock_opname_company (company_id, status)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS warehouse_stock_opname_item (
    id                         VARCHAR(50)   NOT NULL PRIMARY KEY,
    stock_opname_id            VARCHAR(50)   NOT NULL,
    warehouse_lot_id           VARCHAR(50)   NOT NULL,
    product_id                 VARCHAR(50)   NOT NULL,
    system_qty                 DECIMAL(15,3) NOT NULL COMMENT 'saldo lot saat dokumen dibuat',
    counted_qty                DECIMAL(15,3) NOT NULL COMMENT 'hasil hitung fisik',
    adjustment_transaction_id  VARCHAR(50)   NULL COMMENT 'warehouse_transaction hasil approve (kosong bila selisih nol)',
    created_by                 VARCHAR(50)   NOT NULL,
    created_at                 DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    deleted_at                 DATETIME      NULL,
    KEY idx_stock_opname_item_header (stock_opname_id),
    KEY idx_stock_opname_item_lot (warehouse_lot_id)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

-- 4. Transfer yang menunggu approval. items_json berisi item yang sudah tervalidasi (warehouse_lot_id, product_id, quantity, ...).
CREATE TABLE IF NOT EXISTS warehouse_transfer_request (
    id                        VARCHAR(50)  NOT NULL PRIMARY KEY,
    company_id                VARCHAR(50)  NOT NULL,
    transaction_date          DATE         NOT NULL,
    notes                     VARCHAR(500) NULL,
    items_json                LONGTEXT     NOT NULL,
    status                    ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    warehouse_transaction_id  VARCHAR(50)  NULL,
    decision_note             VARCHAR(500) NULL,
    requested_by              VARCHAR(50)  NOT NULL,
    requested_at              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_by                VARCHAR(50)  NULL,
    decided_at                DATETIME     NULL,
    deleted_at                DATETIME     NULL,
    KEY idx_transfer_request_company (company_id, status)
) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
