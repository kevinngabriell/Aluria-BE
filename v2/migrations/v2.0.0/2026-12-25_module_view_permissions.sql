-- =====================================================================================
-- R2-BE-24 / D2: kunci <modul>.view untuk modul gudang dan Sales Profit, plus izin baca
-- pembayaran untuk staf gudang (keputusan pemilik: staf gudang boleh melihat pembayaran dan unit_cost).
--
-- Dipakai oleh: helpers/permission.php requireModuleView() dan lookup/index.php.
--   warehouse_transaction.view, warehouse_lot.view, reorder_point.view  (GET di warehouse/*)
--   finance_payment.view                                                (GET di finance-payment, sudah ada sejak v80)
--   sales_profit.view                                                   (disiapkan untuk GET Sales Profit)
-- Daftar lengkap: docs/PERMISSION_RULES.md.
--
-- Aturan grant (sama dengan v80):
--   - Business Owner mendapat semua key baru.
--   - Role yang sudah memegang key tulis (create/update/delete/approve) dari sumber yang ditentukan di
--     tmp_view_map mendapat key view itu. Tanpa grant ini role tersebut kehilangan akses baca.
--   - Staf gudang (role yang memegang key tulis warehouse_*) mendapat finance_payment.view.
--
-- Aman dijalankan ulang: anti-join pada app_id + permission_key, dan INSERT hanya menambah baris.
-- Tidak mengubah baris yang sudah ada. Semua baris ada di CORE_SCHEMA (movira_core / movira_core_dev).
--
-- CATATAN: ganti nilai @app_id dengan APP_ID Aluria dari .env sebelum dijalankan.
-- JANGAN dijalankan sebelum pemilik memberi instruksi migrasi (D11). File ini hanya ditulis.
-- =====================================================================================

SET @app_id := 'APP_ID_ALURIA';

-- 1. Katalog key
CREATE TEMPORARY TABLE tmp_module_view (permission_key VARCHAR(100), module VARCHAR(60), label VARCHAR(150));
INSERT INTO tmp_module_view (permission_key, module, label) VALUES
 ('warehouse_transaction.view', 'Warehouse', 'View Warehouse Transaction'),
 ('warehouse_lot.view',         'Warehouse', 'View Warehouse Lot (incl. unit cost)'),
 ('reorder_point.view',         'Warehouse', 'View Reorder Point'),
 ('sales_profit.view',          'Sales',     'View Sales Profit');

INSERT INTO app_permission (permission_id, app_id, permission_key, module, label, description)
SELECT UUID(), @app_id, n.permission_key, n.module, n.label, ''
FROM tmp_module_view n
WHERE NOT EXISTS (
  SELECT 1 FROM app_permission p WHERE p.app_id = @app_id AND p.permission_key = n.permission_key
);

-- 2. Peta sumber grant: key view <- prefix modul yang memegang key tulis
CREATE TEMPORARY TABLE tmp_view_map (view_key VARCHAR(100), source_prefix VARCHAR(60));
INSERT INTO tmp_view_map (view_key, source_prefix) VALUES
 ('warehouse_transaction.view', 'warehouse_transaction'),
 ('warehouse_transaction.view', 'warehouse_lot'),
 ('warehouse_lot.view',         'warehouse_lot'),
 ('warehouse_lot.view',         'warehouse_transaction'),
 ('reorder_point.view',         'reorder_point'),
 ('reorder_point.view',         'warehouse_transaction'),
 ('sales_profit.view',          'sales_profit'),
 ('finance_payment.view',       'warehouse_transaction'),
 ('finance_payment.view',       'warehouse_lot');

-- 3. Grant
-- a. Business Owner mendapat semua key baru.
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM app_role r
JOIN tmp_module_view n ON 1 = 1
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = n.permission_key
WHERE r.app_id = @app_id AND r.role_name = 'Business Owner'
  AND NOT EXISTS (
    SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
  );

-- b. Role yang memegang key tulis dari sumber yang dipetakan.
INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM app_role r
JOIN tmp_view_map m ON 1 = 1
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = m.view_key
WHERE r.app_id = @app_id
  AND EXISTS (
    SELECT 1 FROM app_role_permission rp
    JOIN app_permission q ON q.permission_id = rp.permission_id
    WHERE rp.app_role_id = r.app_role_id
      AND SUBSTRING_INDEX(q.permission_key, '.', 1) = m.source_prefix
      AND SUBSTRING_INDEX(q.permission_key, '.', -1) IN ('create', 'update', 'delete', 'approve')
  )
  AND NOT EXISTS (
    SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
  );

DROP TEMPORARY TABLE tmp_view_map;
DROP TEMPORARY TABLE tmp_module_view;

-- 4. Verifikasi (jalankan manual setelah migrasi; hasil diharapkan: setiap key punya >= 1 role)
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = @app_id
  AND p.permission_key IN ('warehouse_transaction.view', 'warehouse_lot.view', 'reorder_point.view',
                           'sales_profit.view', 'finance_payment.view')
GROUP BY p.permission_key;
