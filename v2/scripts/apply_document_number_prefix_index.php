<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * BE-TRX-22: document-number search is now a prefix match (`col LIKE 'abc%'`) instead of a
 * contains match (`col LIKE '%abc%'`). A prefix match can use a B-tree index; a leading wildcard
 * cannot. This script adds one index per searched document-number column.
 * Idempotent: an index is created only if it is missing.
 *
 * Usage: php v2/scripts/apply_document_number_prefix_index.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';

$conn   = getConn();
$schema = APP_SCHEMA;

// table => [column, index name]
const DOC_NUMBER_INDEXES = [
    'purchase_order'      => ['po_display_number',      'idx_purchase_order_po_display_number'],
    'purchase_invoice'    => ['invoice_display_number', 'idx_purchase_invoice_display_number'],
    'sales_order'         => ['so_display_number',      'idx_sales_order_so_display_number'],
    'sales_delivery'      => ['do_display_number',      'idx_sales_delivery_do_display_number'],
    'sales_invoice'       => ['invoice_display_number', 'idx_sales_invoice_display_number'],
    'sales_sppb'          => ['sppb_display_number',    'idx_sales_sppb_sppb_display_number'],
    'finance_transaction' => ['voucher_number',         'idx_finance_transaction_voucher_number'],
    'finance_payment'     => ['invoice_number',         'idx_finance_payment_invoice_number'],
];

echo "Target schema: $schema\n\n";

foreach (DOC_NUMBER_INDEXES as $table => [$column, $index]) {
    $exists = $conn->query("SELECT 1 FROM information_schema.statistics
        WHERE table_schema = '$schema' AND table_name = '$table' AND index_name = '$index' LIMIT 1");
    if ($exists && $exists->num_rows > 0) {
        echo "= $table.$column: index $index exists\n";
        continue;
    }
    $conn->query("ALTER TABLE $schema.$table ADD INDEX $index ($column)");
    echo "+ $table.$column: index $index added\n";
}

echo "\nDone.\n";
