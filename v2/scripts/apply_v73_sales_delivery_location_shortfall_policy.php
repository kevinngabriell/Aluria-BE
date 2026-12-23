<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Applies v73_sales_delivery_location_shortfall_policy.md — schema only.
 * Idempotent: each ALTER checks information_schema first.
 *
 * Usage: php v2/scripts/apply_v73_sales_delivery_location_shortfall_policy.php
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

if (!columnExists($conn, $schema, 'sales_delivery', 'location_id')) {
    echo "Adding sales_delivery.location_id...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`sales_delivery`
        ADD COLUMN `location_id` VARCHAR(50) NULL AFTER `sales_order_id`")) {
        throw new Exception($conn->error);
    }
} else { echo "sales_delivery.location_id already exists, skipping.\n"; }

if (!columnExists($conn, $schema, 'warehouse_company_setting', 'shortfall_policy')) {
    echo "Adding warehouse_company_setting.shortfall_policy...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_company_setting`
        ADD COLUMN `shortfall_policy` VARCHAR(32) NOT NULL DEFAULT 'block' AFTER `auto_stock_in_enabled`")) {
        throw new Exception($conn->error);
    }
} else { echo "warehouse_company_setting.shortfall_policy already exists, skipping.\n"; }

echo "\nDone.\n";
