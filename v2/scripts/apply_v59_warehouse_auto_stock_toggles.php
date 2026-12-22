<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Applies v59_warehouse_auto_stock_toggles.md — schema only.
 * Idempotent: the ALTER checks information_schema first.
 *
 * Usage: php v2/scripts/apply_v59_warehouse_auto_stock_toggles.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';

$conn = getConn();

function columnExists(mysqli $conn, string $schema, string $table, string $column): bool {
    $res = $conn->query("SELECT 1 FROM information_schema.columns
        WHERE table_schema = '$schema' AND table_name = '$table' AND column_name = '$column' LIMIT 1");
    return $res && $res->num_rows > 0;
}

$schema = APP_SCHEMA;

echo "Target schema: $schema\n\n";

if (!columnExists($conn, $schema, 'warehouse_company_setting', 'auto_stock_in_enabled')) {
    echo "Adding warehouse_company_setting.auto_stock_in_enabled...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_company_setting`
        ADD COLUMN `auto_stock_in_enabled` TINYINT(1) NOT NULL DEFAULT 1 AFTER `fifo_enabled`")) {
        throw new Exception($conn->error);
    }
} else { echo "warehouse_company_setting.auto_stock_in_enabled already exists, skipping.\n"; }

echo "\nDone.\n";
