<?php
// Reference lookups for dropdowns and labels on transaction screens (BE-HR-02 follow-up).
//   GET /v2/lookup/{entity}?search=&page=&limit=   -> { data: [...], pagination: {...} }
//   GET /v2/lookup/{supplier|customer}?sort=outstanding -> same, partners with an open balance first
//   GET /v2/lookup/{entity}/{id}                   -> one row
//
// Rows have the same shape as the master list/detail (same columns, same outstanding fields on
// customer/supplier lists), so the frontend mappers keep working. Any logged-in user can read these.
// The master endpoints themselves need `master.<entity>.view` (see docs/migrations/v69_master_view_permissions.md).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/finance_payment.php';

// table: master table · scoped: filtered by company_id · order: list sort column
// search: columns matched by ?search= · outstanding: FK in finance_payment for the outstanding fields
const LOOKUP_ENTITIES = [
    'origin'             => ['table' => 'origin',             'scoped' => false, 'order' => 'origin_name',   'search' => ['origin_name']],
    'unit-of-measure'    => ['table' => 'unit_of_measure',    'scoped' => false, 'order' => 'uom_name',      'search' => ['uom_name']],
    'currency'           => ['table' => 'currency',           'scoped' => false, 'order' => 'currency_code', 'search' => ['currency_code', 'currency_name']],
    'ppn-type'           => ['table' => 'ppn_type',           'scoped' => false, 'order' => 'ppn_name',      'search' => ['ppn_name']],
    'purchase-status'    => ['table' => 'purchase_status',    'scoped' => false, 'order' => 'status_name',   'search' => ['status_name']],
    'purchase-type'      => ['table' => 'purchase_type',      'scoped' => false, 'order' => 'type_name',     'search' => ['type_name']],
    'sales-status'       => ['table' => 'sales_status',       'scoped' => false, 'order' => 'status_name',   'search' => ['status_name']],
    'ship-via'           => ['table' => 'ship_via',           'scoped' => false, 'order' => 'ship_name',     'search' => ['ship_name']],
    'payment-method'     => ['table' => 'payment_method',     'scoped' => false, 'order' => 'method_name',   'search' => ['method_name']],
    'payment-term'       => ['table' => 'payment_term',       'scoped' => false, 'order' => 'term_name',     'search' => ['term_name']],
    'finance-category'   => ['table' => 'finance_category',   'scoped' => false, 'order' => 'category_name', 'search' => ['category_name']],
    'shipment-period'    => ['table' => 'shipment_period',    'scoped' => false, 'order' => 'sort_order',    'search' => ['period_name']],
    'account-code'       => ['table' => 'account_code',       'scoped' => true,  'order' => 'account_code',  'search' => ['account_code', 'account_code_name']],
    'bank-account'       => ['table' => 'bank_account',       'scoped' => true,  'order' => 'bank_name',     'search' => ['bank_number', 'bank_name']],
    'customer'           => ['table' => 'customer',           'scoped' => true,  'order' => 'customer_name', 'search' => ['customer_name', 'customer_pic_name'], 'outstanding' => 'customer_id'],
    'supplier'           => ['table' => 'supplier',           'scoped' => true,  'order' => 'supplier_name', 'search' => ['supplier_name', 'supplier_pic_name'], 'outstanding' => 'supplier_id'],
    'product'            => ['table' => 'product',            'scoped' => true,  'order' => 'product_name',  'search' => ['product_name', 'product_code', 'hs_code']],
    'warehouse-location' => ['table' => 'warehouse_location', 'scoped' => true,  'order' => 'location_name', 'search' => ['location_name', 'address']],
];

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

$entity_key = route_action();
$config     = LOOKUP_ENTITIES[$entity_key] ?? null;
if ($config === null) {
    jsonResponse(404, 'Unknown lookup');
    exit;
}
$lookup_id = route_param(4);

try {
    $conn       = getConn();
    $company    = mysqli_real_escape_string($conn, $company_id);
    $table      = APP_SCHEMA . '.' . $config['table'];
    $where      = 't.deleted_at IS NULL';
    if ($config['scoped']) {
        $where .= " AND t.company_id = '$company'";
    }

    // Single row: same as the master detail (no outstanding fields).
    if ($lookup_id !== '') {
        $id     = mysqli_real_escape_string($conn, $lookup_id);
        $result = mysqli_query($conn, "SELECT t.* FROM $table t WHERE $where AND t.id = '$id' LIMIT 1");
        $row    = $result ? mysqli_fetch_assoc($result) : null;
        if (!$row) {
            jsonResponse(404, 'Not found');
            exit;
        }
        jsonResponse(200, 'Found', $row);
        exit;
    }

    // List: same as the master list, including outstanding fields for customer/supplier.
    $select = 't.*';
    $join   = '';
    if (!empty($config['outstanding'])) {
        $fk      = $config['outstanding'];
        $balance = financeInvoiceBalanceSql($fk, $company);
        // outstanding_amount: every open invoice (the AR/AP report figure), pending approval included.
        // payable_amount: only open invoices with no payment waiting for approval, i.e. what can still be paid.
        $join   = "LEFT JOIN (
                SELECT party_id AS $fk, SUM(outstanding) AS outstanding_amount
                FROM ($balance) b
                WHERE b.outstanding > 0
                GROUP BY party_id
            ) fpo ON fpo.$fk = t.id
            LEFT JOIN (
                SELECT b.party_id AS $fk, SUM(b.outstanding) AS payable_amount
                FROM ($balance) b
                WHERE b.outstanding > 0
                  AND NOT EXISTS (
                    SELECT 1 FROM " . APP_SCHEMA . ".finance_payment p
                    WHERE p.company_id = '$company' AND p.$fk = b.party_id AND p.invoice_number = b.invoice_number
                      AND p.payment_date IS NOT NULL AND p.transaction_status IN ('draft', 'submitted', 'partially_approved')
                      AND p.deleted_at IS NULL
                  )
                GROUP BY b.party_id
            ) fpp ON fpp.$fk = t.id";
        $select = 't.*, COALESCE(fpo.outstanding_amount, 0) AS outstanding_amount, COALESCE(fpp.payable_amount, 0) AS payable_amount';
    }

    $page   = max(1, (int)($_GET['page'] ?? 1));
    $limit  = min(100, max(1, (int)($_GET['limit'] ?? 10)));
    $offset = ($page - 1) * $limit;

    $search = trim((string)($_GET['search'] ?? ''));
    if ($search !== '') {
        $needle = str_replace(['%', '_'], ['\%', '\_'], mysqli_real_escape_string($conn, $search));
        $clauses = array_map(fn($column) => "t.$column LIKE '%$needle%'", $config['search']);
        $where  .= ' AND (' . implode(' OR ', $clauses) . ')';
    }

    // sort=outstanding (customer/supplier only): partners with a payable balance first, then partners whose
    // balance is only waiting for approval, then the rest by name. Sorted in SQL so pagination and search stay consistent.
    $order = "t.{$config['order']} ASC";
    if (($_GET['sort'] ?? '') === 'outstanding' && !empty($config['outstanding'])) {
        $order = "COALESCE(fpp.payable_amount, 0) > 0 DESC, COALESCE(fpp.payable_amount, 0) DESC,
            COALESCE(fpo.outstanding_amount, 0) > 0 DESC, COALESCE(fpo.outstanding_amount, 0) DESC,
            t.{$config['order']} ASC";
    }

    $result = mysqli_query($conn, "SELECT $select FROM $table t $join WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset");
    $count  = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $table t WHERE $where");
    $total  = $count ? (int)mysqli_fetch_assoc($count)['total'] : 0;

    $data = [];
    if ($result) {
        foreach (mysqli_fetch_all($result, MYSQLI_ASSOC) as $row) {
            if (!empty($config['outstanding'])) {
                $row['outstanding_amount'] = bcadd((string)$row['outstanding_amount'], '0', 2);
                $row['has_outstanding']    = bccomp($row['outstanding_amount'], '0', 2) > 0;
                $row['payable_amount']          = bcadd((string)$row['payable_amount'], '0', 2);
                $row['has_payable_outstanding'] = bccomp($row['payable_amount'], '0', 2) > 0;
            }
            $data[] = $row;
        }
    }

    jsonResponse(200, 'Lookup found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
} catch (Exception $e) {
    handleModuleException($e);
}
