# Aluria Schema Addendum — v68: user_id on log_request (BE-CORE-33)

`CORE_SCHEMA.log_request` is shared with `movira_api` and holds one row per API request. Until now
`flushRequestLog()` wrote only `username` (the email), so a request could not be matched to a user id
even though the code had it. This adds the column.

Additive only: nullable, no default, no existing row changes. Rows written by `movira_api` (which does not
know the column) get NULL. Coordinate with the `movira_api` owners before running it on prod.

Run on the **core** schema (`movira_core_{env}` / `movira_core`), dev first, then prod, in a quiet window.

## Step 1: check whether the column already exists (read-only)

```sql
SELECT COUNT(*) AS has_user_id
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'movira_core_dev'        -- change to movira_core on prod
  AND TABLE_NAME = 'log_request'
  AND COLUMN_NAME = 'user_id';
```

If the result is `1`, skip Step 2.

## Step 2: add the column

```sql
ALTER TABLE `movira_core_dev`.`log_request`
    ADD COLUMN `user_id` VARCHAR(64) NULL AFTER `username`,
    ALGORITHM=INPLACE, LOCK=NONE;
```

`VARCHAR(64)` matches `app_user.user_id`. If `ALGORITHM=INPLACE, LOCK=NONE` is refused on the partitioned table,
drop that clause; the change is still quick for a nullable column, but check the table size first.

## Step 3 (optional): index for per-user lookup

```sql
CREATE INDEX `idx_log_request_user_ts`
    ON `movira_core_dev`.`log_request` (`user_id`, `timestamp`);
```

Only needed when support or audit queries filter by user. Skip it if they are rare.

## Order of deploy

1. Run Step 2 on the target schema.
2. Deploy the code (`v2/helpers/error_handler.php` inserts `user_id`).

If the code is deployed first, the INSERT fails with "Unknown column" and falls back to the JSONL file in
`v2/storage/logs/`. No request is failed by this, but the DB row is lost until the column exists.

## Verification

```sql
SELECT request_id, username, user_id, endpoint, timestamp
FROM `movira_core_dev`.`log_request`
ORDER BY timestamp DESC
LIMIT 20;
```

After a login and a profile call from the app, the newest rows should carry the same `user_id` as the
`app_user.user_id` of that account. Rows older than the deploy have NULL, which is expected.
