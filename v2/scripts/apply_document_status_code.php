<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * BE-TRX-24: adds the stable status_code column to purchase_status and sales_status, then fills it
 * for the built-in statuses (Draft, Approved, Rejected) by matching their current label.
 * Admin-created statuses keep status_code NULL. Renaming a label later does not affect the code.
 * Idempotent: the column and index are created only if missing, and codes are set only where NULL.
 *
 * Usage: php v2/scripts/apply_document_status_code.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';
require __DIR__ . '/../helpers/document_common.php';

$conn = getConn();
$schema = APP_SCHEMA;

function columnExistsForStatus(mysqli $conn, string $schema, string $table, string $column): bool {
    $res = $conn->query("SELECT 1 FROM information_schema.columns
        WHERE table_schema = '$schema' AND table_name = '$table' AND column_name = '$column' LIMIT 1");
    return $res && $res->num_rows > 0;
}

function indexExistsForStatus(mysqli $conn, string $schema, string $table, string $index): bool {
    $res = $conn->query("SELECT 1 FROM information_schema.statistics
        WHERE table_schema = '$schema' AND table_name = '$table' AND index_name = '$index' LIMIT 1");
    return $res && $res->num_rows > 0;
}

echo "Target schema: $schema\n\n";

foreach ([DOCUMENT_STATUS_TABLE_PURCHASE, DOCUMENT_STATUS_TABLE_SALES] as $table) {
    echo "== $table\n";

    if (!columnExistsForStatus($conn, $schema, $table, 'status_code')) {
        $conn->query("ALTER TABLE $schema.$table ADD COLUMN status_code VARCHAR(20) NULL AFTER status_name");
        echo "  + column status_code added\n";
    } else {
        echo "  = column status_code exists\n";
    }

    if (!indexExistsForStatus($conn, $schema, $table, "idx_{$table}_status_code")) {
        $conn->query("ALTER TABLE $schema.$table ADD INDEX idx_{$table}_status_code (status_code)");
        echo "  + index idx_{$table}_status_code added\n";
    } else {
        echo "  = index idx_{$table}_status_code exists\n";
    }

    foreach (statusCodesForTable($table) as $label => $code) {
        $label_sql = $conn->real_escape_string($label);
        $code_sql  = $conn->real_escape_string($code);
        $conn->query("UPDATE $schema.$table SET status_code = '$code_sql'
            WHERE status_code IS NULL AND deleted_at IS NULL AND LOWER(TRIM(status_name)) = LOWER('$label_sql')");
        echo "  label '$label' -> $code: " . $conn->affected_rows . " row(s) coded\n";
    }

    $dup = $conn->query("SELECT status_code, COUNT(*) AS n FROM $schema.$table
        WHERE status_code IS NOT NULL AND deleted_at IS NULL GROUP BY status_code HAVING n > 1");
    if ($dup && $dup->num_rows > 0) {
        echo "  WARNING: duplicate active status_code rows, resolve manually:\n";
        while ($row = $dup->fetch_assoc()) {
            echo "    {$row['status_code']} x{$row['n']}\n";
        }
    }

    $missing = [];
    foreach (statusCodesForTable($table) as $label => $code) {
        $check = $conn->query("SELECT 1 FROM $schema.$table WHERE status_code = '" . $conn->real_escape_string($code) . "' AND deleted_at IS NULL LIMIT 1");
        if (!$check || $check->num_rows === 0) {
            $missing[] = "$label ($code)";
        }
    }
    echo $missing
        ? "  WARNING: no active row for: " . implode(', ', $missing) . " — approvals will fail until it exists\n"
        : "  OK: every built-in status has an active coded row\n";
    echo "\n";
}

echo "Done.\n";
