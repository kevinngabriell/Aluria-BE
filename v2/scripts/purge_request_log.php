<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }

/**
 * BE-CORE-21: retention for CORE_SCHEMA.log_request, which every API request writes to.
 *
 * Deletes rows older than --days (default 30) in small batches so the delete does not hold a long
 * lock on the table shared by all Movira apps. Dry run unless --execute is given.
 *
 *   php v2/scripts/purge_request_log.php                 # count only
 *   php v2/scripts/purge_request_log.php --days=60       # count, 60-day retention
 *   php v2/scripts/purge_request_log.php --execute       # delete (schedule daily, e.g. cron)
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../connection/db.php';

$days    = 30;
$execute = false;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--execute') {
        $execute = true;
    } elseif (preg_match('/^--days=(\d+)$/', $arg, $m)) {
        $days = (int)$m[1];
    } else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(2);
    }
}
if ($days < 1) {
    fwrite(STDERR, "--days must be at least 1\n");
    exit(2);
}

$BATCH_SIZE = 5000;
$conn   = getConn();
$table  = CORE_SCHEMA . '.log_request';
$cutoff = date('Y-m-d H:i:s', time() - $days * 86400);

$count_stmt = $conn->prepare("SELECT COUNT(*) FROM $table WHERE timestamp < ?");
$count_stmt->bind_param('s', $cutoff);
$count_stmt->execute();
$to_delete = (int)$count_stmt->get_result()->fetch_row()[0];
$count_stmt->close();

echo "Target: $table\n";
echo "Cutoff: rows with timestamp < $cutoff ($days days)\n";
echo "Rows to delete: $to_delete\n";

if (!$execute) {
    echo "Dry run. Re-run with --execute to delete.\n";
    exit(0);
}

$del_stmt = $conn->prepare("DELETE FROM $table WHERE timestamp < ? LIMIT $BATCH_SIZE");
$deleted  = 0;
do {
    $del_stmt->bind_param('s', $cutoff);
    if (!$del_stmt->execute()) {
        fwrite(STDERR, "Delete failed after $deleted rows: " . $conn->error . "\n");
        exit(1);
    }
    $batch = $del_stmt->affected_rows;
    $deleted += $batch;
} while ($batch === $BATCH_SIZE);
$del_stmt->close();

echo "Deleted: $deleted\n";
