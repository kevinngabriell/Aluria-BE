<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Applies v58_warehouse_company_setting.md — schema only.
 * Idempotent: every CREATE checks information_schema first.
 *
 * Usage: php v2/scripts/apply_v58_warehouse_company_setting.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';

$conn = getConn();

function tableExists(mysqli $conn, string $schema, string $table): bool {
    $res = $conn->query("SELECT 1 FROM information_schema.tables
        WHERE table_schema = '$schema' AND table_name = '$table' LIMIT 1");
    return $res && $res->num_rows > 0;
}

$schema = APP_SCHEMA;

echo "Target schema: $schema\n\n";

if (!tableExists($conn, $schema, 'warehouse_company_setting')) {
    echo "Creating warehouse_company_setting...\n";
    if (!$conn->query("CREATE TABLE `$schema`.`warehouse_company_setting` (
        `company_id` VARCHAR(50) NOT NULL PRIMARY KEY,
        `qc_hold_enabled` TINYINT(1) NOT NULL DEFAULT 1,
        `fifo_enabled` TINYINT(1) NOT NULL DEFAULT 1,
        `created_by` VARCHAR(50) NOT NULL,
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_by` VARCHAR(50) NULL,
        `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci")) {
        throw new Exception($conn->error);
    }
} else { echo "warehouse_company_setting already exists, skipping.\n"; }

echo "\nDone.\n";
