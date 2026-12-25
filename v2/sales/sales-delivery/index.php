<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/landed_cost.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../helpers/document_void.php'; // R2-BE-76: void Surat Jalan
require_once __DIR__ . '/../../helpers/document_number.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php';
require_once __DIR__ . '/../../helpers/document_common.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;

// Tautan Surat Jalan ke SPPB (opsional). Tidak wajib, dan qty Surat Jalan tidak dibatasi qty SPPB.
// Yang dijaga: SPPB milik company ini, mengacu ke SO yang sama, untuk customer yang sama, dan tidak Rejected/Voided.
function assertSalesDeliverySppbLink($conn, string $company_id, string $sppb_id, string $sales_order_id, string $customer_id): void {
    $sppb = dbOne($conn, "SELECT ssp.sales_order_id, ssp.customer_id, st.status_code
        FROM " . APP_SCHEMA . ".sales_sppb ssp
        LEFT JOIN " . APP_SCHEMA . ".sales_status st ON st.id = ssp.status_id
        WHERE ssp.id = ? AND ssp.company_id = ? AND ssp.deleted_at IS NULL LIMIT 1", [$sppb_id, $company_id]);
    if (!$sppb) {
        throw new BusinessRuleException('SPPB not found', 404);
    }
    if ((string)$sppb['sales_order_id'] !== $sales_order_id) {
        throw new BusinessRuleException('SPPB tidak mengacu ke sales order yang sama dengan Surat Jalan', 400);
    }
    if ((string)$sppb['customer_id'] !== $customer_id) {
        throw new BusinessRuleException('SPPB tidak sama customer-nya dengan Surat Jalan', 400);
    }
    if (in_array($sppb['status_code'] ?? '', [documentStatusCode('Rejected'), documentStatusCode('Voided')], true)) {
        throw new BusinessRuleException('SPPB yang ditolak atau dibatalkan tidak bisa ditautkan', 409);
    }
}

function generateSalesDeliveryNumber($conn, $company_id) {
    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    // BE-TRX-10: hanya preview. Nomor final dialokasikan server saat create (lihat createSalesDelivery).
    $template          = salesDocumentNumberTemplate($company_code, 'DO');
    $do_display_number = previewDocumentNumber($conn, $company_id, 'sales_delivery', DOCUMENT_NUMBER_NO_TYPE, $template, DOCUMENT_NUMBER_SALES_DIGITS);

    jsonResponse(200, 'Sales delivery number generated successfully', ['do_display_number' => $do_display_number]);
}

function getAllSalesDeliveries($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "sd.company_id = '$company_id' AND sd.deleted_at IS NULL";
    if ($search) {
        $where .= " AND sd.do_display_number LIKE '$search%'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND sd.status_id = '$status_id'";
    }
    if (isset($params['customer_id']) && trim($params['customer_id']) !== '') {
        $customer_id = mysqli_real_escape_string($conn, $params['customer_id']);
        $where .= " AND sd.customer_id = '$customer_id'";
    }
    if (isset($params['sales_order_id']) && trim($params['sales_order_id']) !== '') {
        $sales_order_id = mysqli_real_escape_string($conn, $params['sales_order_id']);
        $where .= " AND sd.sales_order_id = '$sales_order_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND sd.delivery_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND sd.delivery_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".sales_delivery sd
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sd.customer_id AND c.company_id = sd.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sd.sales_order_id AND so.company_id = sd.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = sd.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sd.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sd.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = sd.approved_by";

    $result       = mysqli_query($conn, "SELECT sd.*, c.customer_name, so.so_display_number, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY sd.created_at DESC" . sqlLimitClause($paging));
    // BE-TRX-22: all WHERE conditions are on the base table, so COUNT does not need the joins.
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_delivery sd WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Sales deliveries found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Sales deliveries found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createSalesDelivery($conn, $input, $username, $company_id) {
    // BE-TRX-10: nomor DO tidak lagi dikirim client; server mengalokasikannya saat create.
    $required = ['customer_id', 'sales_order_id', 'delivery_date', 'bill_to_address', 'ship_to_address', 'items'];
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

    $product_names = loadProductNamesByIds($conn, $company_id, array_map(fn($i) => is_array($i) ? ($i['product_id'] ?? '') : '', (array)$input['items']));
    foreach ($input['items'] as $item) {
        $item_required = ['product_name', 'quantity'];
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

    $customer_id        = mysqli_real_escape_string($conn, $input['customer_id']);
    $sales_order_id     = mysqli_real_escape_string($conn, $input['sales_order_id']);
    $delivery_date      = mysqli_real_escape_string($conn, sqlDate($input['delivery_date'], 'delivery_date'));
    // BE-TRX-15: customer dan sales order harus milik company ini.
    if (!isTenantRefValid($conn, 'customer', $input['customer_id'], $company_id)) {
        jsonResponse(404, 'Customer not found');
        return;
    }
    if (!isTenantRefValid($conn, 'sales_order', $input['sales_order_id'], $company_id)) {
        jsonResponse(404, 'Sales order not found');
        return;
    }
    $bill_to_address    = mysqli_real_escape_string($conn, $input['bill_to_address']);
    $ship_to_address    = mysqli_real_escape_string($conn, $input['ship_to_address']);
    // BE-TRX-27: gudang asal DO. Opsional; tanpa lokasi approval tetap jalan, FIFO lintas lokasi (dicatat audit).
    $location_id_sql    = 'NULL';
    if (isset($input['location_id']) && trim((string)$input['location_id']) !== '') {
        if (!isTenantRefValid($conn, 'warehouse_location', $input['location_id'], $company_id)) {
            jsonResponse(404, 'Warehouse location not found');
            return;
        }
        $location_id_sql = "'" . mysqli_real_escape_string($conn, trim((string)$input['location_id'])) . "'";
    }

    $so_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_order WHERE id = '$sales_order_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($so_check) === 0) {
        jsonResponse(404, 'Sales order not found');
        return;
    }

    $status_id = getSalesStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default sales status "Draft" is not configured');
        return;
    }

    // Tautan SPPB opsional. Kosong berarti tidak ditautkan.
    $sppb_sql = 'NULL';
    if (isset($input['sales_sppb_id']) && trim((string)$input['sales_sppb_id']) !== '') {
        try {
            assertSalesDeliverySppbLink($conn, $company_id, trim((string)$input['sales_sppb_id']), (string)$input['sales_order_id'], (string)$input['customer_id']);
        } catch (BusinessRuleException $e) {
            jsonResponse($e->getCode() ?: 400, $e->getMessage());
            return;
        }
        $sppb_sql = "'" . mysqli_real_escape_string($conn, trim((string)$input['sales_sppb_id'])) . "'";
    }

    $container_number_sql = isset($input['container_number']) && trim($input['container_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['container_number']) . "'" : 'NULL';
    $bl_number_sql        = isset($input['bl_number']) && trim($input['bl_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['bl_number']) . "'" : 'NULL';
    $vessel_name_sql      = isset($input['vessel_name']) && trim($input['vessel_name']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['vessel_name']) . "'" : 'NULL';
    $etd_date_sql         = isset($input['etd_date']) && trim($input['etd_date']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['etd_date']) . "'" : 'NULL';
    $eta_date_sql         = isset($input['eta_date']) && trim($input['eta_date']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['eta_date']) . "'" : 'NULL';

    $sales_delivery_id = generateUUID();
    $now               = date('Y-m-d H:i:s');

    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    $conn->begin_transaction();
    try {
        $do_display_number = allocateDocumentNumber($conn, $company_id, 'sales_delivery', DOCUMENT_NUMBER_NO_TYPE,
            salesDocumentNumberTemplate($company_code, 'DO'), DOCUMENT_NUMBER_SALES_DIGITS, $username);

        $sql = "INSERT INTO " . APP_SCHEMA . ".sales_delivery
                (id, company_id, do_display_number, customer_id, sales_order_id, location_id, delivery_date, bill_to_address, ship_to_address,
                 container_number, bl_number, vessel_name, etd_date, eta_date, sales_sppb_id, status_id, created_by, created_at)
                VALUES
                ('$sales_delivery_id', '$company_id', '$do_display_number', '$customer_id', '$sales_order_id', $location_id_sql, '$delivery_date', '$bill_to_address', '$ship_to_address',
                 $container_number_sql, $bl_number_sql, $vessel_name_sql, $etd_date_sql, $eta_date_sql, $sppb_sql, '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        foreach ($input['items'] as $item) {
            $item_id      = generateUUID();
            $product_name = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity     = sqlPositiveDecimal($item['quantity'], 'quantity');
            $notes_sql    = isset($item['notes']) && trim($item['notes']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['notes']) . "'" : 'NULL';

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

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_delivery_item
                         (id, sales_delivery_id, product_name, product_id, quantity, notes, created_by, created_at)
                         VALUES ('$item_id', '$sales_delivery_id', '$product_name', $product_id_sql, $quantity, $notes_sql, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        // BE-TRX-16: SO harus Approved, customer sama, dan qty tidak melebihi sisa SO.
        assertDocumentLinks($conn, $company_id, 'sales_delivery', $sales_delivery_id);

        insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'created', $username);

        $conn->commit();
        // R2-BE-112: permintaan approval untuk dokumen yang baru dibuat.
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'sales_delivery',
            'source_document_id' => $sales_delivery_id,
            'title'              => 'Surat Jalan Menunggu Approval',
            'body'               => "Dokumen Surat Jalan *$do_display_number* membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'sales_delivery'),
        ]);
        jsonResponse(201, 'Sales delivery created successfully', ['sales_delivery_id' => $sales_delivery_id, 'do_display_number' => $do_display_number]);
    } catch (BusinessRuleException $e) {
        $conn->rollback();
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
    } catch (Exception $e) {
        $conn->rollback();
        if (isDuplicateKeyException($e)) {
            jsonResponse(409, 'Sales delivery number already used, please try again');
            return;
        }
        jsonResponse(500, 'Failed to create sales delivery', safeErrorResponse($e));
    }
}

function getDetailSalesDelivery($conn, $sales_delivery_id, $company_id) {
    $sales_delivery_id = mysqli_real_escape_string($conn, $sales_delivery_id);

    $from   = APP_SCHEMA . ".sales_delivery sd
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sd.customer_id AND c.company_id = sd.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sd.sales_order_id AND so.company_id = sd.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = sd.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sd.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sd.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = sd.approved_by";
    $result = mysqli_query($conn, "SELECT sd.*, c.customer_name, so.so_display_number, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE sd.id = '$sales_delivery_id' AND sd.company_id = '$company_id' AND sd.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales delivery not found');
        return;
    }

    $sales_delivery = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".sales_delivery_item sdi
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sdi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sdi.updated_by";
    $items_result = mysqli_query($conn, "SELECT sdi.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE sdi.sales_delivery_id = '$sales_delivery_id' AND sdi.deleted_at IS NULL ORDER BY sdi.created_at ASC");
    $sales_delivery['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Sales delivery found', $sales_delivery);
}

function updateSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id) {
    $updates = [];

    $string_fields = ['do_display_number', 'customer_id', 'bill_to_address', 'ship_to_address', 'container_number', 'bl_number', 'vessel_name'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    // etd/eta opsional: string kosong mengosongkan nilai (sama seperti create). delivery_date wajib.
    $date_fields = ['delivery_date', 'etd_date', 'eta_date'];
    foreach ($date_fields as $field) {
        if (isset($input[$field])) {
            if ($field !== 'delivery_date' && trim((string)$input[$field]) === '') {
                $updates[] = "$field = NULL";
                continue;
            }
            $val = mysqli_real_escape_string($conn, sqlDate($input[$field], $field));
            $updates[] = "$field = '$val'";
        }
    }

    // BE-TRX-27: lokasi gudang asal. Kosong = lepas lokasi (NULL).
    if (isset($input['location_id'])) {
        $loc = trim((string)$input['location_id']);
        if ($loc === '') {
            $updates[] = "location_id = NULL";
        } else {
            if (!isTenantRefValid($conn, 'warehouse_location', $loc, $company_id)) {
                jsonResponse(404, 'Warehouse location not found');
                return;
            }
            $updates[] = "location_id = '" . mysqli_real_escape_string($conn, $loc) . "'";
        }
    }

    // Tautan SPPB opsional. Kosong = lepas tautan. Dicek terhadap customer yang berlaku setelah update.
    if (array_key_exists('sales_sppb_id', $input)) {
        $sppb_val = trim((string)$input['sales_sppb_id']);
        if ($sppb_val === '') {
            $updates[] = "sales_sppb_id = NULL";
        } else {
            $current = dbOne($conn, "SELECT sales_order_id, customer_id FROM " . APP_SCHEMA . ".sales_delivery
                WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$sales_delivery_id, $company_id]);
            if (!$current) { jsonResponse(404, 'Sales delivery not found'); return; }
            $customer_for_link = isset($input['customer_id']) && trim((string)$input['customer_id']) !== ''
                ? trim((string)$input['customer_id']) : (string)$current['customer_id'];
            try {
                assertSalesDeliverySppbLink($conn, $company_id, $sppb_val, (string)$current['sales_order_id'], $customer_for_link);
            } catch (BusinessRuleException $e) {
                jsonResponse($e->getCode() ?: 400, $e->getMessage());
                return;
            }
            $updates[] = "sales_sppb_id = '" . mysqli_real_escape_string($conn, $sppb_val) . "'";
        }
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    withDocumentLock($conn, APP_SCHEMA . '.sales_delivery', APP_SCHEMA . '.sales_status', $sales_delivery_id, $company_id, ['Draft'], 'Sales delivery', 'update',
        function () use ($conn, $sales_delivery_id, $company_id, $username, $updates) {
            $id_sql  = mysqli_real_escape_string($conn, $sales_delivery_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            try {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_delivery SET " . implode(', ', $updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            } catch (mysqli_sql_exception $e) {
                // BE-TRX-10: nomor DO yang diedit bentrok dengan dokumen lain = 409, bukan 500.
                if (isDuplicateKeyException($e)) {
                    return ['code' => 409, 'message' => 'Sales delivery number already used'];
                }
                throw $e;
            }
            // BE-TRX-16: customer baru harus sama dengan SO.
            assertDocumentLinks($conn, $company_id, 'sales_delivery', $sales_delivery_id);
            insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'updated', $username);
            return ['code' => 200, 'message' => 'Sales delivery updated successfully'];
        });
}

function deleteSalesDelivery($conn, $sales_delivery_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.sales_delivery', APP_SCHEMA . '.sales_status', $sales_delivery_id, $company_id, ['Draft', 'Rejected'], 'Sales delivery', 'delete',
        function () use ($conn, $sales_delivery_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $sales_delivery_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_delivery_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE sales_delivery_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_delivery SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Sales delivery deleted successfully'];
        });
}

function approveSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_delivery',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales delivery',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Sales delivery approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id, $sales_delivery_id) {
            // BE-TRX-16: cek ulang saat approve (SO masih Approved, qty masih dalam sisa SO).
            assertDocumentLinks($conn, $company_id, 'sales_delivery', $sales_delivery_id);

            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT sd.do_display_number, sd.created_by, sd.delivery_date, sd.location_id, c.customer_name
                FROM " . APP_SCHEMA . ".sales_delivery sd
                LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sd.customer_id AND c.company_id = sd.company_id
                WHERE sd.id = '{$ctx['id_sql']}' AND sd.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'post'         => function (array $ctx) use ($conn, $sales_delivery_id, $company_id, $username, $notes) {
            $doc    = $ctx['doc'];
            $id_sql = $ctx['id_sql'];

            // P0-3: approving a Surat Jalan normally draws stock out FIFO from the
            // matching product's QC-passed lots, from the DO's own warehouse (BE-TRX-27).
            // Unmatched products are logged to the audit trail. A shortfall blocks the
            // approval under shortfall_policy = 'block' (default) and is only logged
            // under 'allow_with_flag'.
            // v59: a company can turn FIFO auto-consumption off and post the
            // stock_out itself afterward through the manual Stock Out to Customer
            // page instead.
            // BE-TRX-06: semua item dialokasikan dulu, lalu diposting SEKALI sebagai
            // satu warehouse_transaction (UNIQUE source per dokumen).
            $warehouse_setting = getWarehouseCompanySetting($conn, $company_id);
            // Model persediaan: HPP dihitung dari barang yang keluar saat approve, jadi stok harus keluar di sini.
            if (isInventoryCostingEnabled($conn, $company_id) && !$warehouse_setting['fifo_enabled']) {
                throw new BusinessRuleException('Model persediaan (metode average/fifo) butuh FIFO otomatis di pengaturan gudang, karena HPP dihitung saat Surat Jalan di-approve', 409);
            }
            if ($warehouse_setting['fifo_enabled']) {
                if (!assertWarehouseSyncNotAlreadyApplied($conn, $company_id, 'sales_delivery', $sales_delivery_id)) {
                    throw new BusinessRuleException('Warehouse stock for this delivery was already posted', 409);
                }

                // BE-TRX-27: FIFO hanya dari gudang asal DO. DO tanpa lokasi (data lama) tetap
                // mengambil dari semua lokasi, tapi dicatat di audit log.
                $location_id = !empty($doc['location_id']) ? $doc['location_id'] : null;

                $items_result = mysqli_query($conn, "SELECT id, product_name, product_id, quantity FROM " . APP_SCHEMA . ".sales_delivery_item
                        WHERE sales_delivery_id = '$id_sql' AND deleted_at IS NULL");
                $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

                $unmatched = [];
                $lines     = [];   // baris yang produknya ketemu, urutan sama dengan $line_items
                $line_items = [];
                foreach ($items as $item) {
                    // P0-6: prefer the item's own product_id when set; only fall back to
                    // the legacy product_name text-match for rows created before v60.
                    $product_id = $item['product_id'] ?: findProductIdByName($conn, $company_id, $item['product_name']);
                    if (!$product_id) {
                        $unmatched[] = $item['product_name'];
                        continue;
                    }
                    $lines[]      = ['product_id' => $product_id, 'quantity' => $item['quantity']];
                    $line_items[] = $item;
                }

                $alloc = allocateWarehouseStockOutFifo($conn, $company_id, $lines, $location_id);

                $shortfalls = [];
                foreach ($line_items as $idx => $item) {
                    if (($alloc['shortfalls'][$idx] ?? 0) > 0) {
                        $shortfalls[] = "{$item['product_name']} (kurang {$alloc['shortfalls'][$idx]})";
                    }
                }

                // BE-TRX-27: policy 'block' menolak approval SEBELUM ada stock_out yang ditulis.
                // withDocumentLock() melakukan rollback, jadi status tetap Draft.
                if (!empty($shortfalls) && $warehouse_setting['shortfall_policy'] === 'block') {
                    throw new BusinessRuleException('Stok gudang tidak cukup, Surat Jalan belum bisa di-approve: ' . implode(', ', $shortfalls), 409);
                }

                // BE-TRX-21 (landed cost): stok keluar memakai harga per item dari movement (FIFO dan rata-rata
                // bergerak, R2-BE-16). Harga itu disimpan di warehouse_transaction_item lalu dibaca di sini.
                $stock_out = ['by_product' => [], 'total' => ['fifo' => '0', 'average' => '0']];
                if (!empty($alloc['items'])) {
                    $stock_out_tx = createWarehouseStockMovement(
                        $conn, $company_id, $username, $doc['delivery_date'], 'stock_out',
                        $alloc['items'], 'sales_delivery', $sales_delivery_id,
                        "Sales Delivery {$doc['do_display_number']}"
                    );
                    $stock_out = warehouseOutflowCostByProduct($conn, (string)$stock_out_tx);
                }

                // R2-BE-70: item yang dicocokkan lewat nama menyimpan product_id hasil pencocokan, supaya stok dan HPP
                // mengacu ke produk yang sama. Harga per item disimpan untuk Sales Profit dan Retur Penjualan.
                foreach ($line_items as $idx => $item) {
                    if (!isset($item['id'])) continue;
                    $pid = (string)($lines[$idx]['product_id'] ?? '');
                    if ($pid === '') continue;
                    $unit = $stock_out['by_product'][$pid] ?? ['fifo' => null, 'average' => null];
                    dbExec($conn, "UPDATE " . APP_SCHEMA . ".sales_delivery_item
                        SET product_id = COALESCE(product_id, ?), unit_cost_fifo = ?, unit_cost_average = ? WHERE id = ?",
                        [$pid, $unit['fifo'], $unit['average'], $item['id']]);
                }

                // BE-TRX-21 (persediaan): HPP = biaya barang yang benar-benar keluar, sesuai metode perusahaan.
                if (isInventoryCostingEnabled($conn, $company_id)) {
                    if (!empty($unmatched) || !empty($shortfalls)) {
                        throw new BusinessRuleException('HPP belum bisa dihitung, produk tanpa master atau stok kurang: '
                            . implode(', ', array_merge($unmatched, $shortfalls)), 409);
                    }
                    $method     = getLandedCostMethod($conn, $company_id);
                    $total_cost = $stock_out['total'][$method] ?? null;
                    if ($total_cost === null) {
                        throw new BusinessRuleException('Harga beli barang Surat Jalan belum diketahui (lot stok tanpa harga beli). Isi harga lewat PR, atau pakai metode manual', 409);
                    }
                    postInventoryMovementJournal($conn, $company_id, $doc['delivery_date'],
                        "HPP - Sales Delivery {$doc['do_display_number']}", 'sales_delivery', $sales_delivery_id,
                        roundMoneyHalfUp($total_cost, MONEY_SCALE), 'cogs', 'inventory', $username);
                }

                if ($location_id === null) {
                    insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'warehouse_sync_no_location', $username,
                        'Surat Jalan tanpa lokasi gudang: stok diambil dari semua lokasi.');
                }
                if (!empty($unmatched)) {
                    insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'warehouse_sync_partial', $username,
                        'Produk tidak ditemukan di master produk, stok tidak otomatis berkurang untuk: ' . implode(', ', $unmatched));
                }
                if (!empty($shortfalls)) {
                    insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'warehouse_sync_shortfall', $username,
                        'Stok gudang tidak cukup untuk: ' . implode(', ', $shortfalls));
                }
            } else {
                insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'warehouse_sync_skipped', $username,
                    'FIFO otomatis dimatikan untuk perusahaan ini — input stok keluar secara manual lewat Stock Out ke Customer.');
            }

            insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'approved', $username, $notes);
        },
        'after'        => function (array $ctx) use ($conn, $sales_delivery_id, $company_id, $username) {
            $doc = $ctx['doc'];
            $now = $ctx['now'];
            $approver_name = resolveDisplayName($conn, $username);
            $detail_link   = rtrim(APPROVAL_BASE_URL, '/') . '/sales/sales-delivery/' . $sales_delivery_id;
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'sales_delivery',
                'source_document_id' => $sales_delivery_id,
                'title'              => 'Sales Delivery Disetujui',
                        'body'               => "Dokumen Sales Delivery *{$doc['do_display_number']}* telah *disetujui* oleh $approver_name pada " . formatIndonesianDate($now) . ', ' . date('H:i', strtotime($now)) . " WIB.\n\n" .
                                                 "Customer: {$doc['customer_name']}\n\n" .
                                                 "Lihat detail dokumen pada link berikut:\n$detail_link",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_delivery_id, $company_id, $username, $notes);
}

function rejectSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_delivery',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales delivery',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Sales delivery rejected successfully',
        'pre'          => function (array &$ctx) use ($conn) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT do_display_number, created_by FROM " . APP_SCHEMA . ".sales_delivery WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $sales_delivery_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'rejected', $username, $notes);
            invalidateApprovalTokens($conn, 'sales_delivery', $sales_delivery_id);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes" : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'sales_delivery',
                'source_document_id' => $sales_delivery_id,
                'title'              => 'Sales Delivery Ditolak',
                'body'               => "Dokumen Sales Delivery *{$doc['do_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_delivery_id, $company_id, $username, $notes);
}

function reviseSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_delivery',
        'status_table' => 'sales_status',
        'status_word'  => 'Default sales',
        'label'        => 'Sales delivery',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Sales delivery revised successfully',
        'after'        => function (array $ctx) use ($conn, $sales_delivery_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'revised', $username, $notes);
        },
    ], $sales_delivery_id, $company_id, $username, $notes);
}

// R2-BE-76: void Surat Jalan yang sudah approved. Status Voided, stok keluar dibalik (lot dan HPP ikut),
// jurnal HPP dibalik, dan faktur SO yang sudah terbit tidak boleh melebihi qty yang tersisa.
function voidSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id) {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        jsonResponse(400, 'reason wajib diisi untuk membatalkan Surat Jalan');
        return;
    }

    withDocumentLock($conn, APP_SCHEMA . '.sales_delivery', APP_SCHEMA . '.sales_status', $sales_delivery_id, $company_id, ['Approved'], 'Sales delivery', 'void',
        function () use ($conn, $sales_delivery_id, $company_id, $username, $reason) {
            $status_id = getSalesStatusIdByName($conn, 'Voided');
            if (!$status_id) {
                return ['code' => 500, 'message' => 'Sales status "Voided" is not configured'];
            }

            $cfg = documentLinkConfig('sales_delivery');
            $sd  = dbOne($conn, "SELECT do_display_number, {$cfg['parent_fk']} AS parent_id FROM " . APP_SCHEMA . ".sales_delivery
                WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$sales_delivery_id, $company_id]);
            if (!$sd) {
                return ['code' => 404, 'message' => 'Sales delivery not found'];
            }

            assertParentNotClosed($conn, $company_id, 'sales_delivery', (string)$sd['parent_id']);
            markDocumentVoided($conn, 'sales_delivery', $sales_delivery_id, $company_id, $status_id, $username, $reason);
            voidDocumentWarehouseStock($conn, $company_id, 'sales_delivery', $sales_delivery_id, $username);
            reverseJournalForDocument($conn, $company_id, 'sales_delivery', $sales_delivery_id, $username);
            assertInvoiceWithinDeliveries($conn, $company_id, (string)$sd['parent_id']);

            return [
                'code'         => 200,
                'message'      => 'Sales delivery voided successfully',
                'after_commit' => function () use ($conn, $sales_delivery_id, $company_id, $username, $reason) {
                    insertAuditLog($conn, $company_id, 'sales_delivery', $sales_delivery_id, 'voided', $username, $reason);
                },
            ];
        }, $username);
}

function exportSalesDelivery($conn, $sales_delivery_id, $company_id) {
    $sales_delivery_id = mysqli_real_escape_string($conn, $sales_delivery_id);

    $from   = APP_SCHEMA . ".sales_delivery sd
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sd.customer_id AND c.company_id = sd.company_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = sd.approved_by";
    $result = mysqli_query($conn, "SELECT sd.*, c.customer_name, c.customer_address, c.customer_phone,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE sd.id = '$sales_delivery_id' AND sd.company_id = '$company_id' AND sd.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales delivery not found');
        return;
    }

    $sales_delivery = mysqli_fetch_assoc($result);

    $items_result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".sales_delivery_item
            WHERE sales_delivery_id = '$sales_delivery_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    // BE-73: nomor lot dari alokasi stok keluar Surat Jalan ini, bukan teks placeholder.
    $lot_result = mysqli_query($conn, "SELECT wti.product_id, wti.quantity, wl.lot_number
            FROM " . APP_SCHEMA . ".warehouse_transaction wt
            JOIN " . APP_SCHEMA . ".warehouse_transaction_item wti ON wti.warehouse_transaction_id = wt.id AND wti.deleted_at IS NULL
            JOIN " . APP_SCHEMA . ".warehouse_lot wl ON wl.id = wti.warehouse_lot_id
            WHERE wt.company_id = '$company_id' AND wt.source_module = 'sales_delivery'
              AND wt.source_document_id = '$sales_delivery_id' AND wt.transaction_type = 'stock_out' AND wt.deleted_at IS NULL
            ORDER BY wl.lot_date ASC, wti.created_at ASC");
    $lot_rows   = $lot_result ? mysqli_fetch_all($lot_result, MYSQLI_ASSOC) : [];
    $lot_labels = documentLotLabelsForItems($items, $lot_rows);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('G1', formatIndonesianDate($sales_delivery['delivery_date']));
    $sheet->setCellValue('G3', $sales_delivery['customer_name']);
    $sheet->setCellValue('G4', $sales_delivery['customer_address']);
    $sheet->setCellValue('B5', $sales_delivery['do_display_number']);
    $sheet->setCellValue('G5', $sales_delivery['ship_to_address']);
    $sheet->setCellValue('G6', $sales_delivery['customer_phone']);
    $sheet->setCellValue('A8', 'Banyaknya');
    $sheet->setCellValue('C8', 'Nama Barang');

    $row = 9;
    foreach ($items as $idx => $item) {
        $sheet->setCellValue("A$row", $item['quantity']);
        $sheet->setCellValue("C$row", $item['product_name']);
        $row++;
        $sheet->setCellValue("C$row", $item['notes'] ?? '');
        $row++;
        $sheet->setCellValue("C$row", 'Lot No:');
        $sheet->setCellValue("D$row", $lot_labels[$idx] !== '' ? $lot_labels[$idx] : '-');
        $row++;
    }

    $sheet->setCellValue('G24', $sales_delivery['approved_by_name'] ?? '-');

    foreach (range('A', 'J') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'surat_jalan_' . sanitizeFilename($sales_delivery['do_display_number']) . '.xlsx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'sales_delivery', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'sales_delivery', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$sales_delivery_id = !empty(route_action()) ? route_action() : null;
$sub_action         = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sales_delivery_id === 'generate-number' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        generateSalesDeliveryNumber($conn, $company_id);

    } elseif ($sales_delivery_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportSalesDelivery($conn, $sales_delivery_id, $company_id);

    } elseif ($sales_delivery_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_delivery.approve')) {
                    jsonResponse(403, 'You do not have permission to approve sales deliveries');
                }
                approveSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_delivery.approve')) {
                    jsonResponse(403, 'You do not have permission to reject sales deliveries');
                }
                rejectSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_delivery.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales deliverys');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                reviseSalesDeliveryWithItems($conn, $sales_delivery_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_delivery.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales deliveries');
                }
                reviseSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id);
                break;
            case 'void':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_delivery.approve')) {
                    jsonResponse(403, 'You do not have permission to void sales deliveries');
                }
                voidSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($sales_delivery_id) {
        switch ($method) {
            case 'GET':
                getDetailSalesDelivery($conn, $sales_delivery_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalesDelivery($conn, $sales_delivery_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteSalesDelivery($conn, $sales_delivery_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalesDeliveries($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalesDelivery($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
