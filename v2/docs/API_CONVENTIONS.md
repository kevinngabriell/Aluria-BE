# Konvensi API (v2)

Aturan kecil supaya semua modul memberi respons yang sama. Tindak lanjut BE-TRX-28 di
`CODE_REVIEW_2026-12-22.md`. Kalau ada modul yang menyimpang, perbaiki modulnya, bukan
konvensinya.

## Kode HTTP

| Kode | Dipakai untuk |
|------|----------------|
| 400  | Input tidak valid: field wajib kosong, format salah, nilai di luar pilihan |
| 404  | Data tidak ditemukan, atau milik company lain (`isTenantRefValid`) |
| 409  | Konflik state atau aturan bisnis yang bergantung pada state: status tidak sesuai, sudah di-approve/diposting, stok tidak cukup |
| 500  | Error server. Detail hanya tampil saat `APP_ENV=development` (`safeErrorResponse`) |

Keputusan: **422 tidak dipakai.** Aturan bisnis yang sudah ada memakai `BusinessRuleException`
dengan default 409 (lihat `helpers/business_rule.php`). Mengganti ke 422 berarti mengubah
banyak pemanggil dan kontrak FE, dan manfaatnya kecil.

## Error

- Error approve/reject/update lewat `withDocumentLock()` memakai `safeErrorResponse($e)`.
  Modul create sudah memakai cara yang sama.
- Konflik "sudah diposting" dilempar sebagai `BusinessRuleException(..., 409)`, bukan `Exception`
  biasa. `Exception` biasa jatuh ke 500.
- Jangan tampilkan `mysqli_error` mentah ke client. Pakai `safeDbError()` atau `safeErrorResponse()`.

## Daftar dan paging

- Setiap endpoint daftar memakai `resolveListPaging($params)` (helpers/pagination.php). Default
  dan maksimum per halaman 15. `limit=all` dibatasi `LIST_ALL_MAX_ROWS`.
- Respons paging memakai `buildPagination()`.
- Status: `finance-transaction` dan `warehouse-transaction` sudah pindah. Sekitar 40 endpoint
  lain (master, reports, items.php) masih menulis `min(15, ...)` sendiri. Pindahkan saat
  menyentuh file itu.
- `limit=all` sampai `LIST_ALL_MAX_ROWS` (5000) baris. Kalau hasilnya terpotong, respons
  membawa `pagination.truncated = true`. Klien yang butuh semua data harus memakai filter atau
  export. Batas ini belum diturunkan ke 500 karena halaman FE `SeeAll*` (sales, purchase)
  masih memakai `limit=all`.

## Akses database

- Query baru memakai prepared statement lewat `dbAll()`, `dbOne()`, dan `dbExec()`
  (helpers/db.php). Nilai dikirim sebagai parameter `?`, jangan diinterpolasi.
- `mysqli_real_escape_string` hanya untuk kode lama yang belum dipindah. Jangan dipakai di kode baru.
  Banyak file lama masih memakainya, jadi pindahkan saat menyentuh file itu.
- Nilai yang diinterpolasi tanpa tanda kutip (angka, id) harus lolos `is_numeric` atau cast
  `(int)` dulu, lihat BE-TRX-01.

## Penamaan

- Field baru memakai bahasa Inggris (`exchange_rate`, `location_id`, `shortfall_policy`).
- Field lama yang sudah dipakai FE tetap apa adanya (`kurs` di SO/PI/SI). Jangan di-rename
  tanpa koordinasi FE.
- Catatan audit (`insertAuditLog`) boleh berbahasa Indonesia. Itu teks yang dibaca user.

## Pesan respons

- Pesan list kosong dan sukses memakai pola `<Entitas> found` / `No <entitas> found`. Belum
  diseragamkan karena FE mungkin mencocokkan teks. Ubah bersama FE.

## Pajak (PPN)

- Tarif dan metode 11/12 dihitung lewat `helpers/ppn.php`:
  `calculatePpnAmount()`, `ppnEffectiveRate()`. Dipakai oleh total SO, ekspor SO, dan notifikasi.
- Sales Invoice memakai metode per perusahaan (`sales_company_setting.sales_invoice_tax_method`,
  migrasi v74): `item_tax` (default, perilaku lama) atau `ppn_master` (lewat helper). Perusahaan
  tidak dipaksa sama karena jurnal lamanya sudah diposting dengan rumus lama.
- Pengecualian: faktur dari SO 11/12 selalu memakai `ppn_master` (efektif 11%), apa pun metode perusahaan.
  Lihat `salesInvoiceTaxMethodFor()`. Metode dikunci di `sales_invoice.tax_method` saat approve. Faktur yang
  sudah diposting dibaca dengan metode tersimpannya, supaya tetap sama dengan jurnalnya.

## Diskon pelunasan

- Diskon ke pelanggan: Dr Potongan Penjualan (role `sales_discount`, tipe `revenue`), jadi mengurangi penjualan
  bersih. Akunnya dicari atau dibuat otomatis.
- Diskon dari supplier: akun default `is_default_payment_discount` (tipe `expense`), wajib diatur dulu.
