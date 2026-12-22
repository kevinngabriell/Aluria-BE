<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Applies v56_warehouse_receive_delivery_link.md — schema + permission seed.
 * Idempotent: every ALTER/INSERT checks information_schema / existing rows first.
 *
 * Usage: php v2/scripts/apply_v56_warehouse_receive_delivery_link.php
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
$core   = CORE_SCHEMA;

echo "Target schema: $schema / $core\n\n";

// --- warehouse_lot ---------------------------------------------------------
if (!columnExists($conn, $schema, 'warehouse_lot', 'qc_status')) {
    echo "Adding warehouse_lot.qc_status...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_lot` ADD COLUMN `qc_status` ENUM('pending','passed','hold') NOT NULL DEFAULT 'passed' AFTER `product_id`")) {
        throw new Exception($conn->error);
    }
} else { echo "warehouse_lot.qc_status already exists, skipping.\n"; }

if (!columnExists($conn, $schema, 'warehouse_lot', 'source_module')) {
    echo "Adding warehouse_lot.source_module / source_document_id...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_lot` ADD COLUMN `source_module` VARCHAR(50) NULL AFTER `qc_status`, ADD COLUMN `source_document_id` CHAR(36) NULL AFTER `source_module`")) {
        throw new Exception($conn->error);
    }
} else { echo "warehouse_lot.source_module already exists, skipping.\n"; }

if (!indexExists($conn, $schema, 'warehouse_lot', 'idx_warehouse_lot_source')) {
    echo "Adding warehouse_lot index idx_warehouse_lot_source...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_lot` ADD INDEX `idx_warehouse_lot_source` (`source_module`, `source_document_id`)")) {
        throw new Exception($conn->error);
    }
} else { echo "idx_warehouse_lot_source already exists, skipping.\n"; }

if (!indexExists($conn, $schema, 'warehouse_lot', 'idx_warehouse_lot_qc_status')) {
    echo "Adding warehouse_lot index idx_warehouse_lot_qc_status...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_lot` ADD INDEX `idx_warehouse_lot_qc_status` (`company_id`, `product_id`, `qc_status`)")) {
        throw new Exception($conn->error);
    }
} else { echo "idx_warehouse_lot_qc_status already exists, skipping.\n"; }

// --- warehouse_transaction ---------------------------------------------------
if (!columnExists($conn, $schema, 'warehouse_transaction', 'source_module')) {
    echo "Adding warehouse_transaction.source_module / source_document_id...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_transaction` ADD COLUMN `source_module` VARCHAR(50) NULL, ADD COLUMN `source_document_id` CHAR(36) NULL")) {
        throw new Exception($conn->error);
    }
} else { echo "warehouse_transaction.source_module already exists, skipping.\n"; }

if (!indexExists($conn, $schema, 'warehouse_transaction', 'uniq_warehouse_transaction_source')) {
    echo "Adding warehouse_transaction unique index uniq_warehouse_transaction_source...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`warehouse_transaction` ADD UNIQUE INDEX `uniq_warehouse_transaction_source` (`company_id`, `source_module`, `source_document_id`)")) {
        throw new Exception($conn->error);
    }
} else { echo "uniq_warehouse_transaction_source already exists, skipping.\n"; }

// --- purchase_receive ---------------------------------------------------
if (!columnExists($conn, $schema, 'purchase_receive', 'location_id')) {
    echo "Adding purchase_receive.location_id / qc_hold...\n";
    if (!$conn->query("ALTER TABLE `$schema`.`purchase_receive` ADD COLUMN `location_id` CHAR(36) NULL AFTER `ship_via_id`, ADD COLUMN `qc_hold` TINYINT(1) NOT NULL DEFAULT 0 AFTER `location_id`")) {
        throw new Exception($conn->error);
    }
} else { echo "purchase_receive.location_id already exists, skipping.\n"; }

// --- permission seed ---------------------------------------------------
$app_id = APP_ID;
if (!$app_id) {
    echo "\nAPP_ID is not set in .env — skipping permission seed. Seed warehouse.qc.view / warehouse.qc.release manually.\n";
} else {
    $app_id_sql = $conn->real_escape_string($app_id);
    $keys = [
        'warehouse.qc.view'    => 'View QC Hold',
        'warehouse.qc.release' => 'Release QC Hold',
    ];
    foreach ($keys as $key => $label) {
        $exists = $conn->query("SELECT permission_id FROM `$core`.`app_permission` WHERE app_id = '$app_id_sql' AND permission_key = '$key' LIMIT 1");
        if ($exists && $exists->num_rows > 0) {
            $permission_id = $exists->fetch_assoc()['permission_id'];
            echo "Permission $key already exists, skipping insert.\n";
        } else {
            $permission_id = $conn->query("SELECT UUID()")->fetch_row()[0];
            $label_sql = $conn->real_escape_string($label);
            $desc_sql  = $conn->real_escape_string("$label ($key)");
            if (!$conn->query("INSERT INTO `$core`.`app_permission` (permission_id, app_id, permission_key, module, label, description)
                VALUES ('$permission_id', '$app_id_sql', '$key', 'Warehouse', '$label_sql', '$desc_sql')")) {
                throw new Exception($conn->error);
            }
            echo "Inserted permission $key.\n";
        }

        // Grant to every role named "Business Owner" for this app (same default v53 used for ambiguous keys).
        $granted = $conn->query("SELECT rp.app_role_id FROM `$core`.`app_role_permission` rp
            JOIN `$core`.`app_role` r ON r.app_role_id = rp.app_role_id
            WHERE rp.permission_id = '$permission_id'");
        $alreadyGrantedRoles = $granted ? array_column($granted->fetch_all(MYSQLI_ASSOC), 'app_role_id') : [];

        $owners = $conn->query("SELECT app_role_id FROM `$core`.`app_role` WHERE app_id = '$app_id_sql' AND role_name = 'Business Owner'");
        if ($owners) {
            foreach ($owners->fetch_all(MYSQLI_ASSOC) as $role) {
                if (in_array($role['app_role_id'], $alreadyGrantedRoles, true)) continue;
                if (!$conn->query("INSERT INTO `$core`.`app_role_permission` (app_role_id, permission_id, created_at)
                    VALUES ('{$role['app_role_id']}', '$permission_id', NOW())")) {
                    throw new Exception($conn->error);
                }
                echo "Granted $key to role {$role['app_role_id']}.\n";
            }
        }
    }
}

echo "\nDone.\n";
