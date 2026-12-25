-- =====================================================================================
-- 2026-12-25: BE-08 / BE-09 / BE-94
--
-- 1. finance_payment.invoice_id: tautan pembayaran ke faktur lewat id (sales_invoice / purchase_invoice).
--    Nomor faktur pembelian ditentukan supplier, jadi dua pihak bisa memakai nomor yang sama. Dengan
--    kolom ini, pencocokan tidak lagi bergantung pada nomor saja. Kode PHP (helpers/finance_invoice_match.php)
--    memakai kolom ini hanya bila sudah ada, dan baris lama yang invoice_id-nya NULL tetap dicocokkan
--    lewat pihak + nomor + deleted_at IS NULL.
-- 2. Backfill invoice_id hanya untuk baris yang punya tepat SATU faktur cocok (pihak + nomor, belum dihapus).
--    Baris yang ambigu dibiarkan NULL dan ditinjau manual.
-- 3. Indeks untuk buku kas (BE-94): (company_id, bank_account_id, tanggal) pada pembayaran dan voucher.
--
-- Aman dijalankan ulang: setiap perubahan memeriksa information_schema dulu. Tidak menghapus data.
-- CATATAN: file ini ditulis, BELUM dijalankan. Migrasi prod diinstruksikan ulang oleh pemilik (D11).
-- =====================================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'finance_payment' AND column_name = 'invoice_id') = 0,
            'ALTER TABLE finance_payment ADD COLUMN `invoice_id` varchar(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NULL AFTER `invoice_number`',
            'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'finance_payment' AND index_name = 'idx_fp_invoice_id') = 0,
            'ALTER TABLE finance_payment ADD INDEX `idx_fp_invoice_id` (`invoice_id`)',
            'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

-- Backfill sales: hanya bila pihak + nomor cocok dengan tepat satu faktur penjualan yang belum dihapus.
UPDATE finance_payment fp
JOIN sales_invoice si
  ON si.company_id = fp.company_id AND si.customer_id = fp.customer_id
 AND si.invoice_display_number = fp.invoice_number AND si.deleted_at IS NULL
SET fp.invoice_id = si.id
WHERE fp.invoice_id IS NULL AND fp.deleted_at IS NULL AND fp.customer_id IS NOT NULL
  AND (SELECT COUNT(*) FROM sales_invoice x
       WHERE x.company_id = fp.company_id AND x.customer_id = fp.customer_id
         AND x.invoice_display_number = fp.invoice_number AND x.deleted_at IS NULL) = 1;

-- Backfill pembelian: sama, untuk supplier.
UPDATE finance_payment fp
JOIN purchase_invoice pi
  ON pi.company_id = fp.company_id AND pi.supplier_id = fp.supplier_id
 AND pi.invoice_display_number = fp.invoice_number AND pi.deleted_at IS NULL
SET fp.invoice_id = pi.id
WHERE fp.invoice_id IS NULL AND fp.deleted_at IS NULL AND fp.supplier_id IS NOT NULL
  AND (SELECT COUNT(*) FROM purchase_invoice x
       WHERE x.company_id = fp.company_id AND x.supplier_id = fp.supplier_id
         AND x.invoice_display_number = fp.invoice_number AND x.deleted_at IS NULL) = 1;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'finance_payment' AND index_name = 'idx_fp_cash_account_date') = 0,
            'ALTER TABLE finance_payment ADD INDEX `idx_fp_cash_account_date` (`company_id`, `bank_account_id`, `payment_date`)',
            'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = 'finance_transaction' AND index_name = 'idx_ft_cash_account_date') = 0,
            'ALTER TABLE finance_transaction ADD INDEX `idx_ft_cash_account_date` (`company_id`, `bank_account_id`, `transaction_date`)',
            'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
