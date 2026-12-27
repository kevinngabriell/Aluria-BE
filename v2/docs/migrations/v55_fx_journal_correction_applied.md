# Aluria Schema Addendum — v55: FX journal correction (P0-1) — APPLIED

**Status: APPLIED to prod (`aluria`) on 2026-12-02.** All 71 mismatched journal entries found by
`fx_journal_correction_dryrun.php` were corrected via `fx_journal_correction_apply.php --execute`.
A pre-correction backup of every affected `general_journal_detail` row was written to
`aluria.fx_journal_correction_backup_20261202_132216`.

## Background

Audit finding P0-1 (`docs/AUDIT_EKSPOR_IMPOR_ALURIA.md` in the VenkenReact repo, §5.1): `postPurchaseInvoiceRecognition()`
and `postFinancePaymentSettlement()` posted the invoice/payment's face-value amount straight to the General Journal
without multiplying by `kurs` / `exchange_rate`. A USD 10,000 invoice at kurs 15,500 got posted as Rp 10,000 instead
of Rp 155,000,000.

**Code fix (shipped 2026-12-02):**
- `v2/purchase/purchase-invoice/index.php` — `postPurchaseInvoiceRecognition()` now converts by `kurs`.
- `v2/finance/finance-payment/index.php` — `postFinancePaymentSettlement()` now converts by `exchange_rate`.
- `VenkenReact: src/main/page/purchase/DetailPurchaseInvoice.js` — the "revise after reject" kurs input used free
  text + `parseFloat`, which misreads an Indonesian-formatted "16.000" (meant as 16,000) as `16`. This is the
  confirmed source of the truncated kurs values found in prod (see below). Fixed to use the same
  `formatDecimalInputIDR`/`parseDecimalInputIDR` helpers the rest of the form uses.

These three fixes affect invoices/payments approved from now on. The data-correction below is what fixed the
journals that were already posted in `aluria` before the fix shipped.

## What was wrong, and what was corrected

Company `cmp7738323d94503bbc` (Venken). Found via `v2/scripts/fx_journal_correction_dryrun.php` (read-only) on
2026-12-02:

| | Count |
|---|---|
| Posted GL entries (purchase_invoice recognition + finance_payment settlement) with a currency mismatch | 71 |
| ...of which kurs/rate looked real (plain numeric, ≥ 100) from the start | 42 |
| ...of which kurs/rate looked truncated (2–19) — the parseFloat bug above; real rate was unknown | 29 |
| **29 truncated rows confirmed by the client** against `~/Downloads/LIST DATA PERUBAHAN KURS.xlsx` — real rates kept in `~/aluria-data/fx/confirmed_kurs_2026-12-02.json`, outside the repo since BE-CORE-20 (override path with env `FX_CONFIRMED_KURS_FILE`) | all 29 resolved |
| **Corrected on 2026-12-02** — all 71 rows (142 `general_journal_detail` lines) | **0 mismatches remaining** (re-verified by re-running the dry-run after applying) |
| Total understatement that was corrected on Hutang Usaha / Kas | **≈ Rp 66,293,315,792.50** |

Example: invoice `IPHS20250428` had posted Hutang Usaha = Rp 121,100; at its stored kurs (2291) it is now
Rp 277,478,100.

## How the correction worked

`v2/scripts/fx_journal_correction_apply.php` (uses the same `computeFxMismatchRows()` as the dry-run, from the
shared `fx_journal_correction_lib.php`, so the applied numbers are exactly what was reviewed beforehand):

1. For every mismatched journal, read its `general_journal_detail` lines.
2. **Important finding during this run**: `postGeneralJournalEntry()` does NOT store opposing-sign debit/credit
   amounts. Every line of a 2-line entry is stored with the *same sign and same magnitude* — recognition entries
   (Dr Expense / Cr Hutang) store both lines **positive** (both increase their own natural balance); payment
   settlement entries (Dr Hutang / Cr Bank, paying down) store both lines **negative** (both decrease their own
   natural balance). Balance is enforced at posting time via `account_type` (debit-normal vs. credit-normal), not
   by the raw amounts summing to zero. An initial version of this script assumed amounts summed to 0 per journal —
   that assumption was caught by a safety check *before* any write happened, and was fixed to instead require all
   lines in a journal have equal magnitude and sign, matching the dry-run's `posted_idr`.
3. Each line is rescaled by `corrected_idr / posted_idr` (same factor for every line in that journal) — this
   preserves the balance invariant for free, since every line scales uniformly.
4. Before writing, every affected `general_journal_detail` row (plus its `general_journal_id`, `account_code_id`,
   original amount, and the source module/document it belongs to) was snapshotted into
   `aluria.fx_journal_correction_backup_20261202_132216` for rollback if ever needed.
5. All 142 line updates ran inside one transaction. One `audit_log` row was written
   (`module='general_journal'`, `reference_id='BULK'`, `action='fx_journal_correction_applied'`).
6. Re-ran the dry-run immediately after: 0 mismatches remained among the 71 corrected rows.

**Also found**: 6 of the 71 corrected rows were `finance_payment` settlement entries (not just `purchase_invoice`
recognition) — their own `exchange_rate` was independently wrong (and, for these 6, was already a plausible
≥100 value, so no client confirmation was needed for them).

## About "Selisih Kurs" (realized FX gain/loss) — turned out NOT to block this correction

Earlier analysis assumed a new `is_default_exchange_difference` account was needed before any correction could run,
because an invoice's recognition kurs can differ from its payment's exchange_rate, leaving a residual balance in
Hutang Usaha. On closer look **this doesn't block correcting the 71 journals above**: each journal was corrected
independently using its *own* stored kurs/exchange_rate, so each entry stays self-balanced without touching any
other journal or needing a new account.

The residual-balance case (Hutang Usaha not netting to exactly zero for an invoice whose recognition kurs ≠ its
payment's kurs — real example found in prod: invoice `25000463 RH`, kurs at recognition 20,030 vs. kurs at payment
19,645, paid 4,100 → Rp 1,578,500 residual) is a **separate, smaller, and lower-priority item**: it's not a posting
error, it's the normal realized FX gain/loss that any multi-currency AP ledger accumulates. It only needs an
`is_default_exchange_difference` account if/when the company wants that residual swept out of Hutang Usaha into its
own P&L line. Not scoped yet; not blocking.

## Next steps (not started)

- [ ] Decide whether to build the realized-FX-gain/loss sweep (new `is_default_exchange_difference` account flag +
      a script to reclassify residual Hutang Usaha balances) — separate, lower-priority item, see above.
- [ ] Share the before/after XLSX (`~/Desktop/FX_Journal_Correction_Dryrun.xlsx`, generated before applying) and
      this doc with Venken's accountant as a record of what changed, since it affects historical financials.

## How to re-check current state

```bash
php v2/scripts/fx_journal_correction_dryrun.php                       # console report
php v2/scripts/fx_journal_correction_dryrun.php --xlsx=report.xlsx    # same, as Excel
php v2/scripts/fx_journal_correction_dryrun.php --company=<id>        # scope to one company
```

Target DB comes from `DB_HOST` + `APP_SCHEMA` in `.env` (no hardcoded host or schema since BE-CORE-20). Pass
`--host=<db_host>` to override `DB_HOST` for one run. Both scripts print the target first. `--execute` also asks you
to type the target label (`<host>/<schema>`) in an interactive terminal, and refuses when stdin is not a TTY.

Read-only — never runs INSERT/UPDATE/DELETE. Should report 0 mismatches for the 71 rows corrected above.

## Rollback (if ever needed)

```sql
UPDATE `aluria`.`general_journal_detail` gjd
JOIN `aluria`.`fx_journal_correction_backup_20261202_132216` b ON b.id = gjd.id
SET gjd.amount = b.amount_before;
```
