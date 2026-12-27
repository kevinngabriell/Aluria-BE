# Aluria Schema Addendum — v74: metode pajak Sales Invoice per perusahaan

Tindak lanjut BE-TRX-29 (`CODE_REVIEW_2026-12-22.md`). Pajak per item SI langsung masuk jurnal
saat approval. Perusahaan yang memakai metode 11/12 atau tarif master harus memakai helper
`helpers/ppn.php`, tetapi perusahaan lain sudah punya jurnal dengan perhitungan lama. Keduanya
tidak bisa dipaksa sama, jadi metode dipilih per perusahaan.

## Schema

```sql
CREATE TABLE aluria_dev.sales_company_setting (
    company_id VARCHAR(50) NOT NULL PRIMARY KEY,
    sales_invoice_tax_method VARCHAR(32) NOT NULL DEFAULT 'item_tax',
    created_by VARCHAR(50) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by VARCHAR(50) NULL,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
```

Jalankan: `php v2/scripts/apply_v74_sales_company_setting.php` (idempotent).

## Nilai `sales_invoice_tax_method`

- Berlaku untuk tarif selain 11/12. Sejak 2026-12-27 faktur dari SO 11/12 selalu memakai `ppn_master`.
- `item_tax` (default, tanpa baris = default): total = qty × harga × (1 + tax%). Sama persis dengan
  perilaku sebelumnya. Jurnal yang sudah diposting tidak berubah.
- `ppn_master`: pajak dihitung lewat `calculatePpnAmount()` dengan dasar qty × harga. Metode 11/12
  dikenali dari `ppn_type` SO induk, dan hanya jika tarif item sama dengan tarif SO.

## Mengubah per perusahaan

Lewat endpoint `GET` dan `PUT /sales-setting` (butuh permission `master.company_setting.manage`).

```
PUT /sales-setting
{ "sales_invoice_tax_method": "ppn_master" }
```

- Nilai selain `item_tax` dan `ppn_master` ditolak dengan 400.
- `GET` mengembalikan nilai aktif dan daftar nilai yang diizinkan.
- Perubahan hanya berlaku untuk approval dan ekspor berikutnya. Dokumen yang sudah diposting
  tetap dengan jurnal lamanya.
