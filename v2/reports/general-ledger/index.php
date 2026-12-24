<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// v77 (butir 5): akun yang sudah dihapus tetap tampil kalau punya mutasi posted sampai date_to,
// supaya buku besar cocok dengan neraca dan laba rugi. Akun terhapus tanpa mutasi tetap disembunyikan.
function glAccountVisibilitySql(string $company_id, string $date_to): string {
    return "(ac.deleted_at IS NULL OR EXISTS (
            SELECT 1 FROM " . postedLedgerSubquery($company_id, null, $date_to) . " vis
            WHERE vis.account_code_id = ac.id AND vis.transaction_date <= '$date_to'))";
}

// BE-RPT-11: kondisi mutasi untuk saldo awal (sebelum date_from).
// Akun neraca (aset, liabilitas, ekuitas) membawa saldo dari awal waktu.
// Akun nominal (pendapatan, beban) hanya membawa mutasi sejak 1 Januari tahun date_from, karena saldonya
// ditutup tiap tahun. Belum ada setting tahun fiskal, jadi tahun buku = tahun kalender.
// $account_type_expr: ekspresi SQL untuk tipe akun (kolom, atau literal '...').
function glOpeningCondition(string $account_type_expr, string $date_column, string $date_from): string {
    $nominal_from = substr($date_from, 0, 4) . '-01-01';
    return "$date_column < '$date_from' AND ($account_type_expr NOT IN ('revenue', 'expense') OR $date_column >= '$nominal_from')";
}

// Sama dengan cleanMemo() di FE: buang UUID internal dari memo jurnal dan rapikan token tipe dokumen.
// Memo jurnal otomatis berbentuk "Pengakuan piutang - sales_invoice <uuid>".
function glCleanMemo(?string $memo): string {
    $memo = preg_replace('/\s*\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '', (string)$memo);
    $memo = preg_replace('/\b(sales|purchase)_invoice\b/', '$1 invoice', $memo);
    return trim(preg_replace('/\s{2,}/', ' ', $memo));
}

function getAllGeneralLedgerAccounts($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $where = "ac.company_id = '$company_id' AND " . glAccountVisibilitySql($company_id, $date_to);

    $result = mysqli_query($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name, ac.account_type,
            COALESCE(SUM(CASE WHEN " . glOpeningCondition('ac.account_type', 'combined.transaction_date', $date_from) . " THEN combined.amount ELSE 0 END), 0) AS opening_balance,
            COALESCE(SUM(CASE WHEN combined.transaction_date BETWEEN '$date_from' AND '$date_to' THEN combined.amount ELSE 0 END), 0) AS period_movement
        FROM " . APP_SCHEMA . ".account_code ac
        LEFT JOIN " . postedLedgerSubquery($company_id, null, $date_to) . " combined ON combined.account_code_id = ac.id AND combined.transaction_date <= '$date_to'
        WHERE $where
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.account_type
        ORDER BY ac.account_code ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".account_code ac WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($data as &$row) {
        $row['opening_balance']  = bcadd($row['opening_balance'], '0', 2);
        $row['period_movement']  = bcadd($row['period_movement'], '0', 2);
        $row['closing_balance']  = bcadd($row['opening_balance'], $row['period_movement'], 2);
    }

    jsonResponse(200, 'General ledger found', [
        'date_from'  => $date_from,
        'date_to'    => $date_to,
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function getDetailGeneralLedgerAccount($conn, $account_code_id, $company_id, $params) {
    $account_code_id = mysqli_real_escape_string($conn, $account_code_id);

    $account_result = mysqli_query($conn, "SELECT id AS account_code_id, account_code, account_code_name, account_type
        FROM " . APP_SCHEMA . ".account_code
        WHERE id = '$account_code_id' AND company_id = '$company_id' LIMIT 1"); // akun terhapus tetap bisa dibuka kalau punya mutasi (butir 5)
    if (!$account_result || mysqli_num_rows($account_result) === 0) {
        jsonResponse(404, 'Account code not found');
        return;
    }
    $account = mysqli_fetch_assoc($account_result);

    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $combined = "(
            SELECT ftd.id, ftd.account_code_id, ftd.amount, ft.transaction_date, ft.created_at,
                   ft.voucher_number AS reference_number, NULL AS document_number, ft.memo, 'cash_transaction' AS source, NULL AS source_module, NULL AS source_document_id
            FROM " . APP_SCHEMA . ".finance_transaction_detail ftd
            JOIN " . APP_SCHEMA . ".finance_transaction ft ON ft.id = ftd.finance_transaction_id AND ft.deleted_at IS NULL AND ft.transaction_status = 'posted'
            WHERE ftd.deleted_at IS NULL AND ft.company_id = '$company_id'
            UNION ALL
            SELECT gjd.id, gjd.account_code_id, gjd.amount, gj.transaction_date, gj.created_at,
                   gj.journal_number AS reference_number, COALESCE(si.invoice_display_number, pi.invoice_display_number) AS document_number, gj.memo, 'general_journal' AS source, gj.source_module, gj.source_document_id
            FROM " . APP_SCHEMA . ".general_journal_detail gjd
            JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            LEFT JOIN " . APP_SCHEMA . ".sales_invoice si ON gj.source_module = 'sales_invoice' AND si.id = gj.source_document_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_invoice pi ON gj.source_module = 'purchase_invoice' AND pi.id = gj.source_document_id
            WHERE gjd.deleted_at IS NULL AND gj.company_id = '$company_id'
        ) combined";

    $opening_result = mysqli_query($conn, "SELECT COALESCE(SUM(amount), 0) AS opening_balance
        FROM $combined
        WHERE account_code_id = '$account_code_id' AND " . glOpeningCondition("'" . $account['account_type'] . "'", 'transaction_date', $date_from) . "");
    $opening_balance = bcadd(mysqli_fetch_assoc($opening_result)['opening_balance'], '0', 2);

    $paging = resolveListPaging($params);

    $page   = $paging['page'];

    $limit  = $paging['limit'];

    $offset = $paging['offset'];

    // Zero-amount lines do not move the balance; leave them out so the ledger and its pager count only real movements.
    $where = "account_code_id = '$account_code_id' AND amount <> 0 AND transaction_date BETWEEN '$date_from' AND '$date_to'";

    $result = mysqli_query($conn, "SELECT id, transaction_date, reference_number, document_number, memo, source, source_module, source_document_id, amount AS account_amount
        FROM $combined
        WHERE $where
        ORDER BY transaction_date ASC, created_at ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM $combined WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    $preceding_balance = 0;
    if ($offset > 0) {
        $preceding_result = mysqli_query($conn, "SELECT COALESCE(SUM(t.account_amount), 0) AS preceding_balance
            FROM (
                SELECT amount AS account_amount
                FROM $combined
                WHERE $where
                ORDER BY transaction_date ASC, created_at ASC LIMIT $offset
            ) t");
        $preceding_balance = bcadd(mysqli_fetch_assoc($preceding_result)['preceding_balance'], '0', 2);
    }

    $running_balance = bcadd($opening_balance, $preceding_balance, 2);
    $transactions    = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($transactions as &$row) {
        $row['account_amount']  = bcadd($row['account_amount'], '0', 2);
        $running_balance       = bcadd($running_balance, $row['account_amount'], 2);
        $row['running_balance'] = $running_balance;
    }

    jsonResponse(200, 'General ledger account found', array_merge($account, [
        'date_from'       => $date_from,
        'date_to'         => $date_to,
        'opening_balance' => $opening_balance,
        'transactions'    => $transactions,
        'closing_balance' => $running_balance,
        'pagination'      => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]));
}

function exportGeneralLedgerSummary($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $where = "ac.company_id = '$company_id' AND " . glAccountVisibilitySql($company_id, $date_to);

    $result = mysqli_query($conn, "SELECT ac.account_code, ac.account_code_name, ac.account_type,
            COALESCE(SUM(CASE WHEN " . glOpeningCondition('ac.account_type', 'combined.transaction_date', $date_from) . " THEN combined.amount ELSE 0 END), 0) AS opening_balance,
            COALESCE(SUM(CASE WHEN combined.transaction_date BETWEEN '$date_from' AND '$date_to' THEN combined.amount ELSE 0 END), 0) AS period_movement
        FROM " . APP_SCHEMA . ".account_code ac
        LEFT JOIN " . postedLedgerSubquery($company_id, null, $date_to) . " combined ON combined.account_code_id = ac.id AND combined.transaction_date <= '$date_to'
        WHERE $where
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.account_type
        ORDER BY ac.account_code ASC");
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'BUKU BESAR');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:F1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:F2');

    $headers = ['No', 'Kode Akun', 'Nama Akun', 'Saldo Awal', 'Pergerakan', 'Saldo Akhir'];
    $sheet->fromArray($headers, null, 'A4');
    $sheet->getStyle('A4:F4')->getFont()->setBold(true);
    $sheet->getStyle('A4:F4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A4:F4')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row = 5;
    $no  = 1;
    foreach ($rows as $account) {
        $opening_balance = bcadd($account['opening_balance'], '0', 2);
        $period_movement = bcadd($account['period_movement'], '0', 2);
        $closing_balance = bcadd($opening_balance, $period_movement, 2);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $account['account_code']);
        $sheet->setCellValue("C$row", $account['account_code_name']);
        setNumericCell($sheet, "D$row", $opening_balance, 2);
        setNumericCell($sheet, "E$row", $period_movement, 2);
        setNumericCell($sheet, "F$row", $closing_balance, 2);
        $sheet->getStyle("A$row:F$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $row++;
        $no++;
    }

    foreach (range('A', 'F') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'buku_besar_' . sanitizeFilename("{$date_from}_{$date_to}") . '.xlsx');
}

function exportGeneralLedgerDetail($conn, $account_code_id, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    $account_code_id = mysqli_real_escape_string($conn, $account_code_id);

    $account_result = mysqli_query($conn, "SELECT id AS account_code_id, account_code, account_code_name, account_type
        FROM " . APP_SCHEMA . ".account_code
        WHERE id = '$account_code_id' AND company_id = '$company_id' LIMIT 1"); // akun terhapus tetap bisa dibuka kalau punya mutasi (butir 5)
    if (!$account_result || mysqli_num_rows($account_result) === 0) {
        jsonResponse(404, 'Account code not found');
        return;
    }
    $account = mysqli_fetch_assoc($account_result);

    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $combined = "(
            SELECT ftd.account_code_id, ftd.amount, ft.transaction_date, ft.created_at,
                   ft.voucher_number AS reference_number, NULL AS document_number, ft.memo, 'Transaksi Kas/Bank' AS source
            FROM " . APP_SCHEMA . ".finance_transaction_detail ftd
            JOIN " . APP_SCHEMA . ".finance_transaction ft ON ft.id = ftd.finance_transaction_id AND ft.deleted_at IS NULL AND ft.transaction_status = 'posted'
            WHERE ftd.deleted_at IS NULL AND ft.company_id = '$company_id'
            UNION ALL
            SELECT gjd.account_code_id, gjd.amount, gj.transaction_date, gj.created_at,
                   gj.journal_number AS reference_number, COALESCE(si.invoice_display_number, pi.invoice_display_number) AS document_number, gj.memo, 'Jurnal Umum' AS source
            FROM " . APP_SCHEMA . ".general_journal_detail gjd
            JOIN " . APP_SCHEMA . ".general_journal gj ON gj.id = gjd.general_journal_id AND gj.deleted_at IS NULL AND gj.transaction_status = 'posted'
            LEFT JOIN " . APP_SCHEMA . ".sales_invoice si ON gj.source_module = 'sales_invoice' AND si.id = gj.source_document_id
            LEFT JOIN " . APP_SCHEMA . ".purchase_invoice pi ON gj.source_module = 'purchase_invoice' AND pi.id = gj.source_document_id
            WHERE gjd.deleted_at IS NULL AND gj.company_id = '$company_id'
        ) combined";

    $opening_result = mysqli_query($conn, "SELECT COALESCE(SUM(amount), 0) AS opening_balance
        FROM $combined
        WHERE account_code_id = '$account_code_id' AND " . glOpeningCondition("'" . $account['account_type'] . "'", 'transaction_date', $date_from) . "");
    $opening_balance = bcadd(mysqli_fetch_assoc($opening_result)['opening_balance'], '0', 2);

    $result = mysqli_query($conn, "SELECT transaction_date, reference_number, document_number, memo, source, amount AS account_amount
        FROM $combined
        WHERE account_code_id = '$account_code_id' AND amount <> 0 AND transaction_date BETWEEN '$date_from' AND '$date_to'
        ORDER BY transaction_date ASC, created_at ASC");
    $transactions = mysqli_fetch_all($result, MYSQLI_ASSOC);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'BUKU BESAR');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:G1');

    $sheet->setCellValue('A2', $account['account_code'] . ' - ' . $account['account_code_name']);
    $sheet->mergeCells('A2:G2');
    $sheet->setCellValue('A3', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A3:G3');

    $headers = ['No', 'Tanggal', 'No Referensi', 'No Dokumen', 'Memo', 'Sumber', 'Jumlah'];
    $sheet->fromArray($headers, null, 'A5');
    $sheet->getStyle('A5:G5')->getFont()->setBold(true);
    $sheet->getStyle('A5:G5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A5:G5')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row = 6;
    $sheet->setCellValue("F$row", 'Saldo Awal');
    setNumericCell($sheet, "G$row", $opening_balance, 2);
    $sheet->getStyle("F$row:G$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    $no              = 1;
    $running_balance = $opening_balance;
    foreach ($transactions as $item) {
        $account_amount   = bcadd($item['account_amount'], '0', 2);
        $running_balance = bcadd($running_balance, $account_amount, 2);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['transaction_date']);
        $sheet->setCellValue("C$row", $item['reference_number'] ?? '-');
        $sheet->setCellValue("D$row", $item['document_number'] ?? '-');
        $sheet->setCellValue("E$row", glCleanMemo($item['memo']) ?: '-');
        $sheet->setCellValue("F$row", $item['source']);
        setNumericCell($sheet, "G$row", $account_amount, 2);
        $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $row++;
        $no++;
    }

    $sheet->setCellValue("F$row", 'Saldo Akhir');
    setNumericCell($sheet, "G$row", $running_balance, 2);
    $sheet->getStyle("F$row:G$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    foreach (range('A', 'G') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'buku_besar_' . sanitizeFilename($account['account_code'] . "_{$date_from}_{$date_to}") . '.xlsx');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}
if ($method !== 'GET') {
    methodNotAllowed(['GET']);
    exit;
}

$account_code_id = !empty(route_action()) ? route_action() : null;
$sub_action      = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.general_ledger.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if ($account_code_id === 'export') {
        exportGeneralLedgerSummary($conn, $company_id, $_GET);
    } elseif ($account_code_id && $sub_action === 'export') {
        exportGeneralLedgerDetail($conn, $account_code_id, $company_id, $_GET);
    } elseif ($account_code_id) {
        getDetailGeneralLedgerAccount($conn, $account_code_id, $company_id, $_GET);
    } else {
        getAllGeneralLedgerAccounts($conn, $company_id, $_GET);
    }
} catch (Exception $e) {
    handleModuleException($e);
}
