-- =====================================================================================
-- R2-BE-123: key izin sales order diganti dari sales.so.* ke sales_order.* (pola <modul>.<aksi>,
-- sama dengan sales_delivery.*).
--
-- Dev sudah punya key sales_order.* (dengan grant sendiri) sebelum migrasi ini, jadi UPDATE nama
-- saja akan bentrok di uq_app_permission_key. Karena itu migrasi ini:
--   a. Untuk key yang sudah ada tandingannya (approve, create, delete, update, view): grant dari
--      sales.so.X ditambahkan ke sales_order.X (union, tanpa menghapus grant yang sudah ada), lalu
--      key sales.so.X dihapus.
--   b. Untuk key yang belum ada tandingannya (export, reject, revise): key di-rename.
--
-- Tabel app_permission dan app_role_permission ada di schema CORE. Jalankan dengan koneksi
-- ke schema CORE (mis. movira_core), BUKAN schema APP.
--
-- URUTAN RILIS: jalankan BERSAMA deploy BE dan FE. Kode baru memeriksa sales_order.*.
-- Aman dijalankan ulang: langkah (a) dan (b) hanya mengenai baris sales.so.*.
-- CATATAN: ganti nilai @app_id dengan APP_ID Aluria dari .env sebelum dijalankan.
-- Dev sudah dijalankan pada 2026-12-26 (lihat catatan di CODE_REVIEW). Prod: menunggu instruksi (D11).
-- =====================================================================================

SET @app_id := 'APP_ID_ALURIA';

START TRANSACTION;

-- a. Gabungkan grant ke key sales_order.* yang sudah ada, lalu hapus key sales.so.* yang sama.
INSERT IGNORE INTO app_role_permission (app_role_id, permission_id, created_at)
SELECT rp.app_role_id, tgt.permission_id, NOW()
FROM app_permission src
JOIN app_role_permission rp ON rp.permission_id = src.permission_id
JOIN app_permission tgt
  ON tgt.app_id = src.app_id
 AND tgt.permission_key = CONCAT('sales_order.', SUBSTRING(src.permission_key, CHAR_LENGTH('sales.so.') + 1))
WHERE src.app_id = @app_id AND src.permission_key LIKE 'sales.so.%';

DELETE rp FROM app_role_permission rp
JOIN app_permission src ON src.permission_id = rp.permission_id
JOIN app_permission tgt
  ON tgt.app_id = src.app_id
 AND tgt.permission_key = CONCAT('sales_order.', SUBSTRING(src.permission_key, CHAR_LENGTH('sales.so.') + 1))
WHERE src.app_id = @app_id AND src.permission_key LIKE 'sales.so.%';

DELETE src FROM app_permission src
JOIN app_permission tgt
  ON tgt.app_id = src.app_id
 AND tgt.permission_key = CONCAT('sales_order.', SUBSTRING(src.permission_key, CHAR_LENGTH('sales.so.') + 1))
WHERE src.app_id = @app_id AND src.permission_key LIKE 'sales.so.%';

-- b. Rename sisanya (tidak ada tandingan sales_order.*).
UPDATE app_permission
SET permission_key = CONCAT('sales_order.', SUBSTRING(permission_key, CHAR_LENGTH('sales.so.') + 1))
WHERE app_id = @app_id AND permission_key LIKE 'sales.so.%';

COMMIT;

-- Verifikasi (manual): tidak boleh ada baris sales.so.*.
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = @app_id AND p.permission_key LIKE 'sales_order.%'
GROUP BY p.permission_key;
