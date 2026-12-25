<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../helpers/document_number.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php'; // R2-BE-17: resolveDocumentItemProduct() untuk revisi item

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

function generateSalesSppbNumber($conn, $company_id) {
    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    // BE-TRX-10: hanya preview. Nomor final dialokasikan server saat create (lihat createSalesSppb).
    $template            = salesDocumentNumberTemplate($company_code, 'SPPB');
    $sppb_display_number = previewDocumentNumber($conn, $company_id, 'sales_sppb', DOCUMENT_NUMBER_NO_TYPE, $template, DOCUMENT_NUMBER_SALES_DIGITS);

    jsonResponse(200, 'Sales SPPB number generated successfully', ['sppb_display_number' => $sppb_display_number]);
}

function getAllSalesSppbs($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "ssp.company_id = '$company_id' AND ssp.deleted_at IS NULL";
    if ($search) {
        $where .= " AND ssp.sppb_display_number LIKE '$search%'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND ssp.status_id = '$status_id'";
    }
    if (isset($params['customer_id']) && trim($params['customer_id']) !== '') {
        $customer_id = mysqli_real_escape_string($conn, $params['customer_id']);
        $where .= " AND ssp.customer_id = '$customer_id'";
    }
    if (isset($params['sales_order_id']) && trim($params['sales_order_id']) !== '') {
        $sales_order_id = mysqli_real_escape_string($conn, $params['sales_order_id']);
        $where .= " AND ssp.sales_order_id = '$sales_order_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND ssp.sppb_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND ssp.sppb_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".sales_sppb ssp
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = ssp.customer_id AND c.company_id = ssp.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = ssp.sales_order_id AND so.company_id = ssp.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = ssp.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ssp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ssp.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = ssp.approved_by";

    $result       = mysqli_query($conn, "SELECT ssp.*, c.customer_name, so.so_display_number, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY ssp.created_at DESC" . sqlLimitClause($paging));
    // BE-79: semua kondisi WHERE ada di tabel utama, jadi COUNT tidak perlu join.
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_sppb ssp WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Sales SPPBs found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Sales SPPBs found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createSalesSppb($conn, $input, $username, $company_id) {
    // BE-TRX-10: nomor SPPB tidak lagi dikirim client; server mengalokasikannya saat create.
    $required = ['sales_order_id', 'sppb_date', 'customer_id', 'items'];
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
        $item_required = ['send_to_address', 'send_date', 'product_name', 'quantity', 'uom_id'];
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

    $sales_order_id        = mysqli_real_escape_string($conn, $input['sales_order_id']);
    $sppb_date             = mysqli_real_escape_string($conn, sqlDate($input['sppb_date'], 'sppb_date'));
    $customer_id           = mysqli_real_escape_string($conn, $input['customer_id']);
    // BE-TRX-15: sales order dan customer harus milik company ini.
    if (!isTenantRefValid($conn, 'sales_order', $input['sales_order_id'], $company_id)) {
        jsonResponse(404, 'Sales order not found');
        return;
    }
    if (!isTenantRefValid($conn, 'customer', $input['customer_id'], $company_id)) {
        jsonResponse(404, 'Customer not found');
        return;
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

    $sales_sppb_id = generateUUID();
    $now           = date('Y-m-d H:i:s');

    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    $conn->begin_transaction();
    try {
        $sppb_display_number = allocateDocumentNumber($conn, $company_id, 'sales_sppb', DOCUMENT_NUMBER_NO_TYPE,
            salesDocumentNumberTemplate($company_code, 'SPPB'), DOCUMENT_NUMBER_SALES_DIGITS, $username);

        $sql = "INSERT INTO " . APP_SCHEMA . ".sales_sppb
                (id, company_id, sppb_display_number, sales_order_id, sppb_date, customer_id, status_id, created_by, created_at)
                VALUES
                ('$sales_sppb_id', '$company_id', '$sppb_display_number', '$sales_order_id', '$sppb_date', '$customer_id', '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        foreach ($input['items'] as $item) {
            $item_id         = generateUUID();
            $send_to_address = mysqli_real_escape_string($conn, $item['send_to_address']);
            $send_date       = mysqli_real_escape_string($conn, sqlDate($item['send_date'], 'send_date'));
            $product_name    = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity        = sqlPositiveDecimal($item['quantity'], 'quantity');
            $uom_id          = mysqli_real_escape_string($conn, $item['uom_id']);
            $description_sql = isset($item['description']) && trim($item['description']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['description']) . "'" : 'NULL';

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

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_sppb_item
                         (id, sales_sppb_id, send_to_address, send_date, product_name, product_id, quantity, uom_id, description, created_by, created_at)
                         VALUES ('$item_id', '$sales_sppb_id', '$send_to_address', '$send_date', '$product_name', $product_id_sql, $quantity, '$uom_id', $description_sql, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        // BE-TRX-16: SO harus Approved, customer sama, dan qty tidak melebihi sisa SO.
        assertDocumentLinks($conn, $company_id, 'sales_sppb', $sales_sppb_id);

        insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'created', $username);

        $conn->commit();
        // R2-BE-112: permintaan approval untuk dokumen yang baru dibuat.
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'sales_sppb',
            'source_document_id' => $sales_sppb_id,
            'title'              => 'SPPB Menunggu Approval',
            'body'               => "Dokumen SPPB *$sppb_display_number* membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'sales_sppb'),
        ]);
        jsonResponse(201, 'Sales SPPB created successfully', ['sales_sppb_id' => $sales_sppb_id, 'sppb_display_number' => $sppb_display_number]);
    } catch (BusinessRuleException $e) {
        $conn->rollback();
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
    } catch (Exception $e) {
        $conn->rollback();
        if (isDuplicateKeyException($e)) {
            jsonResponse(409, 'Sales SPPB number already used, please try again');
            return;
        }
        jsonResponse(500, 'Failed to create sales SPPB', safeErrorResponse($e));
    }
}

function getDetailSalesSppb($conn, $sales_sppb_id, $company_id) {
    $sales_sppb_id = mysqli_real_escape_string($conn, $sales_sppb_id);

    $from   = APP_SCHEMA . ".sales_sppb ssp
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = ssp.customer_id AND c.company_id = ssp.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = ssp.sales_order_id AND so.company_id = ssp.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = ssp.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ssp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = ssp.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = ssp.approved_by";
    $result = mysqli_query($conn, "SELECT ssp.*, c.customer_name, so.so_display_number, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE ssp.id = '$sales_sppb_id' AND ssp.company_id = '$company_id' AND ssp.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales SPPB not found');
        return;
    }

    $sales_sppb = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".sales_sppb_item sspi
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sspi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sspi.updated_by";
    $items_result = mysqli_query($conn, "SELECT sspi.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE sspi.sales_sppb_id = '$sales_sppb_id' AND sspi.deleted_at IS NULL ORDER BY sspi.created_at ASC");
    $sales_sppb['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Sales SPPB found', $sales_sppb);
}

function updateSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id) {
    $updates = [];

    $string_fields = ['sppb_display_number', 'customer_id'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    if (isset($input['sppb_date'])) {
        $val = mysqli_real_escape_string($conn, sqlDate($input['sppb_date'], 'sppb_date'));
        $updates[] = "sppb_date = '$val'";
    }

    // items is optional: when present, it fully replaces the SPPB's existing items
    // (old rows soft-deleted, new rows inserted) — same shape/validation as create,
    // so a rejected SPPB can correct item-level fields (send_to_address, send_date,
    // quantity, product_name, uom_id, description) before resubmitting.
    $items_provided = array_key_exists('items', $input);
    $product_names  = []; // R2-BE-17: diisi bila items dikirim; dicapture closure di bawah
    if ($items_provided) {
        if (!is_array($input['items']) || count($input['items']) === 0) {
            jsonResponse(400, 'items must be a non-empty array');
            return;
        }
        $product_names = loadProductNamesByIds($conn, $company_id, array_map(fn($i) => is_array($i) ? ($i['product_id'] ?? '') : '', (array)$input['items']));
        foreach ($input['items'] as $item) {
            $item_required = ['send_to_address', 'send_date', 'product_name', 'quantity', 'uom_id'];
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
    }

    if (empty($updates) && !$items_provided) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');

    withDocumentLock($conn, APP_SCHEMA . '.sales_sppb', APP_SCHEMA . '.sales_status', $sales_sppb_id, $company_id, ['Draft'], 'Sales SPPB', 'update',
        function () use ($conn, $sales_sppb_id, $company_id, $username, $updates, $items_provided, $input, $now, $product_names) {
            $id_sql  = mysqli_real_escape_string($conn, $sales_sppb_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);

            if (!empty($updates)) {
                $header_updates   = $updates;
                $header_updates[] = "updated_by = '$user_sql'";
                $header_updates[] = "updated_at = '$now'";
                try {
                    if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_sppb SET " . implode(', ', $header_updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                        throw new Exception(mysqli_error($conn));
                    }
                } catch (mysqli_sql_exception $e) {
                    // BE-TRX-10: nomor SPPB yang diedit bentrok dengan dokumen lain = 409, bukan 500.
                    if (isDuplicateKeyException($e)) {
                        return ['code' => 409, 'message' => 'Sales SPPB number already used'];
                    }
                    throw $e;
                }
            }

            if ($items_provided) {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_sppb_item SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE sales_sppb_id = '$id_sql' AND deleted_at IS NULL")) {
                    throw new Exception(mysqli_error($conn));
                }

                foreach ($input['items'] as $item) {
                    $item_id          = generateUUID();
                    $send_to_address  = mysqli_real_escape_string($conn, $item['send_to_address']);
                    $send_date        = mysqli_real_escape_string($conn, sqlDate($item['send_date'], 'send_date'));
                    $product_name     = mysqli_real_escape_string($conn, $item['product_name']);
                    $quantity         = sqlPositiveDecimal($item['quantity'], 'quantity');
                    $uom_id           = mysqli_real_escape_string($conn, $item['uom_id']);
                    $description_sql  = isset($item['description']) && trim($item['description']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['description']) . "'" : 'NULL';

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
                            $product_id_sql = "'$product_id_val'";
                        }
                    }

                    $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_sppb_item
                                 (id, sales_sppb_id, send_to_address, send_date, product_name, product_id, quantity, uom_id, description, created_by, created_at)
                                 VALUES ('$item_id', '$id_sql', '$send_to_address', '$send_date', '$product_name', $product_id_sql, $quantity, '$uom_id', $description_sql, '$user_sql', '$now')";
                    if (!mysqli_query($conn, $item_sql)) {
                        throw new Exception(mysqli_error($conn));
                    }
                }
            }

            // BE-TRX-16: item baru tidak boleh melebihi sisa SO, dan customer harus sama.
            assertDocumentLinks($conn, $company_id, 'sales_sppb', $sales_sppb_id);
            insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'updated', $username);
            return ['code' => 200, 'message' => 'Sales SPPB updated successfully'];
        });
}

function deleteSalesSppb($conn, $sales_sppb_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.sales_sppb', APP_SCHEMA . '.sales_status', $sales_sppb_id, $company_id, ['Draft', 'Rejected'], 'Sales SPPB', 'delete',
        function () use ($conn, $sales_sppb_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $sales_sppb_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_sppb_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE sales_sppb_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_sppb SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Sales SPPB deleted successfully'];
        });
}

function approveSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_sppb',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales SPPB',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Sales SPPB approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id, $sales_sppb_id) {
            // BE-TRX-16: cek ulang saat approve (SO masih Approved, qty masih dalam sisa SO).
            assertDocumentLinks($conn, $company_id, 'sales_sppb', $sales_sppb_id);

            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT ssp.sppb_display_number, ssp.created_by, c.customer_name
                FROM " . APP_SCHEMA . ".sales_sppb ssp
                LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = ssp.customer_id AND c.company_id = ssp.company_id
                WHERE ssp.id = '{$ctx['id_sql']}' AND ssp.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $sales_sppb_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            $now = $ctx['now'];
            insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'approved', $username, $notes);

            $approver_name = resolveDisplayName($conn, $username);
            $detail_link   = rtrim(APPROVAL_BASE_URL, '/') . '/sales/sales-sppb/' . $sales_sppb_id;
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'sales_sppb',
                'source_document_id' => $sales_sppb_id,
                'title'              => 'Sales SPPB Disetujui',
                'body'               => "Dokumen Sales SPPB *{$doc['sppb_display_number']}* telah *disetujui* oleh $approver_name pada " . formatIndonesianDate($now) . ', ' . date('H:i', strtotime($now)) . " WIB.\n\n" .
                                         "Customer: {$doc['customer_name']}\n\n" .
                                         "Lihat detail dokumen pada link berikut:\n$detail_link",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_sppb_id, $company_id, $username, $notes);
}

function rejectSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_sppb',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales SPPB',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Sales SPPB rejected successfully',
        'pre'          => function (array &$ctx) use ($conn) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT sppb_display_number, created_by FROM " . APP_SCHEMA . ".sales_sppb WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $sales_sppb_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'rejected', $username, $notes);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes" : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'sales_sppb',
                'source_document_id' => $sales_sppb_id,
                'title'              => 'Sales SPPB Ditolak',
                'body'               => "Dokumen Sales SPPB *{$doc['sppb_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_sppb_id, $company_id, $username, $notes);
}

function reviseSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_sppb',
        'status_table' => 'sales_status',
        'status_word'  => 'Default sales',
        'label'        => 'Sales SPPB',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Sales SPPB revised successfully',
        'after'        => function (array $ctx) use ($conn, $sales_sppb_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_sppb', $sales_sppb_id, 'revised', $username, $notes);
        },
    ], $sales_sppb_id, $company_id, $username, $notes);
}

function exportSalesSppb($conn, $sales_sppb_id, $company_id) {
    $sales_sppb_id = mysqli_real_escape_string($conn, $sales_sppb_id);

    $from   = APP_SCHEMA . ".sales_sppb ssp
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = ssp.customer_id AND c.company_id = ssp.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = ssp.sales_order_id AND so.company_id = ssp.company_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = ssp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = ssp.approved_by";
    $result = mysqli_query($conn, "SELECT ssp.*, c.customer_name, so.so_display_number,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE ssp.id = '$sales_sppb_id' AND ssp.company_id = '$company_id' AND ssp.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales SPPB not found');
        return;
    }

    $sales_sppb = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".sales_sppb_item sspi
            LEFT JOIN " . APP_SCHEMA . ".unit_of_measure uom ON uom.id = sspi.uom_id";
    $items_result = mysqli_query($conn, "SELECT sspi.*, uom.uom_name
            FROM $items_from WHERE sspi.sales_sppb_id = '$sales_sppb_id' AND sspi.deleted_at IS NULL ORDER BY sspi.created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'SURAT PERMINTAAN PENGELUARAN BARANG (SPPB)');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

    $sheet->getColumnDimension('A')->setWidth(20);
    $sheet->getColumnDimension('B')->setWidth(25);
    $sheet->getColumnDimension('C')->setWidth(35);

    $sheet->mergeCells('A1:C1');
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    $sheet->getStyle('A1')->getAlignment()->setWrapText(true);

    $sheet->mergeCells('A2:B2');
    $sheet->setCellValue('A2', 'No SPPB : ');
    $sheet->setCellValue('C2', $sales_sppb['sppb_display_number']);
    $sheet->mergeCells('A3:B3');
    $sheet->setCellValue('A3', 'Tanggal : ');
    $sheet->setCellValue('C3', formatIndonesianDate($sales_sppb['sppb_date']));
    $sheet->mergeCells('A4:B4');
    $sheet->setCellValue('A4', 'Customer : ');
    $sheet->setCellValue('C4', $sales_sppb['customer_name']);

    $table_headers = ['', 'NO SO', 'DIKIRIM KE', 'Tgl Kirim', 'Nama Barang', 'QTY', 'SAT', 'Keterangan'];
    $sheet->fromArray($table_headers, null, 'A5');
    $sheet->getStyle('A5:H5')->getFont()->setBold(true);
    $sheet->getStyle('A5:H5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A5:H5')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row = 6;
    $no  = 1;

    foreach ($items as $item) {
        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $sales_sppb['so_display_number'] ?? '-');
        $sheet->setCellValue("C$row", $item['send_to_address']);
        $sheet->setCellValue("D$row", formatIndonesianDate($item['send_date']));
        $sheet->setCellValue("E$row", $item['product_name']);
        setNumericCell($sheet, "F$row", (string)$item['quantity'], 2);
        $sheet->setCellValue("G$row", $item['uom_name']);
        $sheet->setCellValue("H$row", $item['description']);

        $sheet->getStyle("A$row:H$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $row++;
        $no++;
    }

    $sheet->getStyle("A$row:H$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    $sheet->getStyle("A$row:H$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    $sheet->setCellValue("A$row", 'DIBUAT OLEH,');
    $sheet->setCellValue("C$row", 'MENGETAHUI OLEH,');
    $sheet->setCellValue("E$row", 'DISETUJUI OLEH,');
    $row++;
    $sheet->setCellValue("A$row", ($sales_sppb['created_by_name'] ?? '-') . ' pada ' . $sales_sppb['created_at']);
    $sheet->setCellValue("C$row", ($sales_sppb['created_by_name'] ?? '-') . ' pada ' . $sales_sppb['created_at']);
    $sheet->setCellValue("E$row", ($sales_sppb['approved_by_name'] ?? '-') . ' pada ' . ($sales_sppb['approved_at'] ?? '-'));
    $row += 3;
    $signatures = getDocumentSignatures($conn, $company_id, 'sales_sppb');
    $sheet->setCellValue("A$row", $signatures['created']);
    $sheet->setCellValue("C$row", $signatures['acknowledged']);
    $sheet->setCellValue("E$row", $signatures['approved']);

    foreach (range('A', 'J') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'sales_sppb_' . sanitizeFilename($sales_sppb['sppb_display_number']) . '.xlsx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'sales_sppb', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'sales_sppb', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$sales_sppb_id = !empty(route_action()) ? route_action() : null;
$sub_action    = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sales_sppb_id === 'generate-number' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        generateSalesSppbNumber($conn, $company_id);

    } elseif ($sales_sppb_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportSalesSppb($conn, $sales_sppb_id, $company_id);

    } elseif ($sales_sppb_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_sppb.approve')) {
                    jsonResponse(403, 'You do not have permission to approve sales SPPBs');
                }
                approveSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_sppb.approve')) {
                    jsonResponse(403, 'You do not have permission to reject sales SPPBs');
                }
                rejectSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_sppb.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales sppbs');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                reviseSalesSppbWithItems($conn, $sales_sppb_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_sppb.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales SPPBs');
                }
                reviseSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($sales_sppb_id) {
        switch ($method) {
            case 'GET':
                getDetailSalesSppb($conn, $sales_sppb_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalesSppb($conn, $sales_sppb_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteSalesSppb($conn, $sales_sppb_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalesSppbs($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalesSppb($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
