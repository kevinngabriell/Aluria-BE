<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../helpers/document_void.php'; // R2-BE-76: tutup SO
require_once __DIR__ . '/../../helpers/document_number.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/document_list.php'; // R2-BE-81: daftar dan detail dokumen
require_once __DIR__ . '/../../helpers/ppn.php';
require_once __DIR__ . '/../../helpers/document_item_input.php'; // BE-29, BE-65, BE-66: validasi item bersama
require_once __DIR__ . '/../../helpers/warehouse_stock.php'; // R2-BE-17: resolveDocumentItemProduct() untuk ubah item
require_once __DIR__ . '/../../helpers/finance_payment.php'; // BE-GAP-03: credit limit memakai outstanding AR
require_once __DIR__ . '/../../helpers/permission.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// BE-TRX-29: pajak dihitung lewat calculatePpnAmount() (helpers/ppn.php), bukan daftar tarif tetap.
function calculateSalesOrderTotal($conn, $sales_order_id, $ppn_percentage, $ppn_name) {
    $sales_order_id = mysqli_real_escape_string($conn, $sales_order_id);
    $result = mysqli_query($conn, "SELECT SUM(quantity * unit_price * kurs) AS subtotal
            FROM " . APP_SCHEMA . ".sales_order_item WHERE sales_order_id = '$sales_order_id' AND deleted_at IS NULL");
    $subtotal = $result ? (string)(mysqli_fetch_assoc($result)['subtotal'] ?? '0') : '0';

    return bcadd($subtotal, calculatePpnAmount($subtotal, (float)$ppn_percentage, $ppn_name ?? ''), 2);
}

function generateSalesOrderNumber($conn, $company_id) {
    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    // BE-TRX-10: hanya preview. Nomor final dialokasikan server saat create (lihat createSalesOrder).
    $template          = salesDocumentNumberTemplate($company_code, 'SO');
    $so_display_number = previewDocumentNumber($conn, $company_id, 'sales_order', DOCUMENT_NUMBER_NO_TYPE, $template, DOCUMENT_NUMBER_SALES_DIGITS);

    jsonResponse(200, 'Sales order number generated successfully', ['so_display_number' => $so_display_number]);
}

function salesOrderDocSpec($conn, string $company_id): array {
    $s = APP_SCHEMA;
    return [
        'label'         => 'Sales order',
        'plural'        => 'Sales orders',
        'table'         => 'sales_order',
        'alias'         => 'so',
        'join'          => "LEFT JOIN $s.customer c ON c.id = so.customer_id AND c.company_id = so.company_id
            LEFT JOIN $s.ppn_type pt ON pt.id = so.ppn_type_id
            LEFT JOIN $s.sales_status ss ON ss.id = so.status_id",
        'select'        => 'c.customer_name, pt.ppn_name, ss.status_name',
        'search'        => [['so.so_display_number', 'prefix']],
        'filters'       => ['status_id' => 'so.status_id', 'customer_id' => 'so.customer_id'],
        'date'          => ['col' => 'so.so_date', 'from_suffix' => '', 'to_suffix' => ''],
        'order'         => 'so.created_at DESC',
        // R2-BE-77: kunci baris (product_id atau nama) dipakai untuk menghitung qty terkirim dan difakturkan.
        'items'         => ['table' => 'sales_order_item', 'alias' => 'soi', 'fk' => 'sales_order_id', 'order' => 'soi.created_at ASC',
                            'select' => documentLineKeySql($conn, $company_id, 'soi') . ' AS line_key'],
    ];
}

function getAllSalesOrders($conn, $company_id, $params) {
    documentList($conn, salesOrderDocSpec($conn, $company_id), $company_id, $params);
}

function createSalesOrder($conn, $input, $username, $company_id) {
    // BE-TRX-10: nomor SO tidak lagi dikirim client; server mengalokasikannya saat create.
    $required = ['so_date', 'ppn_type_id', 'customer_id', 'send_date', 'items'];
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

    // BE-79: nama produk semua item diambil dalam satu query (bukan satu query per item).
    $product_names = loadProductNamesByIds($conn, $company_id, array_map(fn($i) => is_array($i) ? ($i['product_id'] ?? '') : '', (array)$input['items']));
    foreach ($input['items'] as $item) {
        $item_required = ['product_name', 'quantity', 'uom_id', 'currency_id', 'unit_price', 'kurs'];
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

    $so_date            = mysqli_real_escape_string($conn, sqlDate($input['so_date'], 'so_date'));
    $ppn_type_id        = mysqli_real_escape_string($conn, $input['ppn_type_id']);
    $customer_id        = mysqli_real_escape_string($conn, $input['customer_id']);
    $send_date          = mysqli_real_escape_string($conn, sqlDate($input['send_date'], 'send_date'));
    // BE-TRX-15: customer harus milik company ini.
    if (!isTenantRefValid($conn, 'customer', $input['customer_id'], $company_id)) {
        jsonResponse(404, 'Customer not found');
        return;
    }

    // PO sumber yang sudah dipakai SO aktif lain tidak boleh dipakai lagi (dicek sekali per PO).
    $checked_po_ids = [];
    foreach ($input['items'] as $item) {
        documentItemPoNumber($item['po_number'] ?? null, $item['purchase_order_id'] ?? null); // validasi panjang sebelum transaksi
        $po_id = trim((string)($item['purchase_order_id'] ?? ''));
        if ($po_id === '' || isset($checked_po_ids[$po_id])) { continue; }
        $checked_po_ids[$po_id] = true;
        $used_in_so = findActiveSalesOrderUsingPurchaseOrder($conn, $company_id, $po_id);
        if ($used_in_so !== null) {
            jsonResponse(409, "Purchase order sudah dipakai di Sales Order $used_in_so");
            return;
        }
    }

    $status_id = getSalesStatusIdByName($conn, 'Menunggu Approval');
    if (!$status_id) {
        jsonResponse(500, 'Sales status "Menunggu Approval" is not configured');
        return;
    }

    $send_to_address_sql = isset($input['send_to_address']) && trim($input['send_to_address']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['send_to_address']) . "'" : 'NULL';

    $sales_order_id = generateUUID();
    $now            = date('Y-m-d H:i:s');

    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    // Nomor SO manual (opsional, diisi di form). Kalau diisi: format dibatasi, dicek unik, lalu dipakai apa adanya.
    // Kalau kosong: server mengalokasikan nomor dari format SO (BE-TRX-10).
    $manual_so_number = trim((string)($input['so_display_number'] ?? ''));
    if ($manual_so_number !== '') {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9\/\-._ ]{0,49}$/', $manual_so_number)) {
            jsonResponse(400, 'so_display_number tidak valid: maks 50 karakter (huruf, angka, /, -, ., _, spasi)');
            return;
        }
        // Sama dengan unique key uq_so_display_number, jadi baris yang sudah dihapus juga dihitung.
        if (dbOne($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_order WHERE company_id = ? AND so_display_number = ? LIMIT 1", [$company_id, $manual_so_number])) {
            jsonResponse(409, "Nomor SO $manual_so_number sudah dipakai");
            return;
        }
    }

    $conn->begin_transaction();
    try {
        $so_display_number = $manual_so_number !== '' ? $manual_so_number
            : allocateDocumentNumber($conn, $company_id, 'sales_order', DOCUMENT_NUMBER_NO_TYPE,
                salesDocumentNumberTemplate($company_code, 'SO', $so_date), DOCUMENT_NUMBER_SALES_DIGITS, $username);

        $sql = "INSERT INTO " . APP_SCHEMA . ".sales_order
                (id, company_id, so_display_number, so_date, ppn_type_id, customer_id, send_to_address, send_date, status_id,
                 created_by, created_at)
                VALUES
                ('$sales_order_id', '$company_id', '$so_display_number', '$so_date', '$ppn_type_id', '$customer_id', $send_to_address_sql, '$send_date', '$status_id',
                 '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }

        $po_ref_valid = [];
        foreach ($input['items'] as $item) {
            $item_id            = generateUUID();
            $product_name        = mysqli_real_escape_string($conn, $item['product_name']);
            $uom_id              = mysqli_real_escape_string($conn, $item['uom_id']);
            $currency_id         = mysqli_real_escape_string($conn, $item['currency_id']);
            // BE-29 / BE-65: qty, harga, dan kurs (IDR = 1, valas > 0) lewat validasi bersama.
            $nums                = documentItemNumbers($conn, $item, (string)$item['currency_id']);
            $quantity            = $nums['quantity'];
            $unit_price          = $nums['unit_price'];
            $kurs                = $nums['kurs'];
            // BE-TRX-15: PO sumber item harus milik company ini.
            // BE-79: satu PO bisa dipakai banyak item; validitasnya dicek sekali per PO, bukan per item.
            $po_ref = isset($item['purchase_order_id']) ? (string)$item['purchase_order_id'] : null;
            if ($po_ref !== null && !array_key_exists($po_ref, $po_ref_valid)) {
                $po_ref_valid[$po_ref] = isTenantRefValid($conn, 'purchase_order', $po_ref, $company_id);
            }
            if ($po_ref !== null && !$po_ref_valid[$po_ref]) {
                $conn->rollback();
                jsonResponse(404, 'Purchase order not found');
                return;
            }
            $purchase_order_id_sql = isset($item['purchase_order_id']) && trim($item['purchase_order_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $item['purchase_order_id']) . "'" : 'NULL';
            $po_number              = documentItemPoNumber($item['po_number'] ?? null, $item['purchase_order_id'] ?? null);
            $po_number_sql          = $po_number !== null ? "'" . mysqli_real_escape_string($conn, $po_number) . "'" : 'NULL';

            // product_id is optional; when provided it was already validated against
            // this company's product master above, and the item's product_name is
            // overwritten with the master's current name so the stored snapshot
            // always matches the resolved product (P0-6).
            $product_id_sql = 'NULL';
            if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
                $product_id_val = mysqli_real_escape_string($conn, $item['product_id']);
                $master_key     = strtolower(trim((string)$item['product_id']));
                if (isset($product_names[$master_key])) {
                    $product_name    = mysqli_real_escape_string($conn, $product_names[$master_key]);
                    $product_id_sql  = "'$product_id_val'";
                }
            }

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_order_item
                         (id, sales_order_id, purchase_order_id, po_number, product_name, product_id, quantity, uom_id, currency_id, unit_price, kurs, created_by, created_at)
                         VALUES ('$item_id', '$sales_order_id', $purchase_order_id_sql, $po_number_sql, '$product_name', $product_id_sql, $quantity, '$uom_id', '$currency_id', $unit_price, $kurs, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'created', $username);

        $conn->commit();

        notifySalesOrderPendingApproval($conn, $company_id, $sales_order_id, $so_display_number, $username);

        jsonResponse(201, 'Sales order created successfully', ['sales_order_id' => $sales_order_id, 'so_display_number' => $so_display_number]);
    } catch (Exception $e) {
        $conn->rollback();
        if (isDuplicateKeyException($e)) {
            jsonResponse(409, 'Sales order number already used, please try again');
            return;
        }
        jsonResponse(500, 'Failed to create sales order', safeErrorResponse($e));
    }
}

function getDetailSalesOrder($conn, $sales_order_id, $company_id) {
    $sales_order = documentDetail($conn, salesOrderDocSpec($conn, $company_id), $sales_order_id, $company_id);
    if ($sales_order === null) {
        return;
    }

    // R2-BE-77: qty terkirim (bersih retur) dan qty difakturkan per baris, dari tiga agregasi per SO (bukan per item).
    $items    = $sales_order['items'];
    $line_qty = salesOrderLineQuantities($conn, $company_id, $sales_order_id, $items);
    foreach ($items as &$item) {
        $qty = $line_qty[(string)$item['id']] ?? ['delivered_quantity' => '0', 'invoiced_quantity' => '0'];
        $item['delivered_quantity'] = $qty['delivered_quantity'];
        $item['invoiced_quantity']  = $qty['invoiced_quantity'];
        $item['remaining_quantity'] = bcsub((string)$item['quantity'], $qty['delivered_quantity'], 3);
        unset($item['line_key']);
    }
    unset($item);
    $sales_order['items'] = $items;

    jsonResponse(200, 'Sales order found', $sales_order);
}

function updateSalesOrder($conn, $sales_order_id, $input, $username, $company_id) {
    $updates = [];

    // R2-BE-124: nomor SO dialokasikan server saat create dan tidak boleh diubah lewat update.
    if (array_key_exists('so_display_number', $input)) {
        jsonResponse(400, 'so_display_number cannot be changed');
        return;
    }

    // BE-67: pelanggan baru harus milik company ini (sama seperti saat create).
    if (isset($input['customer_id']) && !isTenantRefValid($conn, 'customer', $input['customer_id'], $company_id)) {
        jsonResponse(404, 'Customer not found');
        return;
    }

    $string_fields = ['ppn_type_id', 'customer_id', 'send_to_address'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    $date_fields = ['so_date', 'send_date'];
    foreach ($date_fields as $field) {
        if (isset($input[$field])) {
            $val = mysqli_real_escape_string($conn, $input[$field]);
            $updates[] = "$field = '$val'";
        }
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    withDocumentLock($conn, APP_SCHEMA . '.sales_order', APP_SCHEMA . '.sales_status', $sales_order_id, $company_id, ['Rejected'], 'Sales order', 'update',
        function () use ($conn, $sales_order_id, $company_id, $username, $updates) {
            $id_sql  = mysqli_real_escape_string($conn, $sales_order_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            try {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_order SET " . implode(', ', $updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
            } catch (mysqli_sql_exception $e) {
                // BE-TRX-10: bentrok unique key saat update = 409, bukan 500. Nomor SO tidak diubah di sini (R2-BE-124).
                if (isDuplicateKeyException($e)) {
                    return ['code' => 409, 'message' => 'Sales order number already used'];
                }
                throw $e;
            }
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'updated', $username);
            return ['code' => 200, 'message' => 'Sales order updated successfully'];
        });
}

function deleteSalesOrder($conn, $sales_order_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.sales_order', APP_SCHEMA . '.sales_status', $sales_order_id, $company_id, ['Menunggu Approval', 'Rejected'], 'Sales order', 'delete',
        function () use ($conn, $sales_order_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $sales_order_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_order_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE sales_order_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_order SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Sales order deleted successfully'];
        });
}

// BE-GAP-03: credit limit customer ditegakkan saat SO di-approve (ini titik submit di alur Aluria).
// Exposure = sisa tagihan AR customer (definisi tunggal FINANCE_INVOICE_OUTSTANDING_SQL) + nilai SO ini.
// Limit NULL atau 0 berarti tanpa batas. Keputusan: blokir (409), tanpa jalur approval terpisah.
// Catatan: SO yang sudah approved tapi belum ditagih belum ikut dihitung.
function salesOrderCreditLimitError($conn, string $company_id, ?string $customer_id, string $so_total): ?array {
    if (!$customer_id) {
        return null;
    }
    $customer = dbOne($conn, "SELECT credit_limit FROM " . APP_SCHEMA . ".customer
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$customer_id, $company_id]);
    $limit = $customer['credit_limit'] ?? null;
    if ($limit === null || bccomp((string)$limit, '0', 2) <= 0) {
        return null;
    }

    $cid = mysqli_real_escape_string($conn, $company_id);
    $pid = mysqli_real_escape_string($conn, $customer_id);
    // BE-29: sisa tagihan dalam valas dikalikan kurs faktur lebih dulu, lalu dijumlah dalam rupiah.
    // Kurs NULL atau 0 (faktur IDR) dibaca sebagai 1.
    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(GREATEST(b.outstanding, 0) * COALESCE(NULLIF(x.kurs, 0), 1)), 0) AS ar
        FROM (" . financeInvoiceBalanceSql('customer_id', $cid, $pid) . ") b
        LEFT JOIN (SELECT si.invoice_display_number, MAX(si.kurs) AS kurs FROM " . APP_SCHEMA . ".sales_invoice si
            WHERE si.company_id = '$cid' AND si.customer_id = '$pid' AND si.deleted_at IS NULL
            GROUP BY si.invoice_display_number) x ON x.invoice_display_number = b.invoice_number"));
    $ar       = bcadd((string)($row['ar'] ?? '0'), '0', 2);
    $exposure = bcadd($ar, $so_total, 2);
    if (bccomp($exposure, (string)$limit, 2) > 0) {
        return ['code' => 409, 'message' => 'Credit limit customer terlampaui: sisa tagihan Rp ' . number_format((float)$ar, 0, ',', '.')
            . ' + nilai SO Rp ' . number_format((float)$so_total, 0, ',', '.')
            . ' melebihi limit Rp ' . number_format((float)$limit, 0, ',', '.')];
    }
    return null;
}

function approveSalesOrder($conn, $sales_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_order',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales order',
        'action'       => 'approve',
        'allowed'      => ['Menunggu Approval'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Sales order approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id, $sales_order_id) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT so.so_display_number, so.created_by, so.customer_id, c.customer_name, pt.ppn_percentage, pt.ppn_name
                FROM " . APP_SCHEMA . ".sales_order so
                LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = so.customer_id AND c.company_id = so.company_id
                LEFT JOIN " . APP_SCHEMA . ".ppn_type pt ON pt.id = so.ppn_type_id
                WHERE so.id = '{$ctx['id_sql']}' AND so.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            if (empty($ctx['doc'])) {
                return null;
            }
            $so_total = calculateSalesOrderTotal($conn, $sales_order_id, $ctx['doc']['ppn_percentage'] ?? 0, $ctx['doc']['ppn_name'] ?? '');
            return salesOrderCreditLimitError($conn, $company_id, $ctx['doc']['customer_id'] ?? null, $so_total);
        },
        // R2-BE-123: audit dan pembatalan token ditulis di dalam transaksi (post), bukan setelah commit.
        'post'         => function (array $ctx) use ($conn, $sales_order_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'approved', $username, $notes);
            invalidateApprovalTokens($conn, 'sales_order', $sales_order_id);
        },
        // Notifikasi tetap setelah commit: pesan tidak boleh terkirim untuk transaksi yang gagal.
        'after'        => function (array $ctx) use ($conn, $sales_order_id, $company_id, $username) {
            $doc = $ctx['doc'];
            $now = date('Y-m-d H:i:s');

            $approver_name = resolveDisplayName($conn, $username);
            $total         = calculateSalesOrderTotal($conn, $sales_order_id, $doc['ppn_percentage'] ?? 0, $doc['ppn_name'] ?? '');
            $detail_link   = rtrim(APPROVAL_BASE_URL, '/') . '/sales/sales-order/' . $sales_order_id;

            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'sales_order',
                'source_document_id' => $sales_order_id,
                'title'              => 'Sales Order Disetujui',
                'body'               => "Dokumen Sales Order *{$doc['so_display_number']}* telah *disetujui* oleh $approver_name pada " . formatIndonesianDate($now) . ', ' . date('H:i', strtotime($now)) . " WIB.\n\n" .
                                         "Customer: {$doc['customer_name']}\n" .
                                         'Total: Rp ' . number_format($total, 0, ',', '.') . "\n\n" .
                                         "Lihat detail dokumen pada link berikut:\n$detail_link",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_order_id, $company_id, $username, $notes);
}

function rejectSalesOrder($conn, $sales_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_order',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales order',
        'action'       => 'reject',
        'allowed'      => ['Menunggu Approval'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Sales order rejected successfully',
        'pre'          => function (array &$ctx) use ($conn) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT so_display_number, created_by FROM " . APP_SCHEMA . ".sales_order WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'post'         => function (array $ctx) use ($conn, $sales_order_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'rejected', $username, $notes);
            invalidateApprovalTokens($conn, 'sales_order', $sales_order_id);
        },
        'after'        => function (array $ctx) use ($conn, $sales_order_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes." : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'sales_order',
                'source_document_id' => $sales_order_id,
                'title'              => 'Sales Order Ditolak',
                'body'               => "Dokumen Sales Order *{$doc['so_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_order_id, $company_id, $username, $notes);
}

// Kirim SO ke approver: dipanggil saat create dan saat SO Rejected dikirim ulang (status Menunggu Approval).
// $so_display_number null = ambil dari DB (dipakai revisi). Dipanggil setelah commit.
function notifySalesOrderPendingApproval($conn, $company_id, $sales_order_id, $so_display_number, $username) {
    if ($so_display_number === null) {
        $id_sql = mysqli_real_escape_string($conn, $sales_order_id);
        $res    = mysqli_query($conn, "SELECT so_display_number FROM " . APP_SCHEMA . ".sales_order WHERE id = '$id_sql' LIMIT 1");
        $row    = $res ? mysqli_fetch_assoc($res) : null;
        $so_display_number = $row['so_display_number'] ?? $sales_order_id;
    }
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_pending',
        'source_module'      => 'sales_order',
        'source_document_id' => $sales_order_id,
        'title'              => 'Sales Order Menunggu Approval',
        'body'               => "Dokumen Sales Order *$so_display_number* membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
        'created_by'         => $username,
        'recipients'         => resolveApprovalRecipients($conn, $company_id, 'sales_order'),
    ]);
}

function reviseSalesOrder($conn, $sales_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_order',
        'status_table' => 'sales_status',
        'status_word'  => 'Default sales',
        'label'        => 'Sales order',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Menunggu Approval',
        'stamp'        => null,
        'success'      => 'Sales order revised successfully',
        'post'         => function (array $ctx) use ($conn, $sales_order_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'revised', $username, $notes);
            notifySalesOrderPendingApproval($conn, $company_id, $sales_order_id, null, $username);
        },
    ], $sales_order_id, $company_id, $username, $notes);
}

// R2-BE-76: "Tutup SO". Dari Approved saja, dan ditolak bila masih ada surat jalan, faktur, atau SPPB yang belum final.
// Setelah Closed, assertDocumentLinks() menolak dokumen turunan baru karena induknya tidak lagi Approved.
function closeSalesOrder($conn, $sales_order_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;

    withDocumentLock($conn, APP_SCHEMA . '.sales_order', APP_SCHEMA . '.sales_status', $sales_order_id, $company_id, ['Approved'], 'Sales order', 'close',
        function () use ($conn, $sales_order_id, $company_id, $username, $notes) {
            $status_id = getSalesStatusIdByName($conn, 'Closed');
            if (!$status_id) {
                return ['code' => 500, 'message' => 'Sales status "Closed" is not configured'];
            }

            assertNoPendingChildren($conn, $company_id, $sales_order_id, ['sales_delivery', 'sales_invoice', 'sales_sppb'], 'Sales order');

            $now = date('Y-m-d H:i:s');
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".sales_order SET status_id = ?, updated_by = ?, updated_at = ?
                WHERE id = ? AND company_id = ?", [$status_id, $username, $now, $sales_order_id, $company_id]);
            // R2-BE-123: audit di dalam transaksi yang sama dengan perubahan status.
            insertAuditLog($conn, $company_id, 'sales_order', $sales_order_id, 'closed', $username, $notes);

            return [
                'code'    => 200,
                'message' => 'Sales order closed successfully',
            ];
        }, $username);
}

function exportSalesOrder($conn, $sales_order_id, $company_id) {
    $sales_order_id = mysqli_real_escape_string($conn, $sales_order_id);

    $from   = APP_SCHEMA . ".sales_order so
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = so.customer_id AND c.company_id = so.company_id
            LEFT JOIN " . APP_SCHEMA . ".ppn_type pt ON pt.id = so.ppn_type_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = so.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = so.approved_by";
    $result = mysqli_query($conn, "SELECT so.*, c.customer_name, c.customer_address, c.customer_top_days,
            pt.ppn_name, pt.ppn_percentage,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE so.id = '$sales_order_id' AND so.company_id = '$company_id' AND so.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales order not found');
        return;
    }

    $sales_order = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".sales_order_item soi
            LEFT JOIN " . APP_SCHEMA . ".unit_of_measure uom ON uom.id = soi.uom_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = soi.currency_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = soi.purchase_order_id";
    $items_result = mysqli_query($conn, "SELECT soi.*, uom.uom_name, cur.currency_name, po.po_display_number
            FROM $items_from WHERE soi.sales_order_id = '$sales_order_id' AND soi.deleted_at IS NULL ORDER BY soi.created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->mergeCells('A1:B1');
    $sheet->setCellValue('A1', 'SALES ORDER');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $sheet->setCellValue('A2', 'No SO :');
    $sheet->setCellValue('B2', $sales_order['so_display_number']);
    $sheet->setCellValue('F2', 'Customer :');
    $sheet->setCellValue('G2', $sales_order['customer_name']);
    $sheet->setCellValue('F3', 'ALAMAT :');
    $sheet->setCellValue('G3', $sales_order['customer_address']);
    $sheet->setCellValue('F4', 'PO NO :');
    $sheet->setCellValue('G4', $items[0]['po_display_number'] ?? $items[0]['po_number'] ?? '-');
    $sheet->setCellValue('A3', 'Tanggal :');
    $sheet->setCellValue('B3', formatIndonesianDate($sales_order['so_date']));
    $sheet->setCellValue('A4', 'PPN/NO PPN : ');
    $sheet->setCellValue('B4', $sales_order['ppn_name']);

    $table_headers = ['NO', 'BARANG', 'QTY', 'SAT', 'CURR', 'HARGA @', 'TOTAL', 'KURS', 'DPP', 'PPN'];
    $sheet->fromArray($table_headers, null, 'A5');
    $sheet->getStyle('A5:J5')->getFont()->setBold(true);
    $sheet->getStyle('A5:J5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A5:J5')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row        = 6;
    $no         = 1;
    $total_dpp  = '0';
    $total_ppn  = '0';
    $by_currency = [];
    // BE-TRX-29: tarif dan metode 11/12 dari helper yang sama dengan total SO dan notifikasi.
    $ppn_percentage = (float)($sales_order['ppn_percentage'] ?? 0);
    $ppn_name       = $sales_order['ppn_name'] ?? '';

    foreach ($items as $item) {
        $dpp = roundMoneyHalfUp(bcmul((string)$item['quantity'], (string)$item['unit_price'], 6), 2);
        $ppn = calculatePpnAmount($dpp, $ppn_percentage, $ppn_name);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['product_name']);
        $sheet->setCellValue("C$row", $item['quantity']);
        $sheet->setCellValue("D$row", $item['uom_name']);
        $sheet->setCellValue("E$row", $item['currency_name']);
        $sheet->setCellValue("F$row", formatUnitPrice($item['unit_price']));
        setNumericCell($sheet, "G$row", $dpp, 2);
        setNumericCell($sheet, "H$row", (string)$item['kurs'], 2);
        setNumericCell($sheet, "I$row", $dpp, 2);
        setNumericCell($sheet, "J$row", $ppn, 2);

        $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $total_dpp = bcadd($total_dpp, $dpp, 2);
        $total_ppn = bcadd($total_ppn, $ppn, 2);
        // BE-73: total dipisah per mata uang item. Menjumlah USD dan IDR jadi satu angka itu salah.
        $cur_label = (string)($item['currency_name'] ?? '') !== '' ? (string)$item['currency_name'] : 'IDR';
        $by_currency[$cur_label]['dpp'] = bcadd($by_currency[$cur_label]['dpp'] ?? '0', $dpp, 2);
        $by_currency[$cur_label]['ppn'] = bcadd($by_currency[$cur_label]['ppn'] ?? '0', $ppn, 2);
        $row++;
        $no++;
    }

    $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $sheet->setCellValue("A$row", 'TOP :');
    $sheet->setCellValue("B$row", ($sales_order['customer_top_days'] ?? '-') . ' hari');
    $row++;
    $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    // Satu mata uang: format lama. Lebih dari satu: satu blok total per mata uang, berlabel mata uangnya.
    $currency_totals = count($by_currency) > 1 ? $by_currency : ['' => ['dpp' => $total_dpp, 'ppn' => $total_ppn]];
    foreach ($currency_totals as $cur_code => $cur_total) {
        $suffix = $cur_code === '' ? '' : " ($cur_code)";
        $sheet->setCellValue("F$row", 'Total' . $suffix . ' :');
        setNumericCell($sheet, "G$row", $cur_total['dpp'], 2);
        setNumericCell($sheet, "I$row", $cur_total['dpp'], 2);
        setNumericCell($sheet, "J$row", $cur_total['ppn'], 2);
        $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;

        $sheet->mergeCells("I$row:J$row");
        setNumericCell($sheet, "I$row", bcadd($cur_total['dpp'], $cur_total['ppn'], 2), 2);
        $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    // R2-BE-73: total dokumen memakai fungsi yang sama dengan API (calculateSalesOrderTotal), jadi angka yang
    // disetujui pelanggan sama dengan yang tampil di sistem. Blok per baris dan per mata uang di atas hanya rincian.
    $system_total = calculateSalesOrderTotal($conn, $sales_order_id, $ppn_percentage, $ppn_name);
    $sheet->setCellValue("F$row", 'Total SO :');
    $sheet->mergeCells("I$row:J$row");
    setNumericCell($sheet, "I$row", $system_total, 2);
    $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    $sheet->setCellValue("A$row", 'DIKIRIM Tgl : ');
    $sheet->setCellValue("B$row", formatIndonesianDate($sales_order['send_date']));
    $row++;
    $sheet->setCellValue("A$row", 'DIKIRIM KE : ');
    $sheet->setCellValue("B$row", $sales_order['send_to_address'] ?? '-');
    $row++;

    $row += 2;
    $sheet->setCellValue("A$row", 'DIBUAT OLEH,');
    $sheet->setCellValue("D$row", 'MENGETAHUI OLEH,');
    $sheet->setCellValue("I$row", 'DISETUJUI OLEH,');
    $row++;
    $sheet->setCellValue("A$row", ($sales_order['created_by_name'] ?? '-') . ' pada ' . $sales_order['created_at']);
    $sheet->setCellValue("D$row", ($sales_order['created_by_name'] ?? '-') . ' pada ' . $sales_order['created_at']);
    $sheet->setCellValue("I$row", ($sales_order['approved_by_name'] ?? '-') . ' pada ' . ($sales_order['approved_at'] ?? '-'));
    $row += 3;
    $signatures = getDocumentSignatures($conn, $company_id, 'sales_order');
    $sheet->setCellValue("A$row", $signatures['created']);
    $sheet->setCellValue("D$row", $signatures['acknowledged']);
    $sheet->setCellValue("I$row", $signatures['approved']);

    foreach (range('A', 'J') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'sales_order_' . sanitizeFilename($sales_order['so_display_number']) . '.xlsx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'sales_order', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'sales_order', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$sales_order_id = !empty(route_action()) ? route_action() : null;
$sub_action     = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sales_order_id === 'generate-number' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        generateSalesOrderNumber($conn, $company_id);

    } elseif ($sales_order_id && $sub_action === 'items') {
        require __DIR__ . '/items.php';

    } elseif ($sales_order_id && $sub_action === 'revision') {
        // FE-PAGE-10 (opsi b): revisi atomik header + item + status Menunggu Approval dalam satu transaksi.
        if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
        if (!userHasPermission($conn, $app_role_id, 'sales_order.revise')) {
            jsonResponse(403, 'You do not have permission to revise sales orders');
        }
        require_once __DIR__ . '/revision.php';
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        reviseSalesOrderWithItems($conn, $sales_order_id, $input, $username, $company_id);

    } elseif ($sales_order_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportSalesOrder($conn, $sales_order_id, $company_id);

    } elseif ($sales_order_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_order.approve')) {
                    jsonResponse(403, 'You do not have permission to approve sales orders');
                }
                approveSalesOrder($conn, $sales_order_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_order.approve')) {
                    jsonResponse(403, 'You do not have permission to reject sales orders');
                }
                rejectSalesOrder($conn, $sales_order_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_order.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales orders');
                }
                reviseSalesOrder($conn, $sales_order_id, $input, $username, $company_id);
                break;
            case 'close':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_order.approve')) {
                    jsonResponse(403, 'You do not have permission to close sales orders');
                }
                closeSalesOrder($conn, $sales_order_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($sales_order_id) {
        switch ($method) {
            case 'GET':
                getDetailSalesOrder($conn, $sales_order_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalesOrder($conn, $sales_order_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteSalesOrder($conn, $sales_order_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }

    } else {
        switch ($method) {
            case 'GET':
                getAllSalesOrders($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalesOrder($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
