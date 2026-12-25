-- =====================================================================================
-- 2026-12-25: otp_codes.purpose menjadi VARCHAR, dan channel_target diperlebar.
--
-- 1. purpose (R2-BE-02). Enum dari 2026-12-24 tidak memuat 'verify_email' dan 'change_phone', padahal
--    kode menyimpannya. INSERT ditolak di mode strict (ERROR 1265): pendaftaran membuat akun lalu 500,
--    dan ganti nomor HP selalu 500. Nilai yang dipakai kode sekarang: register, forgot_password,
--    verify_email, change_phone, approval_step_up, login_mfa.
-- 2. channel_target (R2-BE-22, D16). Diperlebar ke 100 karena sekarang berisi APP_ID|tujuan
--    (otpChannelBinding() di helpers/otp.php). Nilai lama (nomor HP register) tidak berubah.
--
-- Hanya memperlebar/mengganti tipe kolom. Tidak mengubah baris data. Aman dijalankan ulang.
-- Cek sebelum dan sesudah:
--   SHOW COLUMNS FROM otp_codes LIKE 'purpose';        -- Type: varchar(32)
--   SHOW COLUMNS FROM otp_codes LIKE 'channel_target'; -- Type: varchar(100)
-- Jalankan di schema CORE (mis. movira_core / movira_core_dev). JANGAN dijalankan sebelum disetujui pemilik.
-- =====================================================================================
ALTER TABLE otp_codes
    MODIFY COLUMN purpose VARCHAR(32) NOT NULL,
    MODIFY COLUMN channel_target VARCHAR(100) NULL;
