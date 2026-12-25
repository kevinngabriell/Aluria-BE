<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../helpers/document_void.php'; // R2-BE-76: tutup PO
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/word_export.php';
require_once __DIR__ . '/../../helpers/document_number.php';
require_once __DIR__ . '/../../helpers/ppn.php'; // FE-PAGE-02: vat/total pembelian dihitung server
require_once __DIR__ . '/../../helpers/document_item_input.php'; // BE-66: product_id item PO lewat validasi bersama
require_once __DIR__ . '/../../helpers/document_links.php'; // FE-PAGE-13: qty sudah diterima per item
require_once __DIR__ . '/../../helpers/warehouse_stock.php'; // FE-24: findProductIdByName untuk daftar produk yang dilewati

use PhpOffice\PhpWord\TemplateProcessor;

const PURCHASE_ORDER_SHIPMENT_METHODS = ['FOB', 'CIF', 'EXW', 'CFR', 'CIP', 'DAP', 'DDP', 'FCA'];
const PURCHASE_ORDER_SHIPPING_MARKS_KEY = 'purchase_order.shipping_marks_default';

// Template nomor PO dari format purchase_type (BE-TRX-10). Token perusahaan dan periode sudah diisi,
// {seq} dibiarkan supaya dipakai sebagai scope counter (document_sequence). Null kalau gagal;
// response error sudah dikirim.
function purchaseOrderNumberTemplate($conn, $company_id, string $type_id): ?array {
    $type_id_escaped = mysqli_real_escape_string($conn, $type_id);
    $result = mysqli_query($conn, "SELECT type_name, number_format, sequence_digits FROM " . APP_SCHEMA . ".purchase_type WHERE id = '$type_id_escaped' AND deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase type not found');
        return null;
    }
    $purchase_type = mysqli_fetch_assoc($result);

    $number_format = $purchase_type['number_format'];
    if (!$number_format || !str_contains($number_format, '{seq}')) {
        jsonResponse(500, "Purchase type \"{$purchase_type['type_name']}\" has no number_format configured");
        return null;
    }

    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return null;
    }

    $roman_month  = romanMonthLabel((int)date('n'));

    $tokens = [
        '{company_code}' => $company_code,
        '{month}'        => $roman_month,
        '{yyyy}'         => date('Y'),
        '{yy}'           => date('y'),
    ];

    return [
        'template' => strtr($number_format, $tokens),
        'digits'   => (int)($purchase_type['sequence_digits'] ?? 4),
    ];
}

// Pratinjau saja. Nomor yang benar-benar dipakai dialokasikan saat create (createPurchaseOrder).
function generatePurchaseOrderNumber($conn, $company_id, $params) {
    $type_id = trim($params['type_id'] ?? '');
    if ($type_id === '') {
        jsonResponse(400, 'type_id is required');
        return;
    }

    $format = purchaseOrderNumberTemplate($conn, $company_id, $type_id);
    if ($format === null) {
        return;
    }

    $po_display_number = previewDocumentNumber($conn, $company_id, 'purchase_order', $type_id, $format['template'], $format['digits']);
    jsonResponse(200, 'Purchase order number generated successfully', ['po_display_number' => $po_display_number]);
}

// Delivery address shown on Purchase Order (Local) — the authenticated company's own address,
// not a per-PO field.
function getDeliveryAddress($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT company_name, company_address FROM " . CORE_SCHEMA . ".app_company WHERE company_id = '$company_id' LIMIT 1");
    $row    = $result ? mysqli_fetch_assoc($result) : null;
    if (!$row) {
        jsonResponse(404, 'Company not found');
        return;
    }
    jsonResponse(200, 'Delivery address retrieved', [
        'company_name'     => $row['company_name'] ?? '',
        'delivery_address' => $row['company_address'] ?? '',
    ]);
}

function getShippingMarksDefault($conn, $company_id) {
    $shipping_marks_default = getCompanySetting($conn, $company_id, PURCHASE_ORDER_SHIPPING_MARKS_KEY, '');
    jsonResponse(200, 'Shipping marks default retrieved', ['shipping_marks_default' => $shipping_marks_default]);
}

function updateShippingMarksDefault($conn, $input, $username, $company_id) {
    if (!isset($input['shipping_marks_default'])) {
        jsonResponse(400, 'shipping_marks_default is required');
        return;
    }

    $shipping_marks_default = trim($input['shipping_marks_default']);

    setCompanySetting($conn, $company_id, PURCHASE_ORDER_SHIPPING_MARKS_KEY, $shipping_marks_default, $username);
    insertAuditLog($conn, $company_id, 'company_setting', PURCHASE_ORDER_SHIPPING_MARKS_KEY, 'updated', $username);
    jsonResponse(200, 'Shipping marks default updated successfully', ['shipping_marks_default' => $shipping_marks_default]);
}

function getAllPurchaseOrders($conn, $company_id, $params) {
    // R2-FE-20: daftar PO (mis. di halaman supplier) boleh meminta page size sampai 100, bukan 15 diam-diam.
    // Respons selalu memuat pagination.total dan pagination.limit yang dipakai, sehingga pemanggil tahu batasnya.
    $paging = resolveListPaging($params, MASTER_LIST_MAX_PAGE_SIZE);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "po.company_id = '$company_id' AND po.deleted_at IS NULL";
    if ($search) {
        $where .= " AND (po.po_display_number LIKE '$search%' ESCAPE '\\\\'
                      OR s.supplier_name LIKE '%$search%' ESCAPE '\\\\'
                      OR o.origin_name LIKE '%$search%' ESCAPE '\\\\')";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND po.status_id = '$status_id'";
    }
    if (isset($params['supplier_id']) && trim($params['supplier_id']) !== '') {
        $supplier_id = mysqli_real_escape_string($conn, $params['supplier_id']);
        $where .= " AND po.supplier_id = '$supplier_id'";
    }
    if (isset($params['type_id']) && trim($params['type_id']) !== '') {
        $type_id = mysqli_real_escape_string($conn, $params['type_id']);
        $where .= " AND po.type_id = '$type_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND po.po_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND po.po_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".purchase_order po
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id AND s.company_id = po.company_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = po.status_id
            LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = po.term_id
            LEFT JOIN " . APP_SCHEMA . ".payment_method pm ON pm.id = po.payment_method_id
            LEFT JOIN " . APP_SCHEMA . ".origin o ON o.id = po.origin_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_type pty ON pty.id = po.type_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            LEFT JOIN " . APP_SCHEMA . ".ppn_type ppn ON ppn.id = po.ppn_type_id
            LEFT JOIN " . APP_SCHEMA . ".shipment_period sp ON sp.id = po.shipment_period_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = po.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = po.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = po.approved_by";

    $result       = mysqli_query($conn, "SELECT po.*, s.supplier_name, ps.status_name, pt.term_name, pm.method_name,
            o.origin_name, pty.type_name, cur.currency_code, cur.currency_name, ppn.ppn_name, sp.period_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY po.created_at DESC " . sqlLimitClause($paging));
    // BE-TRX-22: COUNT only joins what WHERE uses (search on supplier and origin). The other joins are
    // many-to-one on id and do not change the row count, so they are skipped.
    $count_from   = APP_SCHEMA . ".purchase_order po
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id AND s.company_id = po.company_id
            LEFT JOIN " . APP_SCHEMA . ".origin o ON o.id = po.origin_id";
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $count_from WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Purchase orders found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Purchase orders found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createPurchaseOrder($conn, $input, $username, $company_id) {
    // BE-TRX-10: nomor PO tidak lagi dikirim client; server mengalokasikannya saat create.
    $required = ['type_id', 'po_date', 'supplier_id', 'items'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            jsonResponse(400, "$field is required");
            return;
        }
    }

    if (!is_array($input['items']) || count($input['items']) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }

    $shipment_method = null;
    if (isset($input['shipment_method']) && trim($input['shipment_method']) !== '') {
        $shipment_method = strtoupper(trim($input['shipment_method']));
        if (!in_array($shipment_method, PURCHASE_ORDER_SHIPMENT_METHODS, true)) {
            jsonResponse(400, 'shipment_method must be one of ' . implode(', ', PURCHASE_ORDER_SHIPMENT_METHODS));
            return;
        }
    }

    $product_names = loadProductNamesByIds($conn, $company_id, array_map(fn($i) => is_array($i) ? ($i['product_id'] ?? '') : '', $input['items']));
    foreach ($input['items'] as $item) {
        $item_required = ['product_name', 'quantity', 'packaging_size', 'unit_price'];
        foreach ($item_required as $field) {
            if (!isset($item[$field]) || (is_string($item[$field]) && trim($item[$field]) === '')) {
                jsonResponse(400, "items.$field is required");
                return;
            }
        }
        if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
            if (!isset($product_names[strtolower(trim((string)$item['product_id']))])) {
                jsonResponse(404, 'Product not found');
                return;
            }
        }
    }

    $type_id            = trim($input['type_id']);
    $po_date            = mysqli_real_escape_string($conn, sqlDate($input['po_date'], 'po_date'));
    $supplier_id        = mysqli_real_escape_string($conn, $input['supplier_id']);
    if (!isTenantRefValid($conn, 'supplier', $input['supplier_id'], $company_id)) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    $number_format = purchaseOrderNumberTemplate($conn, $company_id, $type_id);
    if ($number_format === null) {
        return;
    }

    $status_id = getPurchaseStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default purchase status "Draft" is not configured');
        return;
    }

    $shipment_method_sql     = $shipment_method !== null ? "'$shipment_method'" : 'NULL';
    $shipment_period_id_sql  = isset($input['shipment_period_id']) && trim($input['shipment_period_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['shipment_period_id']) . "'" : 'NULL';
    $term_id_sql          = isset($input['term_id']) && trim($input['term_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['term_id']) . "'" : 'NULL';
    $payment_method_id_sql = isset($input['payment_method_id']) && trim($input['payment_method_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['payment_method_id']) . "'" : 'NULL';
    $origin_id_sql        = isset($input['origin_id']) && trim($input['origin_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['origin_id']) . "'" : 'NULL';
    $shipping_marks_sql   = isset($input['shipping_marks']) && trim($input['shipping_marks']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['shipping_marks']) . "'" : 'NULL';
    $remarks_sql          = isset($input['remarks']) && trim($input['remarks']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['remarks']) . "'" : 'NULL';
    $type_id_sql          = isset($input['type_id']) && trim($input['type_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['type_id']) . "'" : 'NULL';
    $currency_id_sql      = isset($input['currency_id']) && trim($input['currency_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['currency_id']) . "'" : 'NULL';
    $ppn_type_id_sql      = isset($input['ppn_type_id']) && trim($input['ppn_type_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['ppn_type_id']) . "'" : 'NULL';
    $container_number_sql = isset($input['container_number']) && trim($input['container_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['container_number']) . "'" : 'NULL';
    $bl_number_sql        = isset($input['bl_number']) && trim($input['bl_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['bl_number']) . "'" : 'NULL';
    $vessel_name_sql      = isset($input['vessel_name']) && trim($input['vessel_name']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['vessel_name']) . "'" : 'NULL';
    $etd_date_sql         = isset($input['etd_date']) && trim($input['etd_date']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['etd_date']) . "'" : 'NULL';
    $eta_date_sql         = isset($input['eta_date']) && trim($input['eta_date']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['eta_date']) . "'" : 'NULL';

    $po_id = generateUUID();
    $now   = date('Y-m-d H:i:s');

    $conn->begin_transaction();
    try {
        // Nomor dialokasikan dalam transaksi yang sama dengan INSERT: kalau gagal, counter ikut rollback.
        $po_display_number = allocateDocumentNumber($conn, $company_id, 'purchase_order', $type_id,
            $number_format['template'], $number_format['digits'], $username);

        $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_order
                (id, company_id, po_display_number, po_date, supplier_id, shipment_method, shipment_period_id,
                 term_id, payment_method_id, origin_id, shipping_marks, remarks, status_id, type_id,
                 currency_id, ppn_type_id, container_number, bl_number, vessel_name, etd_date, eta_date,
                 created_by, created_at)
                VALUES
                ('$po_id', '$company_id', '$po_display_number', '$po_date', '$supplier_id', $shipment_method_sql, $shipment_period_id_sql,
                 $term_id_sql, $payment_method_id_sql, $origin_id_sql, $shipping_marks_sql, $remarks_sql, '$status_id', $type_id_sql,
                 $currency_id_sql, $ppn_type_id_sql, $container_number_sql, $bl_number_sql, $vessel_name_sql, $etd_date_sql, $eta_date_sql,
                 '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        foreach ($input['items'] as $item) {
            $item_id        = generateUUID();
            $product_name   = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity       = sqlPositiveDecimal($item['quantity'], 'quantity');
            $packaging_size = sqlDecimal($item['packaging_size'], 'packaging_size');
            $unit_price     = sqlDecimal($item['unit_price'], 'unit_price', false);
            // FE-PAGE-02: vat/total dihitung server dari ppn_type PO. Nilai vat/total dari client diabaikan.
            $line_amounts = purchaseLineAmounts($conn, $input['ppn_type_id'] ?? null, $quantity, $unit_price);
            $vat          = $line_amounts['vat'];
            $total        = $line_amounts['total'];

            // product_id is optional; when provided it was already validated against
            // this company's product master above, and the item's product_name is
            // overwritten with the master's current name so the stored snapshot
            // always matches the resolved product (P0-6).
            $product_id_sql = 'NULL';
            if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
                $product_id_val = mysqli_real_escape_string($conn, $item['product_id']);
                $master_key = strtolower(trim((string)$item['product_id']));
                if (isset($product_names[$master_key])) {
                    $product_name   = mysqli_real_escape_string($conn, $product_names[$master_key]);
                    $product_id_sql  = "'$product_id_val'";
                }
            }

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".purchase_order_item
                         (id, purchase_order_id, product_name, product_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                         VALUES ('$item_id', '$po_id', '$product_name', $product_id_sql, $quantity, $packaging_size, $unit_price, $vat, $total, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        insertAuditLog($conn, $company_id, 'purchase_order', $po_id, 'created', $username);

        $conn->commit();

        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'purchase_order',
            'source_document_id' => $po_id,
            'title'              => 'Purchase Order Menunggu Approval',
            'body'               => "Dokumen Purchase Order *$po_display_number* membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'purchase_order'),
        ]);

        jsonResponse(201, 'Purchase order created successfully', ['purchase_order_id' => $po_id, 'po_display_number' => $po_display_number]);
    } catch (Exception $e) {
        $conn->rollback();
        if (isDuplicateKeyException($e)) {
            jsonResponse(409, 'Purchase order number already used, please try again');
            return;
        }
        jsonResponse(500, 'Failed to create purchase order', safeErrorResponse($e));
    }
}

function getDetailPurchaseOrder($conn, $purchase_order_id, $company_id) {
    $purchase_order_id = mysqli_real_escape_string($conn, $purchase_order_id);

    $from   = APP_SCHEMA . ".purchase_order po
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id AND s.company_id = po.company_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = po.status_id
            LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = po.term_id
            LEFT JOIN " . APP_SCHEMA . ".payment_method pm ON pm.id = po.payment_method_id
            LEFT JOIN " . APP_SCHEMA . ".origin o ON o.id = po.origin_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_type pty ON pty.id = po.type_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            LEFT JOIN " . APP_SCHEMA . ".ppn_type ppn ON ppn.id = po.ppn_type_id
            LEFT JOIN " . APP_SCHEMA . ".shipment_period sp ON sp.id = po.shipment_period_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = po.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = po.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = po.approved_by";
    $result = mysqli_query($conn, "SELECT po.*, s.supplier_name, ps.status_name, pt.term_name, pm.method_name,
            o.origin_name, pty.type_name, cur.currency_code, cur.currency_name, ppn.ppn_name, sp.period_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE po.id = '$purchase_order_id' AND po.company_id = '$company_id' AND po.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase order not found');
        return;
    }

    $purchase_order = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".purchase_order_item poi
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = poi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = poi.updated_by";
    $items_result = mysqli_query($conn, "SELECT poi.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE poi.purchase_order_id = '$purchase_order_id' AND poi.deleted_at IS NULL ORDER BY poi.created_at ASC");
    $purchase_order['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    // FE-PAGE-13: qty yang sudah diterima per item, dari penerimaan barang aktif (tidak Rejected/Voided).
    // Dicocokkan per nama produk yang dinormalisasi, sama dengan validasi BE-TRX-16 (documentChildTotals).
    $received = documentChildTotals($conn, $company_id, documentLinkConfig('purchase_receive'), $purchase_order_id, false);
    foreach ($purchase_order['items'] as &$po_item) {
        $key = strtolower(trim((string)($po_item['product_name'] ?? '')));
        $po_item['received_quantity'] = $received[$key]['qty'] ?? '0';
    }
    unset($po_item);

    jsonResponse(200, 'Purchase order found', $purchase_order);
}

function updatePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id) {
    $updates = [];

    // BE-TRX-15: supplier harus milik company ini (tidak boleh id tenant lain).
    if (isset($input['supplier_id']) && !isTenantRefValid($conn, 'supplier', $input['supplier_id'], $company_id)) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    $string_fields = [
        'po_display_number', 'supplier_id', 'term_id', 'payment_method_id', 'origin_id',
        'type_id', 'currency_id', 'ppn_type_id',
        'container_number', 'bl_number', 'vessel_name', 'shipment_period_id',
    ];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    $nullable_fields = ['shipping_marks', 'remarks'];
    foreach ($nullable_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            $updates[] = $val === '' ? "$field = NULL" : "$field = '$val'";
        }
    }

    // etd/eta opsional: string kosong mengosongkan nilai (sama seperti create). po_date wajib.
    $date_fields = ['po_date', 'etd_date', 'eta_date'];
    foreach ($date_fields as $field) {
        if (isset($input[$field])) {
            if ($field !== 'po_date' && trim((string)$input[$field]) === '') {
                $updates[] = "$field = NULL";
                continue;
            }
            $val = mysqli_real_escape_string($conn, sqlDate($input[$field], $field));
            $updates[] = "$field = '$val'";
        }
    }

    if (isset($input['shipment_method'])) {
        $shipment_method = strtoupper(trim($input['shipment_method']));
        if (!in_array($shipment_method, PURCHASE_ORDER_SHIPMENT_METHODS, true)) {
            jsonResponse(400, 'shipment_method must be one of ' . implode(', ', PURCHASE_ORDER_SHIPMENT_METHODS));
            return;
        }
        $updates[] = "shipment_method = '$shipment_method'";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    // BE-64: bila jenis PPN berganti, vat dan total setiap item dihitung ulang dengan tarif baru.
    $ppn_type_change = isset($input['ppn_type_id']) ? trim((string)$input['ppn_type_id']) : null;

    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', APP_SCHEMA . '.purchase_status', $purchase_order_id, $company_id, ['Draft'], 'Purchase order', 'update',
        function () use ($conn, $purchase_order_id, $company_id, $username, $updates, $ppn_type_change) {
            $id_sql  = mysqli_real_escape_string($conn, $purchase_order_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            // BE-TRX-20: field bernilai dicatat before/after di audit log.
            $audit_fields = ['po_display_number', 'supplier_id', 'term_id', 'payment_method_id', 'origin_id', 'type_id',
                'currency_id', 'ppn_type_id', 'po_date', 'etd_date', 'eta_date', 'shipment_method', 'container_number', 'bl_number', 'vessel_name'];
            $before = readAuditFields($conn, 'purchase_order', $purchase_order_id, $company_id, $audit_fields);
            try {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order SET " . implode(', ', $updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            } catch (mysqli_sql_exception $e) {
                // BE-TRX-10: nomor PO yang diedit bentrok dengan dokumen lain = 409, bukan 500.
                if (isDuplicateKeyException($e)) {
                    return ['code' => 409, 'message' => 'Purchase order number already used'];
                }
                throw $e;
            }
            if ($ppn_type_change !== null && $ppn_type_change !== '') {
                $item_ids = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".purchase_order_item
                    WHERE purchase_order_id = '$id_sql' AND deleted_at IS NULL");
                foreach ($item_ids ? mysqli_fetch_all($item_ids, MYSQLI_ASSOC) : [] as $row) {
                    recalcPurchaseItemTax($conn, 'purchase_order_item', (string)$row['id'], $ppn_type_change);
                }
            }
            $after = readAuditFields($conn, 'purchase_order', $purchase_order_id, $company_id, $audit_fields);
            insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'updated', $username, null, auditFieldDiff($before, $after));
            return ['code' => 200, 'message' => 'Purchase order updated successfully'];
        });
}

function deletePurchaseOrder($conn, $purchase_order_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', APP_SCHEMA . '.purchase_status', $purchase_order_id, $company_id, ['Draft', 'Rejected'], 'Purchase order', 'delete',
        function () use ($conn, $purchase_order_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $purchase_order_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            // BE-TRX-20: PO yang sudah dipakai penerimaan atau faktur tidak boleh dihapus (referensi menggantung).
            $in_use = dbOne($conn, "SELECT
                    (SELECT COUNT(*) FROM " . APP_SCHEMA . ".purchase_receive WHERE purchase_order_id = ? AND deleted_at IS NULL) +
                    (SELECT COUNT(*) FROM " . APP_SCHEMA . ".purchase_invoice WHERE purchase_order_id = ? AND deleted_at IS NULL) AS total",
                [$purchase_order_id, $purchase_order_id]);
            if ((int)($in_use['total'] ?? 0) > 0) {
                return ['code' => 409, 'message' => 'Purchase order sudah dipakai penerimaan barang atau faktur pembelian, tidak bisa dihapus'];
            }

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE purchase_order_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_order
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Purchase order deleted successfully'];
        });
}

// FE-24: nama produk di PO yang tidak cocok ke master produk. Saat penerimaan disetujui, produk seperti
// ini dilewati (stok tidak bertambah), jadi daftarnya dikembalikan di respons approve PO.
function purchaseOrderSkippedProductNames($conn, string $company_id, string $po_id_sql): array {
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $items = mysqli_query($conn, "SELECT product_name, product_id FROM " . APP_SCHEMA . ".purchase_order_item
        WHERE purchase_order_id = '$po_id_sql' AND deleted_at IS NULL ORDER BY created_at ASC");
    $rows = $items ? mysqli_fetch_all($items, MYSQLI_ASSOC) : [];

    $ids = array_values(array_unique(array_filter(array_map(fn($r) => trim((string)($r['product_id'] ?? '')), $rows))));
    $valid_ids = [];
    if (!empty($ids)) {
        $ids_sql = implode(',', array_map(fn($id) => "'" . mysqli_real_escape_string($conn, $id) . "'", $ids));
        $found = mysqli_query($conn, "SELECT id FROM " . APP_SCHEMA . ".product
            WHERE company_id = '$cid_sql' AND id IN ($ids_sql) AND deleted_at IS NULL");
        foreach (($found ? mysqli_fetch_all($found, MYSQLI_ASSOC) : []) as $row) {
            $valid_ids[strtolower((string)$row['id'])] = true;
        }
    }

    $skipped = [];
    foreach ($rows as $row) {
        $pid = trim((string)($row['product_id'] ?? ''));
        if ($pid !== '' && isset($valid_ids[strtolower($pid)])) continue;
        if ($pid === '' && findProductIdByName($conn, $company_id, $row['product_name']) !== null) continue;
        $skipped[] = (string)$row['product_name'];
    }
    return array_values(array_unique($skipped));
}

function approvePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_order',
        'status_table' => 'purchase_status',
        'status_word'  => 'Purchase',
        'label'        => 'Purchase order',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Purchase order approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT po_display_number, created_by FROM " . APP_SCHEMA . ".purchase_order WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            $ctx['response_data'] = ['skipped_products' => purchaseOrderSkippedProductNames($conn, $company_id, $ctx['id_sql'])];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $purchase_order_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'approved', $username, $notes);
            invalidateApprovalTokens($conn, 'purchase_order', $purchase_order_id);

            $approver_name = resolveDisplayName($conn, $username);
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'purchase_order',
                'source_document_id' => $purchase_order_id,
                'title'              => 'Purchase Order Disetujui',
                'body'               => "Dokumen Purchase Order *{$doc['po_display_number']}* telah *disetujui* oleh $approver_name.",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $purchase_order_id, $company_id, $username, $notes);
}

function rejectPurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_order',
        'status_table' => 'purchase_status',
        'status_word'  => 'Purchase',
        'label'        => 'Purchase order',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Purchase order rejected successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT po_display_number, created_by FROM " . APP_SCHEMA . ".purchase_order WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $purchase_order_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'rejected', $username, $notes);
            invalidateApprovalTokens($conn, 'purchase_order', $purchase_order_id);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes." : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'purchase_order',
                'source_document_id' => $purchase_order_id,
                'title'              => 'Purchase Order Ditolak',
                'body'               => "Dokumen Purchase Order *{$doc['po_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $purchase_order_id, $company_id, $username, $notes);
}

function revisePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_order',
        'status_table' => 'purchase_status',
        'status_word'  => 'Default purchase',
        'label'        => 'Purchase order',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Purchase order revised successfully',
        'after'        => function (array $ctx) use ($conn, $company_id, $purchase_order_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'revised', $username, $notes);
        },
    ], $purchase_order_id, $company_id, $username, $notes);
}

// R2-BE-76: "Tutup PO". Dari Approved saja, dan ditolak bila masih ada penerimaan atau faktur yang belum final.
// Setelah Closed, assertDocumentLinks() menolak penerimaan dan faktur baru karena induknya tidak lagi Approved.
function closePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

    withDocumentLock($conn, APP_SCHEMA . '.purchase_order', APP_SCHEMA . '.purchase_status', $purchase_order_id, $company_id, ['Approved'], 'Purchase order', 'close',
        function () use ($conn, $purchase_order_id, $company_id, $username, $notes) {
            $status_id = getPurchaseStatusIdByName($conn, 'Closed');
            if (!$status_id) {
                return ['code' => 500, 'message' => 'Purchase status "Closed" is not configured'];
            }

            assertNoPendingChildren($conn, $company_id, $purchase_order_id, ['purchase_receive', 'purchase_invoice'], 'Purchase order');

            $now = date('Y-m-d H:i:s');
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".purchase_order SET status_id = ?, updated_by = ?, updated_at = ?
                WHERE id = ? AND company_id = ?", [$status_id, $username, $now, $purchase_order_id, $company_id]);

            return [
                'code'         => 200,
                'message'      => 'Purchase order closed successfully',
                'after_commit' => function () use ($conn, $purchase_order_id, $company_id, $username, $notes) {
                    insertAuditLog($conn, $company_id, 'purchase_order', $purchase_order_id, 'closed', $username, $notes);
                },
            ];
        }, $username);
}

function exportPurchaseOrder($conn, $purchase_order_id, $company_id) {
    $purchase_order_id = mysqli_real_escape_string($conn, $purchase_order_id);

    $from   = APP_SCHEMA . ".purchase_order po
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id AND s.company_id = po.company_id
            LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = po.term_id
            LEFT JOIN " . APP_SCHEMA . ".payment_method pm ON pm.id = po.payment_method_id
            LEFT JOIN " . APP_SCHEMA . ".origin o ON o.id = po.origin_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_type pty ON pty.id = po.type_id
            LEFT JOIN " . APP_SCHEMA . ".ppn_type ppn ON ppn.id = po.ppn_type_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            LEFT JOIN " . CORE_SCHEMA . ".app_company co ON co.company_id COLLATE utf8mb4_general_ci = po.company_id";
    $result = mysqli_query($conn, "SELECT po.*, s.supplier_name, s.supplier_address, s.supplier_pic_name,
            pt.term_name, pm.method_name, o.origin_name, pty.type_name, ppn.ppn_percentage, ppn.ppn_name, cur.currency_name AS currency_code,
            co.company_name, co.company_address
            FROM $from WHERE po.id = '$purchase_order_id' AND po.company_id = '$company_id' AND po.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase order not found');
        return;
    }
    $purchase_order = mysqli_fetch_assoc($result);

    $items_result = mysqli_query($conn, "SELECT product_name, quantity, packaging_size, unit_price
            FROM " . APP_SCHEMA . ".purchase_order_item
            WHERE purchase_order_id = '$purchase_order_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $type_name = strtolower($purchase_order['type_name'] ?? '');
    $is_import = str_contains($type_name, 'import');
    $is_local  = str_contains($type_name, 'local');

    if (!$is_import && !$is_local) {
        jsonResponse(400, 'Export template is not configured for purchase type "' . ($purchase_order['type_name'] ?? '-') . '"');
        return;
    }

    // The bundled .docx templates carry PT Venken's letterhead, signer, invoice-under and
    // delivery address, so only that company may use them; everyone else gets a generic
    // document built from their own company profile.
    // BE-34: template .docx hanya punya 5 baris item. PO dengan lebih dari 5 item memakai dokumen
    // generik yang memuat semua baris, supaya item tidak terpotong dan total tetap sama dengan sistem.
    $venken_template_fits = count($items) <= PO_TEMPLATE_MAX_ITEMS;
    if (stripos($purchase_order['company_name'] ?? '', 'venken') === false || !$venken_template_fits) {
        exportPurchaseOrderGeneric($purchase_order, $items, $is_import);
    } elseif ($is_import) {
        exportPurchaseOrderImport($purchase_order, $items);
    } else {
        exportPurchaseOrderLocal($purchase_order, $items);
    }
}

// BE-34: jumlah baris item yang muat di template .docx Venken (5 baris). Lebih dari ini = dokumen generik.
const PO_TEMPLATE_MAX_ITEMS = 5;

// BE-35: label tarif efektif, mis. '11' untuk metode 11/12 (tarif efektif 11%), '10' untuk 10%.
function poEffectivePpnLabel(float $ppn_percentage, ?string $ppn_name): string {
    $percent = bcmul(ppnEffectiveRate($ppn_percentage, $ppn_name), '100', 2);
    return rtrim(rtrim($percent, '0'), '.');
}

// BE-TRX-12: format nominal dokumen dari string desimal tanpa float (gaya number_format: 1,234,567.89).
// Float kehilangan presisi di atas ~15 digit; total PO dalam IDR bisa mencapai itu.
function poMoneyString(string $value, int $decimals = 2): string {
    $rounded      = roundMoneyHalfUp($value, $decimals);
    $negative     = str_starts_with($rounded, '-');
    [$int, $frac] = array_pad(explode('.', ltrim($rounded, '-'), 2), 2, '');
    $grouped      = strrev(implode(',', str_split(strrev($int), 3)));
    return ($negative ? '-' : '') . $grouped . ($decimals > 0 ? '.' . str_pad($frac, $decimals, '0') : '');
}

function fillPurchaseOrderItemPlaceholders(TemplateProcessor $template, array $items): string {
    $grand_total = bcadd('0', '0', 6);

    for ($i = 0; $i < 5; $i++) {
        $item       = $items[$i] ?? null;
        $item_total = $item ? bcmul((string)$item['quantity'], (string)$item['unit_price'], 6) : '0';
        $grand_total = bcadd($grand_total, $item_total, 6);

        $n = $i + 1;
        $template->setValue("no$n", $item ? (string)$n : '');
        $template->setValue("productname$n", $item['product_name'] ?? '');
        $template->setValue("quantity$n", $item ? documentQtyString($item['quantity']) : '');
        $template->setValue("packing$n", $item ? (string)$item['packaging_size'] : '');
        $template->setValue("unitprice$n", $item ? formatUnitPrice($item['unit_price']) : '');
        $template->setValue("total$n", $item ? poMoneyString($item_total) : '');
    }

    return $grand_total;
}

function exportPurchaseOrderGeneric($purchase_order, $items, bool $is_import) {
    $document = new \PhpOffice\PhpWord\PhpWord();
    $section  = $document->addSection();

    $section->addText($purchase_order['company_name'] ?? '', ['bold' => true, 'size' => 14], ['alignment' => 'center']);
    if (!empty($purchase_order['company_address'])) {
        $section->addText($purchase_order['company_address'], ['size' => 9], ['alignment' => 'center']);
    }
    $section->addTextBreak();
    $section->addText('PURCHASE ORDER', ['bold' => true, 'size' => 14], ['alignment' => 'center']);
    $section->addTextBreak();

    $info_rows = [
        ['To :', $purchase_order['supplier_name'] ?? '-', 'No :', $purchase_order['po_display_number'] ?? '-'],
        ['Address :', $purchase_order['supplier_address'] ?? '-', 'Date :', formatIndonesianDate($purchase_order['po_date'] ?? null)],
        ['Attn :', $purchase_order['supplier_pic_name'] ?? '-', 'Payment :', $purchase_order['method_name'] ?? '-'],
    ];
    if ($is_import) {
        $info_rows[] = ['Term :', $purchase_order['term_name'] ?? '-', 'Origin :', $purchase_order['origin_name'] ?? '-'];
        $info_rows[] = ['Shipment :', $purchase_order['shipment_method'] ?? '-', 'Shipping Marks :', $purchase_order['shipping_marks'] ?? '-'];
    } else {
        $info_rows[] = ['Delivery :', formatIndonesianDate($purchase_order['eta_date'] ?? $purchase_order['po_date'] ?? null), 'Delivery Address :', $purchase_order['company_address'] ?? '-'];
    }

    $info_table = $section->addTable(['cellMargin' => 80]);
    foreach ($info_rows as $row) {
        $info_table->addRow();
        $info_table->addCell(1800)->addText($row[0]);
        $info_table->addCell(3500)->addText($row[1]);
        $info_table->addCell(2000)->addText($row[2]);
        $info_table->addCell(3500)->addText($row[3]);
    }
    $section->addTextBreak();

    $currency     = $purchase_order['currency_code'] ?: ($is_import ? 'USD' : 'IDR');
    $border_style = ['borderSize' => 6, 'borderColor' => '000000'];
    $item_table   = $section->addTable($border_style);
    $item_table->addRow();
    foreach (['NO', 'PRODUCT', 'QUANTITY (Kg)', 'PACKING SIZE (Kg)', "UNIT PRICE ($currency)", "TOTAL ($currency)"] as $header) {
        $item_table->addCell(1600, $border_style)->addText($header, ['bold' => true], ['alignment' => 'center']);
    }

    $grand_total = bcadd('0', '0', 6);
    foreach ($items as $i => $item) {
        $item_total  = bcmul((string)$item['quantity'], (string)$item['unit_price'], 6);
        $grand_total = bcadd($grand_total, $item_total, 6);
        $item_table->addRow();
        $item_table->addCell(1600, $border_style)->addText((string)($i + 1), [], ['alignment' => 'center']);
        $item_table->addCell(1600, $border_style)->addText($item['product_name'] ?? '');
        $item_table->addCell(1600, $border_style)->addText(documentQtyString($item['quantity']), [], ['alignment' => 'center']);
        $item_table->addCell(1600, $border_style)->addText((string)$item['packaging_size'], [], ['alignment' => 'center']);
        $item_table->addCell(1600, $border_style)->addText(formatUnitPrice($item['unit_price']), [], ['alignment' => 'right']);
        $item_table->addCell(1600, $border_style)->addText(poMoneyString($item_total), [], ['alignment' => 'right']);
    }

    $add_total_row = function ($label, $value, $bold = false) use ($item_table, $border_style) {
        $item_table->addRow();
        $item_table->addCell(8000, $border_style + ['gridSpan' => 5])->addText($label, ['bold' => $bold], ['alignment' => 'right']);
        $item_table->addCell(1600, $border_style)->addText(poMoneyString($value), ['bold' => $bold], ['alignment' => 'right']);
    };

    $ppn_percentage = (float)($purchase_order['ppn_percentage'] ?? 0);
    if (!$is_import && $ppn_percentage != 0) {
        // BE-35: pajak dihitung lewat calculatePpnAmount(), sama dengan yang tersimpan di sistem.
        $tax = calculatePpnAmount($grand_total, $ppn_percentage, $purchase_order['ppn_name'] ?? '');
        $add_total_row('Subtotal', $grand_total);
        $add_total_row('VAT ' . poEffectivePpnLabel($ppn_percentage, $purchase_order['ppn_name'] ?? '') . ' %', $tax);
        $add_total_row('TOTAL', bcadd($grand_total, $tax, 8), true);
    } else {
        $add_total_row('TOTAL', $grand_total, true);
    }

    if (!empty($purchase_order['remarks'])) {
        $section->addTextBreak();
        $section->addText('Remarks : ' . $purchase_order['remarks']);
    }

    $section->addTextBreak(2);
    $section->addText('Sincerely Yours,');
    $section->addTextBreak(3);
    $section->addText('( ____________________ )');

    streamDocx($document, ($is_import ? 'POImport-' : 'POLocal-') . sanitizeFilename($purchase_order['po_display_number']) . '.docx');
}

function exportPurchaseOrderImport($purchase_order, $items) {
    $template = new TemplateProcessor(__DIR__ . '/templates/template.docx');
    $template->setMacroChars('{', '}');

    $template->setValue('customername', $purchase_order['supplier_name'] ?? '');
    $template->setValue('customeraddress', $purchase_order['supplier_address'] ?? '');
    $template->setValue('picname', $purchase_order['supplier_pic_name'] ?? '');
    $template->setValue('ponumber', $purchase_order['po_display_number'] ?? '');
    $template->setValue('podate', formatIndonesianDate($purchase_order['po_date'] ?? null));
    $template->setValue('term', $purchase_order['term_name'] ?? '-');
    $template->setValue('origin', $purchase_order['origin_name'] ?? '-');
    $template->setValue('shipment', $purchase_order['shipment_method'] ?? '-');
    $template->setValue('payment', $purchase_order['method_name'] ?? '-');
    $template->setValue('shippingremarks', $purchase_order['shipping_marks'] ?? '-');
    $template->setValue('remarks', $purchase_order['remarks'] ?? '-');
    $template->setValue('documents', 'Documents');

    $grand_total = fillPurchaseOrderItemPlaceholders($template, $items);
    $template->setValue('grandtotal', poMoneyString($grand_total));

    streamTemplateDocx($template, 'POImport-' . sanitizeFilename($purchase_order['po_display_number']) . '.docx');
}

function exportPurchaseOrderLocal($purchase_order, $items) {
    $template = new TemplateProcessor(__DIR__ . '/templates/local_template.docx');
    $template->setMacroChars('{', '}');

    $template->setValue('suppliername', $purchase_order['supplier_name'] ?? '');
    $template->setValue('supplieraddress', $purchase_order['supplier_address'] ?? '');
    $template->setValue('ponumber', $purchase_order['po_display_number'] ?? '');
    $template->setValue('podate', formatIndonesianDate($purchase_order['po_date'] ?? null));
    $template->setValue('picname', $purchase_order['supplier_pic_name'] ?? '');
    $template->setValue('payment', $purchase_order['method_name'] ?? '-');
    $template->setValue('delivery', formatIndonesianDate($purchase_order['eta_date'] ?? $purchase_order['po_date'] ?? null));

    $grand_total = fillPurchaseOrderItemPlaceholders($template, $items);

    // BE-35: pajak sama dengan calculatePpnAmount() yang dipakai saat PO disimpan.
    $ppn_percentage = (float)($purchase_order['ppn_percentage'] ?? 0);
    $tax            = $ppn_percentage != 0 ? calculatePpnAmount($grand_total, $ppn_percentage, $purchase_order['ppn_name'] ?? '') : '0';

    $template->setValue('vat', poMoneyString($tax));
    $template->setValue('total', poMoneyString(bcadd($grand_total, $tax, 8)));

    streamTemplateDocx($template, 'POLocal-' . sanitizeFilename($purchase_order['po_display_number']) . '.docx');
}

// BE-NTF-03: notification/approvals.php memuat file ini hanya untuk fungsi approve/reject.
// Router di bawah tidak boleh jalan dalam mode itu.
if (aluriaInternalCallActive()) {
    return;
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = currentActorId($authUser);
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'purchase_order', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'purchase_order', $method); // R2-BE-24

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$purchase_order_id = !empty(route_action()) ? route_action() : null;
$sub_action         = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($purchase_order_id === 'generate-number' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        generatePurchaseOrderNumber($conn, $company_id, $_GET);

    } elseif ($purchase_order_id === 'settings' && $sub_action === 'delivery-address') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        getDeliveryAddress($conn, $company_id);

    } elseif ($purchase_order_id === 'settings' && $sub_action === 'shipping-marks-default') {
        switch ($method) {
            case 'GET':
                getShippingMarksDefault($conn, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateShippingMarksDefault($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT']);
        }

    } elseif ($purchase_order_id && $sub_action === 'items') {
        require __DIR__ . '/items.php';

    } elseif ($purchase_order_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportPurchaseOrder($conn, $purchase_order_id, $company_id);

    } elseif ($purchase_order_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_order.approve')) {
                    jsonResponse(403, 'You do not have permission to approve purchase orders');
                }
                approvePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_order.approve')) {
                    jsonResponse(403, 'You do not have permission to reject purchase orders');
                }
                rejectPurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik header + item + status dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_order.revise')) {
                    jsonResponse(403, 'You do not have permission to revise purchase orders');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                revisePurchaseOrderWithItems($conn, $purchase_order_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_order.revise')) {
                    jsonResponse(403, 'You do not have permission to revise purchase orders');
                }
                revisePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id);
                break;
            case 'close':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_order.approve')) {
                    jsonResponse(403, 'You do not have permission to close purchase orders');
                }
                closePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($purchase_order_id) {
        switch ($method) {
            case 'GET':
                getDetailPurchaseOrder($conn, $purchase_order_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePurchaseOrder($conn, $purchase_order_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deletePurchaseOrder($conn, $purchase_order_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }

    } else {
        switch ($method) {
            case 'GET':
                getAllPurchaseOrders($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPurchaseOrder($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
