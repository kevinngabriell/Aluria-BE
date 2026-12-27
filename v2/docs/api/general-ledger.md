# General Ledger Report API

> **Last updated:** 2026-08-01 12:24:45 WIB
> **Base URL:** `/api/v2/general-ledger`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET    | `/api/v2/general-ledger` | Buku Besar — per-account summary for a date range (paginated) |
| GET    | `/api/v2/general-ledger/export` | Download the per-account summary as an `.xlsx` file |
| GET    | `/api/v2/general-ledger/{account_code_id}` | Transaction-level ledger detail for one account, with running balance |
| GET    | `/api/v2/general-ledger/{account_code_id}/export` | Download one account's transaction ledger as an `.xlsx` file |

---

### GET `/api/v2/general-ledger`

Per-account opening balance, period movement, and closing balance for the authenticated company over a date range.

#### Query parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| date_from | string (date) | No | First day of the current month | Period start (`YYYY-MM-DD`) |
| date_to   | string (date) | No | Today | Period end (`YYYY-MM-DD`) |
| page      | int | No | 1  | Page number |
| limit     | int | No | 10 | Items per page (max 100) |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "General ledger found",
  "data": {
    "date_from": "2026-07-01",
    "date_to": "2026-07-11",
    "data": [
      {
        "account_code_id": "acc_010",
        "account_code": "1-1000",
        "account_code_name": "Cash",
        "account_type": "asset",
        "opening_balance": 480000000,
        "period_movement": 20000000,
        "closing_balance": 500000000
      }
    ],
    "retained_earnings": {
      "account_code_id": null,
      "account_code": "",
      "account_code_name": "Laba Ditahan",
      "account_type": "equity",
      "opening_balance": -356539013.43,
      "period_movement": 0,
      "closing_balance": -356539013.43,
      "is_virtual": true,
      "before_date": "2026-01-01"
    },
    "pagination": {
      "total": 32,
      "page": 1,
      "limit": 10,
      "total_pages": 4
    }
  }
}
```

---

### GET `/api/v2/general-ledger/export`

Same figures as `GET /api/v2/general-ledger`, streamed as an `.xlsx` file — one row per account (opening balance, period movement, closing balance). Not paginated. Filename: `buku_besar_{date_from}_{date_to}.xlsx`.

#### Query parameters

Same as `GET /api/v2/general-ledger` (`date_from`, `date_to`) — pagination params are ignored.

---

### GET `/api/v2/general-ledger/{account_code_id}/export`

Same data as `GET /api/v2/general-ledger/{account_code_id}`, streamed as an `.xlsx` file — the full unpaginated transaction ledger for one account with a running balance, opening balance row, and closing balance row. Filename: `buku_besar_{account_code}_{date_from}_{date_to}.xlsx`.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| account_code_id | string | The `account_code` ID |

#### Query parameters

Same as `GET /api/v2/general-ledger/{account_code_id}` (`date_from`, `date_to`) — pagination params are ignored.

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Account code not found",
  "data": []
}
```

---

### GET `/api/v2/general-ledger/{account_code_id}`

Transaction-level detail for a single account within a date range, including a running balance that starts from the account's opening balance.

#### Path parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| account_code_id | string | The `account_code` ID |

#### Query parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| date_from | string (date) | No | First day of the current month | Period start (`YYYY-MM-DD`) |
| date_to   | string (date) | No | Today | Period end (`YYYY-MM-DD`) |
| page      | int | No | 1  | Page number |
| limit     | int | No | 20 | Items per page (max 100) |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "General ledger account found",
  "data": {
    "account_code_id": "acc_010",
    "account_code": "1-1000",
    "account_code_name": "Cash",
    "account_type": "asset",
    "date_from": "2026-07-01",
    "date_to": "2026-07-11",
    "opening_balance": 480000000,
    "transactions": [
      {
        "id": "f6a7b8c9-d0e1-4f5a-3b4c-5d6e7f8a9b0c",
        "transaction_date": "2026-07-03",
        "reference_number": "JU-ABC-202607-00012",
        "document_number": null,
        "memo": "Customer payment received",
        "account_amount": 20000000,
        "running_balance": 500000000
      }
    ],
    "period_movement": 20000000,
    "closing_balance": 500000000,
    "page_opening_balance": 480000000,
    "page_closing_balance": 500000000,
    "pagination": {
      "total": 1,
      "page": 1,
      "limit": 20,
      "total_pages": 1
    }
  }
}
```

#### Response `404 Not Found`

```json
{
  "status_code": 404,
  "status_message": "Account code not found",
  "data": []
}
```

---

## Error responses (all endpoints)

| Code | When |
|------|------|
| 400  | `company_id` missing from the authenticated token |
| 401  | Missing or expired Bearer token |
| 404  | `account_code_id` not found for this company |
| 405  | HTTP method other than `GET` |
| 500  | Internal server error |

---

## Notes

- `opening_balance` is `SUM(finance_transaction_detail.amount)` for all detail lines posted against this account strictly before `date_from`; `closing_balance` = `opening_balance + period_movement` on both the list and the detail endpoint. It is the closing balance of the whole period, so it is the same on every page.
- Revenue and expense accounts restart at zero every 1 January: their `opening_balance` only counts lines from 1 January of the `date_from` year. Asset, liability, and equity accounts carry their full history.
- `retained_earnings` (list endpoint) is a virtual row, not a real account: the profit or loss made before 1 January of the `date_from` year. It is sent on every page, is not counted in `pagination.total`, and is `null` when the amount is zero. The summary export adds it as the last row.
- `page_opening_balance` and `page_closing_balance` (detail endpoint) are the running balance before the first row and after the last row of the requested page. On the last page `page_closing_balance` equals `closing_balance`.
- **Each row in `transactions` is a `finance_transaction_detail` line, not a `finance_transaction` header** — a single finance transaction with multiple `account_code`s in its `details` (see the `finance-transaction` module doc) now contributes one row per matching detail line here, not one row per transaction. `id` is the detail line's own ID; `transaction_date`, `reference_number`, and `memo` are still resolved from the parent header.
- `reference_number` is the voucher number of a cash/bank transaction (`finance_transaction.voucher_number`) or the journal number of a general journal entry (`general_journal.journal_number`, `JU-…`).
- `document_number` is the display number of the source document when the journal comes from a sales or purchase invoice (`sales_invoice.invoice_display_number` / `purchase_invoice.invoice_display_number`), and `null` otherwise. The export adds it as the "No Dokumen" column. `source_module` (`sales_invoice`, `purchase_invoice`, `general_journal`, or null for cash/bank) and `source_document_id` (the source document's UUID) let the FE link to the document.
- `memo` is returned as stored. The export strips internal UUIDs and turns `sales_invoice`/`purchase_invoice` tokens into readable text, the same way the FE does.
- The detail endpoint's `transactions` are ordered oldest to newest (`transaction_date ASC, created_at ASC`) so `running_balance` accumulates correctly; pagination applies to this transaction list, not to the opening/closing balance calculation (those are computed from the full unpaginated history/period).
- This is a read-only reporting endpoint — no `POST`/`PUT`/`DELETE`. It generalizes the dashboard's fixed all-time `buku_besar_summary` widget (`GET /api/v2/dashboard`) into a date-range report with pagination and a per-account transaction drill-down.
