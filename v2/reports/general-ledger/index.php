<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/ledger_balance.php';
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

// Kondisi saldo awal (glOpeningCondition) dan aturan Laba Ditahan ada di helpers/ledger_balance.php, dipakai juga Neraca Saldo.

// Baris virtual Laba Ditahan: laba (rugi) sebelum 1 Januari tahun date_from. Akun pendapatan dan beban mulai dari
// nol tiap 1 Januari, jadi tanpa baris ini jumlah saldo akhir tidak seimbang. Null bila nol.
function fetchLedgerRetainedEarnings($conn, string $company_id, string $date_from): ?array {
    $rows = dbAll($conn, "SELECT ac.account_type, SUM(l.amount) AS prior_year_net
        FROM " . postedLedgerSubquery($company_id, null, $date_from) . " l
        JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = l.account_code_id AND ac.company_id = ?
        WHERE " . ledgerPriorYearCondition('ac.account_type', 'l.transaction_date', $date_from) . "
        GROUP BY ac.account_type", [$company_id]);
    $total = ledgerRetainedEarnings($rows);
    if (bccomp($total, '0', 2) === 0) {
        return null;
    }
    return [
        'account_code_id'   => null,
        'account_code'      => '',
        'account_code_name' => LEDGER_RETAINED_EARNINGS_LABEL,
        'account_type'      => 'equity',
        'opening_balance'   => $total,
        'period_movement'   => '0.00',
        'closing_balance'   => $total,
        'is_virtual'        => true,
        'before_date'       => ledgerNominalYearStart($date_from),
    ];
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
        'retained_earnings' => fetchLedgerRetainedEarnings($conn, $company_id, $date_from),
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
            'truncated'   => $paging['all'] && $total > $limit, // BE-95: limit=all dipotong di LIST_ALL_MAX_ROWS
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

    // BE-06: sumber sama dengan ringkasan (postedLedgerSubquery). Voucher sudah berjurnal sendiri (v77).
    $combined = postedLedgerDetailSubquery($company_id, $date_to) . " combined";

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
        ORDER BY transaction_date ASC, created_at ASC, id ASC LIMIT $limit OFFSET $offset");
    // Jumlah baris dan total mutasi seluruh periode: saldo akhir tidak boleh bergantung pada halaman yang dibuka.
    $period_row      = dbOne($conn, "SELECT COUNT(*) AS total, COALESCE(SUM(amount), 0) AS movement FROM $combined WHERE $where");
    $total           = (int)($period_row['total'] ?? 0);
    $period_movement = bcadd((string)($period_row['movement'] ?? '0'), '0', 2);

    $preceding_balance = 0;
    if ($offset > 0) {
        $preceding_result = mysqli_query($conn, "SELECT COALESCE(SUM(t.account_amount), 0) AS preceding_balance
            FROM (
                SELECT amount AS account_amount
                FROM $combined
                WHERE $where
                ORDER BY transaction_date ASC, created_at ASC, id ASC LIMIT $offset
            ) t");
        $preceding_balance = bcadd(mysqli_fetch_assoc($preceding_result)['preceding_balance'], '0', 2);
    }

    $running_balance = bcadd($opening_balance, $preceding_balance, 2);
    $page_movement   = '0.00';
    $transactions    = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($transactions as &$row) {
        $row['account_amount']  = bcadd($row['account_amount'], '0', 2);
        $running_balance       = bcadd($running_balance, $row['account_amount'], 2);
        $row['running_balance'] = $running_balance;
        $page_movement          = bcadd($page_movement, $row['account_amount'], 2);
    }
    unset($row);

    jsonResponse(200, 'General ledger account found', array_merge($account, [
        'date_from'       => $date_from,
        'date_to'         => $date_to,
        'opening_balance' => $opening_balance,
        'period_movement' => $period_movement,
        'transactions'    => $transactions,
    ], ledgerPageBalances($opening_balance, $period_movement, (string)$preceding_balance, $page_movement), [
        'pagination'      => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
            'truncated'   => $paging['all'] && $total > $limit, // BE-95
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

    $retained = fetchLedgerRetainedEarnings($conn, $company_id, $date_from);
    if ($retained !== null) {
        $sheet->setCellValue("C$row", $retained['account_code_name'] . ' (laba/rugi sebelum ' . formatIndonesianDate($retained['before_date']) . ')');
        setNumericCell($sheet, "D$row", $retained['opening_balance'], 2);
        setNumericCell($sheet, "E$row", $retained['period_movement'], 2);
        setNumericCell($sheet, "F$row", $retained['closing_balance'], 2);
        $sheet->getStyle("A$row:F$row")->getFont()->setItalic(true);
        $sheet->getStyle("A$row:F$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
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

    // BE-06: rincian export memakai sumber yang sama dengan layar (postedLedgerDetailSubquery).
    $combined = postedLedgerDetailSubquery($company_id, $date_to) . " combined";

    $opening_result = mysqli_query($conn, "SELECT COALESCE(SUM(amount), 0) AS opening_balance
        FROM $combined
        WHERE account_code_id = '$account_code_id' AND " . glOpeningCondition("'" . $account['account_type'] . "'", 'transaction_date', $date_from) . "");
    $opening_balance = bcadd(mysqli_fetch_assoc($opening_result)['opening_balance'], '0', 2);

    $result = mysqli_query($conn, "SELECT transaction_date, reference_number, document_number, memo, source, amount AS account_amount
        FROM $combined
        WHERE account_code_id = '$account_code_id' AND amount <> 0 AND transaction_date BETWEEN '$date_from' AND '$date_to'
        ORDER BY transaction_date ASC, created_at ASC, id ASC");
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
