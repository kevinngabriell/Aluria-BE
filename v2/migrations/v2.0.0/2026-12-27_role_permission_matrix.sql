-- =====================================================================================
-- Matriks izin 8 role tenant untuk key yang benar-benar dicek backend dan frontend.
--
-- Masalah: rancangan akses per role sudah lengkap di key lama (sales.sppb.*, sales.do.*, purchase.gr.*,
-- keuangan.*, warehouse.in.*, ...), tetapi kode memeriksa key baru (<modul>.<aksi>, reports.*.view,
-- warehouse.stock.adjust). Key baru hampir semuanya hanya dipegang Business Owner, jadi role lain
-- mendapat 403. File ini memindahkan rancangan yang sama ke key baru.
--
-- Aturan:
--   - "Membuat" = view + create + update + revise. Hapus tidak ikut, kecuali draft PO untuk Admin Purchase
--     (sama dengan purchase.po_*.delete pada rancangan lama). sales_order.* sudah benar, tidak disentuh.
--   - "Menyetujui" = approve, ditambah notification.<modul>.approver supaya permintaan approval sampai ke WhatsApp.
--   - Business Owner tidak disentuh.
--   - Key platform.* tidak diberikan ke role mana pun (master global hanya superadmin).
--
-- Izin lihat yang dibutuhkan halaman (bukan bagian rancangan lama):
--   - Kepala Gudang, Gudang : purchase_order.view   (form penerimaan membaca PO)
--   - Finance               : sales_delivery.view   (form invoice membaca surat jalan)
--   - Accounting            : sales_sppb.view       (form profit membaca SPPB)
--   - Halaman stok membaca lot dan kartu stok sekaligus, jadi semua role yang boleh melihat stok
--     mendapat warehouse_lot.view dan warehouse_transaction.view.
--
-- Sengaja TIDAK diberikan:
--   - warehouse.stock.adjust ke Manager: key yang sama membuka penyesuaian stok dan persetujuan opname.
--   - finance_payment.view ke Admin Sales, Admin Purchase, Logistic, dan role gudang (K2): satu key membuka
--     pembayaran supplier dan penerimaan pelanggan sekaligus. Bagian 3 mencabut key keuangan.* lama dari
--     Admin Sales dan Admin Purchase, karena key itu hanya memunculkan menu Finance yang isinya 403.
--
-- Aman dijalankan ulang. Semua tabel ada di schema CORE (movira_core / movira_core_dev).
-- CATATAN: ganti nilai @app_id dengan APP_ID Aluria dari .env sebelum dijalankan.
-- Dev dan prod: dijalankan 2026-12-27 atas permintaan pemilik.
-- =====================================================================================

SET @app_id := 'APP_ID_ALURIA';

-- 1. Matriks: satu baris per role dan modul, aksi dipisah koma.
CREATE TEMPORARY TABLE tmp_role_module (role_name VARCHAR(100), module_key VARCHAR(60), actions VARCHAR(120));
INSERT INTO tmp_role_module (role_name, module_key, actions) VALUES
 ('Manager',        'sales_sppb',            'view,create,update,revise,approve'),
 ('Manager',        'sales_profit',          'view,create,update,revise,approve'),
 ('Manager',        'sales_delivery',        'view,create,update,revise,approve'),
 ('Manager',        'sales_invoice',         'view,create,update,revise,approve'),
 ('Manager',        'purchase_order',        'view'),
 ('Manager',        'purchase_receive',      'view'),
 ('Manager',        'purchase_invoice',      'view'),
 ('Manager',        'warehouse_lot',         'view'),
 ('Manager',        'warehouse_transaction', 'view'),
 ('Manager',        'reorder_point',         'view,create,update'),

 ('Finance',        'sales_delivery',        'view'),
 ('Finance',        'sales_invoice',         'view,create,update,revise'),
 ('Finance',        'purchase_order',        'view'),
 ('Finance',        'purchase_receive',      'view'),
 ('Finance',        'purchase_invoice',      'view,create,update,revise'),
 ('Finance',        'finance_transaction',   'view,create,update'),
 ('Finance',        'finance_payment',       'view,create,update'),

 ('Accounting',     'sales_sppb',            'view'),
 ('Accounting',     'sales_profit',          'view,create,update,revise'),
 ('Accounting',     'sales_invoice',         'view'),
 ('Accounting',     'purchase_order',        'view'),
 ('Accounting',     'purchase_receive',      'view'),
 ('Accounting',     'purchase_invoice',      'view'),
 ('Accounting',     'warehouse_lot',         'view'),
 ('Accounting',     'warehouse_transaction', 'view'),
 ('Accounting',     'finance_transaction',   'view,create,update'),
 ('Accounting',     'finance_payment',       'view,create,update'),

 ('Admin Sales',    'sales_sppb',            'view,create,update,revise'),
 ('Admin Sales',    'sales_profit',          'view,create,update,revise'),
 ('Admin Sales',    'sales_delivery',        'view,create,update,revise'),
 ('Admin Sales',    'sales_invoice',         'view,create,update,revise'),
 ('Admin Sales',    'warehouse_lot',         'view'),
 ('Admin Sales',    'warehouse_transaction', 'view'),

 ('Admin Purchase', 'purchase_order',        'view,create,update,revise,delete'),
 ('Admin Purchase', 'purchase_receive',      'view'),
 ('Admin Purchase', 'purchase_invoice',      'view,create,update,revise'),
 ('Admin Purchase', 'warehouse_lot',         'view'),
 ('Admin Purchase', 'warehouse_transaction', 'view'),
 ('Admin Purchase', 'reorder_point',         'view,create,update'),

 ('Logistic',       'sales_sppb',            'view,create,update,revise'),
 ('Logistic',       'sales_delivery',        'view,create,update,revise'),
 ('Logistic',       'purchase_order',        'view'),
 ('Logistic',       'purchase_receive',      'view'),
 ('Logistic',       'warehouse_lot',         'view'),
 ('Logistic',       'warehouse_transaction', 'view'),

 ('Kepala Gudang',  'sales_sppb',            'view'),
 ('Kepala Gudang',  'sales_delivery',        'view'),
 ('Kepala Gudang',  'purchase_order',        'view'),
 ('Kepala Gudang',  'purchase_receive',      'view,create,update,revise'),
 ('Kepala Gudang',  'warehouse_lot',         'view'),
 ('Kepala Gudang',  'warehouse_transaction', 'view,create,update'),
 ('Kepala Gudang',  'reorder_point',         'view,create,update'),

 ('Gudang',         'sales_sppb',            'view'),
 ('Gudang',         'sales_delivery',        'view'),
 ('Gudang',         'purchase_order',        'view'),
 ('Gudang',         'purchase_receive',      'view,create,update,revise'),
 ('Gudang',         'warehouse_lot',         'view'),
 ('Gudang',         'warehouse_transaction', 'view,create,update');

-- 2. Key yang tidak mengikuti pola <modul>.<aksi>.
CREATE TEMPORARY TABLE tmp_role_key (role_name VARCHAR(100), permission_key VARCHAR(100));
INSERT INTO tmp_role_key (role_name, permission_key) VALUES
 ('Manager',       'notification.sales_sppb.approver'),
 ('Manager',       'notification.sales_profit.approver'),
 ('Manager',       'notification.sales_delivery.approver'),
 ('Manager',       'notification.sales_invoice.approver'),
 ('Finance',       'reports.cash_book.view'),
 ('Finance',       'reports.general_ledger.view'),
 ('Finance',       'reports.ar_ap_report.view'),
 ('Accounting',    'reports.cash_book.view'),
 ('Accounting',    'reports.general_ledger.view'),
 ('Accounting',    'reports.ar_ap_report.view'),
 ('Accounting',    'reports.profit_loss.view'),
 ('Accounting',    'reports.balance_sheet.view'),
 ('Accounting',    'reports.cogs_report.view'),
 ('Accounting',    'reports.sales_report.view'),
 ('Kepala Gudang', 'warehouse.stock.adjust');

INSERT INTO tmp_role_key (role_name, permission_key)
SELECT m.role_name, p.permission_key
FROM tmp_role_module m
JOIN app_permission p
  ON p.app_id = @app_id
 AND SUBSTRING_INDEX(p.permission_key, '.', 1) = m.module_key
 AND FIND_IN_SET(SUBSTRING_INDEX(p.permission_key, '.', -1), m.actions) > 0;

START TRANSACTION;

INSERT INTO app_role_permission (app_role_id, permission_id)
SELECT DISTINCT r.app_role_id, p.permission_id
FROM tmp_role_key k
JOIN app_role r       ON r.app_id = @app_id AND r.role_name = k.role_name
JOIN app_permission p ON p.app_id = @app_id AND p.permission_key = k.permission_key
WHERE NOT EXISTS (
  SELECT 1 FROM app_role_permission x WHERE x.app_role_id = r.app_role_id AND x.permission_id = p.permission_id
);

-- 3. Cabut key keuangan lama yang hanya memunculkan menu Finance.
DELETE rp FROM app_role_permission rp
JOIN app_role r       ON r.app_role_id = rp.app_role_id AND r.app_id = @app_id
JOIN app_permission p ON p.permission_id = rp.permission_id AND p.app_id = @app_id
WHERE (r.role_name = 'Admin Sales'    AND p.permission_key IN ('keuangan.ar.view', 'keuangan.ar_outstanding.view'))
   OR (r.role_name = 'Admin Purchase' AND p.permission_key IN ('keuangan.ap.view', 'keuangan.ap_outstanding.view'));

COMMIT;

DROP TEMPORARY TABLE tmp_role_key;
DROP TEMPORARY TABLE tmp_role_module;

-- 4. Verifikasi: jumlah key per role untuk modul di atas.
SELECT r.role_name, SUBSTRING_INDEX(p.permission_key, '.', 1) AS module_key,
       GROUP_CONCAT(SUBSTRING_INDEX(p.permission_key, '.', -1) ORDER BY p.permission_key) AS actions
FROM app_role r
JOIN app_role_permission rp ON rp.app_role_id = r.app_role_id
JOIN app_permission p       ON p.permission_id = rp.permission_id AND p.app_id = @app_id
WHERE r.app_id = @app_id AND r.role_name <> 'Business Owner'
  AND SUBSTRING_INDEX(p.permission_key, '.', 1) IN
      ('sales_order', 'sales_sppb', 'sales_profit', 'sales_delivery', 'sales_invoice', 'purchase_order',
       'purchase_receive', 'purchase_invoice', 'finance_transaction', 'finance_payment',
       'warehouse_lot', 'warehouse_transaction', 'reorder_point')
GROUP BY r.role_name, module_key
ORDER BY r.role_name, module_key;
