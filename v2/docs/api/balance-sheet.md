# Balance Sheet Report API

> **Last updated:** 2026-08-01 12:24:45 WIB
> **Base URL:** `/api/v2/balance-sheet`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET    | `/api/v2/balance-sheet` | Neraca (balance sheet) as of a given date, broken down by account |
| GET    | `/api/v2/balance-sheet/export` | Download the same report as an `.xlsx` file |

---

### GET `/api/v2/balance-sheet`

Asset, liability, and equity balances for the authenticated company as of a given date, broken down per `account_code`.

#### Query parameters

| Parameter  | Type | Required | Default | Description |
|------------|------|----------|---------|-------------|
| as_of_date | string (date) | No | Today | Cumulative balance as of this date (`YYYY-MM-DD`), inclusive |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "Balance sheet report found",
  "data": {
    "as_of_date": "2026-07-11",
    "asset": {
      "total": 500000000,
      "by_account": [
        { "account_code_id": "acc_010", "account_code": "1-1000", "account_code_name": "Cash", "total": 500000000 }
      ]
    },
    "liability": {
      "total": 120000000,
      "by_account": [
        { "account_code_id": "acc_020", "account_code": "2-1000", "account_code_name": "Accounts Payable", "total": 120000000 }
      ]
    },
    "equity": {
      "total": 380000000,
      "by_account": [
        { "account_code_id": "acc_030", "account_code": "3-1000", "account_code_name": "Owner's Capital", "total": 380000000, "is_deleted": false, "is_virtual": false },
        { "account_code_id": null, "account_code": "", "account_code_name": "Laba (Rugi) Tahun Berjalan", "total": 0, "is_deleted": false, "is_virtual": true }
      ]
    },
    "liabilities_and_equity": "500000000.00",
    "is_balanced": true,
    "difference": "0.00"
  }
}
```

Field baru (BE-RPT-02):
- `is_balanced` dan `difference` = `asset.total - (liability.total + equity.total)`. Kalau `is_balanced` false, neraca tidak seimbang. Angka di layar tidak boleh dipakai untuk pelaporan sebelum selisihnya nol.
- `equity.by_account` berisi baris virtual `is_virtual: true` (Laba/Rugi Tahun Berjalan). Baris ini selalu ada, walau nilainya nol.
- `is_deleted: true` untuk akun yang sudah dihapus tetapi masih punya saldo. Namanya diberi suffix ` (dihapus)` di export.

---

### GET `/api/v2/balance-sheet/export`

Same data as `GET /api/v2/balance-sheet`, streamed as an `.xlsx` file — Aset, Liabilitas, and Ekuitas sections each with a per-account table and a subtotal row, plus a "Total Liabilitas + Ekuitas" row and a "Selisih" row with the status `SEIMBANG` or `TIDAK SEIMBANG`. Filename: `neraca_{as_of_date}.xlsx`.

#### Query parameters

Same as `GET /api/v2/balance-sheet` — `as_of_date`.

---

## Error responses (all endpoints)

| Code | When |
|------|------|
| 400  | `company_id` missing from the authenticated token |
| 401  | Missing or expired Bearer token |
| 405  | HTTP method other than `GET` |
| 500  | Internal server error |

---

## Notes

- Sumber saldo tunggal: `general_journal_detail` dengan `general_journal.transaction_status = 'posted'`, cumulative sampai `as_of_date` (`transaction_date <= as_of_date`). Voucher kas/bank membentuk jurnal sendiri saat di-approve (v77), berisi sisi bank dan sisi lawannya sekaligus dalam IDR. Voucher lama harus diposting ulang lewat `scripts/backfill_voucher_journals.php`, sampai itu dijalankan voucher lama tidak masuk neraca.
- Setiap jurnal seimbang (debit = kredit), jadi `is_balanced` seharusnya selalu `true` kalau tidak ada data yang rusak.
- Laba (rugi) tahun berjalan = total `revenue` dikurangi total `expense`, kumulatif sampai `as_of_date`. Tidak ada jurnal penutup, jadi angka ini juga berfungsi sebagai laba ditahan. Kalau nanti ada jurnal penutup tahunan, rumus ini harus diubah.
- `by_account` hanya berisi akun dengan saldo kumulatif tidak nol. Akun yang sudah dihapus tetap tampil kalau saldonya tidak nol (`is_deleted: true`).
- `as_of_date` harus berformat `YYYY-MM-DD`, kalau tidak respons 400.
- This is a read-only reporting endpoint — no `POST`/`PUT`/`DELETE`. It generalizes the dashboard's fixed all-time `neraca_snapshot` widget (`GET /api/v2/dashboard`) into an as-of-date report with a per-account breakdown.
