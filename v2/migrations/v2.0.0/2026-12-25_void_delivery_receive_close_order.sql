-- =====================================================================================
-- 2026-12-25: pembatalan (void) penerimaan barang dan Surat Jalan, serta status Closed untuk PO/SO
-- (CODE_REVIEW R2-BE-76).
--
-- Jalankan di skema aplikasi (APP_SCHEMA), bukan skema core. Jangan dijalankan di prod sebelum
-- diinstruksikan pemilik. Aman dijalankan ulang:
--   - Kolom hanya ditambahkan kalau belum ada (prosedur sementara di bawah).
--   - Baris status CLOSED hanya ditambahkan kalau belum ada.
-- Tidak ada baris dokumen yang diubah.
--
-- Status Voided sudah ada di purchase_status dan sales_status (BE-TRX-21). Status baru di sini: CLOSED.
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

-- Kolom void, sama dengan sales_invoice / purchase_invoice (BE-TRX-21).
CALL aluria_add_column_if_missing('sales_delivery', 'voided_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('sales_delivery', 'voided_by', 'VARCHAR(255) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('sales_delivery', 'void_reason', 'VARCHAR(500) NULL DEFAULT NULL');

CALL aluria_add_column_if_missing('purchase_receive', 'voided_at', 'DATETIME NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('purchase_receive', 'voided_by', 'VARCHAR(255) NULL DEFAULT NULL');
CALL aluria_add_column_if_missing('purchase_receive', 'void_reason', 'VARCHAR(500) NULL DEFAULT NULL');

DROP PROCEDURE IF EXISTS aluria_add_column_if_missing;

-- Status Closed untuk PO dan SO.
INSERT INTO purchase_status (id, status_name, status_code, created_by, created_at)
SELECT UUID(), 'Closed', 'CLOSED', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM purchase_status WHERE status_code = 'CLOSED' AND deleted_at IS NULL);

INSERT INTO sales_status (id, status_name, status_code, created_by, created_at)
SELECT UUID(), 'Closed', 'CLOSED', 'system', NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM sales_status WHERE status_code = 'CLOSED' AND deleted_at IS NULL);
