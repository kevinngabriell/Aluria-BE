<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Read-only dry run for v60_item_product_id_link.md.
 *
 * For each of the 8 item tables, looks at rows where product_id IS NULL and
 * deleted_at IS NULL (i.e. rows created before v60, or created after v60
 * without a product_id), and attempts to match product_name (trimmed,
 * lowercased) against that row's own company's product master (also
 * trimmed/lowercased, not soft-deleted). Prints, per table, how many rows
 * would resolve to exactly one product, zero products, or more than one
 * product (ambiguous — e.g. the company has two products whose names collide
 * after trim/lowercase).
 *
 * This script performs NO writes — it is a reporting aid for deciding whether
 * (and how) to backfill product_id on existing rows. Run it with:
 *
 *   php v2/scripts/report_v60_legacy_product_name_matches.php
 */

require __DIR__ . '/../config.php';
require __DIR__ . '/../connection/db.php';

$conn = getConn();
$schema = APP_SCHEMA;

echo "Target schema: $schema\n";
echo "(read-only — no rows are modified by this script)\n\n";

// Each entry: [item table, FK column on the item table, header table, header PK column]
// company_id is resolved by joining item -> header on that FK/PK pair, exactly the
// way findProductIdByName()'s callers already resolve company_id for each module.
$tables = [
    ['purchase_order_item',   'purchase_order_id',   'purchase_order',   'id'],
    ['purchase_receive_item', 'purchase_receive_id', 'purchase_receive', 'id'],
    ['purchase_invoice_item', 'purchase_invoice_id', 'purchase_invoice', 'id'],
    ['sales_order_item',      'sales_order_id',      'sales_order',      'id'],
    ['sales_sppb_item',       'sales_sppb_id',        'sales_sppb',       'id'],
    ['sales_delivery_item',   'sales_delivery_id',   'sales_delivery',   'id'],
    ['sales_invoice_item',    'sales_invoice_id',    'sales_invoice',    'id'],
    ['sales_profit_item',     'sales_profit_id',     'sales_profit',     'id'],
];

$grand_total = ['one' => 0, 'zero' => 0, 'ambiguous' => 0];

foreach ($tables as [$item_table, $fk_column, $header_table, $header_pk]) {
    $sql = "
        SELECT
            CASE
                WHEN match_count = 0 THEN 'zero'
                WHEN match_count = 1 THEN 'one'
                ELSE 'ambiguous'
            END AS bucket,
            COUNT(*) AS total
        FROM (
            SELECT
                i.id,
                (
                    SELECT COUNT(*)
                    FROM `$schema`.`product` p
                    WHERE p.company_id = h.company_id
                      AND p.deleted_at IS NULL
                      AND LOWER(TRIM(p.product_name)) = LOWER(TRIM(i.product_name))
                ) AS match_count
            FROM `$schema`.`$item_table` i
            JOIN `$schema`.`$header_table` h ON h.`$header_pk` = i.`$fk_column`
            WHERE i.product_id IS NULL AND i.deleted_at IS NULL
        ) t
        GROUP BY bucket
    ";

    $result = $conn->query($sql);
    if (!$result) {
        echo "$item_table: query failed — " . $conn->error . "\n";
        continue;
    }

    $counts = ['one' => 0, 'zero' => 0, 'ambiguous' => 0];
    while ($row = $result->fetch_assoc()) {
        $counts[$row['bucket']] = (int)$row['total'];
    }

    foreach ($counts as $bucket => $count) {
        $grand_total[$bucket] += $count;
    }

    $total_rows = array_sum($counts);
    printf(
        "%-22s total_unmigrated=%-6d one_match=%-6d zero_matches=%-6d ambiguous=%-6d\n",
        $item_table,
        $total_rows,
        $counts['one'],
        $counts['zero'],
        $counts['ambiguous']
    );
}

echo "\n--------------------------------------------------------------------\n";
printf(
    "TOTAL                  one_match=%-6d zero_matches=%-6d ambiguous=%-6d\n",
    $grand_total['one'],
    $grand_total['zero'],
    $grand_total['ambiguous']
);
echo "\nNo rows were modified. This is a report only.\n";
