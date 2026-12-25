-- =====================================================================================
-- 2026-12-25: uang muka pelanggan dan rekonsiliasi rekening koran tersimpan (R2-BE-96).
--   - finance_category.voucher_kind: tambah 'customer_advance' (terima uang muka dari pelanggan = liabilitas).
--   - account_code.is_default_customer_advance: akun liabilitas "uang muka pelanggan". Semua penerimaan
--     uang muka dan semua pelunasan dari uang muka memakai akun ini, supaya saldo GL sama dengan saldo uang muka.
--   - finance_transaction.customer_id: pelanggan pemilik uang muka (voucher customer_advance).
--   - finance_payment.advance_transaction_id: pelunasan faktur dari uang muka. Tanpa rekening bank.
--   - bank_statement_line: baris rekening koran yang diimpor, dicocokkan ke voucher atau pembayaran.
--   - Kategori bawaan "Uang Muka Pelanggan" (hanya kalau belum ada).
--
-- Aman dijalankan ulang. Tidak mengubah baris atau jurnal yang sudah ada.
-- =====================================================================================

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;
DELIMITER $$
CREATE PROCEDURE aluria_add_column_if_missing(IN p_table VARCHAR(64), IN p_column VARCHAR(64), IN p_definition TEXT)
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
    ) THEN
        SET @aluria_ddl = CONCAT('ALTER TABLE `', p_table, '` ADD COLUMN `', p_column, '` ', p_definition);
        PREPARE aluria_stmt FROM @aluria_ddl;
        EXECUTE aluria_stmt;
        DEALLOCATE PREPARE aluria_stmt;
    END IF;
END$$
DELIMITER ;

CALL aluria_add_column_if_missing('account_code', 'is_default_customer_advance', 'TINYINT(1) NOT NULL DEFAULT ''0''');
CALL aluria_add_column_if_missing('finance_transaction', 'customer_id', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'advance_transaction_id', 'VARCHAR(36) NULL DEFAULT NULL');

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;

-- Jenis voucher baru. Nilai ditambahkan di akhir enum, jadi data lama tidak berubah.
SET @s = IF(
    (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_category' AND COLUMN_NAME = 'voucher_kind') LIKE '%''customer_advance''%',
    'DO 0',
    'ALTER TABLE finance_category MODIFY COLUMN voucher_kind ENUM(''standard'',''advance'',''bank_fee'',''tax_remit'',''transfer'',''customer_advance'') NOT NULL DEFAULT ''standard'''
);
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- Indeks untuk pencarian uang muka per pelanggan dan pelunasan per uang muka.
SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_transaction' AND INDEX_NAME = 'idx_ft_customer') = 0,
    'ALTER TABLE finance_transaction ADD INDEX `idx_ft_customer` (`customer_id`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'finance_payment' AND INDEX_NAME = 'idx_fp_advance') = 0,
    'ALTER TABLE finance_payment ADD INDEX `idx_fp_advance` (`advance_transaction_id`)', 'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- Kategori bawaan untuk penerimaan uang muka pelanggan (kas masuk = category_type 'debit').
INSERT INTO finance_category (id, category_name, category_type, voucher_kind, created_by, created_at)
SELECT UUID(), 'Uang Muka Pelanggan', 'debit', 'customer_advance', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM finance_category WHERE category_name = 'Uang Muka Pelanggan' AND voucher_kind = 'customer_advance');

-- Rekening koran yang diimpor. amount bertanda: positif = uang masuk, negatif = uang keluar.
CREATE TABLE IF NOT EXISTS bank_statement_line (
    id                      VARCHAR(36)  NOT NULL,
    company_id              VARCHAR(36)  NOT NULL,
    bank_account_id         VARCHAR(36)  NOT NULL,
    line_date               DATE         NOT NULL,
    amount                  DECIMAL(18,2) NOT NULL,
    description             VARCHAR(255) NULL DEFAULT NULL,
    match_status            ENUM('unmatched','matched','ignored') NOT NULL DEFAULT 'unmatched',
    matched_document_type   ENUM('finance_transaction','finance_payment') NULL DEFAULT NULL,
    matched_document_id     VARCHAR(36)  NULL DEFAULT NULL,
    matched_by              VARCHAR(255) NULL DEFAULT NULL,
    matched_at              DATETIME     NULL DEFAULT NULL,
    created_by              VARCHAR(255) NULL DEFAULT NULL,
    created_at              DATETIME     NULL DEFAULT NULL,
    updated_at              DATETIME     NULL DEFAULT NULL,
    deleted_at              DATETIME     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_bsl_bank (company_id, bank_account_id, line_date),
    KEY idx_bsl_doc (matched_document_type, matched_document_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
