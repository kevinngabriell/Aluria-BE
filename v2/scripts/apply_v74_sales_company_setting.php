<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Applies v74_sales_company_setting.md — schema only. Idempotent (information_schema guard).
 *
 * Usage: php v2/scripts/apply_v74_sales_company_setting.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';

$conn   = getConn();
$schema = APP_SCHEMA;

echo "Target schema: $schema\n\n";

$res = $conn->query("SELECT 1 FROM information_schema.tables
    WHERE table_schema = '$schema' AND table_name = 'sales_company_setting' LIMIT 1");
if ($res && $res->num_rows > 0) {
    echo "sales_company_setting already exists, skipping.\n";
} else {
    echo "Creating sales_company_setting...\n";
    if (!$conn->query("CREATE TABLE `$schema`.`sales_company_setting` (
        `company_id` VARCHAR(50) NOT NULL PRIMARY KEY,
        `sales_invoice_tax_method` VARCHAR(32) NOT NULL DEFAULT 'item_tax',
        `created_by` VARCHAR(50) NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_by` VARCHAR(50) NULL,
        `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci")) {
        throw new Exception($conn->error);
    }
}

echo "\nDone.\n";
