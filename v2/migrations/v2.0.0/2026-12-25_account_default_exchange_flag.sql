-- =====================================================================================
-- 2026-12-25: kolom flag akun default selisih kurs (perbaikan bug R2-BE-96).
--   Kode (helpers/general_journal.php, fx_revaluation, fx_subledger_revaluation, pelunasan) sudah memakai
--   account_code.is_default_exchange_difference, tetapi tidak ada migrasi di repo yang membuatnya.
--   Di dev kolom ini tidak ada, sehingga pelunasan valas dan master akun gagal dengan "Unknown column".
--
-- Aman dijalankan ulang. Default 0: tidak ada akun yang berubah statusnya.
-- =====================================================================================

SET @s = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'account_code' AND COLUMN_NAME = 'is_default_exchange_difference') = 0,
            'ALTER TABLE account_code ADD COLUMN `is_default_exchange_difference` TINYINT(1) NOT NULL DEFAULT ''0''',
            'DO 0');
PREPARE s FROM @s;
EXECUTE s;
DEALLOCATE PREPARE s;
