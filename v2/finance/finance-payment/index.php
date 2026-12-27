<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/dual_approval.php';
require_once __DIR__ . '/../../helpers/notification.php';
require_once __DIR__ . '/../../helpers/approval_step_up.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/document_state.php';
require_once __DIR__ . '/../../helpers/finance_payment.php';
require_once __DIR__ . '/../../helpers/finance_payment_settlement.php'; // R2-BE-96: baris jurnal pelunasan (murni)
require_once __DIR__ . '/../../helpers/tax_accounts.php'; // akun Potongan Penjualan untuk diskon pelanggan
require_once __DIR__ . '/../../helpers/customer_advance.php'; // R2-BE-96: uang muka pelanggan
require_once __DIR__ . '/../../helpers/finance_invoice_match.php'; // BE-09: faktur dicocokkan per pihak
require_once __DIR__ . '/../../helpers/finance_void.php'; // BE-33: pembatalan pembayaran
require_once __DIR__ . '/../../helpers/cash_balance_snapshot.php'; // R2-BE-94: snapshot saldo kas per bulan
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

function getAllFinancePayments($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);

    $where = "fp.company_id = '$company_id' AND fp.deleted_at IS NULL";
    if ($search !== '') {
        // FE-PAGE-06: pencarian juga mencocokkan nama partner (customer/supplier), seperti pencarian di sisi klien sebelumnya.
        $where .= " AND (fp.invoice_number LIKE '$search%' OR c.customer_name LIKE '%$search%' OR s.supplier_name LIKE '%$search%')";
    }
    // FE-PAGE-06: partner=supplier (pembayaran ke supplier) atau partner=customer (penerimaan dari customer).
    $partner = isset($params['partner']) ? (string)$params['partner'] : '';
    if ($partner === 'supplier') {
        $where .= " AND fp.supplier_id IS NOT NULL";
    } elseif ($partner === 'customer') {
        $where .= " AND fp.customer_id IS NOT NULL";
    }
    // Baris baseline (tagihan yang dibuat saat invoice di-approve) tidak punya payment_date dan bukan pembayaran.
    $where .= " AND fp.payment_date IS NOT NULL";
    if (isset($params['customer_id']) && trim($params['customer_id']) !== '') {
        $customer_id = mysqli_real_escape_string($conn, $params['customer_id']);
        $where .= " AND fp.customer_id = '$customer_id'";
    }
    if (isset($params['supplier_id']) && trim($params['supplier_id']) !== '') {
        $supplier_id = mysqli_real_escape_string($conn, $params['supplier_id']);
        $where .= " AND fp.supplier_id = '$supplier_id'";
    }
    if (isset($params['transaction_status']) && trim($params['transaction_status']) !== '') {
        $transaction_status = mysqli_real_escape_string($conn, $params['transaction_status']);
        // pending_approval: still waiting for the Owner / Treasury signatures (the approval inbox).
        if ($transaction_status === 'pending_approval') {
            $where .= " AND fp.transaction_status IN ('draft', 'submitted', 'partially_approved')";
        } else {
            $where .= " AND fp.transaction_status = '$transaction_status'";
        }
    }
    // FE-PAGE-06: filter tanggal bayar (YYYY-MM-DD, inklusif). Dikirim FE sebagai string, bukan Date, supaya tidak bergeser zona waktu.
    foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $op) {
        if (isset($params[$param]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$params[$param])) {
            $where .= " AND fp.payment_date $op '" . $params[$param] . "'";
        }
    }

    $from = APP_SCHEMA . ".finance_payment fp
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = fp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = fp.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user ow ON ow.user_id COLLATE utf8mb4_general_ci = fp.approved_by_owner_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user tr ON tr.user_id COLLATE utf8mb4_general_ci = fp.approved_by_treasury_id
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id";

    // FE-PAGE-06: nama partner ikut di list (sebelumnya FE hanya bisa memetakan 10 master pertama).
    $result       = mysqli_query($conn, "SELECT fp.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(ow.first_name, ' ', ow.last_name) AS approved_by_owner,
            CONCAT(tr.first_name, ' ', tr.last_name) AS approved_by_treasury,
            c.customer_name AS customer_name,
            s.supplier_name AS supplier_name,
            COALESCE(c.customer_name, s.supplier_name) AS partner_name,
            " . financePaymentCurrencySelectSql() . "
            FROM $from WHERE $where ORDER BY fp.payment_date DESC, fp.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $from WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'Finance payments found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'Finance payments found', [
            'data'       => [],
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    }
}

// Daftar invoice yang masih punya sisa tagihan. Sisa = tagihan baseline - pembayaran posted
// (paid + diskon). Pembayaran draft, menunggu approval, dan ditolak tidak mengurangi sisa.
function getOutstandingInvoices($conn, $company_id, $params) {
    $supplier_id = isset($params['supplier_id']) ? trim($params['supplier_id']) : '';
    $customer_id = isset($params['customer_id']) ? trim($params['customer_id']) : '';

    if ($supplier_id === '' && $customer_id === '') {
        jsonResponse(400, 'supplier_id or customer_id is required');
        return;
    }
    if ($supplier_id !== '' && $customer_id !== '') {
        jsonResponse(400, 'Provide only one of supplier_id or customer_id');
        return;
    }

    if ($supplier_id !== '') {
        $supplier_id = mysqli_real_escape_string($conn, $supplier_id);
        $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".supplier WHERE id = '$supplier_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($check) === 0) {
            jsonResponse(404, 'Supplier not found');
            return;
        }

        $balance = financeInvoiceBalanceSql('supplier_id', $company_id, $supplier_id);
        $result  = mysqli_query($conn, "SELECT b.invoice_number, pi.invoice_date,
                b.due_amount AS invoice_value, b.paid_amount, b.discount_amount, b.withholding_amount, b.outstanding,
                MAX(pi.purchase_order_id) AS purchase_order_id,
                MAX(pi.kurs) AS kurs,
                MAX(cur.currency_code) AS currency_code,
                MAX(cur.currency_name) AS currency_name,
                MAX(ps.status_name) AS status_name
            FROM ($balance) b
            LEFT JOIN " . APP_SCHEMA . ".purchase_invoice pi ON pi.invoice_display_number = b.invoice_number
                AND pi.company_id = '$company_id' AND pi.supplier_id = '$supplier_id' AND pi.deleted_at IS NULL
            LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pi.status_id
            WHERE b.outstanding > 0
            GROUP BY b.invoice_number, b.due_amount, b.paid_amount, b.discount_amount, b.withholding_amount, b.outstanding, pi.invoice_date
            ORDER BY pi.invoice_date ASC");
    } else {
        $customer_id = mysqli_real_escape_string($conn, $customer_id);
        $check = mysqli_query($conn, "SELECT 1 FROM " . APP_SCHEMA . ".customer WHERE id = '$customer_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        if (mysqli_num_rows($check) === 0) {
            jsonResponse(404, 'Customer not found');
            return;
        }

        $balance = financeInvoiceBalanceSql('customer_id', $company_id, $customer_id);
        $result  = mysqli_query($conn, "SELECT b.invoice_number, si.invoice_date,
                b.due_amount AS invoice_value, b.paid_amount, b.discount_amount, b.withholding_amount, b.outstanding,
                MAX(si.kurs) AS kurs,
                MAX(cur.currency_code) AS currency_code,
                MAX(cur.currency_name) AS currency_name,
                MAX(ss.status_name) AS status_name
            FROM ($balance) b
            LEFT JOIN " . APP_SCHEMA . ".sales_invoice si ON si.invoice_display_number = b.invoice_number
                AND si.company_id = '$company_id' AND si.customer_id = '$customer_id' AND si.deleted_at IS NULL
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = si.currency_id
            LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = si.status_id
            WHERE b.outstanding > 0
            GROUP BY b.invoice_number, b.due_amount, b.paid_amount, b.discount_amount, b.withholding_amount, b.outstanding, si.invoice_date
            ORDER BY si.invoice_date ASC");
    }

    $invoices = $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
    foreach ($invoices as &$invoice) {
        $invoice['invoice_value']    = (float)$invoice['invoice_value'];
        $invoice['paid_amount']      = (float)$invoice['paid_amount'];
        $invoice['discount_amount']  = (float)$invoice['discount_amount'];
        $invoice['withholding_amount'] = (float)$invoice['withholding_amount'];
        $invoice['outstanding']      = (float)$invoice['outstanding'];
        if (array_key_exists('kurs', $invoice)) {
            $invoice['kurs'] = isset($invoice['kurs']) ? (float)$invoice['kurs'] : null;
        }
    }
    unset($invoice);

    // An invoice with a payment still waiting for approval (draft / submitted / partially_approved) is
    // not offered for payment: the backend would reject it as "sisa tagihan 0". It is listed separately
    // in pending_approval so the screen can say why it is missing.
    $party_column = $supplier_id !== '' ? 'supplier_id' : 'customer_id';
    $party_value  = $supplier_id !== '' ? $supplier_id : $customer_id;
    $pending      = [];
    $pending_result = mysqli_query($conn, "SELECT invoice_number,
            SUM(" . FINANCE_PAYMENT_SETTLEMENT_ROW_SQL . ") AS pending_amount
        FROM " . APP_SCHEMA . ".finance_payment
        WHERE company_id = '$company_id' AND $party_column = '$party_value' AND payment_date IS NOT NULL
          AND transaction_status IN ('draft', 'submitted', 'partially_approved') AND deleted_at IS NULL
        GROUP BY invoice_number");
    if ($pending_result) {
        foreach (mysqli_fetch_all($pending_result, MYSQLI_ASSOC) as $row) {
            $pending[$row['invoice_number']] = (float)$row['pending_amount'];
        }
    }

    $data             = [];
    $pending_approval = [];
    foreach ($invoices as $invoice) {
        if (array_key_exists($invoice['invoice_number'], $pending)) {
            $pending_approval[] = [
                'invoice_number' => $invoice['invoice_number'],
                'pending_amount' => $pending[$invoice['invoice_number']],
            ];
        } else {
            $data[] = $invoice;
        }
    }

    jsonResponse(200, 'Outstanding invoices found', ['data' => $data, 'pending_approval' => $pending_approval]);
}

function exportFinancePayments($conn, $company_id, $params) {
    $type = in_array($params['type'] ?? 'penerimaan', ['penerimaan', 'pembayaran'], true) ? $params['type'] : null;
    if (!$type) {
        jsonResponse(400, 'type must be penerimaan or pembayaran');
        return;
    }

    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $where = "fp.company_id = '$company_id' AND fp.deleted_at IS NULL
              AND fp.payment_date BETWEEN '$date_from' AND '$date_to'
              AND fp." . ($type === 'penerimaan' ? 'customer_id' : 'supplier_id') . " IS NOT NULL";

    // FE-46: ekspor memakai pencarian yang sama dengan daftar di layar (cocok dengan klausa di list).
    $search = isset($params['search']) ? mysqli_real_escape_string($conn, $params['search']) : '';
    $search = str_replace(['%', '_'], ['\%', '\_'], $search);
    if ($search !== '') {
        $where .= " AND (fp.invoice_number LIKE '$search%' OR c.customer_name LIKE '%$search%' OR s.supplier_name LIKE '%$search%')";
    }

    if (isset($params['transaction_status']) && trim($params['transaction_status']) !== '') {
        $transaction_status = mysqli_real_escape_string($conn, $params['transaction_status']);
        // pending_approval: still waiting for the Owner / Treasury signatures (the approval inbox).
        if ($transaction_status === 'pending_approval') {
            $where .= " AND fp.transaction_status IN ('draft', 'submitted', 'partially_approved')";
        } else {
            $where .= " AND fp.transaction_status = '$transaction_status'";
        }
    }

    $from = APP_SCHEMA . ".finance_payment fp
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
            LEFT JOIN " . APP_SCHEMA . ".bank_account ba ON ba.id = fp.bank_account_id";

    $result = mysqli_query($conn, "SELECT fp.payment_date, fp.invoice_number, fp.form_number, fp.paid_amount, fp.due_amount,
            fp.transaction_status, fp.cheque_number, fp.memo, fp.customer_id, fp.supplier_id,
            COALESCE(c.customer_name, s.supplier_name) AS partner_name, ba.bank_name
        FROM $from WHERE $where ORDER BY fp.payment_date ASC, fp.created_at ASC");
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);

    $title = $type === 'penerimaan' ? 'LAPORAN PENERIMAAN' : 'LAPORAN PEMBAYARAN';
    $partner_label = $type === 'penerimaan' ? 'Customer' : 'Supplier';

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', $title);
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:J1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:J2');

    $headers = ['No', 'Tanggal', 'No Invoice', 'No Form', $partner_label, 'Bank', 'No Cek', 'Jumlah Dibayar', 'Status', 'Mata Uang'];
    $sheet->fromArray($headers, null, 'A4');
    $sheet->getStyle('A4:J4')->getFont()->setBold(true);
    $sheet->getStyle('A4:J4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A4:J4')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row    = 5;
    $no     = 1;
    // BE-84: jumlah dipisah per mata uang invoice (jumlah pembayaran dalam mata uang invoice), dan hanya
    // pembayaran berstatus posted. Draft, menunggu approval, ditolak, dan dibatalkan tidak ikut.
    $totals = [];
    foreach ($rows as $item) {
        $paid_amount = sqlDecimal($item['paid_amount'], 'paid_amount');
        $currency    = strtoupper((string)(financePaymentInvoiceCurrency($conn, $company_id, (string)$item['invoice_number'], !empty($item['supplier_id'])) ?? 'IDR'));
        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['payment_date']);
        $sheet->setCellValue("C$row", $item['invoice_number']);
        $sheet->setCellValue("D$row", $item['form_number'] ?? '-');
        $sheet->setCellValue("E$row", $item['partner_name'] ?? '-');
        $sheet->setCellValue("F$row", $item['bank_name'] ?? '-');
        $sheet->setCellValue("G$row", $item['cheque_number'] ?? '-');
        setNumericCell($sheet, "H$row", $paid_amount, 2);
        $sheet->setCellValue("I$row", $item['transaction_status']);
        $sheet->setCellValue("J$row", $currency);
        $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        if ($item['transaction_status'] === 'posted') {
            $totals[$currency] = bcadd($totals[$currency] ?? '0', $paid_amount, 2);
        }
        $row++;
        $no++;
    }

    if (empty($totals)) {
        $totals['IDR'] = '0.00';
    }
    ksort($totals);
    foreach ($totals as $currency => $total) {
        $sheet->setCellValue("G$row", "TOTAL $currency (posted)");
        setNumericCell($sheet, "H$row", $total, 2);
        $sheet->setCellValue("J$row", $currency);
        $sheet->getStyle("G$row:J$row")->getFont()->setBold(true);
        $sheet->getStyle("A$row:J$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    foreach (range('A', 'J') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, ($type === 'penerimaan' ? 'penerimaan_' : 'pembayaran_') . sanitizeFilename("{$date_from}_{$date_to}") . '.xlsx');
}

// Money/rate fields are interpolated unquoted into SQL, so they must be plain decimals (up to 2 dp
// for amounts). Returns the first offending field name, or null when all present fields are valid.
function invalidFinancePaymentNumber(array $input, array $fields): ?string {
    foreach ($fields as $field) {
        if (!isset($input[$field]) || $input[$field] === '') continue;
        if (!is_scalar($input[$field]) || !preg_match('/^\d+(\.\d+)?$/', trim((string)$input[$field]))) return $field;
    }
    return null;
}

// R2-BE-96: validasi potongan PPh dan biaya bank pada pembayaran. Dipakai create (prepare) dan update.
//  - PPh > 0 wajib punya jenis (pph23 / pph4_2) dan akun default PPh sesuai arah:
//    penjualan = PPh dibayar dimuka (pelanggan memotong), pembelian = hutang PPh (kita memotong dari supplier).
//  - Biaya bank > 0 wajib punya rekening bank, tidak boleh melebihi paid, dan butuh akun default biaya bank.
function assertFinancePaymentWithholdingAndFee($conn, string $company_id, bool $is_supplier_payment, string $paid_amount, string $withholding_amount, ?string $withholding_type, string $bank_fee_amount, $bank_account_id): void {
    if ($withholding_type !== null && !in_array($withholding_type, FINANCE_WITHHOLDING_TAX_TYPES, true)) {
        throw new FinanceRuleException('withholding_tax_type harus pph23 atau pph4_2', 400);
    }
    if (bccomp($withholding_amount, '0', 2) > 0) {
        if ($withholding_type === null) {
            throw new FinanceRuleException('withholding_tax_type wajib diisi (pph23 atau pph4_2) jika ada potongan PPh', 400);
        }
        $flag = $is_supplier_payment ? FINANCE_PAYMENT_WITHHOLDING_PAYABLE_FLAG : FINANCE_PAYMENT_WITHHOLDING_RECEIVABLE_FLAG;
        if (!getDefaultAccountCode($conn, $company_id, $flag)) {
            throw new FinanceRuleException("Akun default PPh ($flag) belum diatur. Atur akun tersebut terlebih dahulu.", 400);
        }
    }
    if (bccomp($bank_fee_amount, '0', 2) > 0) {
        if (bccomp($bank_fee_amount, $paid_amount, 2) > 0) {
            throw new FinanceRuleException('bank_fee_amount tidak boleh melebihi paid_amount', 400);
        }
        if ($bank_account_id === null || trim((string)$bank_account_id) === '') {
            throw new FinanceRuleException('bank_account_id wajib diisi jika ada biaya bank', 400);
        }
        if (!getDefaultAccountCode($conn, $company_id, FINANCE_PAYMENT_BANK_FEE_FLAG)) {
            throw new FinanceRuleException('Akun default biaya bank (is_default_bank_fee) belum diatur. Atur akun tersebut terlebih dahulu.', 400);
        }
    }
}

// Mencatat pembayaran baru (BE-TRX-08):
//  - Pihak pembayaran harus sama dengan pihak di invoice. Kalau tidak diisi, diambil dari invoice.
//  - paid harus > 0 dan payment_date wajib, supaya pembayaran selalu bisa diposting.
//  - paid + diskon tidak boleh melewati sisa tagihan. Dicek dalam transaksi dengan kunci baris baseline.
//  - Diskon supplier hanya diterima kalau akun default diskon pelunasan sudah diatur. Diskon pelanggan masuk
//    akun Potongan Penjualan, yang dibuat otomatis saat posting kalau belum ada.
// Validasi dan susun INSERT satu pembayaran. Semua pelanggaran aturan dilempar sebagai
// FinanceRuleException (kode = HTTP status), supaya endpoint tunggal dan batch memakai jalur yang sama.
// Tidak menulis apa pun ke DB. Pemanggil yang memegang txBegin() wajib memanggil
// assertFinancePaymentWithinDue() sebelum menjalankan $row['sql'].
function prepareFinancePaymentInsert($conn, array $input, string $username, string $company_id): array {
    $required = ['invoice_number', 'paid_amount', 'payment_date'];
    foreach ($required as $field) {
        if (!isset($input[$field]) || (is_string($input[$field]) && trim($input[$field]) === '')) {
            throw new FinanceRuleException("$field is required", 400);
        }
    }

    $bad_number = invalidFinancePaymentNumber($input, ['paid_amount', 'due_amount', 'exchange_rate', 'cheque_amount', 'discount_amount', 'withholding_tax_amount', 'bank_fee_amount']);
    if ($bad_number !== null) {
        throw new FinanceRuleException("$bad_number must be a non-negative number", 400);
    }

    $invoice_number      = trim(mysqli_real_escape_string($conn, $input['invoice_number']));
    $paid_amount         = sqlDecimal($input['paid_amount'], 'paid_amount');
    $discount_amount     = isset($input['discount_amount']) && $input['discount_amount'] !== '' ? sqlDecimal($input['discount_amount'], 'discount_amount') : '0';
    // R2-BE-96: PPh yang dipotong dan biaya bank, dalam mata uang pembayaran (sama seperti diskon).
    $withholding_amount  = isset($input['withholding_tax_amount']) && $input['withholding_tax_amount'] !== '' ? sqlDecimal($input['withholding_tax_amount'], 'withholding_tax_amount', false) : '0';
    $bank_fee_amount     = isset($input['bank_fee_amount']) && $input['bank_fee_amount'] !== '' ? sqlDecimal($input['bank_fee_amount'], 'bank_fee_amount', false) : '0';
    $withholding_type    = isset($input['withholding_tax_type']) && trim((string)$input['withholding_tax_type']) !== '' ? trim((string)$input['withholding_tax_type']) : null;
    $is_supplier_payment = isset($input['supplier_id']) && trim($input['supplier_id']) !== '';
    $has_customer_input  = isset($input['customer_id']) && trim($input['customer_id']) !== '';

    if (bccomp($paid_amount, '0', 2) <= 0) {
        throw new FinanceRuleException('paid_amount must be greater than 0', 400);
    }

    if ($is_supplier_payment) {
        // Nomor invoice pembelian hanya unik per supplier (BE-TRX-07), jadi dicocokkan juga dengan supplier.
        $invoice_supplier_sql = mysqli_real_escape_string($conn, trim($input['supplier_id']));
        $invoice_check = mysqli_query($conn, "SELECT ps.status_name, pi.supplier_id FROM " . APP_SCHEMA . ".purchase_invoice pi
                LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pi.status_id
                WHERE pi.invoice_display_number = '$invoice_number' AND pi.supplier_id = '$invoice_supplier_sql' AND pi.company_id = '$company_id' AND pi.deleted_at IS NULL LIMIT 1");
        if (!$invoice_check || mysqli_num_rows($invoice_check) === 0) {
            throw new FinanceRuleException('Purchase invoice not found', 404);
        }
        $purchase_invoice = mysqli_fetch_assoc($invoice_check);
        if ($purchase_invoice['status_name'] !== 'Approved') {
            throw new FinanceRuleException('Purchase invoice must be approved before a payment can be recorded', 400);
        }
        if ($has_customer_input) {
            throw new FinanceRuleException('customer_id must be empty for a supplier payment', 400);
        }
        $supplier_id = trim($input['supplier_id']);
        if ($purchase_invoice['supplier_id'] === null || $supplier_id !== $purchase_invoice['supplier_id']) {
            throw new FinanceRuleException('supplier_id does not match the supplier of this invoice', 400);
        }
        $customer_id = null;
    } else {
        $invoice_check = mysqli_query($conn, "SELECT ss.status_name, si.customer_id FROM " . APP_SCHEMA . ".sales_invoice si
                LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = si.status_id
                WHERE si.invoice_display_number = '$invoice_number' AND si.company_id = '$company_id' AND si.deleted_at IS NULL LIMIT 1");
        if (!$invoice_check || mysqli_num_rows($invoice_check) === 0) {
            throw new FinanceRuleException('Sales invoice not found', 404);
        }
        $sales_invoice = mysqli_fetch_assoc($invoice_check);
        if ($sales_invoice['status_name'] !== 'Approved') {
            throw new FinanceRuleException('Sales invoice must be approved before a payment can be recorded', 400);
        }
        $customer_id = $has_customer_input ? trim($input['customer_id']) : $sales_invoice['customer_id'];
        if ($sales_invoice['customer_id'] === null || $customer_id !== $sales_invoice['customer_id']) {
            throw new FinanceRuleException('customer_id does not match the customer of this invoice', 400);
        }
        $supplier_id = null;
    }

    $party_table = $is_supplier_payment ? 'supplier' : 'customer';
    $party_id    = $is_supplier_payment ? $supplier_id : $customer_id;
    $party_check = dbOne($conn, "SELECT 1 FROM " . APP_SCHEMA . ".$party_table WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$party_id, $company_id]);
    if (!$party_check) {
        throw new FinanceRuleException(ucfirst($party_table) . ' not found', 404);
    }

    if ($is_supplier_payment && bccomp($discount_amount, '0', 2) > 0 && !getFinancePaymentDiscountAccount($conn, $company_id)) {
        throw new FinanceRuleException('Diskon dari supplier memerlukan akun default "Diskon pelunasan" (tipe expense). Atur akun tersebut terlebih dahulu.', 400);
    }
    assertFinancePaymentWithholdingAndFee($conn, $company_id, $is_supplier_payment, $paid_amount, $withholding_amount, $withholding_type, $bank_fee_amount, $input['bank_account_id'] ?? null);

    // R2-BE-96: pelunasan dari uang muka pelanggan. Tanpa rekening bank dan biaya bank, hanya faktur penjualan IDR.
    $advance_id = isset($input['advance_transaction_id']) && trim((string)$input['advance_transaction_id']) !== '' ? trim((string)$input['advance_transaction_id']) : null;
    if ($advance_id !== null) {
        if ($is_supplier_payment) {
            throw new FinanceRuleException('Pelunasan dari uang muka hanya untuk faktur penjualan', 400);
        }
        if (trim((string)($input['bank_account_id'] ?? '')) !== '') {
            throw new FinanceRuleException('Pelunasan dari uang muka tidak memakai rekening bank', 400);
        }
        if (bccomp($bank_fee_amount, '0', 2) > 0) {
            throw new FinanceRuleException('Pelunasan dari uang muka tidak memakai biaya bank', 400);
        }
        if (isForeignCurrencyCode(financePaymentInvoiceCurrency($conn, $company_id, trim((string)$input['invoice_number']), false))) {
            throw new FinanceRuleException('Uang muka hanya bisa dipakai untuk faktur IDR', 400);
        }
        if (!getCustomerAdvanceAccount($conn, $company_id)) {
            throw new FinanceRuleException('Akun default uang muka pelanggan (is_default_customer_advance) belum diatur', 409);
        }
        assertCustomerAdvanceUsable($conn, $company_id, $advance_id, (string)$customer_id, $paid_amount);
    }
    $advance_sql = $advance_id !== null ? "'" . mysqli_real_escape_string($conn, $advance_id) . "'" : 'NULL';

    $customer_id_sql       = $customer_id !== null ? "'" . mysqli_real_escape_string($conn, $customer_id) . "'" : 'NULL';
    $supplier_id_sql        = $supplier_id !== null ? "'" . mysqli_real_escape_string($conn, $supplier_id) . "'" : 'NULL';
    $due_amount_sql         = isset($input['due_amount']) && $input['due_amount'] !== '' ? sqlDecimal($input['due_amount'], 'due_amount') : 'NULL';
    $payment_date_sql       = "'" . mysqli_real_escape_string($conn, $input['payment_date']) . "'";
    $form_number_sql        = isset($input['form_number']) && trim($input['form_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['form_number']) . "'" : 'NULL';
    $bank_account_id_sql    = isset($input['bank_account_id']) && trim($input['bank_account_id']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['bank_account_id']) . "'" : 'NULL';
    // BE-TRX-15: rekening bank harus milik company ini.
    if (!isTenantRefValid($conn, 'bank_account', $input['bank_account_id'] ?? null, $company_id)) {
        throw new FinanceRuleException('Bank account not found', 404);
    }
    // BE-MST-02 + BE-85: rekening tidak diarsipkan, dan mata uang rekening valas cocok dengan invoice.
    if (isset($input['bank_account_id']) && trim((string)$input['bank_account_id']) !== '') {
        assertFinancePaymentBankAccount($conn, $company_id, trim((string)$input['bank_account_id']),
            financePaymentInvoiceCurrency($conn, $company_id, trim((string)$input['invoice_number']), $is_supplier_payment));
    }
    $exchange_rate_sql     = isset($input['exchange_rate']) && $input['exchange_rate'] !== '' ? sqlDecimal($input['exchange_rate'], 'exchange_rate') : 'NULL';
    $cheque_number_sql      = isset($input['cheque_number']) && trim($input['cheque_number']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['cheque_number']) . "'" : 'NULL';
    $cheque_date_sql        = isset($input['cheque_date']) && trim($input['cheque_date']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['cheque_date']) . "'" : 'NULL';
    $cheque_amount_sql      = isset($input['cheque_amount']) && $input['cheque_amount'] !== '' ? sqlDecimal($input['cheque_amount'], 'cheque_amount') : 'NULL';
    $memo_sql               = isset($input['memo']) && trim($input['memo']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['memo']) . "'" : 'NULL';
    $recipient_sql          = isset($input['recipient']) && trim($input['recipient']) !== '' ? "'" . mysqli_real_escape_string($conn, $input['recipient']) . "'" : 'NULL';

    $finance_payment_id = generateUUID();
    $now                = date('Y-m-d H:i:s');

    // PPh hanya disimpan kalau nilainya > 0; jenisnya ikut dibersihkan kalau tidak ada PPh.
    $has_withholding         = bccomp($withholding_amount, '0', 2) > 0;
    $withholding_type_sql    = $has_withholding ? "'" . mysqli_real_escape_string($conn, $withholding_type) . "'" : 'NULL';
    $withholding_amount_sql  = $has_withholding ? $withholding_amount : '0.00';
    $bank_fee_amount_sql     = bccomp($bank_fee_amount, '0', 2) > 0 ? $bank_fee_amount : '0.00';

    $sql = "INSERT INTO " . APP_SCHEMA . ".finance_payment
            (id, company_id, invoice_number, paid_amount, due_amount, customer_id, supplier_id,
             payment_date, form_number, bank_account_id, exchange_rate, cheque_number, cheque_date,
             cheque_amount, memo, recipient, discount_amount, withholding_tax_type, withholding_tax_amount,
             bank_fee_amount, advance_transaction_id, created_by, created_at)
            VALUES ('$finance_payment_id', '$company_id', '$invoice_number', $paid_amount, $due_amount_sql, $customer_id_sql, $supplier_id_sql,
                    $payment_date_sql, $form_number_sql, $bank_account_id_sql, $exchange_rate_sql, $cheque_number_sql, $cheque_date_sql,
                    $cheque_amount_sql, $memo_sql, $recipient_sql, $discount_amount, $withholding_type_sql, $withholding_amount_sql,
                    $bank_fee_amount_sql, $advance_sql, '$username', '$now')";

    return [
        'id'             => $finance_payment_id,
        'sql'            => $sql,
        'invoice_number' => $invoice_number,
        'party_column'   => $is_supplier_payment ? 'supplier_id' : 'customer_id',
        'party_id'       => $party_id,
        'amount'         => bcadd(bcadd($paid_amount, $discount_amount, 2), $withholding_amount, 2), // paid + diskon + PPh (biaya bank tidak mengurangi tagihan)
    ];
}

// Kolom currency_name untuk list dan detail pembayaran (FE-50): mata uang faktur, dicari dengan nomor faktur
// dan pihak seperti getPurchaseInvoiceRecognitionRate / getSalesInvoiceRecognitionRate. Tanpa faktur: IDR.
function financePaymentCurrencySelectSql(): string {
    return "COALESCE(CASE WHEN fp.supplier_id IS NOT NULL THEN (
                SELECT cur.currency_name FROM " . APP_SCHEMA . ".purchase_invoice pi
                JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
                LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
                WHERE pi.invoice_display_number = fp.invoice_number AND pi.supplier_id = fp.supplier_id
                  AND pi.company_id = fp.company_id AND pi.deleted_at IS NULL
                ORDER BY pi.created_at ASC LIMIT 1)
            ELSE (
                SELECT cur.currency_name FROM " . APP_SCHEMA . ".sales_invoice si
                LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = si.currency_id
                WHERE si.invoice_display_number = fp.invoice_number AND si.customer_id = fp.customer_id
                  AND si.company_id = fp.company_id AND si.deleted_at IS NULL
                ORDER BY si.created_at ASC LIMIT 1)
            END, 'IDR') AS currency_name";
}

// Mata uang invoice (ISO) untuk pembayaran. Null berarti IDR. Dipakai validasi rekening (BE-85).
function financePaymentInvoiceCurrency($conn, string $company_id, string $invoice_number, bool $is_supplier): ?string {
    $row = $is_supplier
        ? getPurchaseInvoiceRecognitionRate($conn, $company_id, $invoice_number)
        : getSalesInvoiceRecognitionRate($conn, $company_id, $invoice_number);
    return $row['currency_code'] ?? null;
}

// Efek samping setelah pembayaran tersimpan dan transaksi sudah commit: audit log dan notifikasi approval.
function afterFinancePaymentCreated($conn, string $company_id, array $row, string $username): void {
    insertAuditLog($conn, $company_id, 'finance_payment', $row['id'], 'created', $username);

    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_pending',
        'source_module'      => 'finance_payment',
        'source_document_id' => $row['id'],
        'title'              => 'Finance Payment Menunggu Approval',
        'body'               => "Dokumen Finance Payment *{$row['invoice_number']}* membutuhkan persetujuan Bapak/Ibu (memerlukan 2 tahap persetujuan). Silakan klik link di bawah untuk meninjau dan menyetujui:",
        'created_by'         => $username,
        'recipients'         => resolveApprovalRecipients($conn, $company_id, 'finance_payment'),
    ]);
}

function createFinancePayment($conn, $input, $username, $company_id) {
    try {
        $row = prepareFinancePaymentInsert($conn, $input, $username, $company_id);
    } catch (FinanceRuleException $e) {
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    }

    txBegin($conn);
    try {
        assertFinancePaymentWithinDue($conn, $company_id, $row['party_column'], $row['party_id'], $row['invoice_number'], $row['amount'], null);
        if (!mysqli_query($conn, $row['sql'])) {
            throw new Exception(mysqli_error($conn));
        }
        cashBalanceSyncRow($conn, $company_id, $row['id']); // R2-BE-94
        // R2-BE-48: the idempotency response is stored in the same transaction as the payment.
        stageIdempotentResponse($conn, 201, 'Finance payment created successfully', ['finance_payment_id' => $row['id']]);
        txCommit($conn);
    } catch (FinanceRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        error_log('Finance payment create failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to create finance payment', safeErrorResponse($e));
        return;
    }

    afterFinancePaymentCreated($conn, $company_id, $row, $username);
    jsonResponse(201, 'Finance payment created successfully', ['finance_payment_id' => $row['id']]);
}

// POST /finance-payment/batch — beberapa pembayaran dalam SATU transaksi DB (all-or-nothing).
// Dipakai halaman penerimaan/pembayaran multi-invoice (FE-PAGE-01): kalau satu item gagal,
// tidak ada satu pun yang tersimpan, sehingga user tidak perlu menebak mana yang sudah masuk.
// Setiap item divalidasi dengan aturan yang sama dengan endpoint tunggal, termasuk pengecekan
// sisa tagihan. Pengecekan itu dihitung dari baris yang sudah di-INSERT dalam transaksi yang sama,
// sehingga dua item untuk invoice yang sama tidak bisa sama-sama lolos.
const FINANCE_PAYMENT_BATCH_MAX = 50;

function createFinancePaymentBatch($conn, $input, $username, $company_id) {
    $items = $input['items'] ?? null;
    if (!is_array($items) || count($items) === 0) {
        jsonResponse(400, 'items must be a non-empty array');
        return;
    }
    if (count($items) > FINANCE_PAYMENT_BATCH_MAX) {
        jsonResponse(400, 'items may contain at most ' . FINANCE_PAYMENT_BATCH_MAX . ' payments');
        return;
    }

    $rows  = [];
    $index = 0;
    txBegin($conn);
    try {
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                throw new FinanceRuleException('each item must be an object', 400);
            }
            $row = prepareFinancePaymentInsert($conn, $item, $username, $company_id);
            assertFinancePaymentWithinDue($conn, $company_id, $row['party_column'], $row['party_id'], $row['invoice_number'], $row['amount'], null);
            if (!mysqli_query($conn, $row['sql'])) {
                throw new Exception(mysqli_error($conn));
            }
            cashBalanceSyncRow($conn, $company_id, $row['id']); // R2-BE-94
            $rows[] = $row;
        }
        // R2-BE-48: the batch response is staged in the same transaction, like the single endpoint.
        // Otherwise a failure after COMMIT (audit or notification) returns 500, releases the key, and a retry
        // inserts every payment a second time.
        $batch_data = [
            'finance_payment_ids' => array_column($rows, 'id'),
            'count'               => count($rows),
        ];
        stageIdempotentResponse($conn, 201, 'Finance payments created successfully', $batch_data);
        txCommit($conn);
    } catch (FinanceRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), "items[$index]: " . $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        error_log('Finance payment batch create failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to create finance payments', safeErrorResponse($e));
        return;
    }

    foreach ($rows as $row) {
        afterFinancePaymentCreated($conn, $company_id, $row, $username);
    }
    jsonResponse(201, 'Finance payments created successfully', $batch_data);
}

function getDetailFinancePayment($conn, $finance_payment_id, $company_id) {
    $finance_payment_id = mysqli_real_escape_string($conn, $finance_payment_id);

    $from   = APP_SCHEMA . ".finance_payment fp
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = fp.created_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user uu ON uu.user_id COLLATE utf8mb4_general_ci = fp.updated_by
            LEFT JOIN " . CORE_SCHEMA . ".app_user ow ON ow.user_id COLLATE utf8mb4_general_ci = fp.approved_by_owner_id
            LEFT JOIN " . CORE_SCHEMA . ".app_user tr ON tr.user_id COLLATE utf8mb4_general_ci = fp.approved_by_treasury_id";
    $result = mysqli_query($conn, "SELECT fp.*,
            CONCAT(cu.first_name, ' ', cu.last_name) AS created_by,
            CONCAT(uu.first_name, ' ', uu.last_name) AS updated_by,
            CONCAT(ow.first_name, ' ', ow.last_name) AS approved_by_owner,
            CONCAT(tr.first_name, ' ', tr.last_name) AS approved_by_treasury,
            " . financePaymentCurrencySelectSql() . "
            FROM $from WHERE fp.id = '$finance_payment_id' AND fp.company_id = '$company_id' AND fp.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Finance payment not found');
        return;
    }

    jsonResponse(200, 'Finance payment found', mysqli_fetch_assoc($result));
}

// Ubah pembayaran (BE-TRX-08). Invoice dan pihak tidak bisa dipindah: pembayaran yang sudah
// tercatat harus dihapus dan dibuat ulang. Perubahan paid/diskon dicek ulang terhadap sisa tagihan
// dalam transaksi yang mengunci baris pembayaran lalu baris baseline (urutan kunci sama dengan approve).
function updateFinancePayment($conn, $finance_payment_id, $input, $username, $company_id) {
    $finance_payment_id = mysqli_real_escape_string($conn, $finance_payment_id);

    $numeric_fields = ['paid_amount', 'due_amount', 'exchange_rate', 'cheque_amount', 'discount_amount', 'withholding_tax_amount', 'bank_fee_amount'];
    $bad_number = invalidFinancePaymentNumber($input, $numeric_fields);
    if ($bad_number !== null) {
        jsonResponse(400, "$bad_number must be a non-negative number");
        return;
    }

    txBegin($conn);
    try {
        $current = dbOne($conn, "SELECT invoice_number, customer_id, supplier_id, paid_amount, discount_amount, withholding_tax_type, withholding_tax_amount, bank_fee_amount, bank_account_id, advance_transaction_id, transaction_status
            FROM " . APP_SCHEMA . ".finance_payment WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE",
            [$finance_payment_id, $company_id]);
        if (!$current) {
            txRollback($conn);
            jsonResponse(404, 'Finance payment not found');
            return;
        }

        // BE-TRX-04: pembayaran posted tidak boleh diubah. Yang partially_approved boleh diubah,
        // tapi tanda tangan approval-nya direset (lihat resetFinanceApprovalSignatures).
        if (!in_array($current['transaction_status'], ['draft', 'partially_approved'], true)) {
            txRollback($conn);
            jsonResponse(409, "Finance payment is {$current['transaction_status']}; cannot update (allowed: draft, partially_approved)");
            return;
        }
        $was_partially_approved = $current['transaction_status'] === 'partially_approved';
        $current_party_column   = !empty($current['supplier_id']) ? 'supplier_id' : 'customer_id';
        $current_party_id       = !empty($current['supplier_id']) ? $current['supplier_id'] : $current['customer_id'];

        foreach (['invoice_number', 'customer_id', 'supplier_id'] as $locked_field) {
            if (isset($input[$locked_field]) && trim((string)$input[$locked_field]) !== (string)($current[$locked_field] ?? '')) {
                txRollback($conn);
                jsonResponse(400, "$locked_field cannot be changed on an existing payment");
                return;
            }
        }

        $updates = [];

        $string_fields = ['form_number', 'cheque_number', 'memo', 'recipient'];
        foreach ($string_fields as $field) {
            if (isset($input[$field])) {
                $val = trim(mysqli_real_escape_string($conn, $input[$field]));
                $updates[] = "$field = " . ($val === '' ? 'NULL' : "'$val'");
            }
        }

        // BE-TRX-15: rekening bank baru harus milik company ini.
        if (isset($input['bank_account_id']) && !isTenantRefValid($conn, 'bank_account', $input['bank_account_id'], $company_id)) {
            txRollback($conn);
            jsonResponse(404, 'Bank account not found');
            return;
        }
        if (isset($input['bank_account_id'])) {
            $val = trim(mysqli_real_escape_string($conn, $input['bank_account_id']));
            $updates[] = "bank_account_id = " . ($val === '' ? 'NULL' : "'$val'");
        }
        // R2-BE-96: pelunasan dari uang muka tidak punya rekening bank, dan tidak boleh diberi rekening sekarang.
        if (!empty($current['advance_transaction_id']) && isset($input['bank_account_id']) && trim((string)$input['bank_account_id']) !== '') {
            txRollback($conn);
            jsonResponse(400, 'Pelunasan dari uang muka tidak memakai rekening bank');
            return;
        }
        // BE-87: update memakai validasi rekening yang sama dengan create (aktif, mata uang cocok dengan invoice).
        if (isset($input['bank_account_id']) && trim((string)$input['bank_account_id']) !== '') {
            assertFinancePaymentBankAccount($conn, $company_id, trim((string)$input['bank_account_id']),
                financePaymentInvoiceCurrency($conn, $company_id, $current['invoice_number'], $current_party_column === 'supplier_id'));
        }

        if (isset($input['payment_date']) && trim((string)$input['payment_date']) === '') {
            txRollback($conn);
            jsonResponse(400, 'payment_date is required');
            return;
        }
        foreach (['payment_date', 'cheque_date'] as $field) {
            if (isset($input[$field])) {
                $val = trim(mysqli_real_escape_string($conn, $input[$field]));
                $updates[] = "$field = " . ($val === '' ? 'NULL' : "'$val'");
            }
        }

        $amounts_changed = isset($input['paid_amount']) || isset($input['discount_amount'])
            || isset($input['withholding_tax_amount']) || isset($input['withholding_tax_type']) || isset($input['bank_fee_amount']);
        // R2-BE-96: nilai PPh dan biaya bank, kalau tidak dikirim pakai nilai yang sudah tersimpan.
        $new_withholding = isset($input['withholding_tax_amount']) && $input['withholding_tax_amount'] !== '' ? sqlDecimal($input['withholding_tax_amount'], 'withholding_tax_amount', false) : (string)($current['withholding_tax_amount'] ?? '0');
        $new_bank_fee    = isset($input['bank_fee_amount']) && $input['bank_fee_amount'] !== '' ? sqlDecimal($input['bank_fee_amount'], 'bank_fee_amount', false) : (string)($current['bank_fee_amount'] ?? '0');
        $new_wh_type     = isset($input['withholding_tax_type']) ? (trim((string)$input['withholding_tax_type']) ?: null) : ($current['withholding_tax_type'] ?? null);
        $new_bank_id     = isset($input['bank_account_id']) ? (trim((string)$input['bank_account_id']) ?: null) : ($current['bank_account_id'] ?? null);
        $new_paid        = isset($input['paid_amount']) && $input['paid_amount'] !== '' ? sqlDecimal($input['paid_amount'], 'paid_amount') : (string)$current['paid_amount'];
        $new_discount    = isset($input['discount_amount']) && $input['discount_amount'] !== '' ? sqlDecimal($input['discount_amount'], 'discount_amount') : (string)($current['discount_amount'] ?? '0');

        if ($amounts_changed) {
            if (bccomp($new_paid, '0', 2) <= 0) {
                txRollback($conn);
                jsonResponse(400, 'paid_amount must be greater than 0');
                return;
            }
            if ($current_party_column === 'supplier_id' && bccomp($new_discount, '0', 2) > 0 && !getFinancePaymentDiscountAccount($conn, $company_id)) {
                txRollback($conn);
                jsonResponse(400, 'Diskon dari supplier memerlukan akun default "Diskon pelunasan" (tipe expense). Atur akun tersebut terlebih dahulu.');
                return;
            }
            assertFinancePaymentWithholdingAndFee($conn, $company_id, $current_party_column === 'supplier_id', $new_paid, $new_withholding, $new_wh_type, $new_bank_fee, $new_bank_id);
            if (!empty($current['advance_transaction_id'])) {
                if (bccomp($new_bank_fee, '0', 2) > 0) {
                    throw new FinanceRuleException('Pelunasan dari uang muka tidak memakai biaya bank', 400);
                }
                assertCustomerAdvanceUsable($conn, $company_id, $current['advance_transaction_id'], (string)$current['customer_id'], $new_paid, $finance_payment_id);
            }
            assertFinancePaymentWithinDue($conn, $company_id, $current_party_column, $current_party_id, $current['invoice_number'], bcadd(bcadd($new_paid, $new_discount, 2), $new_withholding, 2), $finance_payment_id);
        }

        foreach (['due_amount', 'exchange_rate', 'cheque_amount'] as $field) {
            if (isset($input[$field]) && $input[$field] !== '') {
                $val = sqlDecimal($input[$field], $field);
                $updates[] = "$field = $val";
            }
        }
        if (isset($input['paid_amount']) && $input['paid_amount'] !== '') {
            $updates[] = "paid_amount = $new_paid";
        }
        if (isset($input['discount_amount']) && $input['discount_amount'] !== '') {
            $updates[] = "discount_amount = $new_discount";
        }
        if ($amounts_changed) {
            // assertFinancePaymentWithholdingAndFee sudah memastikan jenis PPh valid kalau nilainya > 0.
            $wh_type_sql = (bccomp($new_withholding, '0', 2) > 0 && $new_wh_type !== null) ? "'" . mysqli_real_escape_string($conn, $new_wh_type) . "'" : 'NULL';
            $updates[]   = "withholding_tax_type = $wh_type_sql";
            $updates[]   = "withholding_tax_amount = " . (bccomp($new_withholding, '0', 2) > 0 ? $new_withholding : '0.00');
            $updates[]   = "bank_fee_amount = " . (bccomp($new_bank_fee, '0', 2) > 0 ? $new_bank_fee : '0.00');
        }

        if (empty($updates)) {
            txRollback($conn);
            jsonResponse(400, 'No fields provided for update');
            return;
        }

        $now = date('Y-m-d H:i:s');
        $updates[] = "updated_by = '$username'";
        $updates[] = "updated_at = '$now'";

        if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_payment SET " . implode(', ', $updates) . " WHERE id = '$finance_payment_id' AND company_id = '$company_id'")) {
            throw new Exception(mysqli_error($conn));
        }
        cashBalanceSyncRow($conn, $company_id, $finance_payment_id); // R2-BE-94: rekening, tanggal, atau jumlah bisa berubah
        if ($was_partially_approved) {
            resetFinanceApprovalSignatures($conn, APP_SCHEMA . '.finance_payment', $finance_payment_id, $company_id, $username, $now);
        }
        txCommit($conn);
    } catch (FinanceRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Throwable $e) {
        txRollback($conn);
        error_log('Finance payment update failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to update finance payment', safeErrorResponse($e));
        return;
    }

    insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id, $was_partially_approved ? 'updated_approval_reset' : 'updated', $username);
    if ($was_partially_approved) {
        invalidateApprovalTokens($conn, 'finance_payment', $finance_payment_id);
        jsonResponse(200, 'Finance payment updated; existing approvals were reset and it must be approved again');
    }
    jsonResponse(200, 'Finance payment updated successfully');
}

function deleteFinancePayment($conn, $finance_payment_id, $username, $company_id) {
    // Hanya draft atau rejected yang boleh dihapus. Pembayaran posted (termasuk baris baseline
    // invoice, yang statusnya posted) tidak boleh hilang dari buku AR/AP (BE-TRX-04).
    withDocumentLock($conn, APP_SCHEMA . '.finance_payment', null, $finance_payment_id, $company_id, ['draft', 'rejected'], 'Finance payment', 'delete',
        function () use ($conn, $finance_payment_id, $company_id, $username) {
            $id_sql  = mysqli_real_escape_string($conn, $finance_payment_id);
            $cid_sql = mysqli_real_escape_string($conn, $company_id);
            $user_sql = mysqli_real_escape_string($conn, $username);
            $now     = date('Y-m-d H:i:s');

            if (!mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".finance_payment SET deleted_at = '$now', updated_by = '$user_sql', updated_at = '$now' WHERE id = '$id_sql' AND company_id = '$cid_sql'")) {
                throw new Exception(mysqli_error($conn));
            }
            cashBalanceSyncRow($conn, $company_id, $finance_payment_id); // R2-BE-94: baris terhapus keluar dari snapshot
            insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id, 'deleted', $username);
            return ['code' => 200, 'message' => 'Finance payment deleted successfully'];
        });
}

// Posts the cash-side settlement once a payment is fully approved. Journal is always in IDR:
//  - customer: Dr Bank (paid) + Dr Potongan Penjualan (discount) / Cr Piutang (paid + discount)
//  - supplier: Dr Hutang (paid + discount) / Cr Bank (paid) + Cr Diskon pelunasan (discount)
// Customer discounts reduce sales: they go to the contra-revenue account 'sales_discount' (revenue type, so a
// debit is -amount). Supplier discounts stay on the expense account flagged is_default_payment_discount.
//
// Skips (logged via gl_posting_skipped, never guesses an account) when the payment has no
// bank_account_id, that bank has no mapped account_code_id, or the receivable/payable default is missing.
// A discount whose account is missing is different: it blocks the approval (FinanceRuleException),
// because approving would reduce the outstanding balance without any journal behind it.
// BE-TRX-13: pelunasan yang jurnalnya tidak bisa dibentuk (rekening bank / akun default belum diatur)
// sekarang menggagalkan approval dengan 409, bukan lolos diam-diam dengan audit log saja.
//
// BE-TRX-14: pelunasan hutang valas memakai dua kurs. Hutang dicatat pada kurs invoice (saat diakui),
// kas keluar pada kurs pembayaran. Selisihnya dibukukan ke akun is_default_exchange_difference
// sehingga akun Hutang Usaha kembali nol. Sisi piutang (customer) memakai aturan yang sama (v77):
// piutang dilepas pada kurs sales invoice (saat diakui), kas masuk pada kurs pembayaran.
// Jurnal pelunasan satu pembayaran yang sudah posted (approve tahap terakhir). Baris dibentuk di
// helpers/finance_payment_settlement.php (murni, diuji di tests/finance_payment_settlement_test.php).
// Di sini hanya mencari akun dan kurs. Wajib dipanggil di dalam txBegin() pemanggil.
function postFinancePaymentSettlement($conn, $company_id, $finance_payment_id, $invoice_number, $paid_amount, $discount_amount, $withholding_amount, $bank_fee_amount, $exchange_rate, $customer_id, $supplier_id, $bank_account_id, $transaction_date, $username, $advance_transaction_id = null) {
    if (bccomp($paid_amount, '0', 2) <= 0) return;
    if ($advance_transaction_id === null && !$bank_account_id) {
        throw new FinanceRuleException('Pembayaran wajib memakai rekening bank yang sudah dipetakan ke akun GL.', 409);
    }

    // Kurs invoice valas (dari PI yang diakui). Invoice lama tanpa kurs memakai 1.0, sama dengan jurnal saat diakui.
    // BE-09: faktur dicari per pihak (supplier/customer) dan lewat invoice_id bila kolomnya sudah ada.
    $fp_invoice_id = null;
    if (financeHasInvoiceIdColumn($conn)) {
        $fp_row        = dbOne($conn, "SELECT invoice_id FROM " . APP_SCHEMA . ".finance_payment WHERE id = ? LIMIT 1", [$finance_payment_id]);
        $fp_invoice_id = $fp_row['invoice_id'] ?? null;
    }
    $invoice_rate  = $supplier_id
        ? getPurchaseInvoiceRecognitionRate($conn, $company_id, $invoice_number, $supplier_id, $fp_invoice_id)
        : ($customer_id ? getSalesInvoiceRecognitionRate($conn, $company_id, $invoice_number, $customer_id, $fp_invoice_id) : null);
    $currency_code = $invoice_rate['currency_code'] ?? null;
    $is_foreign    = isForeignCurrencyCode($currency_code);
    $invoice_kurs  = ($invoice_rate && $invoice_rate['kurs'] !== null && bccomp((string)$invoice_rate['kurs'], '0', 6) > 0)
        ? bcadd((string)$invoice_rate['kurs'], '0', 6)
        : '1.000000';

    $has_payment_rate = $exchange_rate !== null && bccomp((string)$exchange_rate, '0', 6) > 0;
    if ($is_foreign && !$has_payment_rate) {
        throw new FinanceRuleException("exchange_rate wajib diisi untuk pembayaran invoice $currency_code.", 400);
    }
    // BE-28: kurs pembayaran hanya berlaku untuk valas. Untuk IDR kurs dipaksa 1, walau klien mengirim angka lain.
    $kurs = ($is_foreign && $has_payment_rate) ? bcadd((string)$exchange_rate, '0', 6) : '1.000000';

    // Kas: rekening bank (akun GL-nya), atau akun uang muka pelanggan kalau pelunasan memakai uang muka.
    $cash_is_liability = $advance_transaction_id !== null;
    if ($cash_is_liability) {
        if (bccomp((string)$bank_fee_amount, '0', 2) > 0) {
            throw new FinanceRuleException('Pelunasan dari uang muka tidak memakai biaya bank', 409);
        }
        $advance_account = getCustomerAdvanceAccount($conn, $company_id);
        if (!$advance_account) {
            throw new FinanceRuleException('Akun default uang muka pelanggan (is_default_customer_advance) belum diatur', 409);
        }
        // Cek ulang saat posting. Pelunasan ini tidak dihitung terhadap dirinya sendiri.
        assertCustomerAdvanceUsable($conn, $company_id, $advance_transaction_id, (string)$customer_id, (string)$paid_amount, $finance_payment_id);
        $cash_account_code_id = $advance_account['id'];
    } else {
        // BE-TRX-01 (second-order): bank_account_id comes back from the DB and was interpolated raw.
        $bank_account_id_sql = mysqli_real_escape_string($conn, (string)$bank_account_id);
        $bank_result = mysqli_query($conn, "SELECT account_code_id FROM " . APP_SCHEMA . ".bank_account WHERE id = '$bank_account_id_sql' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
        $bank        = $bank_result ? mysqli_fetch_assoc($bank_result) : null;
        if (!$bank || !$bank['account_code_id']) {
            throw new FinanceRuleException('Rekening bank belum dipetakan ke akun GL (account_code_id), sehingga pelunasan tidak bisa diposting.', 409);
        }
        $cash_account_code_id = $bank['account_code_id'];
    }

    $has_discount    = bccomp((string)$discount_amount, '0', 2) > 0;
    $has_withholding = bccomp((string)$withholding_amount, '0', 2) > 0;
    $has_bank_fee    = bccomp((string)$bank_fee_amount, '0', 2) > 0;
    $is_customer     = (bool)$customer_id;

    // Akun pihak: piutang (pelanggan) atau hutang (supplier).
    $party_account = getDefaultAccountCode($conn, $company_id, $is_customer ? 'is_default_receivable' : 'is_default_payable');
    if (!$party_account) {
        throw new FinanceRuleException($is_customer
            ? 'Akun default piutang (is_default_receivable) belum diatur.'
            : 'Akun default hutang (is_default_payable) belum diatur.', 409);
    }

    $discount_account = null;
    if ($has_discount) {
        $discount_account = $is_customer
            ? ensureAccountByRole($conn, (string)$company_id, 'sales_discount', $username)
            : getFinancePaymentDiscountAccount($conn, $company_id);
        if (!$discount_account) {
            throw new FinanceRuleException('Akun default "Diskon pelunasan" (tipe expense) belum diatur, sehingga diskon supplier tidak bisa diposting.', 409);
        }
    }

    $withholding_account = null;
    if ($has_withholding) {
        $withholding_flag    = $is_customer ? FINANCE_PAYMENT_WITHHOLDING_RECEIVABLE_FLAG : FINANCE_PAYMENT_WITHHOLDING_PAYABLE_FLAG;
        $withholding_account = getDefaultAccountCode($conn, $company_id, $withholding_flag);
        if (!$withholding_account) {
            throw new FinanceRuleException("Akun default PPh ($withholding_flag) belum diatur, sehingga potongan PPh tidak bisa diposting.", 409);
        }
    }

    $bank_fee_account = null;
    if ($has_bank_fee) {
        $bank_fee_account = getDefaultAccountCode($conn, $company_id, FINANCE_PAYMENT_BANK_FEE_FLAG);
        if (!$bank_fee_account) {
            throw new FinanceRuleException('Akun default biaya bank (is_default_bank_fee) belum diatur, sehingga biaya bank tidak bisa diposting.', 409);
        }
    }

    $build_input = [
        'is_customer'            => $is_customer,
        'paid'                   => (string)$paid_amount,
        'discount'               => (string)$discount_amount,
        'withholding'            => (string)$withholding_amount,
        'bank_fee'               => (string)$bank_fee_amount,
        'payment_kurs'           => $kurs,
        'invoice_kurs'           => $invoice_kurs,
        'bank_account_code_id'   => $cash_account_code_id,
        'cash_is_liability'      => $cash_is_liability,
        'party_account_id'       => $party_account['id'],
        'discount_account_id'    => $discount_account['id'] ?? null,
        'discount_account_type'  => $discount_account['account_type'] ?? null,
        'withholding_account_id' => $withholding_account['id'] ?? null,
        'bank_fee_account_id'    => $bank_fee_account['id'] ?? null,
        'fx_account_id'          => null,
        'fx_account_type'        => null,
    ];
    // Akun selisih kurs hanya dicari kalau memang ada selisih (pelunasan IDR tidak menyentuhnya).
    $built = buildFinancePaymentSettlementLines($build_input);
    if ($built['fx_pending']) {
        $fx_account = getDefaultAccountCode($conn, $company_id, 'is_default_exchange_difference');
        if (!$fx_account) {
            throw new FinanceRuleException('Akun default selisih kurs (is_default_exchange_difference) belum diatur, sehingga selisih kurs pelunasan tidak bisa diposting.', 409);
        }
        $build_input['fx_account_id']   = $fx_account['id'];
        $build_input['fx_account_type'] = $fx_account['account_type'];
        $built = buildFinancePaymentSettlementLines($build_input);
    }

    $memo_side = $is_customer ? 'Pelunasan piutang' : 'Pelunasan hutang';
    $memo = $is_foreign
        ? "$memo_side - finance_payment $finance_payment_id (kurs invoice $invoice_kurs, kurs bayar $kurs)"
        : "$memo_side - finance_payment $finance_payment_id";
    postGeneralJournalEntry($conn, $company_id, substr($transaction_date, 0, 10), $memo,
        'finance_payment', $finance_payment_id, $built['lines'], $username);
}

// Kurs dan mata uang sales invoice untuk pelunasan piutang (v77). Null kalau invoice tidak ditemukan.
// kurs NULL di sales_invoice berarti IDR, sama dengan jurnal pengakuan.
// BE-09: wajib memfilter pihak (customer_id). Nomor faktur bisa kembar antar pelanggan.
// Kalau $invoice_id ada (kolom invoice_id sudah dimigrasi), faktur dicari lewat id.
function getSalesInvoiceRecognitionRate($conn, string $company_id, ?string $invoice_number, ?string $customer_id = null, ?string $invoice_id = null): ?array {
    if (($invoice_number === null || $invoice_number === '') && $invoice_id === null) return null;
    if ($customer_id === null || $customer_id === '') return null;
    $match_sql = $invoice_id !== null ? "si.id = ?" : "si.invoice_display_number = ?";
    $match_val = $invoice_id !== null ? $invoice_id : $invoice_number;
    $row = dbOne($conn, "SELECT si.kurs, cur.currency_name AS currency_code
            FROM " . APP_SCHEMA . ".sales_invoice si
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = si.currency_id
            WHERE $match_sql AND si.customer_id = ? AND si.company_id = ? AND si.deleted_at IS NULL
            ORDER BY si.created_at ASC LIMIT 1", [$match_val, $customer_id, $company_id]);
    if (!$row) return null;
    $row['currency_code'] = $row['currency_code'] !== null && $row['currency_code'] !== '' ? strtoupper((string)$row['currency_code']) : null;
    return $row;
}

// Kurs dan mata uang invoice pembelian untuk pelunasan (BE-TRX-14). Null kalau invoice tidak ditemukan.
// BE-09: wajib memfilter pihak (supplier_id). Nomor faktur pembelian ditentukan supplier, jadi bisa kembar.
function getPurchaseInvoiceRecognitionRate($conn, string $company_id, ?string $invoice_number, ?string $supplier_id = null, ?string $invoice_id = null): ?array {
    if (($invoice_number === null || $invoice_number === '') && $invoice_id === null) return null;
    if ($supplier_id === null || $supplier_id === '') return null;
    $match_sql = $invoice_id !== null ? "pi.id = ?" : "pi.invoice_display_number = ?";
    $match_val = $invoice_id !== null ? $invoice_id : $invoice_number;
    $row = dbOne($conn, "SELECT pi.kurs, cur.currency_name AS currency_code
            FROM " . APP_SCHEMA . ".purchase_invoice pi
            JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pi.purchase_order_id AND po.company_id = pi.company_id
            LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = po.currency_id
            WHERE $match_sql AND pi.supplier_id = ? AND pi.company_id = ? AND pi.deleted_at IS NULL
            ORDER BY pi.created_at ASC LIMIT 1", [$match_val, $supplier_id, $company_id]);
    if (!$row) return null;
    $row['currency_code'] = $row['currency_code'] !== null && $row['currency_code'] !== '' ? strtoupper((string)$row['currency_code']) : null;
    return $row;
}

function approveFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id) {
    $finance_payment_id = mysqli_real_escape_string($conn, $finance_payment_id);

    $doc_check = mysqli_query($conn, "SELECT invoice_number, created_by, paid_amount, discount_amount, withholding_tax_amount, bank_fee_amount, advance_transaction_id, exchange_rate, customer_id, supplier_id, bank_account_id, payment_date
            FROM " . APP_SCHEMA . ".finance_payment WHERE id = '$finance_payment_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $doc       = $doc_check ? mysqli_fetch_assoc($doc_check) : null;

    // MFA step-up (BE-CORE-24): the approver confirms with a one-time code before anything is signed.
    $gate = requireApprovalStepUp($conn, $username, $app_role_id, APP_SCHEMA . '.finance_payment', $finance_payment_id, $input, getUserIP());
    if ($gate !== null) {
        jsonResponse($gate['code'], $gate['message'], ['error' => $gate['error'], 'channel' => $gate['channel'] ?? null]);
        return;
    }

    txBegin($conn);
    try {
        $result = applyDualApproval($conn, APP_SCHEMA . '.finance_payment', $finance_payment_id, $company_id, $username, $app_role_id);

        if ($result['code'] !== 200) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message'], isset($result['error']) ? ['error' => $result['error']] : []);
            return;
        }

        $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id, "approved_{$result['slot']}", $username, $notes);

        if ($result['transaction_status'] === 'posted') {
            invalidateApprovalTokens($conn, 'finance_payment', $finance_payment_id);
            if ($doc) {
                // Cek ulang saat posting: tagihan bisa turun setelah pembayaran dibuat (mis. invoice direvisi).
                assertFinancePaymentWithinDue($conn, $company_id, !empty($doc['supplier_id']) ? 'supplier_id' : 'customer_id', !empty($doc['supplier_id']) ? $doc['supplier_id'] : $doc['customer_id'], $doc['invoice_number'], '0', null, 409);

                $settlement_date = $doc['payment_date'] ?? date('Y-m-d H:i:s');
                $paid_amount     = sqlDecimal($doc['paid_amount'], 'paid_amount');
                postFinancePaymentSettlement($conn, $company_id, $finance_payment_id, $doc['invoice_number'], $paid_amount, $doc['discount_amount'] ?? '0',
                    $doc['withholding_tax_amount'] ?? '0', $doc['bank_fee_amount'] ?? '0', $doc['exchange_rate'] ?? null,
                    $doc['customer_id'], $doc['supplier_id'], $doc['bank_account_id'], $settlement_date, $username, $doc['advance_transaction_id'] ?? null);
            }
        }

        txCommit($conn);
    } catch (FinanceRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (BusinessRuleException $e) {
        // R2-BE-82: aturan bisnis (mis. periode akuntansi ditutup, 409) adalah kesalahan pengguna, bukan 500.
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance payment approval failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to process approval');
        return;
    }

    $approver_name    = resolveDisplayName($conn, $username);
    $invoice_display  = $doc['invoice_number'] ?? $finance_payment_id;

    if ($result['transaction_status'] === 'posted') {
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_approved',
            'source_module'      => 'finance_payment',
            'source_document_id' => $finance_payment_id,
            'title'              => 'Finance Payment Fully Approved',
            'body'               => "Dokumen Finance Payment *$invoice_display* telah *disetujui sepenuhnya* (fully approved).",
            'created_by'         => $username,
            'recipients'         => $doc ? [$doc['created_by']] : [],
        ]);
    } else {
        $other_recipients = array_values(array_diff(resolveApprovalRecipients($conn, $company_id, 'finance_payment'), [$username]));
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_pending',
            'source_module'      => 'finance_payment',
            'source_document_id' => $finance_payment_id,
            'title'              => 'Finance Payment — Menunggu Approval Ke-2',
            'body'               => "Dokumen Finance Payment *$invoice_display* telah disetujui oleh $approver_name. Diperlukan persetujuan Bapak/Ibu untuk menyelesaikan proses ini. Silakan klik link di bawah untuk meninjau dan menyetujui:",
            'created_by'         => $username,
            'recipients'         => $other_recipients,
        ]);

        if ($doc) {
            notify($conn, [
                'company_id'         => $company_id,
                'type'               => 'approval_approved',
                'source_module'      => 'finance_payment',
                'source_document_id' => $finance_payment_id,
                'title'              => 'Finance Payment — Progress Approval',
                'body'               => "Dokumen Finance Payment *$invoice_display* telah disetujui oleh $approver_name. Menunggu persetujuan tahap ke-2.",
                'created_by'         => $username,
                'recipients'         => [$doc['created_by']],
            ]);
        }
    }

    jsonResponse(200, 'Finance payment approved successfully', [
        'approved_slot'      => $result['slot'],
        'transaction_status' => $result['transaction_status'],
    ]);
}

function rejectFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id) {
    $finance_payment_id = mysqli_real_escape_string($conn, $finance_payment_id);

    $doc_check = mysqli_query($conn, "SELECT invoice_number, created_by FROM " . APP_SCHEMA . ".finance_payment WHERE id = '$finance_payment_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    $doc       = $doc_check ? mysqli_fetch_assoc($doc_check) : null;

    $result = rejectDualApproval($conn, APP_SCHEMA . '.finance_payment', $finance_payment_id, $company_id, $username, $app_role_id);

    if ($result['code'] !== 200) {
        jsonResponse($result['code'], $result['message'], isset($result['error']) ? ['error' => $result['error']] : []);
        return;
    }

    $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
    insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id, 'rejected', $username, $notes);
    invalidateApprovalTokens($conn, 'finance_payment', $finance_payment_id);

    $rejector_name   = resolveDisplayName($conn, $username);
    $reason_text     = $notes ? " Alasan: $notes." : '';
    $invoice_display = $doc['invoice_number'] ?? $finance_payment_id;
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_rejected',
        'source_module'      => 'finance_payment',
        'source_document_id' => $finance_payment_id,
        'title'              => 'Finance Payment Ditolak',
        'body'               => "Dokumen Finance Payment *$invoice_display* *ditolak* oleh $rejector_name.$reason_text",
        'created_by'         => $username,
        'recipients'         => $doc ? [$doc['created_by']] : [],
    ]);

    jsonResponse(200, 'Finance payment rejected successfully');
}

// ── Pembatalan pembayaran posted (D16 / BE-33) ────────────────────────────────
// Alasan wajib, dua tanda tangan, dan jurnal pembalik untuk jurnal pelunasan. Helper: helpers/finance_void.php.
// Pembayaran yang dibatalkan berstatus 'voided' dan tidak lagi mengurangi tagihan invoice.

function requestVoidFinancePayment($conn, $finance_payment_id, $input, $username, $company_id) {
    try {
        $reason = financeVoidReason(is_array($input) ? $input : []);
    } catch (BusinessRuleException $e) {
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    }

    txBegin($conn);
    try {
        $result = requestFinanceVoid($conn, APP_SCHEMA . '.finance_payment', $finance_payment_id, $company_id, $username, $reason);
        if ($result !== null) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message']);
            return;
        }
        insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id, 'void_requested', $username, $reason);
        txCommit($conn);
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance payment void request failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to request void', safeErrorResponse($e));
        return;
    }

    $doc_check = mysqli_query($conn, "SELECT invoice_number, created_by FROM " . APP_SCHEMA . ".finance_payment WHERE id = '" . mysqli_real_escape_string($conn, $finance_payment_id) . "' LIMIT 1");
    $doc       = $doc_check ? mysqli_fetch_assoc($doc_check) : null;
    $invoice_display = $doc['invoice_number'] ?? $finance_payment_id;
    notify($conn, [
        'company_id'         => $company_id,
        'type'               => 'approval_pending',
        'source_module'      => 'finance_payment',
        'source_document_id' => $finance_payment_id,
        'title'              => 'Finance Payment — Permintaan Pembatalan',
        'body'               => "Dokumen Finance Payment *$invoice_display* diajukan untuk dibatalkan. Alasan: $reason. Diperlukan persetujuan Bapak/Ibu.",
        'created_by'         => $username,
        'recipients'         => resolveApprovalRecipients($conn, $company_id, 'finance_payment'),
    ]);

    jsonResponse(200, 'Void request submitted; waiting for approval', ['void_status' => 'requested']);
}

function approveVoidFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id) {
    // MFA step-up dengan identifier terpisah dari approval biasa (lihat approveVoidFinanceTransaction).
    $gate = requireApprovalStepUp($conn, $username, $app_role_id, APP_SCHEMA . '.finance_payment:void', $finance_payment_id, $input, getUserIP());
    if ($gate !== null) {
        jsonResponse($gate['code'], $gate['message'], ['error' => $gate['error'], 'channel' => $gate['channel'] ?? null]);
        return;
    }

    txBegin($conn);
    try {
        $result = approveFinanceVoid($conn, APP_SCHEMA . '.finance_payment', 'finance_payment', $finance_payment_id, $company_id, $username, $app_role_id);
        if ($result['code'] !== 200) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message']);
            return;
        }
        $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id,
            $result['void_status'] === 'voided' ? 'voided' : "void_approved_{$result['slot']}", $username, $notes);
        txCommit($conn);
    } catch (BusinessRuleException $e) {
        txRollback($conn);
        jsonResponse($e->getCode(), $e->getMessage());
        return;
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance payment void approval failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to process void approval');
        return;
    }

    if ($result['void_status'] === 'voided') {
        $doc_check = mysqli_query($conn, "SELECT invoice_number, created_by FROM " . APP_SCHEMA . ".finance_payment WHERE id = '" . mysqli_real_escape_string($conn, $finance_payment_id) . "' LIMIT 1");
        $doc       = $doc_check ? mysqli_fetch_assoc($doc_check) : null;
        $invoice_display = $doc['invoice_number'] ?? $finance_payment_id;
        notify($conn, [
            'company_id'         => $company_id,
            'type'               => 'approval_approved',
            'source_module'      => 'finance_payment',
            'source_document_id' => $finance_payment_id,
            'title'              => 'Finance Payment Dibatalkan',
            'body'               => "Dokumen Finance Payment *$invoice_display* telah *dibatalkan* dan jurnal pembaliknya sudah dibuat.",
            'created_by'         => $username,
            'recipients'         => $doc ? [$doc['created_by']] : [],
        ]);
    }

    jsonResponse(200, $result['message'], ['void_status' => $result['void_status'], 'approved_slot' => $result['slot'] ?? null]);
}

function rejectVoidFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id) {
    txBegin($conn);
    try {
        $result = rejectFinanceVoid($conn, APP_SCHEMA . '.finance_payment', $finance_payment_id, $company_id, $username, $app_role_id);
        if ($result['code'] !== 200) {
            txRollback($conn);
            jsonResponse($result['code'], $result['message']);
            return;
        }
        $notes = isset($input['notes']) && trim($input['notes']) !== '' ? trim($input['notes']) : null;
        insertAuditLog($conn, $company_id, 'finance_payment', $finance_payment_id, 'void_rejected', $username, $notes);
        txCommit($conn);
    } catch (Exception $e) {
        txRollback($conn);
        error_log('Finance payment void reject failed: ' . $e->getMessage());
        jsonResponse(500, 'Failed to reject void');
        return;
    }
    jsonResponse(200, $result['message'], ['void_status' => null]);
}

// BE-NTF-03: notification/approvals.php memuat file ini hanya untuk fungsi approve/reject.
// Router di bawah tidak boleh jalan dalam mode itu.
if (aluriaInternalCallActive()) {
    return;
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
$username    = currentActorId($authUser);
requireModuleWrite($conn, $authUser['app_role_id'] ?? null, 'finance_payment', $method);
requireModuleView($conn, $authUser['app_role_id'] ?? null, 'finance_payment', $method); // R2-BE-24
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$finance_payment_id = !empty(route_action()) ? route_action() : null;
$sub_action          = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($finance_payment_id === 'outstanding-invoices') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        getOutstandingInvoices($conn, $company_id, $_GET);

    } elseif ($finance_payment_id === 'export') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        exportFinancePayments($conn, $company_id, $_GET);

    } elseif ($finance_payment_id === 'batch') {
        if ($method !== 'POST') { methodNotAllowed(['POST']); }
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        createFinancePaymentBatch($conn, $input, $username, $company_id);

    } elseif ($finance_payment_id && $sub_action !== '') {
        $input = in_array($method, ['POST', 'PUT', 'PATCH'])
            ? (json_decode(file_get_contents('php://input'), true) ?? [])
            : [];

        switch ($sub_action) {
            case 'approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                approveFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id);
                break;
            case 'reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                rejectFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id);
                break;
            case 'void-request':
                if ($method !== 'POST') { methodNotAllowed(['POST']); }
                requestVoidFinancePayment($conn, $finance_payment_id, $input, $username, $company_id);
                break;
            case 'void-approve':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                approveVoidFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id);
                break;
            case 'void-reject':
                if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
                rejectVoidFinancePayment($conn, $finance_payment_id, $input, $username, $app_role_id, $company_id);
                break;
            default:
                jsonResponse(404, 'Route not found');
        }

    } elseif ($finance_payment_id) {
        switch ($method) {
            case 'GET':
                getDetailFinancePayment($conn, $finance_payment_id, $company_id);
                break;
            case 'PUT':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                updateFinancePayment($conn, $finance_payment_id, $input, $username, $company_id);
                break;
            case 'DELETE':
                deleteFinancePayment($conn, $finance_payment_id, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'PUT', 'DELETE']);
        }
    } else {
        switch ($method) {
            case 'GET':
                getAllFinancePayments($conn, $company_id, $_GET);
                break;
            case 'POST':
                $input = json_decode(file_get_contents('php://input'), true) ?? [];
                createFinancePayment($conn, $input, $username, $company_id);
                break;
            default:
                methodNotAllowed(['GET', 'POST']);
        }
    }

} catch (Exception $e) {
    handleModuleException($e);
}
