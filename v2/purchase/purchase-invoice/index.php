<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/invoice_due_date.php'; // BE-RPT-09: jatuh tempo invoice
require_once __DIR__ . '/../../helpers/invoice_void.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/pagination.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/word_export.php';
require_once __DIR__ . '/../../helpers/finance_payment.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/invoice_tax_split.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';
require_once __DIR__ . '/../../helpers/landed_cost.php';
require_once __DIR__ . '/../../helpers/document_state.php';

use PhpOffice\PhpWord\PhpWord;

// BE-TRX-12: total dikembalikan sebagai string desimal (skala MONEY_SCALE), tanpa float.
function calculatePurchaseInvoiceTotal($conn, $purchase_invoice_id) {
    $purchase_invoice_id = mysqli_real_escape_string($conn, $purchase_invoice_id);
    $result = mysqli_query($conn, "SELECT SUM(total) AS total_invoice
            FROM " . APP_SCHEMA . ".purchase_invoice_item WHERE purchase_invoice_id = '$purchase_invoice_id' AND deleted_at IS NULL");
    $total  = $result ? (mysqli_fetch_assoc($result)['total_invoice'] ?? '0') : '0';
    return bcadd((string)$total, '0', MONEY_SCALE);
}

// BE-TRX-14: mata uang PO sumber invoice. Null = tidak diisi (diperlakukan sebagai IDR, sama seperti
// perilaku jurnal sebelumnya). Mengembalikan currency_name (label ISO), bukan currency_code: kode berisi
// id internal (IDR = '604'), jadi tidak bisa dibandingkan dengan 'IDR'.
function getPurchaseInvoiceCurrencyCode($conn, $company_id, $purchase_invoice_id): ?string {
    $row = dbOne($conn, "SELECT cur.currency_name AS currency_code
            FROM " . APP_SCHEMA . ".purchase_invoice pi
            JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            WHERE pi.id = ? AND pi.company_id = ? LIMIT 1", [$purchase_invoice_id, $company_id]);
    return $row && $row['currency_code'] !== null && $row['currency_code'] !== '' ? strtoupper((string)$row['currency_code']) : null;
}

function isForeignCurrencyCode(?string $currency_code): bool {
    return $currency_code !== null && $currency_code !== 'IDR';
}

// Pengakuan hutang saat PI di-approve. BE-TRX-21 (PPN & selisih harga):
//   Dr Beban pembelian      = harga sesuai PO (qty x harga PO)
//   Dr/Cr Selisih harga     = selisih antara harga faktur dan harga PO (Cr kalau faktur lebih murah)
//   Dr PPN Masukan          = PPN dari faktur
//   Cr Hutang usaha         = total faktur (termasuk PPN)
// Item yang tidak ada di PO diakui penuh ke beban tanpa selisih. Akun PPN Masukan dan Selisih harga
// dibuat otomatis kalau belum ada di chart perusahaan.
//
// Nilai dihitung dalam mata uang faktur lalu dikonversi ke IDR per komponen, sehingga jurnal selalu
// seimbang. $kurs adalah kurs yang tersimpan di faktur (NULL/1 untuk IDR).
// $transaction_date harus tanggal dokumen (invoice_date), bukan tanggal approval (BE-TRX-13).
function postPurchaseInvoiceRecognition($conn, $company_id, $purchase_invoice_id, $kurs, $transaction_date, $username) {
    $splits = purchaseInvoiceItemSplits($conn, $company_id, $purchase_invoice_id);
    $sum = function (string $key) use ($splits): string {
        $total = bcadd('0', '0', MONEY_SCALE);
        foreach ($splits as $split) {
            $total = bcadd($total, (string)$split[$key], MONEY_SCALE);
        }
        return $total;
    };
    $gross_valas = $sum('gross');
    if (bccomp($gross_valas, '0', MONEY_SCALE) <= 0) return;

    $rate = ($kurs !== null && bccomp((string)$kurs, '0', 6) > 0) ? bcadd((string)$kurs, '0', 6) : '1.000000';
    // Nilai barang sesuai harga PO, dipisah: item yang cocok PO (sudah dicatat saat PR di-approve sebagai
    // persediaan lewat GRNI) dan item di luar PO (belum pernah dicatat, langsung ke persediaan/beban).
    $matched_v   = bcadd('0', '0', MONEY_SCALE);
    $unmatched_v = bcadd('0', '0', MONEY_SCALE);
    foreach ($splits as $split) {
        if ($split['po_matched']) {
            $matched_v = bcadd($matched_v, (string)$split['po_net'], MONEY_SCALE);
        } else {
            $unmatched_v = bcadd($unmatched_v, (string)$split['po_net'], MONEY_SCALE);
        }
    }
    $matched_idr   = roundMoneyHalfUp(bcmul($matched_v, $rate, 6), MONEY_SCALE);
    $unmatched_idr = roundMoneyHalfUp(bcmul($unmatched_v, $rate, 6), MONEY_SCALE);
    $expense_idr   = bcadd($matched_idr, $unmatched_idr, MONEY_SCALE);
    $variance_idr = roundMoneyHalfUp(bcmul($sum('variance'), $rate, 6), MONEY_SCALE);
    $ppn_idr      = roundMoneyHalfUp(bcmul($sum('vat'), $rate, 6), MONEY_SCALE);
    $gross_idr    = bcadd(bcadd($expense_idr, $variance_idr, MONEY_SCALE), $ppn_idr, MONEY_SCALE);

    $payable_account = getDefaultAccountCode($conn, $company_id, 'is_default_payable');
    $expense_account = getDefaultAccountCode($conn, $company_id, 'is_default_purchase_expense');
    if (!$expense_account || !$payable_account) {
        throw new RuntimeException('Default account belum diatur: is_default_purchase_expense / is_default_payable');
    }

    $lines = [];
    if (isInventoryCostingEnabled($conn, $company_id)) {
        // Model persediaan: pelunasan GRNI untuk yang cocok PO, sisanya ke persediaan.
        if (bccomp($matched_idr, '0', MONEY_SCALE) !== 0) {
            $grni = ensureAccountByRole($conn, $company_id, 'grni', $username);
            $lines[] = journalDebitLine($conn, $company_id, $grni['id'], $matched_idr);
        }
        if (bccomp($unmatched_idr, '0', MONEY_SCALE) !== 0) {
            $inventory = ensureAccountByRole($conn, $company_id, 'inventory', $username);
            $lines[] = journalDebitLine($conn, $company_id, $inventory['id'], $unmatched_idr);
        }
    } else {
        $lines[] = journalDebitLine($conn, $company_id, $expense_account['id'], $expense_idr);
    }
    if (bccomp($variance_idr, '0', MONEY_SCALE) !== 0) {
        $variance_account = ensureAccountByRole($conn, $company_id, 'purchase_price_variance', $username);
        $lines[] = journalDebitLine($conn, $company_id, $variance_account['id'], $variance_idr);
    }
    if (bccomp($ppn_idr, '0', MONEY_SCALE) !== 0) {
        $ppn_input = ensureAccountByRole($conn, $company_id, 'ppn_input', $username);
        $lines[] = journalDebitLine($conn, $company_id, $ppn_input['id'], $ppn_idr);
    }
    $lines[] = journalDebitLine($conn, $company_id, $payable_account['id'], bcmul($gross_idr, '-1', MONEY_SCALE));

    $memo = bccomp($rate, '1.000000', 6) !== 0
        ? "Pengakuan hutang - purchase_invoice $purchase_invoice_id (valas $gross_valas @ kurs $rate)"
        : "Pengakuan hutang - purchase_invoice $purchase_invoice_id";

    postGeneralJournalEntry($conn, $company_id, substr($transaction_date, 0, 10), $memo,
        'purchase_invoice', $purchase_invoice_id, $lines, $username);
}

function getAllPurchaseInvoices($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "pi.company_id = '$company_id' AND pi.deleted_at IS NULL";
    if ($search) {
        $where .= " AND pi.invoice_display_number LIKE '$search%' ESCAPE '\\\\'";
    }
    if (isset($params['supplier_id']) && trim($params['supplier_id']) !== '') {
        $supplier_id = mysqli_real_escape_string($conn, $params['supplier_id']);
        $where .= " AND pi.supplier_id = '$supplier_id'";
    }
    if (isset($params['status_id']) && trim($params['status_id']) !== '') {
        $status_id = mysqli_real_escape_string($conn, $params['status_id']);
        $where .= " AND pi.status_id = '$status_id'";
    }
    if (isset($params['date_from']) && trim($params['date_from']) !== '') {
        $date_from = mysqli_real_escape_string($conn, $params['date_from']);
        $where .= " AND pi.invoice_date >= '$date_from'";
    }
    if (isset($params['date_to']) && trim($params['date_to']) !== '') {
        $date_to = mysqli_real_escape_string($conn, $params['date_to']);
        $where .= " AND pi.invoice_date <= '$date_to'";
    }

    $from = APP_SCHEMA . ".purchase_invoice pi
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pi.supplier_id AND s.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = pi.term_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pi.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pi.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pi.approved_by";

    // FE-68: status PO ikut di daftar agar FE tidak mengambil PO satu per satu.
    $result       = mysqli_query($conn, "SELECT pi.*, po.po_display_number, po.status_id AS po_status_id, s.supplier_name, pt.term_name, ps.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE $where ORDER BY pi.created_at DESC " . sqlLimitClause($paging));
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".purchase_invoice pi WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Purchase invoices found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => buildPagination($paging, $total),
        ]);
    } else {
        jsonResponse(200, 'Purchase invoices found', [
            'data'       => [],
            'pagination' => buildPagination($paging, $total),
        ]);
    }
}

function createPurchaseInvoice($conn, $input, $username, $company_id) {
    $required = ['invoice_display_number', 'purchase_order_id', 'supplier_id', 'invoice_date', 'ship_date', 'items'];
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
        // BE-71: baris PO yang dipetakan harus milik PO faktur ini.
        documentPurchaseOrderItemLink($conn, $company_id, (string)($input['purchase_order_id'] ?? ''), $item['purchase_order_item_id'] ?? null);
    }

    $invoice_display_number = trim(mysqli_real_escape_string($conn, $input['invoice_display_number']));
    $purchase_order_id       = mysqli_real_escape_string($conn, $input['purchase_order_id']);
    $supplier_id             = mysqli_real_escape_string($conn, $input['supplier_id']);
    // BE-TRX-15: supplier harus milik company ini.
    if (!isTenantRefValid($conn, 'supplier', $input['supplier_id'], $company_id)) {
        jsonResponse(404, 'Supplier not found');
        return;
    }
    // BE-TRX-21: draft tidak boleh dibuat dengan tanggal di periode yang sudah ditutup.
    assertAccountingPeriodOpen($conn, $company_id, sqlDate($input['invoice_date'], 'invoice_date'));
    $invoice_date            = mysqli_real_escape_string($conn, sqlDate($input['invoice_date'], 'invoice_date'));
    $ship_date               = mysqli_real_escape_string($conn, sqlDate($input['ship_date'], 'ship_date'));

    $po_check = mysqli_query($conn, "SELECT po_display_number FROM " . APP_SCHEMA . ".purchase_order WHERE id = '$purchase_order_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($po_check) === 0) {
        jsonResponse(404, 'Purchase order not found');
        return;
    }
    $po_display_number = mysqli_fetch_assoc($po_check)['po_display_number'];

    $dup = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".purchase_invoice WHERE company_id = '$company_id' AND supplier_id = '$supplier_id' AND invoice_display_number = '$invoice_display_number' AND deleted_at IS NULL LIMIT 1");
    if (mysqli_num_rows($dup) > 0) {
        jsonResponse(409, 'Purchase invoice already exists');
        return;
    }

    $status_id = getPurchaseStatusIdByName($conn, 'Draft');
    if (!$status_id) {
        jsonResponse(500, 'Default purchase status "Draft" is not configured');
        return;
    }

    $tax_invoice_number_sql = isset($input['tax_invoice_number']) && trim($input['tax_invoice_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['tax_invoice_number']) . "'" : 'NULL';
    $term_id_sql            =isset($input['term_id']) && trim($input['term_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['term_id']) . "'" : 'NULL';

    // BE-TRX-14: invoice valas wajib punya kurs, supaya jurnal IDR dan saldo hutang bisa dihitung.
    $po_currency = dbOne($conn, "SELECT cur.currency_name AS currency_code FROM " . APP_SCHEMA . ".purchase_order po
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            WHERE po.id = ? AND po.company_id = ? LIMIT 1", [$input['purchase_order_id'], $company_id]);
    $po_currency_code = $po_currency && $po_currency['currency_code'] !== null ? strtoupper((string)$po_currency['currency_code']) : null;
    $kurs_sql         = fxKursSqlForCurrency($po_currency_code, $input['kurs'] ?? null); // BE-28: IDR selalu 1
    if (isForeignCurrencyCode($po_currency_code) && $kurs_sql === 'NULL') {
        jsonResponse(400, "kurs is required for a purchase invoice in $po_currency_code");
        return;
    }

    $purchase_invoice_id = generateUUID();
    $now                 = date('Y-m-d H:i:s');

    $conn->begin_transaction();
    try {
        $sql = "INSERT INTO " . APP_SCHEMA . ".purchase_invoice
                (id, company_id, invoice_display_number, purchase_order_id, supplier_id, invoice_date, ship_date,
                 tax_invoice_number, kurs, term_id, status_id, created_by, created_at)
                VALUES ('$purchase_invoice_id', '$company_id', '$invoice_display_number', '$purchase_order_id', '$supplier_id', '$invoice_date', '$ship_date',
                        $tax_invoice_number_sql, $kurs_sql, $term_id_sql, '$status_id', '$username', '$now')";

        if (!mysqli_query($conn, $sql)) {
            throw new Exception(mysqli_error($conn));
        }
        refreshPurchaseInvoiceDueDate($conn, $purchase_invoice_id, $company_id); // BE-RPT-09: jatuh tempo disimpan saat dibuat

        foreach ($input['items'] as $item) {
            $item_id        = generateUUID();
            $product_name   = mysqli_real_escape_string($conn, $item['product_name']);
            $quantity       = sqlPositiveDecimal($item['quantity'], 'quantity');
            $packaging_size = sqlDecimal($item['packaging_size'], 'packaging_size');
            $unit_price     = sqlDecimal($item['unit_price'], 'unit_price', false);
            // FE-PAGE-02: vat/total dihitung server dari ppn_type PO induk. Nilai vat/total dari client diabaikan.
            $line_amounts = purchaseLineAmounts($conn, purchaseOrderPpnTypeIdForDoc($conn, 'purchase_order', $input['purchase_order_id'], $company_id), $quantity, $unit_price);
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

            // BE-71: baris PO yang dipetakan (sudah divalidasi di atas). NULL = pencocokan lewat nama.
            $po_item_link = documentPurchaseOrderItemLink($conn, $company_id, (string)$input['purchase_order_id'], $item['purchase_order_item_id'] ?? null);
            $po_item_sql  = $po_item_link !== null ? "'" . mysqli_real_escape_string($conn, $po_item_link) . "'" : 'NULL';

            $item_sql = "INSERT INTO " . APP_SCHEMA . ".purchase_invoice_item
                         (id, purchase_invoice_id, product_name, product_id, purchase_order_item_id, quantity, packaging_size, unit_price, vat, total, created_by, created_at)
                         VALUES ('$item_id', '$purchase_invoice_id', '$product_name', $product_id_sql, $po_item_sql, $quantity, $packaging_size, $unit_price, $vat, $total, '$username', '$now')";

            if (!mysqli_query($conn, $item_sql)) {
                throw new Exception(mysqli_error($conn));
            }
        }

        // BE-TRX-16: PO harus Approved, supplier sama, dan qty tidak melebihi sisa PO.
        assertDocumentLinks($conn, $company_id, 'purchase_invoice', $purchase_invoice_id);

        insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'created', $username);

        $conn->commit();

        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'purchase_invoice',
            'source_document_id' => $purchase_invoice_id,
            'title'              => 'Purchase Invoice Menunggu Approval',
            'body'               => "Dokumen Purchase Invoice *$invoice_display_number* (PO *$po_display_number*) membutuhkan persetujuan Bapak/Ibu. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => resolveApprovalRecipients($conn, $company_id, 'purchase_invoice'),
        ]);

        jsonResponse(201, 'Purchase invoice created successfully', ['purchase_invoice_id' => $purchase_invoice_id]);
    } catch (BusinessRuleException $e) {
        $conn->rollback();
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
    } catch (Exception $e) {
        $conn->rollback();
        jsonResponse(500, 'Failed to create purchase invoice', safeErrorResponse($e));
    }
}

function getDetailPurchaseInvoice($conn, $purchase_invoice_id, $company_id) {
    $purchase_invoice_id = mysqli_real_escape_string($conn, $purchase_invoice_id);

    $from   = APP_SCHEMA . ".purchase_invoice pi
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pi.supplier_id AND s.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = pi.term_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pi.status_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pi.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pi.approved_by";
    $result = mysqli_query($conn, "SELECT pi.*, po.po_display_number, s.supplier_name, pt.term_name, ps.status_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by
            FROM $from WHERE pi.id = '$purchase_invoice_id' AND pi.company_id = '$company_id' AND pi.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase invoice not found');
        return;
    }

    $purchase_invoice = mysqli_fetch_assoc($result);

    $items_from   = APP_SCHEMA . ".purchase_invoice_item pii
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pii.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = pii.updated_by";
    $items_result = mysqli_query($conn, "SELECT pii.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by
            FROM $items_from WHERE pii.purchase_invoice_id = '$purchase_invoice_id' AND pii.deleted_at IS NULL ORDER BY pii.created_at ASC");
    $purchase_invoice['items'] = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'Purchase invoice found', $purchase_invoice);
}

function updatePurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id) {
    $updates = [];

    // BE-TRX-15: supplier baru harus milik company ini.
    if (isset($input['supplier_id']) && !isTenantRefValid($conn, 'supplier', $input['supplier_id'], $company_id)) {
        jsonResponse(404, 'Supplier not found');
        return;
    }

    $string_fields = ['invoice_display_number', 'supplier_id', 'tax_invoice_number', 'term_id'];
    foreach ($string_fields as $field) {
        if (isset($input[$field])) {
            $val = trim(mysqli_real_escape_string($conn, $input[$field]));
            if ($val === '') { jsonResponse(400, "$field cannot be empty"); return; }
            $updates[] = "$field = '$val'";
        }
    }

    $date_fields = ['invoice_date', 'ship_date'];
    foreach ($date_fields as $field) {
        if (isset($input[$field])) {
            $val = mysqli_real_escape_string($conn, sqlDate($input[$field], $field));
            $updates[] = "$field = '$val'";
        }
    }

    if (isset($input['kurs']) && $input['kurs'] !== '') {
        // BE-28: kurs dipaksa 1 untuk IDR lewat satu helper (fxKursSqlForCurrency).
        $updates[] = "kurs = " . fxKursSqlForCurrency(getPurchaseInvoiceCurrencyCode($conn, $company_id, $purchase_invoice_id), $input['kurs']);
    }

    if (empty($updates)) {
        jsonResponse(400, 'No fields provided for update');
        return;
    }

    $now = date('Y-m-d H:i:s');
    $updates[] = "updated_by = '" . mysqli_real_escape_string($conn, $username) . "'";
    $updates[] = "updated_at = '$now'";

    // BE-TRX-20: field bernilai dicatat before/after di audit log.
    $audit_fields = ['invoice_display_number', 'supplier_id', 'tax_invoice_number', 'term_id', 'invoice_date', 'ship_date', 'kurs'];

    // BE-TRX-21: tanggal lama dan tanggal baru harus sama-sama di periode terbuka.
    $current_pi = dbOne($conn, "SELECT invoice_date FROM " . APP_SCHEMA . ".purchase_invoice
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$purchase_invoice_id, $company_id]);
    if ($current_pi) {
        assertAccountingPeriodOpen($conn, $company_id, substr((string)$current_pi['invoice_date'], 0, 10));
    }
    if (isset($input['invoice_date'])) {
        assertAccountingPeriodOpen($conn, $company_id, sqlDate($input['invoice_date'], 'invoice_date'));
    }

    withDocumentLock($conn, APP_SCHEMA . '.purchase_invoice', APP_SCHEMA . '.purchase_status', $purchase_invoice_id, $company_id, ['Draft'], 'Purchase invoice', 'update',
        function () use ($conn, $purchase_invoice_id, $company_id, $username, $updates, $audit_fields) {
            $id_sql  = mysqli_real_escape_string($conn, $purchase_invoice_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            $before  = readAuditFields($conn, 'purchase_invoice', $purchase_invoice_id, $company_id, $audit_fields);

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice SET " . implode(', ', $updates) . " WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            refreshPurchaseInvoiceDueDate($conn, $purchase_invoice_id, $company_id); // BE-RPT-09: tanggal/supplier berubah = jatuh tempo dihitung ulang
            // BE-TRX-16: supplier baru harus sama dengan PO, dan qty tetap dalam sisa PO.
            assertDocumentLinks($conn, $company_id, 'purchase_invoice', $purchase_invoice_id);

            $after   = readAuditFields($conn, 'purchase_invoice', $purchase_invoice_id, $company_id, $audit_fields);
            $changes = auditFieldDiff($before, $after);
            insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'updated', $username, null, $changes);
            return ['code' => 200, 'message' => 'Purchase invoice updated successfully'];
        });
}

function deletePurchaseInvoice($conn, $purchase_invoice_id, $username, $company_id) {
    withDocumentLock($conn, APP_SCHEMA . '.purchase_invoice', APP_SCHEMA . '.purchase_status', $purchase_invoice_id, $company_id, ['Draft', 'Rejected'], 'Purchase invoice', 'delete',
        function () use ($conn, $purchase_invoice_id, $company_id, $username) {
            $id_sql   = mysqli_real_escape_string($conn, $purchase_invoice_id);
            $cid_sql  = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now      = date('Y-m-d H:i:s');

            mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice_item
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE purchase_invoice_id = '$id_sql' AND deleted_at IS NULL");

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice
                SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now'
                WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Purchase invoice deleted successfully'];
        });
}

function approvePurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_invoice',
        'status_table' => 'purchase_status',
        'status_word'  => 'Purchase',
        'label'        => 'Purchase invoice',
        'action'       => 'approve',
        'allowed'      => ['Draft'],
        'target'       => 'Approved',
        'stamp'        => 'approved',
        'success'      => 'Purchase invoice approved successfully',
        'pre'          => function (array &$ctx) use ($conn, $company_id, $purchase_invoice_id) {
            // BE-TRX-16: cek ulang saat approve (PO masih Approved, qty masih dalam sisa PO).
            assertDocumentLinks($conn, $company_id, 'purchase_invoice', $purchase_invoice_id);

            $pi = mysqli_fetch_assoc(mysqli_query($conn, "SELECT invoice_display_number, supplier_id, created_by, kurs, invoice_date
                FROM " . APP_SCHEMA . ".purchase_invoice WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1"));
            $ctx['doc'] = $pi ?: [];

            // BE-TRX-13: jurnal harus terbentuk. Kalau akun default belum diatur, approval ditolak (422)
            // dan tidak meninggalkan dokumen approved tanpa jurnal.
            $missing_accounts = findMissingDefaultAccounts($conn, $company_id, ['is_default_purchase_expense', 'is_default_payable']);
            if (!empty($missing_accounts)) {
                return ['code' => 422, 'message' => 'Configure default AP and purchase-expense accounts first (' . implode(', ', $missing_accounts) . ')'];
            }

            // BE-TRX-14: PO valas wajib punya kurs sebelum approval.
            $currency_code = getPurchaseInvoiceCurrencyCode($conn, $company_id, $purchase_invoice_id);
            if (isForeignCurrencyCode($currency_code) && (($pi['kurs'] ?? null) === null || bccomp((string)$pi['kurs'], '0', 6) <= 0)) {
                return ['code' => 422, 'message' => "Kurs wajib diisi untuk invoice $currency_code sebelum approve"];
            }

            // BE-TRX-21 (selisih harga): harga faktur tidak boleh melebihi toleransi dari harga PO.
            $over = purchasePriceToleranceViolations(purchaseInvoiceItemSplits($conn, $company_id, $purchase_invoice_id));
            if (!empty($over)) {
                return ['code' => 409, 'message' => 'Harga faktur melebihi toleransi ' . PURCHASE_PRICE_TOLERANCE_PERCENT . '% dari harga PO untuk: '
                    . implode(', ', $over) . '. Minta supplier merevisi faktur, atau perbaiki harga PO lewat revisi PO'];
            }
            return null;
        },
        'post'         => function (array $ctx) use ($conn, $purchase_invoice_id, $company_id, $username) {
            $pi = $ctx['doc'];
            $total_invoice = calculatePurchaseInvoiceTotal($conn, $purchase_invoice_id);
            seedFinancePaymentBaseline($conn, $company_id, $pi['invoice_display_number'], $total_invoice, null, $pi['supplier_id'], $username);
            postPurchaseInvoiceRecognition($conn, $company_id, $purchase_invoice_id, $pi['kurs'] ?? null, $pi['invoice_date'], $username);
        },
        'after'        => function (array $ctx) use ($conn, $purchase_invoice_id, $company_id, $username, $notes) {
            $pi = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'approved', $username, $notes);
            invalidateApprovalTokens($conn, 'purchase_invoice', $purchase_invoice_id);

            $approver_name = resolveDisplayName($conn, $username);
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'purchase_invoice',
                'source_document_id' => $purchase_invoice_id,
                'title'              => 'Purchase Invoice Disetujui',
                'body'               => "Dokumen Purchase Invoice *{$pi['invoice_display_number']}* telah *disetujui* oleh $approver_name.",
                'created_by'         => $username,
                'recipients'         => [$pi['created_by']],
            ]);
        },
    ], $purchase_invoice_id, $company_id, $username, $notes);
}

function rejectPurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_invoice',
        'status_table' => 'purchase_status',
        'status_word'  => 'Purchase',
        'label'        => 'Purchase invoice',
        'action'       => 'reject',
        'allowed'      => ['Draft'],
        'target'       => 'Rejected',
        'stamp'        => null,
        'success'      => 'Purchase invoice rejected successfully',
        'pre'          => function (array &$ctx) use ($conn) {
            $ctx['doc'] = mysqli_fetch_assoc(mysqli_query($conn, "SELECT invoice_display_number, created_by FROM " . APP_SCHEMA . ".purchase_invoice WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}' LIMIT 1")) ?: [];
            return null;
        },
        'after'        => function (array $ctx) use ($conn, $purchase_invoice_id, $company_id, $username, $notes) {
            $pi = $ctx['doc'];
            insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'rejected', $username, $notes);
            invalidateApprovalTokens($conn, 'purchase_invoice', $purchase_invoice_id);

            $rejector_name = resolveDisplayName($conn, $username);
            $reason_text   = $notes ? " Alasan: $notes." : '';
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_rejected',
                'source_module'      => 'purchase_invoice',
                'source_document_id' => $purchase_invoice_id,
                'title'              => 'Purchase Invoice Ditolak',
                'body'               => "Dokumen Purchase Invoice *{$pi['invoice_display_number']}* *ditolak* oleh $rejector_name.$reason_text",
                'created_by'         => $username,
                'recipients'         => [$pi['created_by']],
            ]);
        },
    ], $purchase_invoice_id, $company_id, $username, $notes);
}

// BE-TRX-21: void = status Voided + jurnal pembalik. Hanya dari Approved, dan ditolak bila sudah ada pembayaran.
function voidPurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id) {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        jsonResponse(400, 'reason wajib diisi untuk membatalkan faktur');
        return;
    }

    withDocumentLock($conn, APP_SCHEMA . '.purchase_invoice', APP_SCHEMA . '.purchase_status', $purchase_invoice_id, $company_id, ['Approved'], 'Purchase invoice', 'void',
        function () use ($conn, $purchase_invoice_id, $company_id, $username, $reason) {
            $status_id = getPurchaseStatusIdByName($conn, 'Voided');
            if (!$status_id) {
                return ['code' => 500, 'message' => 'Purchase status "Voided" is not configured'];
            }

            $pi = dbOne($conn, "SELECT invoice_display_number, supplier_id FROM " . APP_SCHEMA . ".purchase_invoice
                WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$purchase_invoice_id, $company_id]);
            if (!$pi) {
                return ['code' => 404, 'message' => 'Purchase invoice not found'];
            }

            assertNoOpenReturnsForInvoice($conn, 'purchase', $company_id, $purchase_invoice_id);
            assertNoPaymentsForInvoice($conn, $company_id, 'supplier_id', $pi['supplier_id'], $pi['invoice_display_number'], 'Faktur pembelian');

            $now = date('Y-m-d H:i:s');
            dbExec($conn, "UPDATE " . APP_SCHEMA . ".purchase_invoice
                SET status_id = ?, voided_at = ?, voided_by = ?, void_reason = ?, updated_by = ?, updated_at = ?
                WHERE id = ? AND company_id = ?",
                [$status_id, $now, $username, $reason, $username, $now, $purchase_invoice_id, $company_id]);

            removeBaselinePayment($conn, $company_id, 'supplier_id', $pi['supplier_id'], $pi['invoice_display_number'], $username);
            reverseJournalForDocument($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, $username);

            return [
                'code'    => 200,
                'message' => 'Purchase invoice voided successfully',
                'after_commit' => function () use ($conn, $purchase_invoice_id, $company_id, $username, $reason) {
                    insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'voided', $username, $reason);
                },
            ];
        }, $username);
}

function revisePurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id) {
    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    transitionDocumentStatus($conn, [
        'table'        => 'purchase_invoice',
        'status_table' => 'purchase_status',
        'status_word'  => 'Default purchase',
        'label'        => 'Purchase invoice',
        'action'       => 'revise',
        'allowed'      => ['Rejected'],
        'target'       => 'Draft',
        'stamp'        => null,
        'success'      => 'Purchase invoice revised successfully',
        'after'        => function (array $ctx) use ($conn, $purchase_invoice_id, $company_id, $username, $notes) {
            insertAuditLog($conn, $company_id, 'purchase_invoice', $purchase_invoice_id, 'revised', $username, $notes);
        },
    ], $purchase_invoice_id, $company_id, $username, $notes);
}

function exportPurchaseInvoice($conn, $purchase_invoice_id, $company_id) {
    $purchase_invoice_id = mysqli_real_escape_string($conn, $purchase_invoice_id);

    $from   = APP_SCHEMA . ".purchase_invoice pi
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = pi.supplier_id AND s.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = pi.term_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = pi.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user au ON au.user_id COLLATE utf8mb4_general_ci = pi.approved_by";
    $result = mysqli_query($conn, "SELECT pi.*, po.po_display_number, s.supplier_name, s.supplier_address, pt.term_name,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by_name,
            CONCAT(au.first_name, ' ', au.last_name) AS approved_by_name
            FROM $from WHERE pi.id = '$purchase_invoice_id' AND pi.company_id = '$company_id' AND pi.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Purchase invoice not found');
        return;
    }
    $purchase_invoice = mysqli_fetch_assoc($result);

    $items_result = mysqli_query($conn, "SELECT product_name, quantity, packaging_size, unit_price, vat, total
            FROM " . APP_SCHEMA . ".purchase_invoice_item
            WHERE purchase_invoice_id = '$purchase_invoice_id' AND deleted_at IS NULL ORDER BY created_at ASC");
    $items = $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [];

    $document = new PhpWord();
    $section  = $document->addSection();

    $section->addText('PURCHASE INVOICE', ['bold' => true, 'size' => 14], ['alignment' => 'center']);
    $section->addTextBreak();

    $info_table = $section->addTable(['cellMargin' => 80]);
    $info_rows = [
        ['No Invoice :', $purchase_invoice['invoice_display_number'] ?? '-', 'PO No :', $purchase_invoice['po_display_number'] ?? '-'],
        ['Tanggal :', formatIndonesianDate($purchase_invoice['invoice_date'] ?? null), 'Supplier :', $purchase_invoice['supplier_name'] ?? '-'],
        ['Tgl Kirim :', formatIndonesianDate($purchase_invoice['ship_date'] ?? null), 'Alamat :', $purchase_invoice['supplier_address'] ?? '-'],
        ['No Faktur Pajak :', $purchase_invoice['tax_invoice_number'] ?? '-', 'Termin :', $purchase_invoice['term_name'] ?? '-'],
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
        $item_table->addCell(1300, $border_style)->addText(number_format((float)$item['quantity'], 0), [], ['alignment' => 'center']);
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
    $footer_table->addCell(4500)->addText('(' . ($purchase_invoice['created_by_name'] ?? '-') . ')');
    $footer_table->addCell(4500)->addText('(' . ($purchase_invoice['approved_by_name'] ?? '-') . ')');

    streamDocx($document, 'PurchaseInvoice-' . sanitizeFilename($purchase_invoice['invoice_display_number']) . '.docx');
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
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice', $method); // R2-BE-24

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$purchase_invoice_id = !empty(route_action()) ? route_action() : null;
$sub_action           = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($purchase_invoice_id && $sub_action === 'items') {
        require __DIR__ . '/items.php';

    } elseif ($purchase_invoice_id && $sub_action === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportPurchaseInvoice($conn, $purchase_invoice_id, $company_id);

    } elseif ($purchase_invoice_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice.approve')) {
                    jsonResponse(403, 'You do not have permission to approve purchase invoices');
                }
                approvePurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice.approve')) {
                    jsonResponse(403, 'You do not have permission to reject purchase invoices');
                }
                rejectPurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id);
                break;
            case 'revision':
                // FE-PAGE-10 (opsi b): revisi atomik header + item + status dalam satu transaksi.
                if ($method !== 'PUT') { methodNotAllowed(['PUT']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice.revise')) {
                    jsonResponse(403, 'You do not have permission to revise purchase invoices');
                }
                require_once __DIR__ . '/revision.php';
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                revisePurchaseInvoiceWithItems($conn, $purchase_invoice_id, $input, $username, $company_id);
                break;
            case 'revise':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice.revise')) {
                    jsonResponse(403, 'You do not have permission to revise purchase invoices');
                }
                revisePurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id);
                break;
            case 'void':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                if (!userHasPermission($conn, $authUser['app_role_id'] ?? null, 'purchase_invoice.approve')) {
                    jsonResponse(403, 'You do not have permission to void purchase invoices');
                }
                voidPurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($purchase_invoice_id) {
        switch ($method) {
            case 'GET':
                getDetailPurchaseInvoice($conn, $purchase_invoice_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updatePurchaseInvoice($conn, $purchase_invoice_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deletePurchaseInvoice($conn, $purchase_invoice_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllPurchaseInvoices($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createPurchaseInvoice($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
