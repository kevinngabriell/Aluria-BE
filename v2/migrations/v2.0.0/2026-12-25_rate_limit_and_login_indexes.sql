-- =====================================================================================
-- 2026-12-25: indeks untuk pembersihan rate limit dan notifikasi login.
--
-- 1. rate_limit_counter(window_start) (R2-BE-46). Pembersihan `DELETE ... WHERE window_start < ? LIMIT 500`
--    memindai seluruh tabel tanpa indeks. PK (scope_key, window_start) tidak membantu karena window_start
--    bukan awalan PK.
-- 2. log(resource_id, action) (R2-BE-47). Query isNewLoginLocation() dan login notice memfilter kolom ini.
--
-- Idempotent: indeks dibuat hanya bila belum ada (dicek di information_schema).
-- Tidak mengubah baris data. Jalankan di schema CORE. JANGAN dijalankan sebelum disetujui pemilik.
-- Cek sesudahnya: SHOW INDEX FROM rate_limit_counter WHERE Key_name = 'idx_rate_limit_window_start';
--                 SHOW INDEX FROM `log` WHERE Key_name = 'idx_log_resource_action';
-- =====================================================================================

SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rate_limit_counter'
      AND INDEX_NAME = 'idx_rate_limit_window_start'
);
SET @sql := IF(@idx_exists = 0,
    'CREATE INDEX idx_rate_limit_window_start ON rate_limit_counter (window_start)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'log'
      AND INDEX_NAME = 'idx_log_resource_action'
);
SET @sql := IF(@idx_exists = 0,
    'CREATE INDEX idx_log_resource_action ON `log` (resource_id, action)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
