# Aluria Schema Addendum — v66: log retention and rate-limit index (BE-CORE-21)

Closes the performance parts of BE-CORE-21 in `CODE_REVIEW_2026-12-22.md` that touch the database.

Additive only. No existing rows change. Apply on dev first, then prod, in a quiet window.

## Step 1: check the current indexes on the shared `log` table (read-only)

```sql
SHOW INDEX FROM `movira_core_dev`.`log`;
```

Look for an index whose leading columns are `(app_id, module, ip_address, occurred_at)` and another
whose leading columns are `(app_id, module, actor_username, occurred_at)`. Skip the matching
`CREATE INDEX` below if the index already exists.

## Step 2: composite indexes for the legacy rate-limit queries

`checkRateLimitByIP()` and `checkRateLimitByEmail()` in `v2/helpers/rate_limit.php` filter on
`app_id = APP_ID`, `module = 'auth'`, the identity column, `action LIKE 'prefix%'` and `occurred_at > ...`.
Without a composite index MySQL scans the whole shared table on every login and OTP request.

The queries now filter by `app_id`, so a login on another Movira app no longer counts against Aluria.
`app_id` is written on every `log` row by `writeAuthLog()` (`v2/helpers/auth_log.php`).

```sql
CREATE INDEX `idx_log_app_module_ip_occurred`
    ON `movira_core_dev`.`log` (`app_id`, `module`, `ip_address`, `occurred_at`);

CREATE INDEX `idx_log_app_module_actor_occurred`
    ON `movira_core_dev`.`log` (`app_id`, `module`, `actor_username`, `occurred_at`);
```

Run the same two statements against the production core schema after the dev check. Use
`ALGORITHM=INPLACE, LOCK=NONE` on MySQL 8 if the table is large. Deploy the code and the index in the
same window; the code is correct without the index, only slower.

## Step 3: request-log retention

`CORE_SCHEMA.log_request` gets one row per API request and had no retention. The job is
`v2/scripts/purge_request_log.php`:

```bash
php v2/scripts/purge_request_log.php                 # dry run: count rows older than 30 days
php v2/scripts/purge_request_log.php --execute       # delete in batches of 5000
```

Schedule it daily with cron (for example `15 2 * * *`). The table is partitioned by month, so the
delete can be replaced with `ALTER TABLE ... DROP PARTITION` once the retention window is settled.

## Verification

```sql
SELECT COUNT(*) FROM `movira_core_dev`.`log_request`;
SELECT MIN(timestamp), MAX(timestamp) FROM `movira_core_dev`.`log_request`;
EXPLAIN SELECT COUNT(*) FROM `movira_core_dev`.`log`
 WHERE app_id = 'aluria' AND ip_address = '127.0.0.1' AND module = 'auth' AND action LIKE 'login%'
   AND occurred_at > DATE_SUB(NOW(), INTERVAL 1 MINUTE);
```

The `EXPLAIN` should show `idx_log_app_module_ip_occurred` in `key`, not a full table scan. Replace
`'aluria'` with the value of `APP_ID` in the dev `.env` if it differs.
