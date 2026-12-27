# Period Adjustment API

> **Last updated:** 2026-12-27 WIB
> **Base URL:** `/api/v2/period-adjustment`

Month-end adjusting journals: inventory (COGS method `manual`) and revaluation of foreign currency balances.

| Method | Path | Permission | Description |
|--------|------|------------|-------------|
| GET  | `/period-adjustment?month=YYYY-MM` | `reports.general_ledger.view` | Preview. Writes nothing |
| POST | `/period-adjustment/closing-rate` | `accounting_period.manage` | Body `{month, currency_id, rate}`. Saves the month-end rate. 409 once the rate has been used |
| POST | `/period-adjustment/inventory` | `accounting_period.manage` | Body `{month}`. Posts inventory adjustments for every open month up to `month` |
| POST | `/period-adjustment/fx` | `accounting_period.manage` | Body `{month}`. Posts all revaluations of that month, or none. 409 before the month has ended |

## Inventory

For each month end (or today, for the running month):

- target inventory = lot balance on that date x lot cost in IDR
- target received-not-invoiced = per PO and product, (received - invoiced) x cost
- COGS (debit) = change in received-not-invoiced - change in inventory

The adjustment is always the difference with the ledger, so running it again posts nothing when nothing changed. Closed months are skipped; their part is carried to the next open month and listed in `closed_months`.

`inventory.status`: `ok` (ready to post), `done`, `skip` (no warehouse data, or method `average`/`fifo`), `error` (goods without a cost). `estimated` lists products valued at their average purchase cost because their lots have no cost. `negative_lots` counts lots that left before their receipt date.

Changing the method from `manual` to `average` or `fifo` posts the same adjustment as the opening inventory balance.

## Foreign currency

`fx.status`: `none`, `ready`, `done`, or `error` (see `errors`). Receivables and payables are valued at the closing rate at month end and reversed on the first day of the next month. Bank accounts are revalued cumulatively, without a reversal.

Journal sources: `inventory_adjustment`, `fx_revaluation` (bank), `fx_revaluation_subledger`, and `fx_revaluation_subledger_rev`.

## Closing a period

`POST /accounting-period` with `status: "closed"` returns 409 while `GET /month-end` still has a check with status `fail`.
