<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../helpers/sales_revenue.php'; // omset: faktur, dikurangi void dan retur, dalam IDR
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// Keterangan di file export. Halaman omset memakai kalimat yang sama dari i18n.
const SALES_REVENUE_NOTE = 'Omset adalah nilai faktur sebelum PPN, dikurangi pembatalan dan retur di bulan terjadinya. '
    . 'Diskon pelunasan tidak mengurangi omset, tetapi mengurangi penjualan bersih di Laba Rugi.';

function fetchSalesReportData($conn, $company_id, $date_from, $date_to) {
    // Faktur di tanggal faktur, void dan retur sebagai pengurang di tanggalnya sendiri (helpers/sales_revenue.php).
    $lines = salesRevenueLinesSql($company_id, $date_from, $date_to) . ' x';

    $row = mysqli_fetch_assoc(mysqli_query($conn, "SELECT COALESCE(SUM(x.revenue), 0) AS total_omset,
            COALESCE(SUM(CASE WHEN x.kind = 'invoice' THEN x.revenue ELSE 0 END), 0) AS invoice_omset,
            COALESCE(SUM(CASE WHEN x.kind = 'void' THEN x.revenue ELSE 0 END), 0) AS void_omset,
            COALESCE(SUM(CASE WHEN x.kind = 'return' THEN x.revenue ELSE 0 END), 0) AS return_omset,
            COUNT(DISTINCT CASE WHEN x.kind = 'invoice' THEN x.document_id END) AS total_invoices,
            COUNT(DISTINCT CASE WHEN x.kind = 'void' THEN x.document_id END) AS voided_invoices,
            COUNT(DISTINCT CASE WHEN x.kind = 'return' THEN x.document_id END) AS total_returns
        FROM $lines"));
    // total_omset = invoice_omset + void_omset + return_omset. Void dan retur bernilai negatif.
    // total_invoices = faktur yang terbit di periode ini, termasuk yang kemudian di-void.
    $summary = [];
    foreach (['total_omset', 'invoice_omset', 'void_omset', 'return_omset'] as $key) $summary[$key] = bcadd((string)$row[$key], '0', 2);
    foreach (['total_invoices', 'voided_invoices', 'total_returns'] as $key) $summary[$key] = (int)$row[$key];

    $monthly_trend = [];
    foreach (salesRevenueByMonth($conn, $company_id, $date_from, $date_to) as $ym => $revenue) {
        $monthly_trend[] = ['ym' => $ym, 'revenue' => $revenue];
    }

    // BE-93: dikelompokkan per product_id (nama bisa berubah antar faktur), bukan per nama.
    $top_products_result = mysqli_query($conn, "SELECT x.product_id, MAX(x.product_name) AS product_name,
            SUM(x.quantity) AS quantity, SUM(x.revenue) AS revenue
        FROM $lines
        GROUP BY x.product_id ORDER BY revenue DESC LIMIT 10");
    $top_products = mysqli_fetch_all($top_products_result, MYSQLI_ASSOC);
    foreach ($top_products as &$row) {
        $row['quantity'] = (float)$row['quantity'];
        $row['revenue']  = bcadd($row['revenue'], '0', 2);
    }

    $top_customers_result = mysqli_query($conn, "SELECT c.id AS customer_id, c.customer_name,
            SUM(x.revenue) AS total
        FROM $lines
        JOIN " . APP_SCHEMA . ".customer c ON c.id = x.customer_id
        GROUP BY c.id, c.customer_name ORDER BY total DESC LIMIT 10");
    $top_customers = mysqli_fetch_all($top_customers_result, MYSQLI_ASSOC);
    foreach ($top_customers as &$row) $row['total'] = bcadd($row['total'], '0', 2);

    return [
        'summary'       => $summary,
        'monthly_trend' => $monthly_trend,
        'top_products'  => $top_products,
        'top_customers' => $top_customers,
    ];
}

function getSalesReport($conn, $company_id, $params) {
    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $report = fetchSalesReportData($conn, $company_id, $date_from, $date_to);

    jsonResponse(200, 'Sales report found', array_merge([
        'date_from' => $date_from,
        'date_to'   => $date_to,
    ], $report));
}

function exportSalesReport($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $report = fetchSalesReportData($conn, $company_id, $date_from, $date_to);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'LAPORAN PENJUALAN (OMSET)');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:D1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:D2');

    $summary = $report['summary'];
    $row     = 4;
    foreach ([
        ['Faktur terbit', $summary['invoice_omset']],
        ['Pembatalan faktur', $summary['void_omset']],
        ['Retur penjualan', $summary['return_omset']],
        ['Total Omset', $summary['total_omset']],
    ] as [$label, $value]) {
        $sheet->setCellValue("A$row", $label);
        setNumericCell($sheet, "B$row", $value, 2);
        $row++;
    }
    $sheet->getStyle('A7:B7')->getFont()->setBold(true);
    $sheet->setCellValue('A8', 'Jumlah faktur terbit');
    $sheet->setCellValue('B8', $summary['total_invoices']);
    $sheet->setCellValue('A9', 'Jumlah faktur dibatalkan');
    $sheet->setCellValue('B9', $summary['voided_invoices']);
    $sheet->setCellValue('A10', SALES_REVENUE_NOTE);
    $sheet->getStyle('A10')->getFont()->setItalic(true);

    $row = 12;
    $sheet->setCellValue("A$row", 'TREN BULANAN');
    $sheet->getStyle("A$row")->getFont()->setBold(true);
    $row++;
    $sheet->fromArray(['Bulan', 'Omset'], null, "A$row");
    $sheet->getStyle("A$row:B$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:B$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle("A$row:B$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    foreach ($report['monthly_trend'] as $item) {
        $sheet->setCellValue("A$row", $item['ym']);
        setNumericCell($sheet, "B$row", $item['revenue'], 2);
        $sheet->getStyle("A$row:B$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    $row += 1;
    $sheet->setCellValue("A$row", 'PRODUK TERLARIS');
    $sheet->getStyle("A$row")->getFont()->setBold(true);
    $row++;
    $sheet->fromArray(['Produk', 'Qty', 'Omset'], null, "A$row");
    $sheet->getStyle("A$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:C$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    foreach ($report['top_products'] as $item) {
        $sheet->setCellValue("A$row", $item['product_name']);
        setNumericCell($sheet, "B$row", $item['quantity'], 0);
        setNumericCell($sheet, "C$row", $item['revenue'], 2);
        $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    $row += 1;
    $sheet->setCellValue("A$row", 'PELANGGAN TERBAIK');
    $sheet->getStyle("A$row")->getFont()->setBold(true);
    $row++;
    $sheet->fromArray(['Pelanggan', 'Total'], null, "A$row");
    $sheet->getStyle("A$row:B$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:B$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle("A$row:B$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    foreach ($report['top_customers'] as $item) {
        $sheet->setCellValue("A$row", $item['customer_name']);
        setNumericCell($sheet, "B$row", $item['total'], 2);
        $sheet->getStyle("A$row:B$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    foreach (range('A', 'D') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'penjualan_' . sanitizeFilename("{$date_from}_{$date_to}") . '.xlsx');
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

    if (!userHasPermission($conn, $app_role_id, 'reports.sales_report.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportSalesReport($conn, $company_id, $_GET);
    } else {
        getSalesReport($conn, $company_id, $_GET);
    }
} catch (Exception $e) {
    handleModuleException($e);
}
