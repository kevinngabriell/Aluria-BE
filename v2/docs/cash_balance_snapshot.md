# Snapshot saldo kas per bulan (R2-BE-94)

Tujuan: saldo "sampai sekarang" (kas di dashboard, saldo bank, kas di analitik overview) tidak lagi membaca seluruh riwayat buku kas setiap kali cache kosong.

Sumber kebenaran tetap `buildCashBookUnion()` (`helpers/cash_book.php`). Snapshot hanya turunannya.

Migrasi: `migrations/v2.0.0/2026-12-25_cash_balance_snapshot.sql`
Helper: `helpers/cash_balance_snapshot.php`
Pembangunan dan pemeriksaan: `scripts/rebuild_cash_balance.php`

## Tabel

| Tabel | Isi | Kunci |
|---|---|---|
| `cash_book_balance_state` | Perusahaan yang snapshot-nya sudah dibangun, dengan `built_at`. | `company_id` |
| `cash_book_row_ledger` | Kontribusi tiap baris buku kas yang sudah dibukukan: `source_kind` (`ft` voucher / `fp` pembayaran), rekening, bulan (tanggal 1), dan `amount` signed. Voucher transfer punya dua baris: `row_id` = id voucher (kaki keluar) dan id voucher + `:in` (kaki masuk di rekening tujuan). Dokumen voided punya baris pembalik (suffix `:v`). Baris dari jurnal (retur tunai, jurnal manual, revaluasi, pembalikan otomatis) memakai `row_id` = id baris jurnal, `source_kind` `ft`, dan disinkronkan dari `postGeneralJournalEntry`. | `row_id` |
| `cash_book_balance_monthly` | Jumlah kontribusi per (perusahaan, rekening, bulan). | `company_id, bank_account_id, period_month` |

Tipe dan collation mengikuti tabel sumber (`varchar(50)`, `utf8mb4_general_ci`).

Saldo "sampai sekarang" per rekening = `SUM(amount)` dari `cash_book_balance_monthly` untuk rekening itu. Tidak perlu membaca baris kas sama sekali.

## Invarian

Untuk perusahaan yang ada di `cash_book_balance_state`, setelah setiap transaksi yang sudah commit:

`cash_book_balance_monthly` per (rekening, bulan) = jumlah `signed_amount` `buildCashBookUnion()` per (rekening, bulan).

Ledger menyimpan kontribusi setiap baris, sehingga sinkron bisa mengurangi nilai lama sebelum menulis nilai baru.

## Sinkron satu baris

`cashBalanceSyncRow($conn, $company_id, $row_id)`, dipanggil **setelah** tulisan ke baris itu, di dalam transaksi yang sama:

1. Cek `cash_book_balance_state` dengan `FOR SHARE`. Kalau perusahaan belum dibangun, selesai (no-op).
2. Kunci baris sumber dengan `SELECT ... FOR UPDATE` (penulis kedua ke baris yang sama menunggu).
3. Ambil kontribusi tercatat dari `cash_book_row_ledger`. Kalau ada, kurangi dari `cash_book_balance_monthly` dan hapus ledger-nya.
4. Hitung kontribusi sekarang dengan `buildCashBookUnion(..., $row_id)`. Baris terhapus, berstatus selain `posted`, atau tanpa rekening menghasilkan nol.
5. Kalau ada, tulis ledger baru dan tambahkan ke `cash_book_balance_monthly`.

Idempoten: memanggil dua kali untuk baris yang sama tidak mengubah hasil (diuji).

`cashBalanceSyncTable($conn, $table, $company_id, $id)` adalah versi generik untuk titik yang menerima nama tabel (dual approval, void). Tabel selain `finance_transaction` dan `finance_payment` diabaikan.

## Titik invalidasi

Setiap titik di bawah ini sudah dipasang di kode.

| Titik | Berkas | Aksi |
|---|---|---|
| Buat voucher | `finance/finance-transaction/index.php` (`createFinanceTransaction`) | sinkron baris |
| Ubah voucher | `finance/finance-transaction/index.php` (`updateFinanceTransaction`, di dalam `withDocumentLock`) | sinkron baris |
| Hapus voucher | `finance/finance-transaction/index.php` (`deleteFinanceTransaction`) | sinkron baris |
| Buat pembayaran (tunggal) | `finance/finance-payment/index.php` (`createFinancePayment`) | sinkron baris |
| Buat pembayaran (batch) | `finance/finance-payment/index.php` (`createFinancePaymentBatch`) | sinkron baris per item |
| Ubah pembayaran | `finance/finance-payment/index.php` (`updateFinancePayment`) | sinkron baris |
| Hapus pembayaran | `finance/finance-payment/index.php` (`deleteFinancePayment`) | sinkron baris |
| Approval / reject (voucher dan pembayaran) | `helpers/dual_approval.php` (`applyDualApproval`, `rejectDualApproval`) | `cashBalanceSyncTable`. Approval terakhir mengubah status menjadi `posted`. |
| Void disetujui (voucher dan pembayaran) | `helpers/finance_void.php` (`approveFinanceVoid`) | `cashBalanceSyncTable`. Status menjadi `voided`. |
| Backfill kurs voucher | `scripts/backfill_voucher_journals.php` | sinkron baris setelah UPDATE kurs |
| Ubah rekening (mata uang) | `master/bank-account/index.php` (`updateBankAccount`) | rebuild perusahaan (kalau sudah dibangun) |
| Ubah nama mata uang | `master/currency/index.php` (`updateCurrency`) | rebuild semua perusahaan yang punya rekening dengan mata uang itu |
| Ubah tipe kategori | `master/finance-category/index.php` (`updateFinanceCategory`) | rebuild semua perusahaan yang punya voucher dengan kategori itu |

Titik yang **sengaja tidak** disinkronkan, karena tidak memengaruhi `buildCashBookUnion()`:

- Baris detail voucher (`finance_transaction_detail`). Union memakai `finance_transaction.amount`, bukan detail.
- Baris baseline pembayaran (`payment_date IS NULL`, tanpa rekening): `helpers/invoice_void.php` (`removeBaselinePayment`), `helpers/document_return.php` (`reduceInvoiceDue`), `helpers/finance_payment.php` (`seedFinancePaymentBaseline`). Union hanya membaca baris yang punya `bank_account_id`.
- `helpers/fx_revaluation.php`, `helpers/fx_subledger_revaluation.php`, `scripts/fx_journal_correction_apply.php`: hanya menulis jurnal dan tabel revaluasi, bukan `finance_transaction` atau `finance_payment`.
- Update status dokumen penjualan dan pembelian: tidak menyentuh tabel kas.

Kalau ada titik baru yang menulis `finance_transaction` atau `finance_payment` dan memengaruhi kolom yang dibaca union, tambahkan sinkron di sana, dan tambahkan baris di tabel ini.

## Pembacaan

Hanya perusahaan yang ada di `cash_book_balance_state` yang memakai snapshot. Yang lain tetap memakai union, jadi perilaku sebelum rebuild tidak berubah.

- `dashboard/index.php` (`computeCashPosition`): saldo semua rekening (`cashBalanceAccounts`).
- `analytics/overview.php` (`cash_position`): totalnya (`cashBalanceTotal`).

Keduanya menghitung saldo sampai hari ini: bulan-bulan sebelumnya dari snapshot, bulan berjalan dari union sampai tanggal itu. Transaksi bertanggal setelah hari ini tidak ikut.

Buku kas, arus kas, dan snapshot bulan berjalan (`buildBukuKasSnapshot`) tetap memakai union, karena sudah dibatasi periode (`buildCashBookUnion($company_id, $from, $to)`).

## Pembangunan dan pemeriksaan

```
php v2/scripts/rebuild_cash_balance.php                 # bangun semua perusahaan yang punya rekening
php v2/scripts/rebuild_cash_balance.php <company_id>    # bangun satu perusahaan
php v2/scripts/rebuild_cash_balance.php --check         # bandingkan snapshot dengan buku kas (tanpa menulis)
```

`--check` exit 1 kalau ada selisih, dan menampilkan sampai 50 selisih per perusahaan. Jadwalkan harian sebagai jaring pengaman untuk titik yang terlewat.

Rebuild satu perusahaan berjalan dalam satu transaksi. Ia mengunci baris state, menghapus ledger dan snapshot perusahaan itu, lalu mengisinya ulang dari `buildCashBookUnion()`.

## Urutan deploy

1. Terapkan migrasi `2026-12-25_cash_balance_snapshot.sql` (manual, sesuai kebiasaan migrasi di repo). Di awal, tabel kosong dan semua pembacaan tetap memakai union.
2. Deploy kode.
3. Jalankan `rebuild_cash_balance.php` saat tidak ada penulisan besar. Pembangunan awal tidak mengunci penulis, jadi lihat catatan di bawah.
4. Jalankan `rebuild_cash_balance.php --check`. Harus keluar 0.
5. Jadwalkan `--check` harian.

## Batasan yang diketahui

- **Pembangunan awal dan penulisan bersamaan.** Penulis yang commit saat rebuild pertama sedang berjalan bisa terlewat: sinkronnya dilewati karena state belum ada, dan rebuild tidak melihat barisnya. Solusinya: bangun saat sepi, lalu `--check`. Penulis setelah state ada selalu aman karena sinkron idempoten.
- **Rebuild dipicu oleh master.** Mengubah rekening, nama mata uang, atau tipe kategori membangun ulang seluruh perusahaan yang terpengaruh. Untuk data besar ini bisa lambat, dan sebaiknya dilakukan di luar jam sibuk. Mengubah tipe kategori jarang terjadi.
- **Kolom yang tidak dicakup.** Perubahan `finance_category.category_type` dan `currency.currency_name` ditangani lewat rebuild. Perubahan lain di luar daftar titik tidak tertangkap sampai `--check` berikutnya.
- **Saldo bulan lampau.** Snapshot menyimpan per bulan, jadi backdate ke bulan lampau tetap benar karena sinkron menghitung ulang baris itu di bulannya yang baru.

## Verifikasi yang sudah dilakukan

Dilakukan terhadap salinan tabel dari dev di schema uji `aluria_cashsnap_test` (schema dibuat sementara, lalu dihapus; `aluria_dev` tidak diubah):

- Rebuild awal sama dengan `buildCashBookUnion()` per (rekening, bulan).
- Sebelum dibangun, sinkron tidak menulis apa pun.
- 380 operasi acak yang meniru jalur tulis (rekening, tanggal, jumlah, status termasuk void, hapus dan pulihkan, insert, ganti kategori, rollback 47 kali). Setelah setiap operasi, snapshot sama dengan buku kas.
- Ganti mata uang rekening dan ganti tipe kategori, masing-masing diikuti rebuild, tetap sama.
- Saldo per rekening dari SQL snapshot sama dengan SQL union.
- Rebuild ulang identik dengan hasil sinkron bertahap.
- Sinkron ganda idempoten.

Belum dilakukan: menjalankan migrasi dan rebuild di `aluria_dev` atau prod, serta pengujian endpoint HTTP. Harness hanya memanggil helper dan SQL yang sama dengan endpoint, bukan endpoint itu sendiri.
