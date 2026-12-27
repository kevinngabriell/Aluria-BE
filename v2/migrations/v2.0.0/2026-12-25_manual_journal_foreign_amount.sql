-- =====================================================================================
-- 2026-12-25: jumlah valas pada jurnal manual (BE-91).
-- Jalankan di skema aplikasi (APP_SCHEMA). Jangan dijalankan di prod sebelum diinstruksikan pemilik (D11).
-- Aman dijalankan ulang: kolom hanya ditambahkan kalau belum ada.
--
-- Kolom foreign_amount menyimpan jumlah dalam mata uang rekening valas untuk baris jurnal di akun rekening valas.
-- Tanda mengikuti amount (positif = menambah saldo normal akun). NULL untuk baris biasa (IDR atau akun non-bank).
-- Revaluasi bank memakai kolom ini untuk saldo valas, sehingga jurnal manual saldo awal tidak lagi salah dinilai.
-- Tidak ada baris data yang diubah.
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

CALL aluria_add_column_if_missing('general_journal_detail', 'foreign_amount', 'DECIMAL(20,2) NULL DEFAULT NULL AFTER amount');

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;
