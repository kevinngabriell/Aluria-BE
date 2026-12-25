-- =====================================================================================
-- R2-BE-24 / D2 / K2: kunci <modul>.view untuk GET modul gudang, sales, dan purchase. Staf gudang
-- boleh melihat unit_cost, tetapi TIDAK boleh melihat pembayaran (finance_payment.view dicabut dari gudang).
--
-- Dipakai oleh: helpers/permission.php requireModuleView() dan lookup/index.php.
--   GET modul gudang : warehouse_transaction.view, warehouse_lot.view, reorder_point.view
--   GET modul sales  : sales_order.view, sales_invoice.view, sales_delivery.view, sales_sppb.view,
--                      sales_return.view, sales_profit.view
--   GET modul purchase: purchase_order.view, purchase_receive.view, purchase_invoice.view, purchase_return.view
--   finance_payment.view: TIDAK diberikan ke role gudang (K2). Key ini sudah ada sejak v80. File ini
--                      mencabutnya dari role gudang yang tidak punya izin keuangan (lihat bagian 5).
-- Daftar lengkap: docs/PERMISSION_RULES.md.
--
-- Aturan grant (sama dengan v80):
--   - Business Owner mendapat semua key baru.
--   - Role yang sudah memegang key tulis (create/update/delete/approve) dari sumber yang ditentukan di
--     tmp_view_map mendapat key view itu. Tanpa grant ini role tersebut kehilangan akses baca.
--   - unit_cost (warehouse_lot) boleh dilihat semua role yang punya warehouse_lot.view (keputusan D2).
--
-- Aman dijalankan ulang: anti-join pada app_id + permission_key, dan INSERT hanya menambah baris.
-- Bagian 5 (cabut) hanya menghapus baris finance_payment.view dari role gudang tanpa izin keuangan.
-- Semua baris ada di CORE_SCHEMA (movira_core / movira_core_dev).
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
 ('sales_order.view',           'Sales',     'View Sales Order'),
 ('sales_invoice.view',         'Sales',     'View Sales Invoice'),
 ('sales_delivery.view',        'Sales',     'View Sales Delivery'),
 ('sales_sppb.view',            'Sales',     'View Sales SPPB'),
 ('sales_return.view',          'Sales',     'View Sales Return'),
 ('sales_profit.view',          'Sales',     'View Sales Profit'),
 ('purchase_order.view',        'Purchase',  'View Purchase Order'),
 ('purchase_receive.view',      'Purchase',  'View Purchase Receive'),
 ('purchase_invoice.view',      'Purchase',  'View Purchase Invoice'),
 ('purchase_return.view',       'Purchase',  'View Purchase Return');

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
 ('sales_order.view',           'sales_order'),
 ('sales_invoice.view',         'sales_invoice'),
 ('sales_delivery.view',        'sales_delivery'),
 ('sales_sppb.view',            'sales_sppb'),
 ('sales_return.view',          'sales_return'),
 ('sales_profit.view',          'sales_profit'),
 ('purchase_order.view',        'purchase_order'),
 ('purchase_receive.view',      'purchase_receive'),
 ('purchase_invoice.view',      'purchase_invoice'),
 ('purchase_return.view',       'purchase_return'),
 ('purchase_order.view',        'purchase_receive'),
 ('purchase_order.view',        'purchase_invoice');
-- Catatan: finance_payment.view TIDAK ada di peta ini. Role gudang tidak menerimanya (K2).
-- purchase_order.view ikut diberikan ke role yang menulis penerimaan/faktur pembelian, karena
-- staf gudang dan admin pembelian membutuhkan PO untuk mencocokkan barang (unit_cost boleh dilihat).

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

-- 4b. Hapus finance_payment.view dari role gudang (K2). Role gudang = role yang memegang key tulis
--     warehouse_*. Role yang juga memegang key keuangan tulis (finance_payment.* / finance_transaction.*)
--     tidak disentuh, karena izin itu memang untuk tugas keuangannya. Aman dijalankan ulang.
-- Role gudang dan role keuangan dipisah dulu ke tabel sementara, supaya DELETE tidak membaca tabel yang sama.
CREATE TEMPORARY TABLE tmp_revoke_view_role AS
SELECT DISTINCT wr.app_role_id
FROM app_role_permission wr
JOIN app_permission wq ON wq.permission_id = wr.permission_id AND wq.app_id = @app_id
WHERE SUBSTRING_INDEX(wq.permission_key, '.', 1) IN ('warehouse_transaction', 'warehouse_lot')
  AND SUBSTRING_INDEX(wq.permission_key, '.', -1) IN ('create', 'update', 'delete', 'approve')
  AND wr.app_role_id NOT IN (
    SELECT fr.app_role_id
    FROM app_role_permission fr
    JOIN app_permission fq ON fq.permission_id = fr.permission_id
    WHERE fq.app_id = @app_id
      AND fq.permission_key IN ('finance_payment.create', 'finance_payment.update', 'finance_payment.delete', 'finance_payment.approve',
                                'finance_transaction.create', 'finance_transaction.update', 'finance_transaction.delete')
  );

DELETE FROM app_role_permission
WHERE permission_id IN (SELECT p.permission_id FROM app_permission p
                        WHERE p.app_id = @app_id AND p.permission_key = 'finance_payment.view')
  AND app_role_id IN (SELECT t.app_role_id FROM tmp_revoke_view_role t);

DROP TEMPORARY TABLE tmp_revoke_view_role;

-- 5. Verifikasi (jalankan manual setelah migrasi; hasil diharapkan: setiap key punya >= 1 role, dan
--    tidak ada role gudang yang punya finance_payment.view tanpa izin keuangan tulis)
SELECT p.permission_key, COUNT(rp.app_role_id) AS roles
FROM app_permission p
LEFT JOIN app_role_permission rp ON rp.permission_id = p.permission_id
WHERE p.app_id = @app_id
  AND p.permission_key IN ('warehouse_transaction.view', 'warehouse_lot.view', 'reorder_point.view',
                           'sales_order.view', 'sales_invoice.view', 'sales_delivery.view', 'sales_sppb.view',
                           'sales_return.view', 'sales_profit.view', 'purchase_order.view', 'purchase_receive.view',
                           'purchase_invoice.view', 'purchase_return.view', 'finance_payment.view')
GROUP BY p.permission_key;
