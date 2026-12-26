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
// active: flag column for ?active_only=1 (R2-FE-92). Only the list is filtered; ?id still returns archived rows,
//         so a label for a value that was chosen earlier can still be shown.
// columns: WHITELIST (R2-BE-107). Only these columns leave the server. Audit and metadata columns
// (created_by, updated_at, deleted_at, company_id, ...) and any column not listed are never selected.
// Add a column here only when a dropdown or label on a transaction screen reads it.
const LOOKUP_ENTITIES = [
    'origin'             => ['table' => 'origin',             'scoped' => false, 'order' => 'origin_name',   'search' => ['origin_name'],
        'columns' => ['id', 'origin_name', 'region_id', 'is_free_trade', 'is_domestic']],
    'unit-of-measure'    => ['table' => 'unit_of_measure',    'scoped' => false, 'order' => 'uom_name',      'search' => ['uom_name'],
        'columns' => ['id', 'uom_name', 'conversion_factor']],
    'currency'           => ['table' => 'currency',           'scoped' => false, 'order' => 'currency_code', 'search' => ['currency_code', 'currency_name'],
        'columns' => ['id', 'currency_code', 'currency_symbol', 'currency_name']],
    'ppn-type'           => ['table' => 'ppn_type',           'scoped' => false, 'order' => 'ppn_name',      'search' => ['ppn_name'],
        'columns' => ['id', 'ppn_name', 'ppn_percentage']],
    'purchase-status'    => ['table' => 'purchase_status',    'scoped' => false, 'order' => 'status_name',   'search' => ['status_name'],
        'columns' => ['id', 'status_name']],
    'purchase-type'      => ['table' => 'purchase_type',      'scoped' => false, 'order' => 'type_name',     'search' => ['type_name'],
        'columns' => ['id', 'type_name', 'vat_applicable', 'number_format', 'sequence_digits']],
    'sales-status'       => ['table' => 'sales_status',       'scoped' => false, 'order' => 'status_name',   'search' => ['status_name'],
        'columns' => ['id', 'status_name']],
    'ship-via'           => ['table' => 'ship_via',           'scoped' => false, 'order' => 'ship_name',     'search' => ['ship_name'],
        'columns' => ['id', 'ship_name']],
    'payment-method'     => ['table' => 'payment_method',     'scoped' => false, 'order' => 'method_name',   'search' => ['method_name'],
        'columns' => ['id', 'method_name']],
    'payment-term'       => ['table' => 'payment_term',       'scoped' => false, 'order' => 'term_name',     'search' => ['term_name'],
        'columns' => ['id', 'term_name', 'days']],
    'finance-category'   => ['table' => 'finance_category',   'scoped' => false, 'order' => 'category_name', 'search' => ['category_name'],
        'columns' => ['id', 'category_name', 'category_type', 'voucher_kind']],
    'shipment-period'    => ['table' => 'shipment_period',    'scoped' => false, 'order' => 'sort_order',    'search' => ['period_name'],
        'columns' => ['id', 'period_name', 'sort_order']],
    'account-code'       => ['table' => 'account_code',       'scoped' => true,  'order' => 'account_code',  'search' => ['account_code', 'account_code_name'],
        'columns' => ['id', 'account_code', 'account_code_name', 'account_code_name_alias', 'account_type', 'parent_account_code_id', 'is_active', 'is_default_customer_advance']],
    'bank-account'       => ['table' => 'bank_account',       'scoped' => true,  'order' => 'bank_name',     'search' => ['bank_number', 'bank_name'], 'active' => 'is_active',
        'columns' => ['id', 'bank_number', 'bank_name', 'bank_branch', 'currency_id', 'is_primary']],
    'customer'           => ['table' => 'customer',           'scoped' => true,  'order' => 'customer_name', 'search' => ['customer_name', 'customer_pic_name'], 'outstanding' => 'customer_id',
        'columns'    => ['id', 'customer_name', 'customer_address', 'customer_pic_name', 'customer_pic_contact', 'customer_top_days', 'npwp', 'tax_invoice_name', 'tax_invoice_address', 'credit_limit'],
        'restricted' => ['credit_limit' => ['master.customer.view', 'sales_order.create']]],
    'supplier'           => ['table' => 'supplier',           'scoped' => true,  'order' => 'supplier_name', 'search' => ['supplier_name', 'supplier_pic_name'], 'outstanding' => 'supplier_id',
        'columns'    => ['id', 'supplier_name', 'supplier_origin_id', 'supplier_address', 'supplier_phone', 'supplier_pic_name', 'supplier_pic_contact', 'supplier_currency_id', 'supplier_term_id', 'supplier_bank_information', 'npwp', 'tax_invoice_name', 'tax_invoice_address'],
        'restricted' => ['supplier_bank_information' => ['master.supplier.view', 'finance_payment.view', 'purchase_order.create']]],
    'product'            => ['table' => 'product',            'scoped' => true,  'order' => 'product_name',  'search' => ['product_name', 'product_code', 'hs_code'],
        'columns' => ['id', 'product_name', 'product_code', 'product_desc', 'hs_code']],
    'warehouse-location' => ['table' => 'warehouse_location', 'scoped' => true,  'order' => 'location_name', 'search' => ['location_name', 'address'],
        'columns' => ['id', 'location_name', 'address']],
];

/** Daftar kolom SELECT: whitelist per entitas dikurangi kolom tersembunyi (R2-BE-107). */
function lookupSelectList(array $config, array $hidden): string {
    $columns = array_values(array_diff($config['columns'], $hidden));
    if (!in_array('id', $columns, true)) $columns[] = 'id';
    return implode(', ', array_map(fn($c) => "t.`$c`", $columns));
}

// R2-BE-107: kolom sensitif (limit kredit, info rekening supplier, nomor rekening bank) hanya dikirim bila
// pemanggil punya salah satu izin di 'restricted' (atau 'bank-account' di bawah). Kolom lain tetap seperti sebelumnya.
const LOOKUP_BANK_NUMBER_PERMISSIONS = ['master.bank_account.view', 'finance_payment.view', 'finance_transaction.view'];
// R2-BE-107 / R2-BE-109: saldo (outstanding) hanya bila diminta (?with_balance=1 atau sort=outstanding) dan
// pemanggil punya izin baca keuangan. Saldo dihitung untuk baris satu halaman, kecuali sort=outstanding.
const LOOKUP_BALANCE_PERMISSIONS = ['finance_payment.view', 'finance_transaction.view'];

function lookupHasAnyPermission($conn, $app_role_id, array $keys): bool {
    foreach ($keys as $key) {
        if (userHasPermission($conn, $app_role_id, $key)) return true;
    }
    return false;
}

/** Kolom yang tidak boleh dikirim ke pemanggil ini, dibaca dari 'restricted' per entitas. */
function lookupHiddenColumns($conn, $app_role_id, array $config): array {
    $hidden = [];
    foreach ($config['restricted'] ?? [] as $column => $keys) {
        if (!lookupHasAnyPermission($conn, $app_role_id, $keys)) $hidden[] = $column;
    }
    if (($config['table'] ?? '') === 'bank_account' && !lookupHasAnyPermission($conn, $app_role_id, LOOKUP_BANK_NUMBER_PERMISSIONS)) {
        $hidden[] = 'bank_number';
    }
    return $hidden;
}

function lookupStripHidden(array $row, array $hidden): array {
    foreach ($hidden as $column) unset($row[$column]);
    return $row;
}

/** Subquery saldo per pihak. $party_ids null = semua pihak (dipakai untuk sort=outstanding). */
function lookupBalanceJoin(string $fk, string $company, ?array $party_ids): string {
    $balance = financeInvoiceBalanceSql($fk, $company, null, $party_ids);
    // outstanding_amount: every open invoice (the AR/AP report figure), pending approval included.
    // payable_amount: only open invoices with no payment waiting for approval, i.e. what can still be paid.
    return "LEFT JOIN (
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
}

function lookupFormatBalance(array $row): array {
    $row['outstanding_amount']          = bcadd((string)($row['outstanding_amount'] ?? '0'), '0', 2);
    $row['has_outstanding']             = bccomp($row['outstanding_amount'], '0', 2) > 0;
    $row['payable_amount']              = bcadd((string)($row['payable_amount'] ?? '0'), '0', 2);
    $row['has_payable_outstanding']     = bccomp($row['payable_amount'], '0', 2) > 0;
    return $row;
}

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
    // R2-FE-92: form transaksi baru hanya menawarkan rekening aktif. Rekening diarsipkan tetap bisa dibaca
    // lewat ?id, dan halaman yang melihat riwayat (buku kas, rekonsiliasi) tidak memakai filter ini.
    if (!empty($config['active']) && ($_GET['active_only'] ?? '') === '1') {
        $where .= " AND t.{$config['active']} = 1";
    }

    $app_role_id    = $authUser['app_role_id'] ?? null;
    $hidden_columns = lookupHiddenColumns($conn, $app_role_id, $config); // R2-BE-107

    // Single row: same as the master detail (no outstanding fields).
    if ($lookup_id !== '') {
        $id     = mysqli_real_escape_string($conn, $lookup_id);
        $result = mysqli_query($conn, "SELECT " . lookupSelectList($config, $hidden_columns) . " FROM $table t WHERE $where AND t.id = '$id' LIMIT 1");
        $row    = $result ? mysqli_fetch_assoc($result) : null;
        if (!$row) {
            jsonResponse(404, 'Not found');
            exit;
        }
        jsonResponse(200, 'Found', lookupStripHidden($row, $hidden_columns));
        exit;
    }

    // R2-BE-107 / R2-BE-109: saldo hanya bila diminta dan pemanggil berhak membaca keuangan.
    $fk              = $config['outstanding'] ?? null;
    $want_balance    = $fk !== null && (($_GET['with_balance'] ?? '') === '1' || ($_GET['sort'] ?? '') === 'outstanding');
    $can_balance     = $want_balance && lookupHasAnyPermission($conn, $app_role_id, LOOKUP_BALANCE_PERMISSIONS);
    $sort_by_balance = $can_balance && ($_GET['sort'] ?? '') === 'outstanding';

    $page   = max(1, (int)($_GET['page'] ?? 1));
    $limit  = min(100, max(1, (int)($_GET['limit'] ?? 10)));
    $offset = ($page - 1) * $limit;

    $search = trim((string)($_GET['search'] ?? ''));
    if ($search !== '') {
        $needle = str_replace(['%', '_'], ['\%', '\_'], mysqli_real_escape_string($conn, $search));
        // Kolom tersembunyi tidak ikut dicari, agar nilainya tidak bisa ditebak lewat ?search= (R2-BE-107).
        $search_columns = array_values(array_diff($config['search'], $hidden_columns));
        $clauses = array_map(fn($column) => "t.$column LIKE '%$needle%'", $search_columns ?: ['id']);
        $where  .= ' AND (' . implode(' OR ', $clauses) . ')';
    }

    // sort=outstanding (customer/supplier only): partners with a payable balance first, then partners whose
    // balance is only waiting for approval, then the rest by name. Sorted in SQL so pagination and search stay consistent.
    $order = "t.{$config['order']} ASC";
    if ($sort_by_balance) {
        $order = "COALESCE(fpp.payable_amount, 0) > 0 DESC, COALESCE(fpp.payable_amount, 0) DESC,
            COALESCE(fpo.outstanding_amount, 0) > 0 DESC, COALESCE(fpo.outstanding_amount, 0) DESC,
            t.{$config['order']} ASC";
    }

    $data = [];
    if ($sort_by_balance) {
        // Urutan saldo menuntut semua pihak, jadi saldo dihitung untuk seluruh pihak (diminta eksplisit).
        $join   = lookupBalanceJoin($fk, $company, null);
        $select = lookupSelectList($config, $hidden_columns) . ', COALESCE(fpo.outstanding_amount, 0) AS outstanding_amount, COALESCE(fpp.payable_amount, 0) AS payable_amount';
        $result = mysqli_query($conn, "SELECT $select FROM $table t $join WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset");
        $rows   = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    } else {
        $result = mysqli_query($conn, "SELECT " . lookupSelectList($config, $hidden_columns) . " FROM $table t WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset");
        $rows   = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
        // R2-BE-109: saldo hanya untuk pihak di halaman ini.
        if ($can_balance && $rows) {
            $join    = lookupBalanceJoin($fk, $company, array_column($rows, 'id'));
            $balance = mysqli_query($conn, "SELECT t.id, COALESCE(fpo.outstanding_amount, 0) AS outstanding_amount,
                    COALESCE(fpp.payable_amount, 0) AS payable_amount
                FROM $table t $join WHERE t.id IN ('" . implode("','", array_map(fn($r) => mysqli_real_escape_string($conn, (string)$r['id']), $rows)) . "')");
            $by_id   = [];
            foreach (($balance ? mysqli_fetch_all($balance, MYSQLI_ASSOC) : []) as $b) {
                $by_id[$b['id']] = $b;
            }
            foreach ($rows as &$row) {
                $row = array_merge($row, $by_id[$row['id']] ?? ['outstanding_amount' => 0, 'payable_amount' => 0]);
            }
            unset($row);
        }
    }

    $count  = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $table t WHERE $where");
    $total  = $count ? (int)mysqli_fetch_assoc($count)['total'] : 0;

    foreach ($rows as $row) {
        if ($can_balance) {
            $row = lookupFormatBalance($row);
        }
        $data[] = lookupStripHidden($row, $hidden_columns);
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
