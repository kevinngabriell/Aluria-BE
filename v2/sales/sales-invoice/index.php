<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/invoice_due_date.php'; // BE-RPT-09: jatuh tempo invoice
require_once __DIR__ . '/../../helpers/invoice_void.php';
require_once __DIR__ . '/../../helpers/document_number.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/ppn.php';
require_once __DIR__ . '/../../helpers/invoice_tax_split.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/finance_payment.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/document_state.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

function generateSalesInvoiceNumber($conn, $company_id) {
    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    // BE-TRX-10: hanya preview. Nomor final dialokasikan server saat create (lihat createSalesInvoice).
    $template               = salesDocumentNumberTemplate($company_code, 'INV');
    $invoice_display_number = previewDocumentNumber($conn, $company_id, 'sales_invoice', DOCUMENT_NUMBER_NO_TYPE, $template, DOCUMENT_NUMBER_SALES_DIGITS);

    jsonResponse(200, 'Sales invoice number generated successfully', ['invoice_display_number' => $invoice_display_number]);
}

// BE-TRX-29: metode pajak per perusahaan (sales_company_setting). Default 'item_tax' = perilaku lama.
function calculateSalesInvoiceTotal($conn, $sales_invoice_id, $company_id) {
    $method = getSalesInvoiceDocTaxMethod($conn, $company_id, $sales_invoice_id);
    $so_ppn = getSalesInvoiceSoPpn($conn, $sales_invoice_id);
    $sid    = mysqli_real_escape_string($conn, $sales_invoice_id);
    $result = mysqli_query($conn, "SELECT quantity, unit_price, tax FROM " . APP_SCHEMA . ".sales_invoice_item
            WHERE sales_invoice_id = '$sid' AND deleted_at IS NULL");
    $total = '0';
    foreach ($result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [] as $item) {
        $total = bcadd($total, salesInvoiceLineTotal((string)$item['quantity'], (string)$item['unit_price'], (string)$item['tax'], $method, $so_ppn['percentage'], $so_ppn['name']), 6);
    }
    return roundMoneyHalfUp($total, 2);
}

// v77 (A): mata uang dan kurs faktur mengikuti order penjualan. Satu order hanya boleh satu mata uang
// dan satu kurs, supaya nilai faktur di jurnal konsisten. Kurs NULL berarti IDR.
// Mengembalikan ['currency_id' => ..., 'kurs' => ... | null, 'error' => ... | null].
function resolveSalesInvoiceCurrency($conn, string $company_id, string $sales_order_id): array {
    $rows = dbAll($conn, "SELECT soi.currency_id, soi.kurs, cur.currency_name AS currency_code
        FROM " . APP_SCHEMA . ".sales_order_item soi
        JOIN " . APP_SCHEMA . ".sales_order so ON so.id = soi.sales_order_id AND so.company_id = ?
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = soi.currency_id
        WHERE soi.sales_order_id = ? AND soi.deleted_at IS NULL", [$company_id, $sales_order_id]);

    $currency_ids = array_values(array_unique(array_map(fn($r) => (string)$r['currency_id'], $rows)));
    if (count($currency_ids) > 1) {
        return ['currency_id' => null, 'kurs' => null, 'error' => 'Order penjualan memakai lebih dari satu mata uang; faktur tidak bisa dibuat'];
    }
    $currency_id   = $currency_ids[0] ?? null;
    $currency_code = strtoupper((string)($rows[0]['currency_code'] ?? 'IDR'));
    if ($currency_code === '' || $currency_code === 'IDR') {
        return ['currency_id' => $currency_id, 'kurs' => null, 'error' => null];
    }

    $kurs_values = array_values(array_unique(array_map(fn($r) => bcadd((string)$r['kurs'], '0', 6), $rows)));
    if (count($kurs_values) !== 1 || bccomp($kurs_values[0], '0', 6) <= 0) {
        return ['currency_id' => $currency_id, 'kurs' => null, 'error' => 'Order penjualan valas harus memakai satu kurs yang lebih dari 0'];
    }
    return ['currency_id' => $currency_id, 'kurs' => $kurs_values[0], 'error' => null];
}

// Nilai faktur dalam IDR untuk jurnal pengakuan. Baseline piutang (finance_payment) tetap valas.
function salesInvoiceTotalIdr(string $total_valas, $kurs): string {
    if ($kurs === null || $kurs === '' || bccomp((string)$kurs, '0', 6) <= 0) {
        return roundMoneyHalfUp($total_valas, 2);
    }
    return roundMoneyHalfUp(bcmul($total_valas, (string)$kurs, 6), 2);
}

// Recognizes Piutang Usaha + Revenue in the General Journal when a sales invoice is
// approved. The caller checks the default receivable/sales-revenue accounts first
// (BE-TRX-13: approval is rejected with 422 instead of skipping silently).
// $transaction_date harus tanggal dokumen (invoice_date), bukan tanggal approval.
// BE-TRX-21 (PPN): $total_idr = piutang termasuk PPN; $net_idr = pendapatan sebelum PPN (keduanya IDR).
// Dr Piutang (total) / Cr Pendapatan (net) / Cr PPN Keluaran (total - net).
function postSalesInvoiceRecognition($conn, $company_id, $sales_invoice_id, $total_idr, $net_idr, $transaction_date, $username) {
    if (bccomp((string)$total_idr, '0', MONEY_SCALE) <= 0) return;

    $receivable_account = getDefaultAccountCode($conn, $company_id, 'is_default_receivable');
    $revenue_account     = getDefaultAccountCode($conn, $company_id, 'is_default_sales_revenue');
    if (!$receivable_account || !$revenue_account) {
        throw new RuntimeException('Default account belum diatur: is_default_receivable / is_default_sales_revenue');
    }

    $total = roundMoneyHalfUp((string)$total_idr, MONEY_SCALE);
    $net   = roundMoneyHalfUp((string)$net_idr, MONEY_SCALE);
    $ppn   = bcsub($total, $net, MONEY_SCALE);

    $lines = [
        journalDebitLine($conn, $company_id, $receivable_account['id'], $total),
        journalDebitLine($conn, $company_id, $revenue_account['id'], bcmul($net, '-1', MONEY_SCALE)),
    ];
    if (bccomp($ppn, '0', MONEY_SCALE) !== 0) {
        $ppn_output = ensureAccountByRole($conn, $company_id, 'ppn_output', $username);
        $lines[] = journalDebitLine($conn, $company_id, $ppn_output['id'], bcmul($ppn, '-1', MONEY_SCALE));
    }

    postGeneralJournalEntry($conn, $company_id, substr($transaction_date, 0, 10), "Pengakuan piutang - sales_invoice $sales_invoice_id",
        'sales_invoice', $sales_invoice_id, $lines, $username);
}

/** Pendapatan sebelum PPN untuk seluruh faktur, dalam mata uang faktur. */
function salesInvoiceNetTotal($conn, string $company_id, string $sales_invoice_id): string {
    $net = bcadd('0', '0', MONEY_SCALE);
    foreach (salesInvoiceItemSplits($conn, $company_id, $sales_invoice_id) as $split) {
        $net = bcadd($net, $split['net'], MONEY_SCALE);
    }
    return $net;
}

function getAllSalesInvoices($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "si.company_id = '$company_id' AND si.deleted_at IS NULL";
    if ($search) {
        $where .= " AND si.invoice_display_number LIKE '$search%'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND si.status_id = '$status_id'";
    }
    if (isset($params['customer_id']) && trim($params['customer_id']) !== '') {
        $customer_id = mysqli_real_escape_string($conn, $params['customer_id']);
        $where .= " AND si.customer_id = '$customer_id'";
    }
    if (isset($params['sales_order_id']) && trim($params['sales_order_id']) !== '') {
        $sales_order_id = mysqli_real_escape_string($conn, $params['sales_order_id']);
        $where .= " AND si.sales_order_id = '$sales_order_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND si.invoice_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND si.invoice_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".sales_invoice si
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id AND c.company_id = si.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = si.sales_order_id AND so.company_id = si.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_delivery sdel ON sdel.id = si.sales_delivery_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = si.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = si.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = si.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = si.approved_by";

    $result       = mysqli_query($conn, "SELECT si.*, c.customer_name, so.so_display_number, sdel.do_display_number, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY si.created_at DESC" . sqlLimitClause($paging));
    // BE-TRX-22: all WHERE conditions are on the base table, so COUNT does not need the joins.
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".sales_invoice si WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Sales invoices found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Sales invoices found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

// D4: baris item SO sebagai sumber harga faktur. Kunci: product_id dan nama yang dinormalisasi.
function salesInvoiceOrderLines($conn, string $sales_order_id): array {
    return dbAll($conn, "SELECT soi.product_id, LOWER(TRIM(soi.product_name)) AS name_key, soi.unit_price
        FROM " . APP_SCHEMA . ".sales_order_item soi
        WHERE soi.sales_order_id = ? AND soi.deleted_at IS NULL", [$sales_order_id]);
}

// D4: tarif PPN SO (dari ppn_type header SO). Item faktur wajib memakai tarif yang sama.
function salesInvoiceOrderTaxPercentage($conn, string $company_id, string $sales_order_id): string {
    $row = dbOne($conn, "SELECT pt.ppn_percentage FROM " . APP_SCHEMA . ".sales_order so
        LEFT JOIN " . APP_SCHEMA . ".ppn_type pt ON pt.id = so.ppn_type_id
        WHERE so.id = ? AND so.company_id = ? AND so.deleted_at IS NULL LIMIT 1", [$sales_order_id, $company_id]);
    return bcadd((string)($row['ppn_percentage'] ?? '0'), '0', 4);
}

function createSalesInvoice($conn, $input, $username, $company_id) {
    // BE-TRX-10: nomor invoice tidak lagi dikirim client; server mengalokasikannya saat create.
    $required = ['customer_id', 'sales_order_id', 'invoice_date', 'ship_to_address', 'bill_to_address', 'items'];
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
        $item_required = ['product_name', 'quantity', 'unit_price'];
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

    $customer_id             = mysqli_real_escape_string($conn, $input['customer_id']);
    $sales_order_id          = mysqli_real_escape_string($conn, $input['sales_order_id']);
    // BE-TRX-21: draft tidak boleh dibuat dengan tanggal di periode yang sudah ditutup.
    assertAccountingPeriodOpen($conn, $company_id, sqlDate($input['invoice_date'], 'invoice_date'));
    $invoice_date            = mysqli_real_escape_string($conn, sqlDate($input['invoice_date'], 'invoice_date'));
    $ship_to_address         = mysqli_real_escape_string($conn, $input['ship_to_address']);
    $bill_to_address         = mysqli_real_escape_string($conn, $input['bill_to_address']);

    $so_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_order WHERE id = '$sales_order_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($so_check) === 0) {
        jsonResponse(404, 'Sales order not found');
        return;
    }

    $sales_delivery_id_sql = 'NULL';
    if (isset($input['sales_delivery_id']) && trim($input['sales_delivery_id']) !== '') {
        $sales_delivery_id = mysqli_real_escape_string($conn, $input['sales_delivery_id']);

        $do_check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".sales_delivery WHERE id = '$sales_delivery_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($do_check) === 0) {
            jsonResponse(404, 'Sales delivery not found');
            return;
        }

        $sales_delivery_id_sql = "'$sales_delivery_id'";
    }

    $tax_invoice_number_sql = isset($input['tax_invoice_number']) && trim($input['tax_invoice_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['tax_invoice_number']) . "'" : 'NULL';

    $status_id = getSalesStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default sales status "Draft" is not configured');
        return;
    }

    $currency = resolveSalesInvoiceCurrency($conn, $company_id, $sales_order_id);
    if ($currency['error'] !== null) {
        jsonResponse(422, $currency['error']);
        return;
    }
    $currency_id_sql = $currency['currency_id'] !== null ? "'" . mysqli_real_escape_string($conn, $currency['currency_id']) . "'" : 'NULL';
    $kurs_sql        = $currency['kurs'] !== null ? $currency['kurs'] : 'NULL';

    // D4: baris SO dan tarif PPN SO dibaca sekali untuk membandingkan harga dan pajak tiap item faktur.
    // BE-61: metode pajak disimpan di faktur saat dibuat (lihat getSalesInvoiceDocTaxMethod).
    $tax_method           = getSalesInvoiceTaxMethod($conn, $company_id);
    $order_lines          = salesInvoiceOrderLines($conn, (string)$input['sales_order_id']);
    $order_tax_percentage = salesInvoiceOrderTaxPercentage($conn, $company_id, (string)$input['sales_order_id']);

    $sales_invoice_id = generateUUID();
    $now              = date('Y-m-d H:i:s');

    $company_code = getCompanyCode($conn, $company_id);
    if (!$company_code) {
        jsonResponse(404, 'Company not found');
        return;
    }

    $conn->begin_transaction();
    try {
        $invoice_display_number = allocateDocumentNumber($conn, $company_id, 'sales_invoice', DOCUMENT_NUMBER_NO_TYPE,
            salesDocumentNumberTemplate($company_code, 'INV'), DOCUMENT_NUMBER_SALES_DIGITS, $username);

        $sql = "INSERT INTO " . APP_SCHEMA . ".sales_invoice
                (id, company_id, invoice_display_number, customer_id, sales_order_id, sales_delivery_id, invoice_date, tax_invoice_number,
                 ship_to_address, bill_to_address, currency_id, kurs, tax_method, status_id, created_by, created_at)
                VALUES
                ('$sales_invoice_id', '$company_id', '$invoice_display_number', '$customer_id', '$sales_order_id', $sales_delivery_id_sql, '$invoice_date', $tax_invoice_number_sql,
                 '$ship_to_address', '$bill_to_address', $currency_id_sql, $kurs_sql, '$tax_method', '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }
        refreshSalesInvoiceDueDate($conn, $sales_invoice_id, $company_id); // BE-RPT-09: jatuh tempo disimpan saat dibuat

        foreach ($input['items'] as $item) {
            $item_id      = generateUUID();
            $product_name = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity     = sqlPositiveDecimal($item['quantity'], 'quantity');
            $unit_price   = sqlDecimal($item['unit_price'], 'unit_price', false);
            $tax          = isset($item['tax']) && $item['tax'] !== '' ? sqlDecimal($item['tax'], 'tax', false) : '0';
            assertTaxPercentageAllowed($conn, $tax); // BE-TRX-17: pajak harus dari master ppn_type

            // product_id is optional; when provided it was already validated against
            // this company's product master above, and the item's product_name is
            // overwritten with the master's current name so the stored snapshot
            // always matches the resolved product (P0-6).
            $product_id_sql = 'NULL';
            $match_product_id = null;
            if (isset($item['product_id']) && trim((string)$item['product_id']) !== '') {
                $product_id_val = mysqli_real_escape_string($conn, $item['product_id']);
                $master_key = strtolower(trim((string)$item['product_id']));
                if (isset($product_names[$master_key])) {
                    $product_name   = mysqli_real_escape_string($conn, $product_names[$master_key]);
                    $product_id_sql  = "'$product_id_val'";
                    $match_product_id = $master_key;
                }
            }

            // D4: harga dan pajak faktur diambil dari SO. Harga atau pajak yang berbeda ditolak.
            $match_name  = $match_product_id !== null ? ($product_names[$match_product_id] ?? $item['product_name']) : $item['product_name'];
            $order_match = salesInvoiceMatchOrderItem($order_lines, $match_product_id, (string)$match_name, $unit_price, $tax, $order_tax_percentage);
            $unit_price  = $order_match['unit_price'];
            $tax         = $order_match['tax'];

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".sales_invoice_item
                         (id, sales_invoice_id, product_name, product_id, quantity, unit_price, tax, created_by, created_at)
                         VALUES ('$item_id', '$sales_invoice_id', '$product_name', $product_id_sql, $quantity, $unit_price, $tax, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        // BE-TRX-16: SO harus Approved, customer sama, dan qty tidak melebihi sisa SO.
        assertDocumentLinks($conn, $company_id, 'sales_invoice', $sales_invoice_id);

        insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'created', $username);

        $conn->commit();
        // R2-BE-112: permintaan approval untuk dokumen yang baru dibuat.
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'sales_invoice',
            'source_document_id' => $sales_invoice_id,
            'title'              => 'Faktur Penjualan Menunggu Approval',
            'body'               => "Dokumen Faktur Penjualan *$invoice_display_number* membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'sales_invoice'),
        ]);
        jsonResponse(201, 'Sales invoice created successfully', ['sales_invoice_id' => $sales_invoice_id, 'invoice_display_number' => $invoice_display_number]);
    } catch (BusinessRuleException $e) {
        $conn->rollback();
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
    } catch (Exception $e) {
        $conn->rollback();
        if (isDuplicateKeyException($e)) {
            jsonResponse(409, 'Sales invoice number already used, please try again');
            return;
        }
        jsonResponse(500, 'Failed to create sales invoice', safeErrorResponse($e));
    }
}

function getDetailSalesInvoice($conn, $sales_invoice_id, $company_id) {
    $sales_invoice_id = mysqli_real_escape_string($conn, $sales_invoice_id);

    $from   = APP_SCHEMA . ".sales_invoice si
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id AND c.company_id = si.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_order so ON so.id = si.sales_order_id AND so.company_id = si.company_id
            LEFT JOIN " . APP_SCHEMA . ".sales_delivery sdel ON sdel.id = si.sales_delivery_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = si.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = si.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = si.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = si.approved_by";
    $result = mysqli_query($conn, "SELECT si.*, c.customer_name, so.so_display_number, sdel.do_display_number, ss.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE si.id = '$sales_invoice_id' AND si.company_id = '$company_id' AND si.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales invoice not found');
        return;
    }

    $sales_invoice = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".sales_invoice_item sii
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = sii.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = sii.updated_by";
    $items_result = mysqli_query($conn, "SELECT sii.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE sii.sales_invoice_id = '$sales_invoice_id' AND sii.deleted_at IS NULL ORDER BY sii.created_at ASC");
    $sales_invoice['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Sales invoice found', $sales_invoice);
}

function updateSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id) {
    $updates = [];

    $string_fields = ['invoice_display_number', 'customer_id', 'tax_invoice_number', 'ship_to_address', 'bill_to_address'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    if (isset($input['invoice_date'])) {
        $val = mysqli_real_escape_string($conn, sqlDate($input['invoice_date'], 'invoice_date'));
        $updates[] = "invoice_date = '$val'";
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    // BE-TRX-21: tanggal lama dan tanggal baru harus sama-sama di periode terbuka.
    $current_si = dbOne($conn, "SELECT invoice_date FROM " . APP_SCHEMA . ".sales_invoice
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$sales_invoice_id, $company_id]);
    if ($current_si) {
        assertAccountingPeriodOpen($conn, $company_id, substr((string)$current_si['invoice_date'], 0, 10));
    }
    if (isset($input['invoice_date'])) {
        assertAccountingPeriodOpen($conn, $company_id, sqlDate($input['invoice_date'], 'invoice_date'));
    }

    withDocumentLock($conn, APP_SCHEMA . '.sales_invoice', APP_SCHEMA . '.sales_status', $sales_invoice_id, $company_id, ['Draft'], 'Sales invoice', 'update',
        function () use ($conn, $sales_invoice_id, $company_id, $username, $updates) {
            $id_sql  = mysqli_real_escape_string($conn, $sales_invoice_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            try {
                if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_invoice SET " . implode(', ', $updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                    throw new Exception(mysqli_error($conn));
                }
                refreshSalesInvoiceDueDate($conn, $sales_invoice_id, $company_id); // BE-RPT-09: tanggal/customer berubah = jatuh tempo dihitung ulang
            } catch (mysqli_sql_exception $e) {
                // BE-TRX-10: nomor invoice yang diedit bentrok dengan dokumen lain = 409, bukan 500.
                if (isDuplicateKeyException($e)) {
                    return ['code' => 409, 'message' => 'Sales invoice number already used'];
                }
                throw $e;
            }
            // BE-TRX-16: customer baru harus sama dengan SO.
            assertDocumentLinks($conn, $company_id, 'sales_invoice', $sales_invoice_id);
            insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'updated', $username);
            return ['code' => 200, 'message' => 'Sales invoice updated successfully'];
        });
}

function deleteSalesInvoice($conn, $sales_invoice_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.sales_invoice', APP_SCHEMA . '.sales_status', $sales_invoice_id, $company_id, ['Draft', 'Rejected'], 'Sales invoice', 'delete',
        function () use ($conn, $sales_invoice_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $sales_invoice_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_invoice_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE sales_invoice_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".sales_invoice SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Sales invoice deleted successfully'];
        });
}

function approveSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    $total = 0;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_invoice',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales invoice',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Sales invoice approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id, $sales_invoice_id) {
            // BE-TRX-16: cek ulang saat approve (SO masih Approved, qty masih dalam sisa SO).
            assertDocumentLinks($conn, $company_id, 'sales_invoice', $sales_invoice_id);

            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT si.created_by, si.invoice_display_number, si.customer_id, si.invoice_date, si.kurs, c.customer_name
                FROM " . APP_SCHEMA . ".sales_invoice si
                LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id AND c.company_id = si.company_id
                WHERE si.id = '{$ctx['id_sql']}' AND si.company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];

            // BE-TRX-13: jurnal pengakuan wajib terbentuk; tanpa akun default, approval ditolak (422).
            $missing_accounts = findMissingDefaultAccounts($conn, $company_id, ['is_default_receivable', 'is_default_sales_revenue']);
            if (!empty($missing_accounts)) {
                return ['code' => 422, 'message' => 'Configure default AR and sales-revenue accounts first (' . implode(', ', $missing_accounts) . ')'];
            }
            return null;
        },
        'post'         => function (array $ctx) use ($conn, $sales_invoice_id, $company_id, $username, $notes, &$total) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'approved', $username, $notes);
            $total = calculateSalesInvoiceTotal($conn, $sales_invoice_id, $company_id);
            // Baseline piutang tetap valas (sama dengan hutang pembelian). Jurnal pengakuan dalam IDR.
            seedFinancePaymentBaseline($conn, $company_id, $doc['invoice_display_number'], $total, $doc['customer_id'], null, $username);
            $total_idr = salesInvoiceTotalIdr($total, $doc['kurs'] ?? null);
            $net_idr   = salesInvoiceTotalIdr(salesInvoiceNetTotal($conn, $company_id, $sales_invoice_id), $doc['kurs'] ?? null);
            postSalesInvoiceRecognition($conn, $company_id, $sales_invoice_id, $total_idr, $net_idr, $doc['invoice_date'], $username);
        },
        'after'        => function (array $ctx) use ($conn, $sales_invoice_id, $company_id, $username, &$total) {
            $doc = $ctx['doc'];
            $now = $ctx['now'];
            $approver_name = resolveDisplayName($conn, $username);
            $detail_link   = rtrim(APPROVAL_BASE_URL, '/') . '/sales/sales-invoice/' . $sales_invoice_id;
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'sales_invoice',
                'source_document_id' => $sales_invoice_id,
                'title'              => 'Sales Invoice Disetujui',
                        'body'               => "Dokumen Sales Invoice *{$doc['invoice_display_number']}* telah *disetujui* oleh $approver_name pada " . formatIndonesianDate($now) . ', ' . date('H:i', strtotime($now)) . " WIB.\n\n" .
                                                 "Customer: {$doc['customer_name']}\n" .
                                                 'Total: Rp ' . number_format((float)salesInvoiceTotalIdr($total, $doc['kurs'] ?? null), 0, ',', '.') . "\n\n" .
                                                 "Lihat detail dokumen pada link berikut:\n$detail_link",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_invoice_id, $company_id, $username, $notes);
}

function rejectSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_invoice',
        'status_table' => 'sales_status',
        'status_word'  => 'Sales',
        'label'        => 'Sales invoice',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Sales invoice rejected successfully',
        'pre'          => function (array &$ctx) use ($conn) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT created_by, invoice_display_number FROM " . APP_SCHEMA . ".sales_invoice WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $sales_invoice_id, $company_id, $username, $notes) {
            $doc = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'rejected', $username, $notes);
            invalidateApprovalTokens($conn, 'sales_invoice', $sales_invoice_id);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes" : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'sales_invoice',
                'source_document_id' => $sales_invoice_id,
                'title'              => 'Sales Invoice Ditolak',
                'body'               => "Dokumen Sales Invoice *{$doc['invoice_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        },
    ], $sales_invoice_id, $company_id, $username, $notes);
}

// BE-TRX-21: void = status Voided + jurnal pembalik. Hanya dari Approved, dan ditolak bila sudah ada pembayaran.

// BE-TRX-21: void = status Voided + jurnal pembalik. Hanya dari Approved, dan ditolak bila sudah ada pembayaran.
function voidSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id) {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        jsonResponse(400, 'reason wajib diisi untuk membatalkan faktur');
        return;
    }

    withDocumentLock($conn, APP_SCHEMA . '.sales_invoice', APP_SCHEMA . '.sales_status', $sales_invoice_id, $company_id, ['Approved'], 'Sales invoice', 'void',
        function () use ($conn, $sales_invoice_id, $company_id, $username, $reason) {
            $status_id = getSalesStatusIdByName($conn, 'Voided');
            if (!$status_id) {
                return ['code' => 500, 'message' => 'Sales status "Voided" is not configured'];
            }

            $si = dbOne($conn, "SELECT invoice_display_number, customer_id FROM " . APP_SCHEMA . ".sales_invoice
                WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$sales_invoice_id, $company_id]);
            if (!$si) {
                return ['code' => 404, 'message' => 'Sales invoice not found'];
            }

            assertNoOpenReturnsForInvoice($conn, 'sales', $company_id, $sales_invoice_id);
            assertNoPaymentsForInvoice($conn, $company_id, 'customer_id', $si['customer_id'], $si['invoice_display_number'], 'Faktur penjualan');

            $now = date('Y-m-d H:i:s');
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".sales_invoice
                SET status_id = ?, voided_at = ?, voided_by = ?, void_reason = ?, updated_by = ?, updated_at = ?
                WHERE id = ? AND company_id = ?",
                [$status_id, $now, $username, $reason, $username, $now, $sales_invoice_id, $company_id]);

            removeBaselinePayment($conn, $company_id, 'customer_id', $si['customer_id'], $si['invoice_display_number'], $username);
            reverseJournalForDocument($conn, $company_id, 'sales_invoice', $sales_invoice_id, $username);

            return [
                'code'    => 200,
                'message' => 'Sales invoice voided successfully',
                'after_commit' => function () use ($conn, $sales_invoice_id, $company_id, $username, $reason) {
                    insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'voided', $username, $reason);
                },
            ];
        }, $username);
}

function reviseSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'sales_invoice',
        'status_table' => 'sales_status',
        'status_word'  => 'Default sales',
        'label'        => 'Sales invoice',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Sales invoice revised successfully',
        'after'        => function (array $ctx) use ($conn, $sales_invoice_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'sales_invoice', $sales_invoice_id, 'revised', $username, $notes);
        },
    ], $sales_invoice_id, $company_id, $username, $notes);
}

function exportSalesInvoice($conn, $sales_invoice_id, $company_id) {
    $sales_invoice_id = mysqli_real_escape_string($conn, $sales_invoice_id);

    $from   = APP_SCHEMA . ".sales_invoice si
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = si.customer_id AND c.company_id = si.company_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = si.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = si.approved_by";
    $result = mysqli_query($conn, "SELECT si.*, c.customer_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE si.id = '$sales_invoice_id' AND si.company_id = '$company_id' AND si.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Sales invoice not found');
        return;
    }

    $sales_invoice = mysqli_fetch_assoc($result);

    $items_result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".sales_invoice_item
            WHERE sales_invoice_id = '$sales_invoice_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'SALES INVOICE');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:B1');

    $sheet->setCellValue('A3', 'No. Invoice :');
    $sheet->setCellValue('B3', $sales_invoice['invoice_display_number']);
    $sheet->setCellValue('A4', 'Tanggal :');
    $sheet->setCellValue('B4', formatIndonesianDate($sales_invoice['invoice_date']));
    $sheet->setCellValue('A5', 'Customer :');
    $sheet->setCellValue('B5', $sales_invoice['customer_name'] ?? '-');
    $sheet->setCellValue('A6', 'Bill To :');
    $sheet->setCellValue('B6', $sales_invoice['bill_to_address'] ?? '-');
    $sheet->setCellValue('A7', 'Ship To :');
    $sheet->setCellValue('B7', $sales_invoice['ship_to_address'] ?? '-');

    $table_headers = ['No', 'Nama Barang', 'Qty', 'Harga Satuan', 'Pajak (%)', 'Subtotal'];
    $sheet->fromArray($table_headers, null, 'A9');
    $sheet->getStyle('A9:F9')->getFont()->setBold(true);
    $sheet->getStyle('A9:F9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A9:F9')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row          = 10;
    $no           = 1;
    $total_amount = '0';
    // BE-TRX-29: ekspor memakai metode yang sama dengan total approval.
    $export_method = getSalesInvoiceDocTaxMethod($conn, $company_id, $sales_invoice_id);
    $export_so_ppn = getSalesInvoiceSoPpn($conn, $sales_invoice_id);

    foreach ($items as $item) {
        $quantity   = (string)$item['quantity'];
        $unit_price = (string)$item['unit_price'];
        $tax        = (string)$item['tax'];
        $subtotal   = roundMoneyHalfUp(salesInvoiceLineTotal($quantity, $unit_price, $tax, $export_method, $export_so_ppn['percentage'], $export_so_ppn['name']), 2);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['product_name']);
        setNumericCell($sheet, "C$row", $quantity, 0);
        $sheet->setCellValue("D$row", formatUnitPrice($unit_price));
        $sheet->setCellValue("E$row", $tax);
        setNumericCell($sheet, "F$row", $subtotal, 2);

        $sheet->getStyle("A$row:F$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $total_amount = bcadd($total_amount, $subtotal, 2);
        $row++;
        $no++;
    }

    $sheet->setCellValue("E$row", 'TOTAL');
    setNumericCell($sheet, "F$row", $total_amount, 2);
    $sheet->getStyle("A$row:F$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row += 3;

    $sheet->setCellValue("A$row", 'DIBUAT OLEH,');
    $sheet->setCellValue("D$row", 'DISETUJUI OLEH,');
    $row++;
    $sheet->setCellValue("A$row", ($sales_invoice['created_by_name'] ?? '-') . ' pada ' . $sales_invoice['created_at']);
    $sheet->setCellValue("D$row", ($sales_invoice['approved_by_name'] ?? '-') . ' pada ' . ($sales_invoice['approved_at'] ?? '-'));

    foreach (range('A', 'F') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'sales_invoice_' . sanitizeFilename($sales_invoice['invoice_display_number']) . '.xlsx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'sales_invoice', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'sales_invoice', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$sales_invoice_id = !empty(route_action()) ? route_action() : null;
$sub_action        = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sales_invoice_id === 'generate-number' && $sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        generateSalesInvoiceNumber($conn, $company_id);

    } elseif ($sales_invoice_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportSalesInvoice($conn, $sales_invoice_id, $company_id);

    } elseif ($sales_invoice_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_invoice.approve')) {
                    jsonResponse(403, 'You do not have permission to approve sales invoices');
                }
                approveSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_invoice.approve')) {
                    jsonResponse(403, 'You do not have permission to reject sales invoices');
                }
                rejectSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_invoice.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales invoices');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                reviseSalesInvoiceWithAddresses($conn, $sales_invoice_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_invoice.revise')) {
                    jsonResponse(403, 'You do not have permission to revise sales invoices');
                }
                reviseSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id);
                break;
            case 'void':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $app_role_id, 'sales_invoice.approve')) {
                    jsonResponse(403, 'You do not have permission to void sales invoices');
                }
                voidSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($sales_invoice_id) {
        switch ($method) {
            case 'GET':
                getDetailSalesInvoice($conn, $sales_invoice_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateSalesInvoice($conn, $sales_invoice_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteSalesInvoice($conn, $sales_invoice_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllSalesInvoices($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createSalesInvoice($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
