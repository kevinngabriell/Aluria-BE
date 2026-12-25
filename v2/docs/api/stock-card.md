# Stock Card API (kartu stok)

> **Base URL:** `/api/v2/stock-card`
> **Auth:** `Authorization: Bearer <access_token>`. Izin: `warehouse_transaction` (lihat view).

Riwayat satu produk, atau satu lot, dengan saldo berjalan. Saldo dihitung di server atas **seluruh** riwayat lebih dulu, baru dipaging. Jadi halaman ke-N selalu benar, dan tidak ada batas 5.000 baris seperti `limit=all` di list lain.

---

## GET `/api/v2/stock-card`

### Query parameters

| Parameter           | Type   | Required | Default | Description |
|---------------------|--------|----------|---------|-------------|
| product_id          | string | Yes      | —       | Produk yang kartu stoknya diminta |
| warehouse_lot_id    | string | No       | —       | Batasi ke satu lot. Saldo awal ikut lot itu saja |
| page                | int    | No       | 1       | Nomor halaman |
| limit               | int    | No       | 50      | Baris per halaman, maks 500. `all` diperlakukan sebagai 500 |

### Arah qty

- `stock_in` dan `stock_out` disimpan positif. Arahnya ditentukan jenisnya.
- `adjustment` dan `transfer` sudah bertanda. Kaki transfer di lot sumber negatif, dan di lot tujuan positif.

Kolom `masuk` dan `keluar` diturunkan dari tanda saldo itu. Jadi kaki transfer tujuan terhitung sebagai masuk, dan kaki sumber terhitung sebagai keluar.

Item dan transaksi yang dihapus (`deleted_at`) tidak ikut dihitung.

### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Stock card found",
  "data": {
    "data": [
      {
        "transaction_id": "T1",
        "transaction_date": "2026-07-01",
        "transaction_type": "stock_in",
        "warehouse_lot_id": "L1",
        "item_notes": "masuk awal",
        "header_notes": null,
        "masuk": "20.000",
        "keluar": "0.000",
        "saldo": "30.000"
      }
    ],
    "summary": {
      "starting_balance": "10.000",
      "total_masuk": "30.000",
      "total_keluar": "22.000",
      "closing_balance": "18.000"
    },
    "pagination": {
      "total": 6,
      "page": 1,
      "limit": 50,
      "total_pages": 1
    }
  }
}
```

- `summary` dihitung atas seluruh riwayat dalam cakupan, bukan halaman ini.
- `closing_balance` = `starting_balance` + total masuk − total keluar.

### Response `400 Bad Request`

`product_id is required`.
