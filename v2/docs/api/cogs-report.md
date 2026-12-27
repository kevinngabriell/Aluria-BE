# COGS Report API

> **Last updated:** 2026-12-27 WIB
> **Base URL:** `/api/v2/cogs-report`
> **Auth:** All endpoints require `Authorization: Bearer <access_token>`

---

## Endpoints

| Method | Path | Description |
|--------|------|-------------|
| GET    | `/api/v2/cogs-report` | HPP (COGS) & gross profit per product, for a date range (paginated) |
| GET    | `/api/v2/cogs-report/export` | Download the full (unpaginated) HPP report as an `.xlsx` file |

---

### GET `/api/v2/cogs-report`

Cost of goods sold and gross profit per product for the authenticated company over a date range.

#### Query parameters

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| date_from | string (date) | No | First day of the current month | Start of the period, inclusive (`YYYY-MM-DD`) |
| date_to   | string (date) | No | Today | End of the period, inclusive (`YYYY-MM-DD`) |
| page      | int | No | 1  | Page number |
| limit     | int | No | 10 | Items per page (max 100) |

#### Response `200 OK`

```json
{
  "status_code": 200,
  "status_message": "COGS report found",
  "data": {
    "date_from": "2026-07-01",
    "date_to": "2026-07-11",
    "data": [
      {
        "product_name": "Steel Rod 12mm",
        "product_id": "915ac109-…",
        "quantity_sold": 500,
        "quantity_shipped": 500,
        "revenue": "27500000.00",
        "cogs": "25000000.00",
        "gross_profit": "2500000.00",
        "margin_percent": 9.09
      }
    ],
    "pagination": {
      "total": 14,
      "page": 1,
      "limit": 10,
      "total_pages": 2
    },
    "summary": {
      "total_revenue": "125000000.00",
      "total_cogs": "100000000.00",
      "total_gross_profit": "25000000.00",
      "overall_margin_percent": 20.0
    },
    "ledger": {
      "cogs": "100000000.00",
      "difference": "0.00",
      "hpp_method": "manual",
      "inventory_adjusted_through": "2026-07-11",
      "hpp_is_purchase_based": false
    }
  }
}
```

---

### GET `/api/v2/cogs-report/export`

Same data as `GET /api/v2/cogs-report`, but unpaginated (full product list) and streamed as an `.xlsx` file with a per-product table and a total row. Filename: `hpp_{date_from}_{date_to}.xlsx`.

#### Query parameters

Same as `GET /api/v2/cogs-report` — `date_from`, `date_to`. `page`/`limit` are ignored.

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

- `revenue` is invoiced sales before VAT in IDR: approved invoices on their invoice date, minus voids on the void date and approved returns on the return date. It is the same source as `GET /sales-report`.
- `cogs` is the cost of goods that left the warehouse: deliveries, minus voided deliveries and sales returns, each on its stock movement date. Method `average`/`fifo` uses the cost locked at shipment; method `manual` uses the purchase cost of the shipped lots.
- `quantity_sold` is the invoiced quantity and `quantity_shipped` the shipped quantity. They differ when goods are shipped and invoiced in different periods.
- `ledger.cogs` is COGS in Profit & Loss for the same period, and `ledger.difference` is `ledger.cogs - summary.total_cogs`. With method `manual` the difference is zero once inventory is adjusted (see `period-adjustment.md`).
- `sales_profit` documents are not used.
- `summary` totals reflect the full unpaginated result set for the date range, not just the current page.
- This is a read-only reporting endpoint — no `POST`/`PUT`/`DELETE`.
