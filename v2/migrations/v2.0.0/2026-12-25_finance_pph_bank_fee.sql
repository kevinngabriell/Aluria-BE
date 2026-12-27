-- =====================================================================================
-- 2026-12-25: potongan PPh dan biaya bank di form pembayaran (R2-BE-96).
--   - finance_payment.withholding_tax_type / withholding_tax_amount: PPh 23 atau PPh 4(2) yang dipotong
--     saat pelunasan. Nilai ini ikut melunasi tagihan (paid + diskon + PPh), sama seperti diskon.
--       Penjualan (pelanggan memotong PPh kita): Dr PPh 23 dibayar dimuka (aset).
--       Pembelian (kita memotong PPh supplier): Cr hutang PPh (liabilitas), disetor lewat voucher 'Setor PPh'.
--   - finance_payment.bank_fee_amount: biaya admin bank untuk pelunasan ini. Mengurangi saldo bank saja,
--     tidak mengurangi tagihan. Penerimaan: kas masuk = paid - biaya. Pengeluaran: kas keluar = paid + biaya.
--   - account_code: tiga flag akun default baru. Dipetakan per perusahaan di master akun, seperti flag lain.
--       is_default_withholding_receivable (aset), is_default_withholding_payable (liabilitas),
--       is_default_bank_fee (beban).
--
-- Jalankan di skema aplikasi (APP_SCHEMA). Jangan dijalankan di prod sebelum diinstruksikan pemilik (D11).
-- Aman dijalankan ulang. Tidak mengubah baris pembayaran atau jurnal yang sudah ada (default 0).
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

CALL aluria_add_column_if_missing('finance_payment', 'withholding_tax_type',
    'ENUM(''pph23'',''pph4_2'') NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'withholding_tax_amount',
    'DECIMAL(18,2) NOT NULL DEFAULT ''0.00''');
CALL aluria_add_column_if_missing('finance_payment', 'bank_fee_amount',
    'DECIMAL(18,2) NOT NULL DEFAULT ''0.00''');

CALL aluria_add_column_if_missing('account_code', 'is_default_withholding_receivable', 'TINYINT(1) NOT NULL DEFAULT ''0''');
CALL aluria_add_column_if_missing('account_code', 'is_default_withholding_payable', 'TINYINT(1) NOT NULL DEFAULT ''0''');
CALL aluria_add_column_if_missing('account_code', 'is_default_bank_fee', 'TINYINT(1) NOT NULL DEFAULT ''0''');

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;

-- Nomor voucher otomatis memakai document_sequence (R2-BE-96). Enum document_type perlu nilai baru.
-- Nilai ditambahkan di akhir enum, jadi baris dan indeks yang sudah ada tidak berubah.
SET @s = IF(
    (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_sequence' AND COLUMN_NAME = 'document_type') LIKE '%''finance_transaction''%',
    'DO 0',
    'ALTER TABLE document_sequence MODIFY COLUMN document_type ENUM(''purchase_order'',''sales_order'',''sales_delivery'',''sales_invoice'',''sales_sppb'',''purchase_return'',''sales_return'',''general_journal'',''finance_transaction'') COLLATE utf8mb4_general_ci NOT NULL'
);
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
