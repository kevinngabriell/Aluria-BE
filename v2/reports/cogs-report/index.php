<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/sales_profit_report.php'; // BE-RPT-10: tanggal dokumen, grup produk, margin

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// BE-RPT-10: periode memakai tanggal dokumen (so_date), dikelompokkan per product_id, hanya APPROVED.
// Margin = laba kotor / pendapatan (salesProfitMarginPercent). Definisi lengkap ada di helpers/sales_profit_report.php.
function cogsReportRowsSql(string $company_id, string $date_from, string $date_to): array {
    $where = "sp.company_id = '$company_id' AND sp.deleted_at IS NULL
              AND " . SALES_PROFIT_DOC_DATE_SQL . " BETWEEN '$date_from' AND '$date_to'";
    return [salesProfitApprovedFromSql(), $where];
}

function getCogsReport($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    [$from, $where] = cogsReportRowsSql($company_id, $date_from, $date_to);
    $group = SALES_PROFIT_PRODUCT_KEY_SQL;

    $result = mysqli_query($conn, "SELECT MAX(spi.product_id) AS product_id, MAX(spi.product_name) AS product_name,
            SUM(spi.quantity) AS quantity_sold,
            SUM(spi.price * spi.quantity) AS revenue,
            SUM(spi.landed_cost * spi.quantity) AS cogs
        FROM $from WHERE $where
        GROUP BY $group ORDER BY revenue DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(DISTINCT $group) AS total FROM $from WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    $data = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($data as &$row) {
        $row['quantity_sold']  = (float)$row['quantity_sold'];
        $row['revenue']        = bcadd($row['revenue'], '0', 2);
        $row['cogs']           = bcadd($row['cogs'], '0', 2);
        $row['gross_profit']   = bcsub($row['revenue'], $row['cogs'], 2);
        $row['margin_percent'] = salesProfitMarginPercent($row['revenue'], $row['gross_profit']);
    }

    $summary_result = mysqli_query($conn, "SELECT
            SUM(spi.price * spi.quantity) AS total_revenue,
            SUM(spi.landed_cost * spi.quantity) AS total_cogs
        FROM $from WHERE $where");
    $summary = mysqli_fetch_assoc($summary_result);
    $total_revenue      = bcadd($summary['total_revenue'] ?? '0', '0', 2);
    $total_cogs         = bcadd($summary['total_cogs'] ?? '0', '0', 2);
    $total_gross_profit = bcsub($total_revenue, $total_cogs, 2);

    jsonResponse(200, 'COGS report found', [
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
        'summary' => [
            'total_revenue'          => $total_revenue,
            'total_cogs'             => $total_cogs,
            'total_gross_profit'     => $total_gross_profit,
            'overall_margin_percent' => salesProfitMarginPercent($total_revenue, $total_gross_profit),
        ],
    ]);
}

function exportCogsReport($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    [$from, $where] = cogsReportRowsSql($company_id, $date_from, $date_to);
    $group = SALES_PROFIT_PRODUCT_KEY_SQL;

    $result = mysqli_query($conn, "SELECT MAX(spi.product_id) AS product_id, MAX(spi.product_name) AS product_name,
            SUM(spi.quantity) AS quantity_sold,
            SUM(spi.price * spi.quantity) AS revenue,
            SUM(spi.landed_cost * spi.quantity) AS cogs
        FROM $from WHERE $where
        GROUP BY $group ORDER BY revenue DESC");
    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'LAPORAN HARGA POKOK PENJUALAN (HPP)');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:F1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:F2');

    $headers = ['No', 'Produk', 'Qty Terjual', 'Pendapatan', 'HPP', 'Laba Kotor', 'Margin %'];
    $sheet->fromArray($headers, null, 'A4');
    $sheet->getStyle('A4:G4')->getFont()->setBold(true);
    $sheet->getStyle('A4:G4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A4:G4')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row                = 5;
    $no                 = 1;
    $total_revenue      = '0.00';
    $total_cogs         = '0.00';
    $total_gross_profit = '0.00';
    foreach ($rows as $item) {
        $quantity_sold = (float)$item['quantity_sold'];
        $revenue       = bcadd($item['revenue'], '0', 2);
        $cogs          = bcadd($item['cogs'], '0', 2);
        $gross_profit  = bcsub($revenue, $cogs, 2);
        $margin        = salesProfitMarginPercent($revenue, $gross_profit);

        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['product_name']);
        setNumericCell($sheet, "C$row", $quantity_sold, 0);
        setNumericCell($sheet, "D$row", $revenue, 2);
        setNumericCell($sheet, "E$row", $cogs, 2);
        setNumericCell($sheet, "F$row", $gross_profit, 2);
        $sheet->setCellValue("G$row", $margin);
        $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $total_revenue      = bcadd($total_revenue, $revenue, 2);
        $total_cogs         = bcadd($total_cogs, $cogs, 2);
        $total_gross_profit = bcadd($total_gross_profit, $gross_profit, 2);
        $row++;
        $no++;
    }

    $overall_margin = salesProfitMarginPercent($total_revenue, $total_gross_profit);

    $sheet->setCellValue("B$row", 'TOTAL');
    setNumericCell($sheet, "D$row", $total_revenue, 2);
    setNumericCell($sheet, "E$row", $total_cogs, 2);
    setNumericCell($sheet, "F$row", $total_gross_profit, 2);
    $sheet->setCellValue("G$row", $overall_margin);
    $sheet->getStyle("B$row:G$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:G$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    foreach (range('A', 'G') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'hpp_' . sanitizeFilename("{$date_from}_{$date_to}") . '.xlsx');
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

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.cogs_report.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportCogsReport($conn, $company_id, $_GET);
    } else {
        getCogsReport($conn, $company_id, $_GET);
    }
} catch (Exception $e) {
    handleModuleException($e);
}
