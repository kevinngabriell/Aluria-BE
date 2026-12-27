-- =====================================================================================
-- 2026-12-25: pembatalan (void) voucher kas/bank dan pembayaran (BE-33, D16).
-- Jalankan di skema aplikasi (APP_SCHEMA), bukan skema core. Jangan dijalankan di prod sebelum
-- diinstruksikan pemilik (D11). Aman dijalankan ulang:
--   - MODIFY enum hanya memperluas nilai, tidak mengubah baris yang ada.
--   - Kolom baru ditambahkan hanya kalau belum ada (prosedur sementara di bawah).
-- Tidak ada baris data yang diubah. Baris voucher dan pembayaran yang sudah posted tetap posted.
--
-- Status baru: transaction_status = 'voided' (dibatalkan lewat jurnal pembalik).
-- Permintaan pembatalan yang menunggu approval: void_status = 'requested' / 'partially_approved'.
-- Kolom void_* mencatat alasan wajib, pengaju, dan dua tanda tangan (owner dan treasury).
-- =====================================================================================

ALTER TABLE finance_transaction
    MODIFY COLUMN transaction_status ENUM('draft','submitted','partially_approved','posted','rejected','voided')
    NOT NULL DEFAULT 'draft';

ALTER TABLE finance_payment
    MODIFY COLUMN transaction_status ENUM('draft','submitted','partially_approved','posted','rejected','voided')
    NOT NULL DEFAULT 'draft';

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

CALL aluria_add_column_if_missing('finance_transaction', 'void_status',
    'ENUM(''requested'',''partially_approved'') NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_reason', 'VARCHAR(500) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_requested_by', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_requested_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_approved_by_owner_id', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_approved_by_owner_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_approved_by_treasury_id', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'void_approved_by_treasury_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'voided_by', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_transaction', 'voided_at', 'DATETIME NULL DEFAULT NULL');

CALL aluria_add_column_if_missing('finance_payment', 'void_status',
    'ENUM(''requested'',''partially_approved'') NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_reason', 'VARCHAR(500) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_requested_by', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_requested_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_approved_by_owner_id', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_approved_by_owner_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_approved_by_treasury_id', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'void_approved_by_treasury_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'voided_by', 'VARCHAR(50) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('finance_payment', 'voided_at', 'DATETIME NULL DEFAULT NULL');

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;
