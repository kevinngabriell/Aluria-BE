<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/fx_rate.php';
require_once __DIR__ . '/../../helpers/ledger_balance.php'; // ledgerPageBalances
require_once __DIR__ . '/../../helpers/cash_book.php'; // BE-DSH-02: sumber buku kas bersama (dipakai juga dashboard)
require_once __DIR__ . '/../../helpers/cache.php'; // BE-94: saldo awal per bulan

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

function getAllCashBooks($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $where = "ba.company_id = '$company_id' AND ba.deleted_at IS NULL";
    $union = buildCashBookUnion($company_id, null, $date_to); // BE-94: semua pembacaan di sini berhenti di date_to

    $result = mysqli_query($conn, "SELECT ba.id AS bank_account_id, ba.bank_name, ba.bank_number,
            COALESCE(SUM(CASE WHEN cb.transaction_date < '$date_from' THEN cb.signed_amount ELSE 0 END), 0) AS opening_balance,
            COALESCE(SUM(CASE WHEN cb.transaction_date BETWEEN '$date_from' AND '$date_to' THEN cb.signed_amount ELSE 0 END), 0) AS period_movement
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN ($union) cb ON cb.bank_account_id = ba.id
        WHERE $where
        GROUP BY ba.id, ba.bank_name, ba.bank_number
        ORDER BY ba.bank_name ASC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".bank_account ba WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($data as &$row) {
        $row['opening_balance'] = bcadd($row['opening_balance'], '0', 2);
        $row['period_movement'] = bcadd($row['period_movement'], '0', 2);
        $row['closing_balance'] = bcadd($row['opening_balance'], $row['period_movement'], 2);
    }

    jsonResponse(200, 'Cash books found', [
        'date_from'  => $date_from,
        'date_to'    => $date_to,
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil($total / $limit),
            'truncated'   => $paging['all'] && $total > $limit, // BE-95
        ],
    ]);
}

function getDetailCashBook($conn, $bank_account_id, $company_id, $params) {
    $bank_account_id = mysqli_real_escape_string($conn, $bank_account_id);

    $bank_result = mysqli_query($conn, "SELECT id AS bank_account_id, bank_name, bank_number
        FROM " . APP_SCHEMA . ".bank_account
        WHERE id = '$bank_account_id' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (!$bank_result || mysqli_num_rows($bank_result) === 0) {
        jsonResponse(404, 'Bank account not found');
        return;
    }
    $bank_account = mysqli_fetch_assoc($bank_result);

    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $union = buildCashBookUnion($company_id, null, $date_to); // BE-94: semua pembacaan di sini berhenti di date_to

    // BE-94: saldo awal per bulan dicache. Hanya untuk periode yang sudah lewat (sebelum bulan berjalan),
    // supaya saldo bulan berjalan selalu dihitung ulang. TTL 300 detik: transaksi yang di-backdate ke bulan
    // tertutup akan terlihat paling lambat setelah 5 menit (lihat helpers/cache.php, no-op tanpa Redis).
    $opening_cache_key = "cashbook:opening:$company_id:$bank_account_id:$date_from";
    $is_closed_period  = $date_from < date('Y-m-01');
    $opening_balance   = $is_closed_period ? cacheGet($opening_cache_key) : null;
    if (!is_string($opening_balance)) {
        $opening_result  = mysqli_query($conn, "SELECT COALESCE(SUM(cb.signed_amount), 0) AS opening_balance
            FROM ($union) cb
            WHERE cb.bank_account_id = '$bank_account_id' AND cb.transaction_date < '$date_from'");
        $opening_balance = bcadd(mysqli_fetch_assoc($opening_result)['opening_balance'], '0', 2);
        if ($is_closed_period) cacheSet($opening_cache_key, $opening_balance, 300);
    }

    $paging = resolveListPaging($params);

    $page   = $paging['page'];

    $limit  = $paging['limit'];

    $offset = $paging['offset'];

    $where = "cb.bank_account_id = '$bank_account_id' AND cb.transaction_date BETWEEN '$date_from' AND '$date_to'";

    $result = mysqli_query($conn, "SELECT cb.transaction_date, cb.reference_number, cb.cheque_number, cb.party_name, cb.memo, d.description, cb.signed_amount
        FROM ($union) cb
        LEFT JOIN (" . buildCashBookDescriptionSql($company_id) . ") d ON d.finance_transaction_id = cb.source_id
        WHERE $where
        ORDER BY cb.transaction_date ASC, cb.created_at ASC, cb.row_id ASC LIMIT $limit OFFSET $offset");
    // Jumlah baris dan total mutasi seluruh periode: saldo akhir tidak boleh bergantung pada halaman yang dibuka.
    $period_row      = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COUNT(*) AS total, COALESCE(SUM(cb.signed_amount), 0) AS movement FROM ($union) cb WHERE $where"));
    $total           = (int)$period_row['total'];
    $period_movement = bcadd((string)$period_row['movement'], '0', 2);

    $preceding_balance = 0;
    if ($offset > 0) {
        $preceding_result = mysqli_query($conn, "SELECT COALESCE(SUM(t.signed_amount), 0) AS preceding_balance
            FROM (
                SELECT cb.signed_amount
                FROM ($union) cb
                WHERE $where
                ORDER BY cb.transaction_date ASC, cb.created_at ASC, cb.row_id ASC LIMIT $offset
            ) t");
        $preceding_balance = bcadd(mysqli_fetch_assoc($preceding_result)['preceding_balance'], '0', 2);
    }

    $running_balance = bcadd($opening_balance, $preceding_balance, 2);
    $page_movement   = '0.00';
    $transactions    = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($transactions as &$row) {
        $row['signed_amount']   = bcadd($row['signed_amount'], '0', 2);
        $running_balance       = bcadd($running_balance, $row['signed_amount'], 2);
        $row['running_balance'] = $running_balance;
        $page_movement          = bcadd($page_movement, $row['signed_amount'], 2);
    }
    unset($row);

    jsonResponse(200, 'Cash book found', array_merge($bank_account, [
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

function exportCashBookSummary($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $where = "ba.company_id = '$company_id' AND ba.deleted_at IS NULL";
    $union = buildCashBookUnion($company_id, null, $date_to); // BE-94: semua pembacaan di sini berhenti di date_to

    $result = mysqli_query($conn, "SELECT ba.bank_name, ba.bank_number,
            COALESCE(SUM(CASE WHEN cb.transaction_date < '$date_from' THEN cb.signed_amount ELSE 0 END), 0) AS opening_balance,
            COALESCE(SUM(CASE WHEN cb.transaction_date BETWEEN '$date_from' AND '$date_to' THEN cb.signed_amount ELSE 0 END), 0) AS period_movement
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN ($union) cb ON cb.bank_account_id = ba.id
        WHERE $where
        GROUP BY ba.id, ba.bank_name, ba.bank_number
        ORDER BY ba.bank_name ASC");
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'BUKU KAS');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:E1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:E2');

    $headers = ['No', 'Bank', 'Saldo Awal', 'Pergerakan', 'Saldo Akhir'];
    $sheet->fromArray($headers, null, 'A4');
    $sheet->getStyle('A4:E4')->getFont()->setBold(true);
    $sheet->getStyle('A4:E4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A4:E4')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row              = 5;
    $no               = 1;
    $total_opening    = '0.00';
    $total_movement   = '0.00';
    $total_closing    = '0.00';
    foreach ($rows as $account) {
        $opening_balance = bcadd($account['opening_balance'], '0', 2);
        $period_movement = bcadd($account['period_movement'], '0', 2);
        $closing_balance = bcadd($opening_balance, $period_movement, 2);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $account['bank_name'] . ' - ' . ($account['bank_number'] ?? '-'));
        setNumericCell($sheet, "C$row", $opening_balance, 2);
        setNumericCell($sheet, "D$row", $period_movement, 2);
        setNumericCell($sheet, "E$row", $closing_balance, 2);
        $sheet->getStyle("A$row:E$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $total_opening  = bcadd($total_opening, $opening_balance, 2);
        $total_movement = bcadd($total_movement, $period_movement, 2);
        $total_closing  = bcadd($total_closing, $closing_balance, 2);
        $row++;
        $no++;
    }

    $sheet->setCellValue("B$row", 'TOTAL');
    setNumericCell($sheet, "C$row", $total_opening, 2);
    setNumericCell($sheet, "D$row", $total_movement, 2);
    setNumericCell($sheet, "E$row", $total_closing, 2);
    $sheet->getStyle("B$row:E$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:E$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    foreach (range('A', 'E') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'buku_kas_' . sanitizeFilename("{$date_from}_{$date_to}") . '.xlsx');
}

function exportCashBookDetail($conn, $bank_account_id, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    $bank_account_id = mysqli_real_escape_string($conn, $bank_account_id);

    $bank_result = mysqli_query($conn, "SELECT ba.id AS bank_account_id, ba.bank_name, ba.bank_number, COALESCE(cur.currency_name, 'IDR') AS currency_code
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        WHERE ba.id = '$bank_account_id' AND ba.company_id = '$company_id' AND ba.deleted_at IS NULL LIMIT 1");
    if (!$bank_result || mysqli_num_rows($bank_result) === 0) {
        jsonResponse(404, 'Bank account not found');
        return;
    }
    $bank_account = mysqli_fetch_assoc($bank_result);

    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $union = buildCashBookUnion($company_id, null, $date_to); // BE-94: semua pembacaan di sini berhenti di date_to

    $opening_result = mysqli_query($conn, "SELECT COALESCE(SUM(cb.signed_amount), 0) AS opening_balance
        FROM ($union) cb
        WHERE cb.bank_account_id = '$bank_account_id' AND cb.transaction_date < '$date_from'");
    $opening_balance = bcadd(mysqli_fetch_assoc($opening_result)['opening_balance'], '0', 2);

    $result = mysqli_query($conn, "SELECT cb.transaction_date, cb.reference_number, cb.cheque_number, cb.party_name, cb.memo, d.description, cb.signed_amount
        FROM ($union) cb
        LEFT JOIN (" . buildCashBookDescriptionSql($company_id) . ") d ON d.finance_transaction_id = cb.source_id
        WHERE cb.bank_account_id = '$bank_account_id' AND cb.transaction_date BETWEEN '$date_from' AND '$date_to'
        ORDER BY cb.transaction_date ASC, cb.created_at ASC, cb.row_id ASC");
    $transactions = mysqli_fetch_all($result, MYSQLI_ASSOC);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'BUKU KAS');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:G1');

    $sheet->setCellValue('A2', $bank_account['bank_name'] . ' - ' . ($bank_account['bank_number'] ?? '-'));
    $sheet->mergeCells('A2:G2');
    $sheet->setCellValue('A3', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A3:G3');
    // Mata uang rekening. Semua nilai di kolom Jumlah sudah dalam IDR (kurs voucher/pembayaran).
    $sheet->setCellValue('A4', 'Mata uang rekening: ' . $bank_account['currency_code'] . ' (jumlah dalam IDR)');
    $sheet->mergeCells('A4:G4');

    $headers = ['No', 'Tanggal', 'No Referensi', 'No Cek', 'Pihak', 'Keterangan', 'Jumlah (IDR)'];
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
        $signed_amount    = bcadd($item['signed_amount'], '0', 2);
        $running_balance = bcadd($running_balance, $signed_amount, 2);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['transaction_date']);
        $sheet->setCellValue("C$row", $item['reference_number'] ?? '-');
        $sheet->setCellValue("D$row", $item['cheque_number'] ?? '-');
        $sheet->setCellValue("E$row", $item['party_name'] ?? '-');
        $sheet->setCellValue("F$row", $item['memo'] ?? $item['description'] ?? '-');
        setNumericCell($sheet, "G$row", $signed_amount, 2);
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

    streamXlsx($spreadsheet, 'buku_kas_' . sanitizeFilename($bank_account['bank_name'] . "_{$date_from}_{$date_to}") . '.xlsx');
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

$bank_account_id = !empty(route_action()) ? route_action() : null;
$sub_action      = route_param(4);

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.cash_book.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if ($bank_account_id === 'export') {
        exportCashBookSummary($conn, $company_id, $_GET);
    } elseif ($bank_account_id && $sub_action === 'export') {
        exportCashBookDetail($conn, $bank_account_id, $company_id, $_GET);
    } elseif ($bank_account_id) {
        getDetailCashBook($conn, $bank_account_id, $company_id, $_GET);
    } else {
        getAllCashBooks($conn, $company_id, $_GET);
    }
} catch (Exception $e) {
    handleModuleException($e);
}
