-- =====================================================================================
-- Tambah purpose 'approval_step_up' ke otp_codes (schema CORE, mis. movira_core / movira_core_dev).
-- Kode approval OTP (helpers/approval_step_up.php, APPROVAL_OTP_PURPOSE) menyimpan purpose ini.
-- Tanpa nilai ini, INSERT di issueOtp gagal di mode strict, approve voucher/pembayaran menjadi 500.
-- Aman dijalankan ulang: kalau enum sudah memuat nilai ini, perintah tidak mengubah apa pun.
-- Tidak mengubah baris data yang ada (hanya memperluas enum).
-- =====================================================================================
ALTER TABLE otp_codes MODIFY COLUMN purpose
    ENUM('login','register','forgot_password','verify_contact','link_account','change_contact','approval_step_up') NOT NULL;
