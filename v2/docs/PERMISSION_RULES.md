# Aturan Izin (BE sebagai acuan)

> Status: 2026-12-26. Bagian dari perbaikan CODE_REVIEW_2026-12-25 (R2-BE-24, R2-BE-25, R2-BE-27, R2-BE-37/38/41/50, R2-BE-56/57/62/104/105/107/109/112/113, R2-BE-123).
> Keputusan D9: backend adalah acuan. Frontend mengikuti dokumen ini dan kode BE, bukan sebaliknya.
> Daftar key umum (katalog, role yang memegangnya) tetap di [PERMISSION_KEYS_REFERENCE.md](PERMISSION_KEYS_REFERENCE.md). Dokumen ini menambah aturan per endpoint.

## 1. Prinsip

1. Setiap gate memeriksa key (`userHasPermission`), bukan nama role.
2. GET modul transaksi butuh `<modul>.view`. Tulisan (POST/PUT/DELETE) butuh `<modul>.create|update|delete`. Approve dan reject butuh `<modul>.approve`. Revise butuh `<modul>.revise` (lihat bagian 6). Pola penamaan key ada di bagian 11.
3. Pemisahan tugas (maker-checker): pembuat dokumen dan orang yang terakhir mengubah isinya tidak boleh menyetujui dokumen itu.
4. Kolom sensitif dikirim hanya ke pemanggil yang berhak (lihat bagian 5).
5. Langganan habis: setelah masa tenggang, perusahaan hanya bisa membaca (lihat bagian 7).

## 2. Modul transaksi: GET dan tulis

Helper: `requireModuleView()` dan `requireModuleWrite()` di `helpers/permission.php`.

| Modul | Endpoint (prefix `/v2`) | GET | POST | PUT | DELETE | Approve/reject/revise |
|---|---|---|---|---|---|---|
| Finance transaksi | `/finance-transaction` | `finance_transaction.view` | `.create` | `.update` | `.delete` | `keuangan.approve_owner` + `keuangan.approve_treasury` (dual) |
| Finance pembayaran | `/finance-payment` | `finance_payment.view` | `.create` | `.update` | `.delete` | dual approval (sama) |
| Jurnal umum | `/general-journal` | `general_journal.view` | (usulan) `general_journal.request` | - | - | `general_journal.approve_manual` |
| Lot gudang | `/warehouse-lot` | `warehouse_lot.view` | `warehouse_lot.create` | `.update` | `.delete` | - |
| Transaksi gudang | `/warehouse-transaction` | `warehouse_transaction.view` | `.create` | `.update` | `.delete` | - |
| Titik pesan ulang | `/reorder-point` | `reorder_point.view` | `.create` | `.update` | `.delete` | - |
| Ringkasan gudang | `/warehouse-summary` | `warehouse.stock.view` | - | - | - | - |
| Laporan stok | `/stock-report` | salah satu `warehouse.stock.view`, `warehouse.report_weekly.view`, `warehouse.report_movement.view` | - | - | - | - |

Catatan:
- Migrasi `2026-12-25_module_view_permissions.sql` menambah `warehouse_transaction.view`, `warehouse_lot.view`, `reorder_point.view`, `sales_profit.view`, dan memberi `finance_payment.view` ke role gudang (keputusan pemilik D2).
- Pembatasan GET belum diterapkan pada modul sales dan purchase. Itu urusan modul masing-masing dengan pola yang sama (`requireModuleView`).
- Keputusan pemilik (D2): `unit_cost` boleh dilihat semua user yang punya `warehouse_lot.view` atau `purchase_order.view`. Staf gudang boleh melihat pembayaran (`finance_payment.view`). Hanya pembuatan dan perubahan yang dibatasi ke role gudang dan owner.
- Risiko pemisahan tugas: staf gudang yang bisa membaca pembayaran dan harga beli sekaligus memegang tulis stok bisa melihat selisih yang akan ia catat. Pertimbangkan key terpisah bila kebijakan berubah.

## 3. Karyawan (`/v2/hr/employee`)

| Aksi | Method dan path | Key | Aturan tambahan |
|---|---|---|---|
| Daftar dan detail | GET `/hr/employee`, GET `/hr/employee/{id}` | `hr.employee.view` | |
| Setujui pendaftar | PATCH `/hr/employee/{id}/approve` | `settings.users.set_status` | hanya status `pending`; batas paket (lihat bagian 8) |
| Tolak pendaftar | PATCH `/hr/employee/{id}/reject` | `settings.users.set_status` | hanya status `pending` |
| Suspend | PATCH `/hr/employee/{id}/suspend` | `settings.users.set_status` | status harus `verified`. Tidak boleh untuk diri sendiri. Owner terakhir tidak boleh disuspend. |
| Aktifkan kembali | PATCH `/hr/employee/{id}/activate` | `settings.users.set_status` | status harus `suspended` |
| Ganti role | PATCH `/hr/employee/{id}/role`, body `{ "app_role_id": "..." }` | `settings.users.assign_role` | status `verified` atau `suspended`. Tidak boleh untuk diri sendiri. Role Business Owner hanya bisa diberikan oleh Business Owner. Owner terakhir tidak boleh dipindah role. |

Efek suspend, aktifkan kembali, dan ganti role: `token_version` naik dan semua `app_session` milik user itu dicabut, dalam satu transaksi. Respons dan audit log (`employee`) mencatat nilai lama dan baru.

## 4. Master data (`/v2/master/*`)

| Aksi | Key |
|---|---|
| GET list dan detail | `master.<entitas>.view` |
| POST | `master.<entitas>.create` (atau `.manage` untuk master yang belum dipecah) |
| PUT | `master.<entitas>.update` |
| DELETE | `master.<entitas>.delete` |
| Pulihkan (`POST /{id}/restore`) | `master.<entitas>.update` |
| Import CSV (`POST /import`) | `master.<entitas>.create` |

Aturan tambahan:
- Hapus ditolak 409 bila entitas masih dirujuk dokumen: customer, supplier, product (dan mata uang, satuan, lokasi gudang). Daftar rujukan ada di `masterReferenceBlockers()` (`helpers/master_usage.php`).
- Import: pemisah kolom dideteksi otomatis (koma, titik koma, atau tab). Kode ganda ditolak (`product_code`), baik di file maupun di master aktif. Semua baris harus valid untuk commit.
- Panjang teks dicek dengan `masterTextLimits()` pada create dan update.

## 5. Lookup (`/v2/lookup/{entitas}`)

Tanpa izin khusus untuk daftar dan detail dasar. Kolom sensitif disembunyikan bila pemanggil tidak punya izin:

| Entitas | Kolom | Izin yang membuka |
|---|---|---|
| customer | `credit_limit` | `master.customer.view`, `sales_order.create` |
| supplier | `supplier_bank_information` | `master.supplier.view`, `finance_payment.view`, `purchase_order.create` |
| bank-account | `bank_number` | `master.bank_account.view`, `finance_payment.view`, `finance_transaction.view` |

Saldo (`outstanding_amount`, `payable_amount`, `has_*`) hanya dikirim bila:
- query berisi `with_balance=1` atau `sort=outstanding`, dan
- pemanggil punya `finance_payment.view` atau `finance_transaction.view`.

Tanpa salah satu syarat itu, field saldo tidak ada di respons. Saldo dihitung untuk pihak di halaman itu saja. `sort=outstanding` menghitung untuk semua pihak (lebih berat).

## 6. Approve, reject, dan revise dokumen

- `transitionDocumentStatus()` dan `withDocumentLock()` (`helpers/document_state.php`):
  - approve ditolak 403 bila penyetuju = `created_by` (maker), atau penyetuju = `updated_by` (orang yang terakhir mengubah isi atau merevisi dokumen).
  - Baris dokumen dikunci dengan `FOR UPDATE OF <dokumen>`. Baris status global tidak ikut terkunci.
- Revise memakai key `<modul>.revise`, terpisah dari `<modul>.approve` (migrasi `2026-12-25_revise_permission_keys.sql`, R2-BE-27). Role yang sudah punya approve mendapat revise saat migrasi, dan admin bisa mencabutnya. Pencatatan nilai per item belum ada.
- Audit ditulis di dalam transaksi yang sama dengan perubahan datanya (bagian 11). Notifikasi tetap dikirim setelah commit.
- Pencocokan induk-anak (`helpers/document_links.php`) memakai `product_id` bila ada, dan nama produk yang dinormalisasi bila tidak. Status induk dicek dengan `status_code` (bukan label).
- Halaman approval dari tautan WhatsApp (`notification/approvals.php`, respons `GET` token) menampilkan pihak, jumlah item, total baris (SO: qty x harga satuan, sebelum pajak; PO: kolom total), dan 5 item pertama. Teks pesan WhatsApp belum berubah.

## 7. Langganan dan akses baca-saja

- `app_company.expired_at` adalah tanggal berakhir (akhir trial atau periode bayar).
- `subscriptionAccessMode()` (`helpers/subscription.php`) menghasilkan `full`, `grace`, atau `read_only`.
  - `full`: sampai tanggal berakhir, atau bila `expired_at` kosong.
  - `grace`: 7 hari (`SUBSCRIPTION_GRACE_DAYS`) setelah berakhir. Akses penuh, UI sebaiknya memberi peringatan.
  - `read_only`: setelah itu. Di `requireAuth()`, semua method selain GET, HEAD, dan OPTIONS ditolak 403 dengan `error_code` `SUB_READ_ONLY`, kecuali modul `subscription` dan `auth`.
- Login tidak ditolak karena langganan habis. Respons login memuat `company.subscription_access`.
- Transfer bank berlaku 7 hari (`SUBSCRIPTION_PAYMENT_EXPIRES_IN_DAYS`). Setelah itu status `expired`. Konfirmasi status `expired` hanya lewat CLI dan wajib `--note`.

## 8. Batas pengguna per paket (TBD)

- Konfigurasi di `helpers/plan_limits.php`: `PLAN_USER_LIMIT_DEFAULT` dan `PLAN_USER_LIMITS` (service_id paket => jumlah pengguna `verified`).
- Angka paket belum ditetapkan pemilik, jadi nilainya TBD dan batas belum berlaku (`null`).
- Dicek saat menyetujui karyawan (`approve`), di dalam transaksi yang sama. Melewati batas: 409.

## 9. Operasi CLI langganan

`subscription/manual_reconcile.php` (CLI saja):
- `--list-pending`: daftar pembayaran `pending` dan `expired`.
- `--payment-id=... --resolution=completed|failed|expired --by=... [--note=...] [--yes]`: menampilkan rincian dan meminta ketikan `ya` (kecuali `--yes`). Owner menerima email setelah aktivasi.
- `expired` hanya bisa `completed`, dengan `--note` wajib.

## 10. Yang belum ada

- Key view untuk GET modul sales dan purchase (`sales_*.view` sudah ada sebagai key pencarian, belum menggate GET).
- Pembatasan percobaan daftar ulang trial per nomor HP atau NPWP.

## 11. Penamaan key dan audit (R2-BE-123)

### 11.1 Pola key

- Key modul transaksi: `<modul>.<aksi>`. `<modul>` adalah nama modul dalam snake_case, sama dengan nama tabel dokumennya (`sales_delivery`, `purchase_order`). `<aksi>` salah satu dari `view`, `create`, `update`, `delete`, `approve`, `revise`, `void`, `close`. Contoh: `sales_delivery.approve`.
- Key master, laporan, dan pengaturan mengikuti pola yang sudah ada: `master.<entitas>.<aksi>` (bagian 4), `reports.<laporan>.view`, `warehouse.<...>.view`, `dashboard.<...>.view`, dan `notification.<...>`.
- Modul sales order memakai `sales_order.view`, `sales_order.approve`, dan `sales_order.revise`. Sebelumnya `sales.so.*`; penggantian dilakukan di `migrations/v2.0.0/2026-12-26_sales_order_permission_keys.sql` (R2-BE-123). Migrasi itu harus jalan bersama deploy BE dan FE.

### 11.2 Audit

- Baris `audit_log` ditulis di dalam transaksi yang sama dengan perubahan datanya.
  - `transitionDocumentStatus()`: pakai hook `post`. Hook ini berjalan sebelum commit.
  - `withDocumentLock()`: tulis di dalam callback `mutate`.
- Notifikasi (`notify()`) dan pesan keluar lainnya tetap di `after` atau `after_commit`, yaitu setelah commit. Pesan tidak boleh terkirim untuk transaksi yang gagal.
- Tidak ada audit yang ditulis di `after` atau `after_commit`. Periksa dengan mencari `insertAuditLog` di dalam closure tersebut sebelum menambah modul baru.
- Sudah mengikuti aturan ini: sales order (approve, reject, revise, close), sales delivery (approve, reject, revise, void), sales invoice (reject, revise, void), sales SPPB (approve, reject, revise), sales profit (approve, reject, revise), purchase order (approve, reject, revise, close), purchase receive (reject, revise, void), purchase invoice (approve, reject, revise, void), dan `helpers/document_return.php` (approve, delete).
