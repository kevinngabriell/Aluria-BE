<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/landed_cost.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/permission.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

function calculateSalesProfitTotal($conn, $sales_profit_id) {
    $sales_profit_id = mysqli_real_escape_string($conn, $sales_profit_id);
    $result = mysqli_query($conn, "SELECT SUM(quantity * (price - landed_cost)) AS total_profit
            FROM " . APP_SCHEMA . ".sales_profit_item WHERE sales_profit_id = '$sales_profit_id' AND deleted_at IS NULL");
    return $result ? (string)(mysqli_fetch_assoc($result)['total_profit'] ?? '0') : '0';
}

function getAllSalesProfits($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "sp.company_id = '$company_id' AND sp.deleted_at IS NULL";
    if ($search) {
        $where .= " AND so.so_display_number LIKE '$search%'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND sp.status_id = '$status_id'";
    }
    if (isset($params['customer_id']) && trim($params['customer_id']) !== '') {
        $customer_id = mysqli_real_escape_string($conn, $params['customer_id']);
        $where .= " AND sp.customer_id = '$customer_id'";
    }
    if (isset($params['sales_order_id']) && trim($params['sales_order_id']) !== '') {
        $sales_order_id = mysqli_real_escape_string($conn, $params['sales_order_id']);
        $where .= " AND sp.sales_order_id = '$sales_order_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND sp.created_at >= '$date_from 00:00:00'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND sp.created_at <= '$date_to 23:59:59'";
    }

    $from = APP_SCHEMA . ".sales_profit sp
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sp.customer_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = sp.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sp.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = sp.approved_by";

    $result       = mysqli_query($conn, "SELECT sp.*, so.so_display_number, c.customer_name, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY sp.created_at DESC" . sqlLimitClause($paging));
    // BE-79: COUNT hanya butuh join SO (untuk filter nomor SO). Join lain tidak mengubah jumlah baris.
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_profit sp
        LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Sales profits found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Sales profits found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createSalesProfit($conn, $input, $username, $company_id) {
    $required = ['sales_order_id', 'customer_id', 'items'];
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
        // BE-TRX-21: landed_cost wajib diisi hanya bila metode HPP perusahaan 'manual'.
        $item_required = array_merge(['product_name', 'quantity', 'price'], getLandedCostMethod($conn, $company_id) === 'manual' ? ['landed_cost'] : []);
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

    $sales_order_id = mysqli_real_escape_string($conn, $input['sales_order_id']);
    $customer_id    = mysqli_real_escape_string($conn, $input['customer_id']);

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

    $sales_profit_id = generateUUID();
    $now             = date('Y-m-d H:i:s');

    $conn->begin_transaction();
    try {
        $sql = "INSERT INTO " . APP_SCHEMA . ".sales_profit
                (id, company_id, sales_order_id, customer_id, status_id, created_by, created_at)
                VALUES
                ('$sales_profit_id', '$company_id', '$sales_order_id', '$customer_id', '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        foreach ($input['items'] as $item) {
            $item_id      = generateUUID();
            $product_name = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity     = sqlPositiveDecimal($item['quantity'], 'quantity');
            $price        = sqlDecimal($item['price'], 'price');
            $landed_cost  = resolveProfitItemLandedCost($conn, $company_id, $input['sales_order_id'] ?? null, $sales_profit_id, $item, getLandedCostMethod($conn, $company_id));
            $purchase_order_id_sql = isset($item['purchase_order_id']) && trim($item['purchase_order_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['purchase_order_id']) . "'" : 'NULL';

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

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_profit_item
                         (id, sales_profit_id, purchase_order_id, product_name, product_id, quantity, price, landed_cost, created_by, created_at)
                         VALUES ('$item_id', '$sales_profit_id', $purchase_order_id_sql, '$product_name', $product_id_sql, $quantity, $price, $landed_cost, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        // BE-TRX-16: SO harus Approved, customer sama, dan qty tidak melebihi sisa SO.
        assertDocumentLinks($conn, $company_id, 'sales_profit', $sales_profit_id);

        insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'created', $username);

        $conn->commit();
        // R2-BE-112: permintaan approval untuk dokumen yang baru dibuat.
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'sales_profit',
            'source_document_id' => $sales_profit_id,
            'title'              => 'Laporan Laba Penjualan Menunggu Approval',
            'body'               => "Dokumen Laba Penjualan membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'sales_profit'),
        ]);
        jsonResponse(201, 'Sales profit created successfully', ['sales_profit_id' => $sales_profit_id]);
    } catch (BusinessRuleException $e) {
        $conn->rollback();
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to create sales profit', safeErrorResponse($e));
    }
}

function getDetailSalesProfit($conn, $sales_profit_id, $company_id) {
    $sales_profit_id = mysqli_real_escape_string($conn, $sales_profit_id);

    $from   = APP_SCHEMA . ".sales_profit sp
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sp.customer_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = sp.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sp.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = sp.approved_by";
    $result = mysqli_query($conn, "SELECT sp.*, so.so_display_number, c.customer_name, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE sp.id = '$sales_profit_id' AND sp.company_id = '$company_id' AND sp.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales profit not found');
        return;
    }

    $sales_profit = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".sales_profit_item spi
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = spi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = spi.updated_by";
    $items_result = mysqli_query($conn, "SELECT spi.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE spi.sales_profit_id = '$sales_profit_id' AND spi.deleted_at IS NULL ORDER BY spi.created_at ASC");
    $sales_profit['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Sales profit found', $sales_profit);
}

function updateSalesProfit($conn, $sales_profit_id, $input, $username, $company_id) {
    $updates = [];

    if (isset($input['customer_id'])) {
        $val = trim(mysqli_real_escape_string($conn, $input['customer_id']));
        if ($val === '') { jsonResponse(400, 'customer_id cannot be empty'); return; }
        $updates[] = "customer_id = '$val'";
    }

    if (isset($input['sales_order_id'])) {
        $sales_order_id = trim(mysqli_real_escape_string($conn, $input['sales_order_id']));
        if ($sales_order_id === '') { jsonResponse(400, 'sales_order_id cannot be empty'); return; }
        $so_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_order WHERE id = '$sales_order_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($so_check) === 0) {
            jsonResponse(404, 'Sales order not found');
            return;
        }
        $updates[] = "sales_order_id = '$sales_order_id'";
    }

    // items is optional: when present, it fully replaces the profit's existing items
    // (old rows soft-deleted, new rows inserted) — same shape/validation as create,
    // so a rejected profit can correct item-level fields (landed_cost, price, quantity)
    // before resubmitting.
    $items_provided = array_key_exists('items', $input);
    $product_names  = []; // R2-BE-17: diisi bila items dikirim; dicapture closure di bawah
    if ($items_provided) {
        if (!is_array($input['items']) || count($input['items']) === 0) {
            jsonResponse(400, 'items must be a non-empty array');
            return;
        }
        $product_names = loadProductNamesByIds($conn, $company_id, array_map(fn($i) => is_array($i) ? ($i['product_id'] ?? '') : '', (array)$input['items']));
        foreach ($input['items'] as $item) {
            // BE-TRX-21: landed_cost wajib diisi hanya bila metode HPP perusahaan 'manual'.
        $item_required = array_merge(['product_name', 'quantity', 'price'], getLandedCostMethod($conn, $company_id) === 'manual' ? ['landed_cost'] : []);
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

    withDocumentLock($conn, APP_SCHEMA . '.sales_profit', APP_SCHEMA . '.sales_status', $sales_profit_id, $company_id, ['Draft'], 'Sales profit', 'update',
        function () use ($conn, $sales_profit_id, $company_id, $username, $updates, $items_provided, $input, $now, $product_names) {
            $id_sql   = mysqli_real_escape_string($conn, $sales_profit_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);

            if (!empty($updates)) {
                $header_updates   = $updates;
                $header_updates[] = "updated_by = '$user_sql'";
                $header_updates[] = "updated_at = '$now'";
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit SET " . implode(', ', $header_updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            }

            if ($items_provided) {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit_item SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE sales_profit_id = '$id_sql' AND deleted_at IS NULL")) {
                    throw new Exception(mysqli_error($conn));
                }

                foreach ($input['items'] as $item) {
                    $item_id      = generateUUID();
                    $product_name = mysqli_real_escape_string($conn, $item['product_name']);
                    $quantity     = sqlPositiveDecimal($item['quantity'], 'quantity');
                    $price        = sqlDecimal($item['price'], 'price');
                    $landed_cost  = resolveProfitItemLandedCost($conn, $company_id, $input['sales_order_id'] ?? null, $sales_profit_id, $item, getLandedCostMethod($conn, $company_id));
                    $purchase_order_id_sql = isset($item['purchase_order_id']) && trim($item['purchase_order_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['purchase_order_id']) . "'" : 'NULL';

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

                    $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_profit_item
                                 (id, sales_profit_id, purchase_order_id, product_name, product_id, quantity, price, landed_cost, created_by, created_at)
                                 VALUES ('$item_id', '$id_sql', $purchase_order_id_sql, '$product_name', $product_id_sql, $quantity, $price, $landed_cost, '$user_sql', '$now')";
                    if (!mysqli_query($conn, $item_sql)) {
                        throw new Exception(mysqli_error($conn));
                    }
                }
            }

            // BE-TRX-16: item baru tidak boleh melebihi sisa SO.
            assertDocumentLinks($conn, $company_id, 'sales_profit', $sales_profit_id);
            insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'updated', $username);
            return ['code' => 200, 'message' => 'Sales profit updated successfully'];
        });
}

function deleteSalesProfit($conn, $sales_profit_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.sales_profit', APP_SCHEMA . '.sales_status', $sales_profit_id, $company_id, ['Draft', 'Rejected'], 'Sales profit', 'delete',
        function () use ($conn, $sales_profit_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $sales_profit_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE sales_profit_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_profit SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Sales profit deleted successfully'];
        });
}

function approveSalesProfit($conn, $sales_profit_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_profit',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales profit',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Sales profit approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id, $sales_profit_id) {
            // BE-TRX-16: cek ulang saat approve (SO masih Approved, qty masih dalam sisa SO).
            assertDocumentLinks($conn, $company_id, 'sales_profit', $sales_profit_id);

            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT sp.created_by, so.so_display_number, c.customer_name
                FROM " . APP_SCHEMA . ".sales_profit sp
                LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id
                LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sp.customer_id
                WHERE sp.id = '{$ctx['id_sql']}' AND sp.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $sales_profit_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            $now = $ctx['now'];
            insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'approved', $username, $notes);

            $approver_name = resolveDisplayName($conn, $username);
            $total_profit  = calculateSalesProfitTotal($conn, $sales_profit_id);
            $detail_link   = rtrim(APPROVAL_BASE_URL, '/') . '/sales/sales-profit/' . $sales_profit_id;
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'sales_profit',
                'source_document_id' => $sales_profit_id,
                'title'              => 'Sales Profit Disetujui',
                'body'               => "Dokumen Sales Profit *{$doc['so_display_number']}* telah *disetujui* oleh $approver_name pada " . formatIndonesianDate($now) . ', ' . date('H:i', strtotime($now)) . " WIB.\n\n" .
                                         "Customer: {$doc['customer_name']}\n" .
                                         'Total Profit: Rp ' . number_format($total_profit, 0, ',', '.') . "\n\n" .
                                         "Lihat detail dokumen pada link berikut:\n$detail_link",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_profit_id, $company_id, $username, $notes);
}

function rejectSalesProfit($conn, $sales_profit_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_profit',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales profit',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Sales profit rejected successfully',
        'pre'          => function (array &$ctx) use ($conn) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT sp.created_by, so.so_display_number
                FROM " . APP_SCHEMA . ".sales_profit sp
                LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id
                WHERE sp.id = '{$ctx['id_sql']}' AND sp.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $sales_profit_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'rejected', $username, $notes);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes" : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'sales_profit',
                'source_document_id' => $sales_profit_id,
                'title'              => 'Sales Profit Ditolak',
                'body'               => "Dokumen Sales Profit *{$doc['so_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_profit_id, $company_id, $username, $notes);
}

function reviseSalesProfit($conn, $sales_profit_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_profit',
        'status_table' => 'sales_status',
        'status_word'  => 'Default sales',
        'label'        => 'Sales profit',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Sales profit revised successfully',
        'after'        => function (array $ctx) use ($conn, $sales_profit_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_profit', $sales_profit_id, 'revised', $username, $notes);
        },
    ], $sales_profit_id, $company_id, $username, $notes);
}

function exportSalesProfit($conn, $sales_profit_id, $company_id) {
    $sales_profit_id = mysqli_real_escape_string($conn, $sales_profit_id);

    $from   = APP_SCHEMA . ".sales_profit sp
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = sp.sales_order_id
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = sp.customer_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = sp.approved_by";
    $result = mysqli_query($conn, "SELECT sp.*, so.so_display_number, c.customer_name, c.customer_top_days,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE sp.id = '$sales_profit_id' AND sp.company_id = '$company_id' AND sp.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales profit not found');
        return;
    }

    $sales_profit = mysqli_fetch_assoc($result);

    $kurs_result = mysqli_query($conn, "SELECT kurs FROM " . APP_SCHEMA . ".sales_order_item
            WHERE sales_order_id = '" . $sales_profit['sales_order_id'] . "' AND deleted_at IS NULL ORDER BY created_at ASC LIMIT 1");
    $kurs_row    = $kurs_result ? mysqli_fetch_assoc($kurs_result) : null;
    $kurs        = $kurs_row ? $kurs_row['kurs'] : null;

    $items_result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".sales_profit_item
            WHERE sales_profit_id = '$sales_profit_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'PROFIT CALCULATION');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

    $sheet->getColumnDimension('A')->setWidth(10);
    $sheet->getColumnDimension('B')->setWidth(45);

    $sheet->mergeCells('A1:B1');
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    $sheet->getStyle('A1')->getAlignment()->setWrapText(true);

    $sheet->setCellValue('A3', 'SO : ');
    $sheet->setCellValue('B3', $sales_profit['so_display_number'] ?? '-');
    $sheet->setCellValue('A4', 'Cust .');
    $sheet->setCellValue('B4', $sales_profit['customer_name']);

    // BE-RPT-10: "Profit %" di dokumen ini adalah markup atas landed cost (profit / HPP), bukan margin.
    // Margin laba kotor (profit / harga jual) ada di laporan HPP dan analytics. Label dibedakan supaya tidak tertukar.
    $table_headers = ['No', 'Nama Barang', 'Qty', 'Harga Jual Satuan', 'Landed Cost', 'PROFIT', 'Markup % (thd Landed Cost)'];
    $sheet->fromArray($table_headers, null, 'A6');
    $sheet->getStyle('A6:G6')->getFont()->setBold(true);
    $sheet->getStyle('A6:G6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A6:G6')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $sheet->setCellValue('B7', 'Kurs = ' . ($kurs ?? 'N/A'));
    $sheet->getStyle('A7:G7')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->getStyle('A8:G8')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row              = 9;
    $no               = 1;
    $total_qty        = '0';
    $total_price      = '0';
    $total_landed     = '0';
    $total_profit     = '0';

    foreach ($items as $item) {
        $quantity    = (string)$item['quantity'];
        $price       = (string)$item['price'];
        $landed_cost = (string)$item['landed_cost'];
        $profit      = bcsub($price, $landed_cost, 2);
        $percentage  = bccomp($landed_cost, '0', 2) !== 0 ? bcmul(bcdiv($profit, $landed_cost, 4), '100', 2) : '0';
        // BE-36: laba per baris = qty x laba per unit, sama dengan calculateSalesProfitTotal().
        $line_profit = bcmul($quantity, $profit, 2);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['product_name']);
        setNumericCell($sheet, "C$row", $quantity, 0);
        $sheet->setCellValue("D$row", formatUnitPrice($price));
        setNumericCell($sheet, "E$row", $landed_cost, 2);
        setNumericCell($sheet, "F$row", $line_profit, 2);
        $sheet->setCellValue("G$row", round((float)$percentage, 2));

        $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $total_qty        = bcadd($total_qty, $quantity, 4);
        $total_price      = bcadd($total_price, $price, 2);
        $total_landed     = bcadd($total_landed, $landed_cost, 2);

        $row++;
        $no++;
    }

    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->setCellValue("A$row", 'TOP :');
    $sheet->setCellValue("B$row", ($sales_profit['customer_top_days'] ?? '-') . ' hari');
    $row++;

    // BE-36: total laba memakai fungsi yang sama dengan API (SUM qty x (harga - landed cost)).
    $total_profit = bcadd(calculateSalesProfitTotal($conn, $sales_profit_id), '0', 2);
    $sheet->setCellValue("B$row", 'TOTAL');
    setNumericCell($sheet, "C$row", $total_qty, 0);
    setNumericCell($sheet, "D$row", $total_price, 2);
    setNumericCell($sheet, "E$row", $total_landed, 2);
    setNumericCell($sheet, "F$row", $total_profit, 2);
    // Total markup dihitung dari total profit dibagi total landed cost, bukan dengan menjumlahkan persentase per baris.
    $total_markup = bccomp($total_landed, '0', 2) !== 0 ? bcmul(bcdiv($total_profit, $total_landed, 4), '100', 2) : '0';
    $sheet->setCellValue("G$row", round((float)$total_markup, 2));
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    $row += 2;
    $sheet->setCellValue("A$row", 'DIBUAT OLEH,');
    $sheet->setCellValue("C$row", 'MENGETAHUI OLEH,');
    $sheet->setCellValue("F$row", 'DISETUJUI OLEH,');
    $row++;
    $sheet->setCellValue("A$row", ($sales_profit['created_by_name'] ?? '-') . ' pada ' . $sales_profit['created_at']);
    $sheet->setCellValue("C$row", ($sales_profit['created_by_name'] ?? '-') . ' pada ' . $sales_profit['created_at']);
    $sheet->setCellValue("F$row", ($sales_profit['approved_by_name'] ?? '-') . ' pada ' . ($sales_profit['approved_at'] ?? '-'));
    $row += 3;
    $signatures = getDocumentSignatures($conn, $company_id, 'sales_profit');
    $sheet->setCellValue("A$row", $signatures['created']);
    $sheet->setCellValue("C$row", $signatures['acknowledged']);
    $sheet->setCellValue("F$row", $signatures['approved']);

    foreach (range('A', 'J') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'sales_profit_' . sanitizeFilename($sales_profit['so_display_number'] ?? $sales_profit_id) . '.xlsx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'sales_profit', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'sales_profit', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$sales_profit_id = !empty(route_action()) ? route_action() : null;
$sub_action       = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sales_profit_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportSalesProfit($conn, $sales_profit_id, $company_id);

    } elseif ($sales_profit_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_profit.approve')) {
                    jsonResponse(403, 'You do not have permission to approve sales profits');
                }
                approveSalesProfit($conn, $sales_profit_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_profit.approve')) {
                    jsonResponse(403, 'You do not have permission to reject sales profits');
                }
                rejectSalesProfit($conn, $sales_profit_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_profit.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales profits');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                reviseSalesProfitWithItems($conn, $sales_profit_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_profit.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales profits');
                }
                reviseSalesProfit($conn, $sales_profit_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($sales_profit_id) {
        switch ($method) {
            case 'GET':
                getDetailSalesProfit($conn, $sales_profit_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalesProfit($conn, $sales_profit_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteSalesProfit($conn, $sales_profit_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalesProfits($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalesProfit($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
