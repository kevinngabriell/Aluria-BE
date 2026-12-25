-- =====================================================================================
-- 2026-12-25: preferensi berhenti langganan ringkasan harian (R2-BE-110).
--
-- Tabel baru di APP schema (mis. aluria_dev). Satu baris per pengguna. digest_opt_out = 1 berarti
-- pengguna tidak menerima ringkasan harian (notification/digest.php membaca kolom ini sebelum mengirim).
-- Baris yang tidak ada = default: menerima. Tidak mengubah tabel yang sudah ada.
-- Aman dijalankan ulang (IF NOT EXISTS).
--
-- Jalankan dengan database APP schema sebagai default (USE aluria_dev; untuk dev).
-- =====================================================================================

CREATE TABLE IF NOT EXISTS notification_preference (
    user_id         VARCHAR(50)  NOT NULL,
    company_id      VARCHAR(50)  NOT NULL,
    digest_opt_out  TINYINT(1)   NOT NULL DEFAULT 0,
    updated_by      VARCHAR(191) NULL,
    updated_at      DATETIME     NULL,
    PRIMARY KEY (user_id),
    KEY idx_notification_preference_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
