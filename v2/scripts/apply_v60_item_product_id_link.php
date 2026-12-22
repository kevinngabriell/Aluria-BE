<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Applies v60_item_product_id_link.md — schema only (no permission seed).
 * Idempotent: every ALTER checks information_schema first.
 *
 * Usage: php v2/scripts/apply_v60_item_product_id_link.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';

$conn = getConn();

function columnExists(mysqli $conn, string $schema, string $table, string $column): bool {
    $res = $conn->query("SELECT 1 FROM information_schema.columns
        WHERE table_schema = '$schema' AND table_name = '$table' AND column_name = '$column' LIMIT 1");
    return $res && $res->num_rows > 0;
}

function indexExists(mysqli $conn, string $schema, string $table, string $indexName): bool {
    $res = $conn->query("SELECT 1 FROM information_schema.statistics
        WHERE table_schema = '$schema' AND table_name = '$table' AND index_name = '$indexName' LIMIT 1");
    return $res && $res->num_rows > 0;
}

$schema = APP_SCHEMA;

echo "Target schema: $schema\n\n";

$tables = [
    'purchase_order_item',
    'purchase_receive_item',
    'purchase_invoice_item',
    'sales_order_item',
    'sales_sppb_item',
    'sales_delivery_item',
    'sales_invoice_item',
    'sales_profit_item',
];

foreach ($tables as $table) {
    if (!columnExists($conn, $schema, $table, 'product_id')) {
        echo "Adding $table.product_id...\n";
        if (!$conn->query("ALTER TABLE `$schema`.`$table` ADD COLUMN `product_id` CHAR(36) NULL AFTER `product_name`")) {
            throw new Exception($conn->error);
        }
    } else {
        echo "$table.product_id already exists, skipping.\n";
    }

    $index_name = "idx_{$table}_product_id";
    if (!indexExists($conn, $schema, $table, $index_name)) {
        echo "Adding $table index $index_name...\n";
        if (!$conn->query("ALTER TABLE `$schema`.`$table` ADD INDEX `$index_name` (`product_id`)")) {
            throw new Exception($conn->error);
        }
    } else {
        echo "$index_name already exists, skipping.\n";
    }
}

echo "\nDone.\n";
