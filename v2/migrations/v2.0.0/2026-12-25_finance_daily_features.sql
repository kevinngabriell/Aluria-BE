-- =====================================================================================
-- 2026-12-25: fitur keuangan harian (BE-96).
--   - finance_category.voucher_kind: jenis kategori voucher (standard, advance, bank_fee, tax_remit, transfer).
--     Menentukan jenis akun detail yang boleh dipakai: uang muka = asset, biaya bank = expense,
--     setor PPh = liability (hutang PPh), transfer = tanpa detail (kaki rekening tujuan).
--   - finance_transaction.transfer_to_bank_account_id: rekening tujuan transfer antar rekening.
--     Satu dokumen menghasilkan satu jurnal seimbang: kredit rekening asal, debit rekening tujuan.
--   - Kategori bawaan untuk fitur di atas (hanya ditambahkan kalau belum ada, berdasarkan nama).
--
-- Jalankan di skema aplikasi (APP_SCHEMA). Jangan dijalankan di prod sebelum diinstruksikan pemilik (D11).
-- Aman dijalankan ulang. Tidak mengubah baris voucher atau jurnal yang sudah ada.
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

CALL aluria_add_column_if_missing('finance_category', 'voucher_kind',
    'ENUM(''standard'',''advance'',''bank_fee'',''tax_remit'',''transfer'') NOT NULL DEFAULT ''standard''');
CALL aluria_add_column_if_missing('finance_transaction', 'transfer_to_bank_account_id', 'VARCHAR(50) NULL DEFAULT NULL');

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;

-- Kategori bawaan. Dibuat hanya bila nama belum ada (aman dijalankan ulang).
INSERT INTO finance_category (id, category_name, category_type, voucher_kind, created_by, created_at)
SELECT UUID(), 'Uang Muka', 'credit', 'advance', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM finance_category WHERE category_name = 'Uang Muka' AND voucher_kind = 'advance');

INSERT INTO finance_category (id, category_name, category_type, voucher_kind, created_by, created_at)
SELECT UUID(), 'Biaya Bank', 'credit', 'bank_fee', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM finance_category WHERE category_name = 'Biaya Bank' AND voucher_kind = 'bank_fee');

INSERT INTO finance_category (id, category_name, category_type, voucher_kind, created_by, created_at)
SELECT UUID(), 'Setor PPh', 'credit', 'tax_remit', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM finance_category WHERE category_name = 'Setor PPh' AND voucher_kind = 'tax_remit');

INSERT INTO finance_category (id, category_name, category_type, voucher_kind, created_by, created_at)
SELECT UUID(), 'Transfer Antar Rekening', 'credit', 'transfer', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM finance_category WHERE category_name = 'Transfer Antar Rekening' AND voucher_kind = 'transfer');
