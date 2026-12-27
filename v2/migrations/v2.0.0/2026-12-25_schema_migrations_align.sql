-- =====================================================================================
-- 2026-12-25: menyelaraskan pencatatan migrasi (R2-BE-40).
--
-- Masalah yang ditutup:
--   a. prod_sync (2026-10-23) tidak memuat migrasi setelahnya, dan tidak ada yang mencatat penerapannya.
--   b. Nomor versi ganda di docs/migrations: v63 (atomic_otp_rate_limit, email_verification), v67 (app_session,
--      transaction_write_permissions), v68 (hr_audit_view_permissions, log_request_user_id), v72 (tiga berkas).
--      Kunci pencatatan adalah NAMA BERKAS (scripts/migration_status.php), jadi nama yang unik sudah cukup.
--      Nomor v-xx hanya label; berkas lama TIDAK diganti namanya karena checksum/catatan sudah memakainya.
--   c. Berkas SQL di migrations/ dan markdown di docs/migrations/ tercatat di satu tempat yang sama.
--
-- Yang dilakukan berkas ini: membuat tabel pencatatan (APP schema) bila belum ada. Persis sama dengan
-- SCHEMA_MIGRATIONS_DDL di scripts/migration_status.php. Berkas ini TIDAK menulis baris catatan, karena
-- hanya pemeriksa manusia yang tahu migrasi mana yang sudah benar-benar diterapkan di tiap database.
--
-- Langkah setelah berkas ini (per database: dev dan prod, dengan USE ke schema APP):
--   1. php v2/scripts/migration_status.php                      -- lihat PENDING / APPLIED / DRIFT
--   2. Untuk tiap berkas yang sudah terbukti diterapkan:
--      php v2/scripts/migration_status.php --record=<nama_berkas> --by=<nama> --execute
--   3. Berkas yang PENDING dan belum diterapkan diterapkan manual sesuai urutan dokumennya.
-- Prod: sesuai keputusan D11, pemilik akan memberi instruksi ulang sebelum migrasi prod dijalankan.
-- Jalankan dengan USE <APP_SCHEMA>; (tabel ini ada di APP schema, bukan CORE).
-- =====================================================================================

CREATE TABLE IF NOT EXISTS schema_migrations (
    version     VARCHAR(191) NOT NULL,
    checksum    CHAR(64)     NOT NULL,
    applied_at  DATETIME     NOT NULL,
    applied_by  VARCHAR(191) NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
