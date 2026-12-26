# Data retention

Two CLI scripts delete old rows. Both are dry run unless `--execute` is given, both delete in batches of 5000 rows, and both refuse to run over HTTP.

| Script | Tables | Default retention | Cron |
|---|---|---|---|
| `v2/scripts/purge_request_log.php` | `CORE_SCHEMA.log_request` | 30 days | daily (BE-CORE-21) |
| `v2/scripts/purge_expired_data.php` | see below | 90 days | daily, `02:30`, after the request-log purge |

## What `purge_expired_data.php` deletes

The rules live in `v2/helpers/data_retention.php`. The cutoff is now minus the retention period.

| Table | Schema | Rule |
|---|---|---|
| `app_session` | core | `expires_at < cutoff`, only rows whose `app_id` is this app's `APP_ID` |
| `otp_codes` | core | `created_at < cutoff`. The table is shared with other apps, and no row older than the cutoff is still in use |
| `approval_action_token` | app | `expires_at < cutoff` |
| `notification_outbox` | app | `created_at < cutoff` and `status IN ('sent', 'failed')`. Pending and processing rows are kept, because the WhatsApp worker still needs them |
| `notification_delivery` | app | `created_at < cutoff`, `status <> 'queued'`, and no `notification_outbox` row points to it |
| `notification` | app | `created_at < cutoff` and no `notification_delivery` row points to it |

Child rows are deleted before their parents, so no row is left pointing at a deleted parent. The same ordering applies on every run.

Tables not listed here are not touched by this script.

## Cron

Terpasang di crontab user `ubuntu` pada server 1 (production, `/home/ubuntu/apps/erpAPI-v.1.0`). Log di `/home/ubuntu/logs/purge_expired_data.log`:

```cron
30 2 * * * /usr/bin/flock -n /home/ubuntu/purge_expired_data.lock /usr/bin/php8.3 /home/ubuntu/apps/erpAPI-v.1.0/v2/scripts/purge_expired_data.php --execute >> /home/ubuntu/logs/purge_expired_data.log 2>&1
```

Tabel yang belum ada di server (error 1146) dilewati dan dicatat sebagai "dilewati" di output, tidak membuat script gagal. Di production per 2026-12-26 yang dilewati: `movira_core.app_session` dan `aluria.notification_outbox` / `aluria.notification_delivery` (tabel notifikasi belum ada di schema aplikasi).

Check it once by hand before scheduling:

```sh
php v2/scripts/purge_expired_data.php            # counts only
php v2/scripts/purge_expired_data.php --days=180 # counts with a longer retention
```

The dry-run counts for `notification` can be lower than what `--execute` deletes. The dry run counts each table before its children are removed.

## Tests

`php tests/purge_expired_data_db_test.php` creates two schemas ending in `_test` on the database in `.env`, fills them with old and new rows, runs the purge in a dry run and then with `--execute` in batches of two, checks what survived and that no row is orphaned, and drops both schemas. It is skipped when the database cannot be reached, unless `REQUIRE_DB_TESTS=1`.

## Adding a table

When a new table holds data that becomes useless after a fixed time, add a target to `dataRetentionTargets()` in `helpers/data_retention.php`, and add a case to the test. Keep the delete order children first. Do not delete rows that a worker can still pick up.
