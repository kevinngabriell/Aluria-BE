<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/gross_profit.php'; // pendapatan dan HPP barang keluar per produk

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// Pendapatan dari baris omset dan HPP dari barang yang keluar gudang, dua-duanya di tanggal kejadiannya.
// Definisi lengkap ada di helpers/gross_profit.php. 'ledger' membandingkannya dengan HPP di Laba Rugi.
function getCogsReport($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    [$date_from, $date_to] = resolveReportDateRange($params);

    $rows   = grossProfitByProduct($conn, $company_id, $date_from, $date_to);
    $totals = grossProfitTotals($rows);
    $total  = count($rows);
    $data   = array_map(fn($r) => [
        'product_id'       => $r['product_id'],
        'product_name'     => $r['product_name'],
        'quantity_sold'    => (float)$r['quantity_sold'],
        'quantity_shipped' => (float)$r['quantity_shipped'],
        'revenue'          => $r['revenue'],
        'cogs'             => $r['cogs'],
        'gross_profit'     => $r['gross_profit'],
        'margin_percent'   => $r['margin_percent'],
    ], array_slice($rows, $paging['offset'], $paging['limit']));
    $ledger_cogs = ledgerCogsTotal($conn, $company_id, $date_from, $date_to);

    jsonResponse(200, 'COGS report found', [
        'date_from'  => $date_from,
        'date_to'    => $date_to,
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $paging['page'],
            'limit'       => $paging['limit'],
            'total_pages' => (int)ceil($total / $paging['limit']),
            'truncated'   => $paging['all'] && $total > $paging['limit'], // BE-95
        ],
        'summary' => [
            'total_revenue'          => $totals['revenue'],
            'total_cogs'             => $totals['cogs'],
            'total_gross_profit'     => $totals['gross_profit'],
            'overall_margin_percent' => $totals['margin_percent'],
        ],
        'ledger' => ['cogs' => $ledger_cogs, 'difference' => bcsub($ledger_cogs, $totals['cogs'], 2)] + cogsBasis($conn, $company_id, $date_to),
    ]);
}

function exportCogsReport($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $rows   = grossProfitByProduct($conn, $company_id, $date_from, $date_to);
    $totals = grossProfitTotals($rows);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'LAPORAN HARGA POKOK PENJUALAN (HPP)');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:H1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:H2');

    $headers = ['No', 'Produk', 'Qty Difakturkan', 'Qty Keluar', 'Pendapatan', 'HPP', 'Laba Kotor', 'Margin %'];
    $sheet->fromArray($headers, null, 'A4');
    $sheet->getStyle('A4:H4')->getFont()->setBold(true);
    $sheet->getStyle('A4:H4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A4:H4')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row = 5;
    foreach ($rows as $idx => $item) {
        $sheet->setCellValue("A$row", $idx + 1);
        $sheet->setCellValue("B$row", $item['product_name']);
        setNumericCell($sheet, "C$row", (float)$item['quantity_sold'], 0);
        setNumericCell($sheet, "D$row", (float)$item['quantity_shipped'], 0);
        setNumericCell($sheet, "E$row", $item['revenue'], 2);
        setNumericCell($sheet, "F$row", $item['cogs'], 2);
        setNumericCell($sheet, "G$row", $item['gross_profit'], 2);
        $sheet->setCellValue("H$row", $item['margin_percent']);
        $sheet->getStyle("A$row:H$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    $sheet->setCellValue("B$row", 'TOTAL');
    setNumericCell($sheet, "E$row", $totals['revenue'], 2);
    setNumericCell($sheet, "F$row", $totals['cogs'], 2);
    setNumericCell($sheet, "G$row", $totals['gross_profit'], 2);
    $sheet->setCellValue("H$row", $totals['margin_percent']);
    $sheet->getStyle("B$row:H$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:H$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    foreach (range('A', 'H') as $col) {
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
