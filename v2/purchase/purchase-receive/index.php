<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/landed_cost.php';
require_once __DIR__ . '/../../helpers/fx_rate.php'; // R2-BE-78: fxKursSqlForCurrency, fxIsIdrCurrency
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../helpers/document_void.php'; // R2-BE-76: void penerimaan barang
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/word_export.php';
require_once __DIR__ . '/../../helpers/warehouse_stock.php';
require_once __DIR__ . '/../../helpers/ppn.php'; // FE-PAGE-02: vat/total penerimaan dihitung server

use PhpOffice\PhpWord\PhpWord;

// Validates and normalizes items[].lots[] for one receive item. When $lots_input
// is empty/absent, falls back to a single implicit lot covering the whole item
// quantity (backward-compatible with the pre-split API shape), using
// $default_qc_hold (the document-level qc_hold) as its QC state. When lots are
// given, their quantities must sum exactly to $item_quantity — otherwise stock
// posted at approve time silently wouldn't match what was actually received.
// $qc_hold_enabled is the company's warehouse-setting toggle (v58) — when false,
// every row is forced to qc_hold = 0 regardless of what the request sent, so a
// company that turned QC hold off can never end up with a held lot even via an
// older/unaware client that still sends qc_hold: true.
function validateAndBuildPurchaseReceiveLots($lots_input, $item_quantity, $default_qc_hold, $qc_hold_enabled = true) {
    $rows = [];
    if (is_array($lots_input) && count($lots_input) > 0) {
        $sum = '0';
        foreach ($lots_input as $lot) {
            if (!isset($lot['quantity']) || (float)$lot['quantity'] <= 0) {
                throw new Exception('items.lots.quantity must be greater than 0');
            }
            $qty = (string)$lot['quantity'];
            $sum = bcadd($sum, $qty, 3);
            $rows[] = [
                'lot_number' => (isset($lot['lot_number']) && trim((string)$lot['lot_number']) !== '') ? trim((string)$lot['lot_number']) : null,
                'quantity'   => $qty,
                'qc_hold'    => ($qc_hold_enabled && !empty($lot['qc_hold'])) ? 1 : 0,
            ];
        }
        if (bccomp($sum, (string)$item_quantity, 3) !== 0) {
            throw new Exception("items.lots quantity total ($sum) must equal item quantity ($item_quantity)");
        }
    } else {
        $rows[] = ['lot_number' => null, 'quantity' => (string)$item_quantity, 'qc_hold' => ($qc_hold_enabled && !empty($default_qc_hold)) ? 1 : 0];
    }
    return $rows;
}

// Reads the company's QC-hold toggle (warehouse_company_setting, v58). No row
// means the default — enabled — so every company's behavior is unchanged until
// they explicitly turn it off.
// R2-BE-78: kode mata uang PO induk. Dipakai saat penerimaan dibuat (PO diketahui dari input).
function purchaseOrderCurrencyCodeForReceive($conn, string $company_id, string $purchase_order_id): ?string {
    $row = dbOne($conn, "SELECT cur.currency_name AS currency_code FROM " . APP_SCHEMA . ".purchase_order po
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
        WHERE po.id = ? AND po.company_id = ? LIMIT 1", [$purchase_order_id, $company_id]);
    return $row && $row['currency_code'] !== null && $row['currency_code'] !== '' ? strtoupper((string)$row['currency_code']) : null;
}

// R2-BE-78: kode mata uang PO induk dari penerimaan yang sudah ada.
function purchaseReceiveCurrencyCodeForDoc($conn, string $company_id, string $purchase_receive_id): ?string {
    $row = dbOne($conn, "SELECT cur.currency_name AS currency_code FROM " . APP_SCHEMA . ".purchase_receive pr
        JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
        WHERE pr.id = ? AND pr.company_id = ? LIMIT 1", [$purchase_receive_id, $company_id]);
    return $row && $row['currency_code'] !== null && $row['currency_code'] !== '' ? strtoupper((string)$row['currency_code']) : null;
}

// R2-BE-78: kurs untuk mengubah harga PO valas menjadi IDR (harga lot dan nilai persediaan). Tanpa kurs yang
// valid dipakai 1, sehingga perilaku penerimaan IDR dan penerimaan valas tanpa kurs (metode manual) tidak berubah.
function purchaseReceiveRate(array $receive): string {
    $kurs = $receive['kurs'] ?? null;
    return ($kurs !== null && bccomp((string)$kurs, '0', 6) > 0) ? bcadd((string)$kurs, '0', 6) : '1.000000';
}

function isQcHoldEnabledForCompany($conn, $company_id) {
    return getWarehouseCompanySetting($conn, $company_id)['qc_hold_enabled'];
}

function insertPurchaseReceiveItemLots($conn, $purchase_receive_item_id, $rows, $username, $now) {
    foreach ($rows as $row) {
        $id             = generateUUID();
        $lot_number_sql = $row['lot_number'] !== null ? "'" . mysqli_real_escape_string($conn, $row['lot_number']) . "'" : 'NULL';
        $quantity_sql   = sqlDecimal($row['quantity'], 'quantity');
        $qc_hold_sql    = $row['qc_hold'] ? 1 : 0;

        $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_receive_item_lot
                (id, purchase_receive_item_id, lot_number, quantity, qc_hold, created_by, created_at)
                VALUES ('$id', '$purchase_receive_item_id', $lot_number_sql, $quantity_sql, $qc_hold_sql, '$username', '$now')";
        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }
    }
}

function getPurchaseReceiveItemLots($conn, $purchase_receive_item_id) {
    $purchase_receive_item_id = mysqli_real_escape_string($conn, $purchase_receive_item_id);
    $result = mysqli_query($conn, "SELECT id, lot_number, quantity, qc_hold FROM " . APP_SCHEMA . ".purchase_receive_item_lot
            WHERE purchase_receive_item_id = '$purchase_receive_item_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// BE-TRX-22: lot untuk banyak item dalam satu query, dikelompokkan per item id. Dipakai di detail dan
// approve, supaya receive dengan N item tidak menjalankan N query lot.
function getPurchaseReceiveLotsByItemIds($conn, array $item_ids): array {
    $ids = array_values(array_unique(array_filter(array_map('strval', $item_ids), fn($v) => $v !== '')));
    $by_item = array_fill_keys($ids, []);
    if (!$ids) {
        return $by_item;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = dbAll($conn,
        "SELECT purchase_receive_item_id, id, lot_number, quantity, qc_hold FROM " . APP_SCHEMA . ".purchase_receive_item_lot
         WHERE purchase_receive_item_id IN ($placeholders) AND deleted_at IS NULL ORDER BY created_at ASC",
        $ids);
    foreach ($rows as $row) {
        $item_id = (string)$row['purchase_receive_item_id'];
        unset($row['purchase_receive_item_id']);
        $by_item[$item_id][] = $row;
    }
    return $by_item;
}

function getAllPurchaseReceives($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "pr.company_id = '$company_id' AND pr.deleted_at IS NULL";
    if ($search) {
        $where .= " AND po.po_display_number LIKE '$search%' ESCAPE '\\\\'";
    }
    if (isset($params['purchase_order_id']) && trim($params['purchase_order_id']) !== '') {
        $purchase_order_id = mysqli_real_escape_string($conn, $params['purchase_order_id']);
        $where .= " AND pr.purchase_order_id = '$purchase_order_id'";
    }
    if (isset($params['supplier_id']) && trim($params['supplier_id']) !== '') {
        $supplier_id = mysqli_real_escape_string($conn, $params['supplier_id']);
        $where .= " AND pr.supplier_id = '$supplier_id'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND pr.status_id = '$status_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND pr.receiving_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND pr.receiving_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".purchase_receive pr LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON pr.purchase_order_id = po.id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pr.supplier_id AND s.company_id = pr.company_id
            LEFT JOIN " . APP_SCHEMA . ".ship_via sv ON sv.id = pr.ship_via_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pr.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pr.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pr.approved_by";

    // FE-68: status PO ikut di daftar agar FE tidak mengambil PO satu per satu.
    $result       = mysqli_query($conn, "SELECT pr.*, po.po_display_number, po.status_id AS po_status_id, s.supplier_name, sv.ship_name, ps.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY pr.created_at DESC " . sqlLimitClause($paging));
    // BE-79: COUNT hanya butuh join PO (untuk filter nomor PO). Supplier, gudang, status, dan user tidak mengubah jumlah.
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_receive pr
        LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON pr.purchase_order_id = po.id WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Purchase receives found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Purchase receives found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createPurchaseReceive($conn, $input, $username, $company_id) {
    $required = ['purchase_order_id', 'supplier_id', 'receiving_date', 'ship_date', 'ship_via_id', 'items'];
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

    $qc_hold_enabled = isQcHoldEnabledForCompany($conn, $company_id);
    $qc_hold = ($qc_hold_enabled && !empty($input['qc_hold'])) ? 1 : 0;

    $product_names = loadProductNamesByIds($conn, $company_id, array_map(fn($i) => is_array($i) ? ($i['product_id'] ?? '') : '', $input['items']));
    foreach ($input['items'] as $item) {
        $item_required = ['product_name', 'quantity', 'packaging_size', 'unit_price'];
        foreach ($item_required as $field) {
            if (!isset($item[$field]) || (is_string($item[$field]) && trim($item[$field]) === '')) {
                jsonResponse(400, "items.$field is required");
                return;
            }
        }
        try {
            validateAndBuildPurchaseReceiveLots($item['lots'] ?? null, $item['quantity'], $qc_hold, $qc_hold_enabled);
        } catch (Exception $e) {
            jsonResponse(400, $e->getMessage());
            return;
        }
        if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
            if (!isset($product_names[strtolower(trim((string)$item['product_id']))])) {
                jsonResponse(404, 'Product not found');
                return;
            }
        }
    }

    // BE-TRX-15: PO dan supplier harus milik company ini.
    if (!isTenantRefValid($conn, 'purchase_order', $input['purchase_order_id'], $company_id)) {
        jsonResponse(404, 'Purchase order not found');
        return;
    }
    if (!isTenantRefValid($conn, 'supplier', $input['supplier_id'], $company_id)) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    $purchase_order_id = mysqli_real_escape_string($conn, $input['purchase_order_id']);
    $supplier_id        = mysqli_real_escape_string($conn, $input['supplier_id']);
    $receiving_date     = mysqli_real_escape_string($conn, sqlDate($input['receiving_date'], 'receiving_date'));
    $ship_date          = mysqli_real_escape_string($conn, sqlDate($input['ship_date'], 'ship_date'));
    $ship_via_id        = mysqli_real_escape_string($conn, $input['ship_via_id']);

    // Where received stock lands once approved, and whether it should be
    // quarantined for QC first (P0-3) — both optional, resolved at approve time.
    $location_id_sql = 'NULL';
    if (isset($input['location_id']) && trim($input['location_id']) !== '') {
        $location_id = mysqli_real_escape_string($conn, $input['location_id']);
        $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$location_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($location_check) === 0) {
            jsonResponse(404, 'Warehouse location not found');
            return;
        }
        $location_id_sql = "'$location_id'";
    }

    $po_check = mysqli_query($conn, "SELECT po_display_number FROM " . APP_SCHEMA . ".purchase_order WHERE id = '$purchase_order_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($po_check) === 0) {
        jsonResponse(404, 'Purchase order not found');
        return;
    }
    $po_display_number = mysqli_fetch_assoc($po_check)['po_display_number'];

    $status_id = getPurchaseStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default purchase status "Draft" is not configured');
        return;
    }

    // R2-BE-78: kurs penerimaan. IDR dipaksa 1; valas boleh kosong di sini dan wajib saat approve pada metode average/fifo.
    $kurs_sql = fxKursSqlForCurrency(purchaseOrderCurrencyCodeForReceive($conn, $company_id, (string)$input['purchase_order_id']), $input['kurs'] ?? null);

    $purchase_receive_id = generateUUID();
    $now                 = date('Y-m-d H:i:s');

    // BE-71: setiap item penerimaan menunjuk baris PO-nya (purchase_order_item_id), bukan hanya nama produk.
    $po_item_rows  = loadPurchaseOrderItemsForLink($conn, $input['purchase_order_id']);
    $po_item_links = [];
    try {
        foreach (array_values($input['items']) as $idx => $item) {
            $po_item_links[$idx] = resolvePurchaseOrderItemIdForReceive($po_item_rows,
                $item['purchase_order_item_id'] ?? null, $item['product_id'] ?? null, (string)$item['product_name']);
        }
    } catch (BusinessRuleException $e) {
        jsonResponse($e->getCode() ?: 422, $e->getMessage());
        return;
    }

    $conn->begin_transaction();
    try {
        $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_receive
                (id, company_id, purchase_order_id, supplier_id, receiving_date, ship_date, ship_via_id, location_id, qc_hold, kurs, status_id, created_by, created_at)
                VALUES ('$purchase_receive_id', '$company_id', '$purchase_order_id', '$supplier_id', '$receiving_date', '$ship_date', '$ship_via_id', $location_id_sql, $qc_hold, $kurs_sql, '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        // BE-79: jenis PPN PO dibaca sekali untuk semua item, bukan per item.
        $receive_ppn_type_id = purchaseOrderPpnTypeIdForDoc($conn, 'purchase_order', $purchase_order_id, $company_id);
        foreach (array_values($input['items']) as $idx => $item) {
            $item_id        = generateUUID();
            $product_name   = mysqli_real_escape_string($conn, $item['product_name']);
            $po_item_id_sql = ($po_item_links[$idx] ?? null) !== null ? "'" . mysqli_real_escape_string($conn, $po_item_links[$idx]) . "'" : 'NULL';
            $quantity       = sqlPositiveDecimal($item['quantity'], 'quantity');
            $packaging_size = sqlDecimal($item['packaging_size'], 'packaging_size');
            $unit_price     = sqlDecimal($item['unit_price'], 'unit_price', false);
            // FE-PAGE-02: vat/total dihitung server dari ppn_type PO induk. Nilai vat/total dari client diabaikan.
            $line_amounts = purchaseLineAmounts($conn, $receive_ppn_type_id, $quantity, $unit_price);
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

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".purchase_receive_item
                         (id, purchase_receive_id, product_name, product_id, purchase_order_item_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                         VALUES ('$item_id', '$purchase_receive_id', '$product_name', $product_id_sql, $po_item_id_sql, $quantity, $packaging_size, $unit_price, $vat, $total, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }

            $lot_rows = validateAndBuildPurchaseReceiveLots($item['lots'] ?? null, $quantity, $qc_hold, $qc_hold_enabled);
            insertPurchaseReceiveItemLots($conn, $item_id, $lot_rows, $username, $now);
        }

        // BE-TRX-16: PO harus Approved, supplier sama, dan qty tidak melebihi sisa PO.
        assertDocumentLinks($conn, $company_id, 'purchase_receive', $purchase_receive_id);

        insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'created', $username);

        $conn->commit();

        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'purchase_receive',
            'source_document_id' => $purchase_receive_id,
            'title'              => 'Purchase Receive Menunggu Approval',
            'body'               => "Dokumen Purchase Receive untuk PO *$po_display_number* tanggal $receiving_date membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'purchase_receive'),
        ]);

        jsonResponse(201, 'Purchase receive created successfully', ['purchase_receive_id' => $purchase_receive_id]);
    } catch (BusinessRuleException $e) {
        $conn->rollback();
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to create purchase receive', safeErrorResponse($e));
    }
}

function getDetailPurchaseReceive($conn, $purchase_receive_id, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);

    $from   = APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pr.supplier_id AND s.company_id = pr.company_id
            LEFT JOIN " . APP_SCHEMA . ".ship_via sv ON sv.id = pr.ship_via_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pr.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pr.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pr.approved_by";
    $result = mysqli_query($conn, "SELECT pr.*, po.po_display_number, s.supplier_name, sv.ship_name, ps.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }

    $purchase_receive = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".purchase_receive_item pri
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pri.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pri.updated_by";
    $items_result = mysqli_query($conn, "SELECT pri.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE pri.purchase_receive_id = '$purchase_receive_id' AND pri.deleted_at IS NULL ORDER BY pri.created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];
    $lots_by_item = getPurchaseReceiveLotsByItemIds($conn, array_column($items, 'id'));
    foreach ($items as &$item) {
        $item['lots'] = $lots_by_item[(string)$item['id']] ?? [];
    }
    unset($item);
    $purchase_receive['items'] = $items;

    jsonResponse(200, 'Purchase receive found', $purchase_receive);
}

function updatePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $updates = [];

    $string_fields = ['supplier_id', 'ship_via_id'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    $date_fields = ['receiving_date', 'ship_date'];
    foreach ($date_fields as $field) {
        if (isset($input[$field])) {
            $val = mysqli_real_escape_string($conn, sqlDate($input[$field], $field));
            $updates[] = "$field = '$val'";
        }
    }

    // Validasi lokasi gudang dilakukan di dalam kunci (lihat closure) agar tidak stale.
    $location_value = null;
    if (array_key_exists('location_id', $input)) {
        $val = trim((string)$input['location_id']);
        $location_value = $val; // '' berarti NULL
        if ($val === '') {
            $updates[] = "location_id = NULL";
        }
    }

    if (isset($input['qc_hold'])) {
        $qc_hold_enabled = isQcHoldEnabledForCompany($conn, $company_id);
        $updates[] = "qc_hold = " . (($qc_hold_enabled && !empty($input['qc_hold'])) ? 1 : 0);
    }

    // R2-BE-78: kurs penerimaan valas. IDR dipaksa 1 (fxKursSqlForCurrency), sama seperti faktur pembelian.
    if (array_key_exists('kurs', $input)) {
        $updates[] = "kurs = " . fxKursSqlForCurrency(purchaseReceiveCurrencyCodeForDoc($conn, $company_id, $purchase_receive_id), $input['kurs']);
    }

    if (empty($updates) && $location_value === null) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    withDocumentLock($conn, APP_SCHEMA . '.purchase_receive', APP_SCHEMA . '.purchase_status', $purchase_receive_id, $company_id, ['Draft'], 'Purchase receive', 'update',
        function () use ($conn, $purchase_receive_id, $company_id, $updates, $location_value, $username) {
            $id_sql  = mysqli_real_escape_string($conn, $purchase_receive_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);

            if ($location_value !== null && $location_value !== '') {
                $loc_sql = mysqli_real_escape_string($conn, $location_value);
                $location_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".warehouse_location WHERE id = '$loc_sql' AND company_id = '$cid_sql' AND deleted_at IS NULL LIMIT 1");
                if (!$location_check || mysqli_num_rows($location_check) === 0) {
                    return ['code' => 404, 'message' => 'Warehouse location not found'];
                }
                $updates[] = "location_id = '$loc_sql'";
            }

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive SET " . implode(', ', $updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            // BE-TRX-16: supplier baru harus sama dengan PO, dan qty tetap dalam sisa PO.
            assertDocumentLinks($conn, $company_id, 'purchase_receive', $purchase_receive_id);
            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'updated', $username);
            return ['code' => 200, 'message' => 'Purchase receive updated successfully'];
        });
}

function deletePurchaseReceive($conn, $purchase_receive_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.purchase_receive', APP_SCHEMA . '.purchase_status', $purchase_receive_id, $company_id, ['Draft', 'Rejected'], 'Purchase receive', 'delete',
        function () use ($conn, $purchase_receive_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $purchase_receive_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            // BE-TRX-20: lot ikut dihapus bersama itemnya, dan penghapusan dicatat di audit log.
            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item_lot
                SET deleted_at = '$now'
                WHERE deleted_at IS NULL AND purchase_receive_item_id IN (
                    SELECT id FROM " . APP_SCHEMA . ".purchase_receive_item WHERE purchase_receive_id = '$id_sql')")) {
                throw new Exception(mysqli_error($conn));
            }

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE purchase_receive_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_receive
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Purchase receive deleted successfully'];
        });
}

function approvePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_receive',
        'status_table' => 'purchase_status',
        'status_word'  => 'Purchase',
        'label'        => 'Purchase receive',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Purchase receive approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $purchase_receive_id, $company_id) {
            // BE-TRX-16: cek ulang saat approve (PO masih Approved, qty masih dalam sisa PO).
            assertDocumentLinks($conn, $company_id, 'purchase_receive', $purchase_receive_id);

            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT pr.created_by, pr.purchase_order_id, pr.location_id, pr.qc_hold, pr.receiving_date, pr.kurs, po.po_display_number,
                    cur.currency_name AS currency_code
                FROM " . APP_SCHEMA . ".purchase_receive pr
                LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
                LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
                WHERE pr.id = '{$ctx['id_sql']}' AND pr.company_id = '{$ctx['cid_sql']}' LIMIT 1"));
            $ctx['doc'] = $ctx['doc'] ?: [];
            // R2-BE-78: penerimaan tanpa lokasi gudang tidak bisa disetujui, karena lot-nya tidak bisa dikeluarkan.
            if (empty($ctx['doc']['location_id'])) {
                throw new BusinessRuleException('Penerimaan belum punya lokasi gudang. Isi lokasi sebelum disetujui', 409);
            }
            // R2-BE-78: pada metode average/fifo, harga lot dan nilai persediaan harus IDR, jadi PO valas butuh kurs.
            if (!fxIsIdrCurrency($ctx['doc']['currency_code'] ?? null) && isInventoryCostingEnabled($conn, $company_id)
                    && (($ctx['doc']['kurs'] ?? null) === null || bccomp((string)$ctx['doc']['kurs'], '0', 6) <= 0)) {
                throw new BusinessRuleException("Kurs penerimaan wajib diisi untuk PO {$ctx['doc']['currency_code']} pada metode persediaan average/fifo", 409);
            }
            return null;
        },
        'post'         => function (array $ctx) use ($conn, $purchase_receive_id, $company_id, $username, $notes) {
            $doc    = $ctx['doc'];
            $id_sql = $ctx['id_sql'];

            // P0-3: approving a receive normally opens warehouse lots and posts a
            // stock_in automatically — items only match product-by-name (P0-6
            // is a separate, unresolved gap), so unmatched items are skipped and
            // noted in the audit log rather than blocking the approval. v59: a
            // company can turn this off and post the stock_in itself afterward
            // through the manual Stock In page instead.
            // Semua langkah ini berjalan di dalam transaksi withDocumentLock().
            $costing       = isInventoryCostingEnabled($conn, $company_id);
            $auto_stock_in = getWarehouseCompanySetting($conn, $company_id)['auto_stock_in_enabled'];
            // R2-BE-59: di metode average/fifo, persediaan dijurnal hanya kalau stoknya benar-benar masuk.
            if ($costing && !$auto_stock_in) {
                throw new BusinessRuleException('Metode persediaan (average/fifo) butuh stok masuk otomatis di pengaturan gudang, karena nilai persediaan dijurnal dari penerimaan ini', 409);
            }
            $receipt_value = bcadd('0', '0', 6);
            if ($auto_stock_in) {
                if (!assertWarehouseSyncNotAlreadyApplied($conn, $company_id, 'purchase_receive', $purchase_receive_id)) {
                    throw new BusinessRuleException('Warehouse stock for this receive was already posted', 409); // BE-TRX-28: konflik state = 409
                }

                $items_result = mysqli_query($conn, "SELECT id, product_name, product_id, quantity, unit_price FROM " . APP_SCHEMA . ".purchase_receive_item
                        WHERE purchase_receive_id = '$id_sql' AND deleted_at IS NULL");
                $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

                // Each PO item line can be split across several physical LOTs (e.g.
                // 1000kg arriving as 10 x 100kg drums, each with its own supplier
                // batch number and its own QC outcome). warehouse_transaction has a
                // UNIQUE(company_id, source_module, source_document_id), so this
                // document can only ever own ONE transaction row — every LOT opened
                // here is posted as one line item of that single transaction, not as
                // separate transactions per LOT (or per item).
                $unmatched      = [];
                $stock_in_items = [];
                $lots_by_item   = getPurchaseReceiveLotsByItemIds($conn, array_column($items, 'id'));
                foreach ($items as $item) {
                    // P0-6: prefer the item's own product_id when set; only fall back to
                    // the legacy product_name text-match for rows created before v60.
                    $product_id = $item['product_id'] ?: findProductIdByName($conn, $company_id, $item['product_name']);
                    if (!$product_id) {
                        $unmatched[] = $item['product_name'];
                        continue;
                    }

                    // R2-BE-58 / D7: harga lot dan nilai persediaan memakai harga PO. Selisih dengan harga kiriman
                    // klien diakui di faktur pembelian, bukan di sini.
                    $po_unit_price = purchaseOrderUnitPriceByName($conn, (string)$doc['purchase_order_id'], (string)$item['product_name'], (string)$product_id);
                    if ($po_unit_price === null) {
                        throw new BusinessRuleException("Produk {$item['product_name']} tidak ada di PO; penerimaan tidak bisa disetujui", 409);
                    }
                    // R2-BE-78: harga lot dan nilai persediaan dalam IDR (harga PO x kurs penerimaan). IDR: kurs 1.
                    $unit_cost_idr = bcmul($po_unit_price, purchaseReceiveRate($doc), 6);

                    $lots = $lots_by_item[(string)$item['id']] ?? [];
                    foreach ($lots as $lot) {
                        // R2-BE-63: penahanan QC di header berlaku untuk semua lot, bukan hanya penanda per lot.
                        $qc_status        = (!empty($lot['qc_hold']) || !empty($doc['qc_hold'])) ? 'hold' : 'passed';
                        $warehouse_lot_id = createWarehouseLotRecord(
                            $conn, $company_id, $username, $product_id, $doc['location_id'],
                            $doc['receiving_date'], $qc_status, 'purchase_receive', $purchase_receive_id,
                            $lot['lot_number']
                        );
                        setWarehouseLotUnitCost($conn, $warehouse_lot_id, $company_id, $unit_cost_idr);
                        if ((float)$lot['quantity'] > 0) {
                            $stock_in_items[] = ['warehouse_lot_id' => $warehouse_lot_id, 'product_id' => $product_id, 'quantity' => $lot['quantity']];
                            $receipt_value    = bcadd($receipt_value, bcmul((string)$lot['quantity'], $unit_cost_idr, 6), 6);
                        }
                    }
                }

                if (!empty($stock_in_items)) {
                    createWarehouseStockMovement(
                        $conn, $company_id, $username, $doc['receiving_date'], 'stock_in',
                        $stock_in_items, 'purchase_receive', $purchase_receive_id,
                        "Purchase Receive {$doc['po_display_number']}"
                    );
                }
                if (!empty($unmatched)) {
                    insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'warehouse_sync_partial', $username,
                        'Produk tidak ditemukan di master produk, stok tidak otomatis bertambah untuk: ' . implode(', ', $unmatched));
                }
            } else {
                insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'warehouse_sync_skipped', $username,
                    'Stok masuk otomatis dimatikan untuk perusahaan ini — input stok secara manual lewat Stock In.');
            }

            // Model persediaan: barang yang diterima masuk Persediaan sekarang, lawannya GRNI sampai faktur datang.
            if ($costing) {
                if (!empty($unmatched)) {
                    throw new BusinessRuleException('Produk tanpa master tidak bisa masuk persediaan (metode average/fifo): ' . implode(', ', $unmatched), 409);
                }
                postGoodsReceiptJournal($conn, $company_id, $purchase_receive_id, $doc['receiving_date'],
                    (string)($doc['po_display_number'] ?? '-'), $receipt_value, $username);
            }

            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'approved', $username, $notes);
        },
        'after'        => function (array $ctx) use ($conn, $purchase_receive_id, $company_id, $username) {
            $doc = $ctx['doc'];
            invalidateApprovalTokens($conn, 'purchase_receive', $purchase_receive_id);

            $approver_name = resolveDisplayName($conn, $username);
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'purchase_receive',
                'source_document_id' => $purchase_receive_id,
                'title'              => 'Purchase Receive Disetujui',
                'body'               => "Dokumen Purchase Receive untuk PO *{$doc['po_display_number']}* telah *disetujui* oleh $approver_name.",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $purchase_receive_id, $company_id, $username, $notes);
}

function rejectPurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_receive',
        'status_table' => 'purchase_status',
        'status_word'  => 'Purchase',
        'label'        => 'Purchase receive',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Purchase receive rejected successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT pr.created_by, po.po_display_number FROM " . APP_SCHEMA . ".purchase_receive pr
                LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
                WHERE pr.id = '{$ctx['id_sql']}' AND pr.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $purchase_receive_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'rejected', $username, $notes);
            invalidateApprovalTokens($conn, 'purchase_receive', $purchase_receive_id);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes." : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'purchase_receive',
                'source_document_id' => $purchase_receive_id,
                'title'              => 'Purchase Receive Ditolak',
                'body'               => "Dokumen Purchase Receive untuk PO *{$doc['po_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $purchase_receive_id, $company_id, $username, $notes);
}

function revisePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_receive',
        'status_table' => 'purchase_status',
        'status_word'  => 'Default purchase',
        'label'        => 'Purchase receive',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Purchase receive revised successfully',
        'after'        => function (array $ctx) use ($conn, $purchase_receive_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'revised', $username, $notes);
        },
    ], $purchase_receive_id, $company_id, $username, $notes);
}

// R2-BE-76: void penerimaan barang yang sudah approved. Status Voided, stok masuk dibalik (lot ikut),
// jurnal persediaan/GRNI dibalik, dan faktur PO yang sudah terbit tidak boleh melebihi qty yang tersisa.
function voidPurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id) {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        jsonResponse(400, 'reason wajib diisi untuk membatalkan penerimaan barang');
        return;
    }

    withDocumentLock($conn, APP_SCHEMA . '.purchase_receive', APP_SCHEMA . '.purchase_status', $purchase_receive_id, $company_id, ['Approved'], 'Purchase receive', 'void',
        function () use ($conn, $purchase_receive_id, $company_id, $username, $reason) {
            $status_id = getPurchaseStatusIdByName($conn, 'Voided');
            if (!$status_id) {
                return ['code' => 500, 'message' => 'Purchase status "Voided" is not configured'];
            }

            $pr = dbOne($conn, "SELECT purchase_order_id FROM " . APP_SCHEMA . ".purchase_receive
                WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$purchase_receive_id, $company_id]);
            if (!$pr) {
                return ['code' => 404, 'message' => 'Purchase receive not found'];
            }

            assertParentNotClosed($conn, $company_id, 'purchase_receive', (string)$pr['purchase_order_id']);
            markDocumentVoided($conn, 'purchase_receive', $purchase_receive_id, $company_id, $status_id, $username, $reason);
            voidDocumentWarehouseStock($conn, $company_id, 'purchase_receive', $purchase_receive_id, $username);
            reverseJournalForDocument($conn, $company_id, 'purchase_receive', $purchase_receive_id, $username);
            assertInvoiceWithinReceipts($conn, $company_id, (string)$pr['purchase_order_id']);

            return [
                'code'         => 200,
                'message'      => 'Purchase receive voided successfully',
                'after_commit' => function () use ($conn, $purchase_receive_id, $company_id, $username, $reason) {
                    insertAuditLog($conn, $company_id, 'purchase_receive', $purchase_receive_id, 'voided', $username, $reason);
                },
            ];
        }, $username);
}

function exportPurchaseReceive($conn, $purchase_receive_id, $company_id) {
    $purchase_receive_id = mysqli_real_escape_string($conn, $purchase_receive_id);

    $from   = APP_SCHEMA . ".purchase_receive pr
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id AND po.company_id = pr.company_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pr.supplier_id AND s.company_id = pr.company_id
            LEFT JOIN " . APP_SCHEMA . ".ship_via sv ON sv.id = pr.ship_via_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pr.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pr.approved_by";
    $result = mysqli_query($conn, "SELECT pr.*, po.po_display_number, s.supplier_name, s.supplier_address, sv.ship_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE pr.id = '$purchase_receive_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase receive not found');
        return;
    }
    $purchase_receive = mysqli_fetch_assoc($result);

    $items_result = mysqli_query($conn, "SELECT product_name, quantity, packaging_size, unit_price, vat, total
            FROM " . APP_SCHEMA . ".purchase_receive_item
            WHERE purchase_receive_id = '$purchase_receive_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $document = new PhpWord();
    $section  = $document->addSection();

    $section->addText('PURCHASE RECEIVE', ['bold' => true, 'size' => 14], ['alignment' => 'center']);
    $section->addTextBreak();

    $info_table = $section->addTable(['cellMargin' => 80]);
    $info_rows = [
        ['PO No :', $purchase_receive['po_display_number'] ?? '-', 'Supplier :', $purchase_receive['supplier_name'] ?? '-'],
        ['Tgl Terima :', formatIndonesianDate($purchase_receive['receiving_date'] ?? null), 'Alamat :', $purchase_receive['supplier_address'] ?? '-'],
        ['Tgl Kirim :', formatIndonesianDate($purchase_receive['ship_date'] ?? null), 'Via :', $purchase_receive['ship_name'] ?? '-'],
    ];
    foreach ($info_rows as $row) {
        $info_table->addRow();
        $info_table->addCell(2200)->addText($row[0]);
        $info_table->addCell(3300)->addText($row[1]);
        $info_table->addCell(1800)->addText($row[2]);
        $info_table->addCell(3300)->addText($row[3]);
    }

    $section->addTextBreak();

    $border_style = ['borderSize' => 6, 'borderColor' => '000000'];
    $item_table   = $section->addTable($border_style);

    $item_table->addRow();
    foreach (['NO', 'PRODUK', 'QTY', 'PACKING', 'HARGA @', 'VAT', 'TOTAL'] as $header) {
        $item_table->addCell(1300, $border_style)->addText($header, ['bold' => true], ['alignment' => 'center']);
    }

    $grand_total = 0;
    $no          = 1;
    foreach ($items as $item) {
        $item_table->addRow();
        $item_table->addCell(1300, $border_style)->addText((string)$no++, [], ['alignment' => 'center']);
        $item_table->addCell(1300, $border_style)->addText($item['product_name']);
        // BE-73: qty tidak dibulatkan ke bilangan bulat, sama dengan API dan ekspor PO.
        $item_table->addCell(1300, $border_style)->addText(documentQtyString($item['quantity']), [], ['alignment' => 'center']);
        $item_table->addCell(1300, $border_style)->addText((string)$item['packaging_size'], [], ['alignment' => 'center']);
        $item_table->addCell(1300, $border_style)->addText(formatUnitPrice($item['unit_price']), [], ['alignment' => 'right']);
        $item_table->addCell(1300, $border_style)->addText(number_format((float)$item['vat'], 2), [], ['alignment' => 'right']);
        $item_table->addCell(1300, $border_style)->addText(number_format((float)$item['total'], 2), [], ['alignment' => 'right']);
        $grand_total += (float)$item['total'];
    }

    $item_table->addRow();
    $item_table->addCell(6500, $border_style + ['gridSpan' => 6])->addText('TOTAL', ['bold' => true], ['alignment' => 'right']);
    $item_table->addCell(1300, $border_style)->addText(number_format($grand_total, 2), ['bold' => true], ['alignment' => 'right']);

    $section->addTextBreak(3);

    $footer_table = $section->addTable(['cellMargin' => 80]);
    $footer_table->addRow();
    $footer_table->addCell(4500)->addText('DIBUAT OLEH,');
    $footer_table->addCell(4500)->addText('DISETUJUI OLEH,');
    $footer_table->addRow();
    $footer_table->addCell(4500)->addTextBreak(2);
    $footer_table->addCell(4500)->addTextBreak(2);
    $footer_table->addRow();
    $footer_table->addCell(4500)->addText('(' . ($purchase_receive['created_by_name'] ?? '-') . ')');
    $footer_table->addCell(4500)->addText('(' . ($purchase_receive['approved_by_name'] ?? '-') . ')');

    streamDocx($document, 'PurchaseReceive-' . sanitizeFilename($purchase_receive['po_display_number']) . '-' . date('Ymd', strtotime($purchase_receive['receiving_date'])) . '.docx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'purchase_receive', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'purchase_receive', $method); // R2-BE-24

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$purchase_receive_id = !empty(route_action()) ? route_action() : null;
$sub_action           = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($purchase_receive_id && $sub_action === 'items') {
        require __DIR__ . '/items.php';

    } elseif ($purchase_receive_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportPurchaseReceive($conn, $purchase_receive_id, $company_id);

    } elseif ($purchase_receive_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_receive.approve')) {
                    jsonResponse(403, 'You do not have permission to approve purchase receives');
                }
                approvePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'void':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_receive.approve')) {
                    jsonResponse(403, 'You do not have permission to void purchase receives');
                }
                voidPurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_receive.approve')) {
                    jsonResponse(403, 'You do not have permission to reject purchase receives');
                }
                rejectPurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik header + item + status dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_receive.revise')) {
                    jsonResponse(403, 'You do not have permission to revise purchase receives');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                revisePurchaseReceiveWithItems($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_receive.revise')) {
                    jsonResponse(403, 'You do not have permission to revise purchase receives');
                }
                revisePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($purchase_receive_id) {
        switch ($method) {
            case 'GET':
                getDetailPurchaseReceive($conn, $purchase_receive_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePurchaseReceive($conn, $purchase_receive_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deletePurchaseReceive($conn, $purchase_receive_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllPurchaseReceives($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPurchaseReceive($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
