<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php'; // isValidYmdDate (as_of_date)
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/finance_payment.php';
require_once __DIR__ . '/../../helpers/fx_rate.php';
require_once __DIR__ . '/../../helpers/invoice_due_date.php'; // BE-RPT-09: aging memakai jatuh tempo tersimpan
require_once __DIR__ . '/../../helpers/finance_invoice_match.php'; // BE-08: pembayaran dicocokkan ke faktur per pihak
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

const AR_AP_BUCKETS = ['current', '30', '60', '90', '90+'];

// Urutan dan key label untuk dropdown/filter di FE. 'all' = tanpa filter bucket (value kosong).
const AR_AP_BUCKET_OPTIONS = [
    ['value' => '',        'key' => 'all'],
    ['value' => 'current', 'key' => 'current'],
    ['value' => '30',      'key' => 'b30'],
    ['value' => '60',      'key' => 'b60'],
    ['value' => '90',      'key' => 'b90'],
    ['value' => '90+',     'key' => 'b90plus'],
];

function agingBucket($days) {
    if ($days <= 0)  return 'current';
    if ($days <= 30) return '30';
    if ($days <= 60) return '60';
    if ($days <= 90) return '90';
    return '90+';
}

// ── Sumber data AR/AP (BE-RPT-03, BE-RPT-04) ─────────────────────────────────
// Semua filter, urutan, dan paginasi dikerjakan di SQL. Tidak ada LIMIT pada sumber data, supaya
// total, ringkasan aging, dan halaman terakhir selalu dihitung dari semua invoice outstanding.
// Outstanding dinyatakan dalam IDR:
//  - AP: sisa tagihan valas × kurs invoice, sama dengan nilai hutang yang diakui di jurnal.
//  - AR: sisa tagihan valas × kurs sales invoice (v77), sama dengan piutang yang diakui di jurnal.
// Umur (days_overdue) dihitung di sini, bukan di PHP, supaya bucket bisa dipakai di WHERE.
function arApSourceSql($conn, string $company_id_sql, string $as_of): string {
    // BE-89: saldo per tanggal as_of. Pembayaran yang sudah posted pada tanggal itu tetap dihitung walau
    // dibatalkan (voided) sesudahnya, sehingga laporan tanggal lampau tidak berubah setelah ada void.
    $posted_as_of  = "(fp.transaction_status = 'posted' OR (fp.transaction_status = 'voided' AND DATE(fp.voided_at) > '$as_of'))";
    $paid_as_of    = "SUM(CASE WHEN $posted_as_of THEN COALESCE(fp.paid_amount, 0) ELSE 0 END)";
    $disc_as_of    = "SUM(CASE WHEN $posted_as_of THEN COALESCE(fp.discount_amount, 0) ELSE 0 END)";
    // R2-BE-96: PPh yang dipotong juga melunasi tagihan.
    $wh_as_of      = "SUM(CASE WHEN $posted_as_of THEN COALESCE(fp.withholding_tax_amount, 0) ELSE 0 END)";
    $outstanding_as_of = "(" . FINANCE_INVOICE_DUE_SQL . " - $paid_as_of - $disc_as_of - $wh_as_of)";

    $ar = "SELECT 'ar' AS type, fp.invoice_number, c.customer_name AS partner_name, c.id AS partner_id, si.invoice_date, si.id AS document_id,
            " . "ROUND(" . $outstanding_as_of . " * COALESCE(NULLIF(MAX(si.kurs), 0), 1), 2)" . " AS outstanding,
            " . $outstanding_as_of . " AS outstanding_valas, COALESCE(NULLIF(MAX(si.kurs), 0), 1) AS kurs,
            COALESCE(cur_ar.currency_name, 'IDR') AS currency_code,
            COALESCE(DATEDIFF('$as_of', " . sqlArDueDate() . "), 0) AS days_overdue
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
        " . financeSalesInvoiceJoinSql($conn, $company_id_sql) . "
        LEFT JOIN " . APP_SCHEMA . ".currency cur_ar ON cur_ar.id = si.currency_id
        WHERE fp.company_id = ? AND fp.customer_id IS NOT NULL AND fp.deleted_at IS NULL
          AND (si.invoice_date IS NULL OR si.invoice_date <= '$as_of') AND (fp.payment_date IS NULL OR fp.payment_date <= '$as_of')
        GROUP BY fp.company_id, fp.customer_id, fp.invoice_number, c.customer_name, c.id, si.id, si.invoice_date, c.customer_top_days, si.due_date, cur_ar.currency_name
        HAVING outstanding > 0";

    $ap = "SELECT 'ap' AS type, fp.invoice_number, s.supplier_name AS partner_name, s.id AS partner_id, pi.invoice_date, pi.id AS document_id,
            " . "ROUND(" . $outstanding_as_of . " * COALESCE(NULLIF(MAX(pi.kurs), 0), 1), 2)" . " AS outstanding,
            " . $outstanding_as_of . " AS outstanding_valas, COALESCE(NULLIF(MAX(pi.kurs), 0), 1) AS kurs,
            COALESCE(cur_ap.currency_name, 'IDR') AS currency_code,
            COALESCE(DATEDIFF('$as_of', " . sqlApDueDate() . "), 0) AS days_overdue
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = s.supplier_term_id
        " . financePurchaseInvoiceJoinSql($conn, $company_id_sql) . "
        LEFT JOIN " . APP_SCHEMA . ".purchase_order po_ap ON po_ap.id = pi.purchase_order_id
        LEFT JOIN " . APP_SCHEMA . ".currency cur_ap ON cur_ap.id = po_ap.currency_id
        WHERE fp.company_id = ? AND fp.supplier_id IS NOT NULL AND fp.deleted_at IS NULL
          AND (pi.invoice_date IS NULL OR pi.invoice_date <= '$as_of') AND (fp.payment_date IS NULL OR fp.payment_date <= '$as_of')
        GROUP BY fp.company_id, fp.supplier_id, fp.invoice_number, s.supplier_name, s.id, pi.id, pi.invoice_date, pt.days, pi.due_date, cur_ap.currency_name
        HAVING outstanding > 0";

    // Derived table `t` dibungkus lagi supaya kolom bucket bisa dipakai di WHERE luar.
    return "SELECT t.*, CASE
                WHEN t.days_overdue <= 0  THEN 'current'
                WHEN t.days_overdue <= 30 THEN '30'
                WHEN t.days_overdue <= 60 THEN '60'
                WHEN t.days_overdue <= 90 THEN '90'
                ELSE '90+' END AS bucket
        FROM (($ar) UNION ALL ($ap)) t";
}

// Filter dari query string. Mengembalikan klausa WHERE (untuk alias f) dan parameternya.
function arApFilter(string $type, string $bucket, string $search): array {
    $where  = [];
    $params = [];
    if ($type !== 'all') {
        $where[]  = 'f.type = ?';
        $params[] = $type;
    }
    if ($bucket !== '') {
        $where[]  = 'f.bucket = ?';
        $params[] = $bucket;
    }
    if ($search !== '') {
        $like     = '%' . addcslashes($search, '%_\\') . '%';
        $where[]  = '(LOWER(f.partner_name) LIKE ? OR LOWER(f.invoice_number) LIKE ?)';
        $params[] = $like;
        $params[] = $like;
    }
    return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $params];
}

function arApParseFilters(array $params): array {
    $type   = (string)($params['type'] ?? 'all');
    $bucket = (string)($params['bucket'] ?? '');
    $search = isset($params['search']) ? mb_strtolower(trim((string)$params['search'])) : '';
    return [
        in_array($type, ['ar', 'ap', 'all'], true) ? $type : 'all',
        in_array($bucket, AR_AP_BUCKETS, true) ? $bucket : '',
        $search,
    ];
}

// BE-GAP-03: aging per tanggal tertentu (as_of_date). Default hari ini, seperti sebelumnya.
// Invoice dan pembayaran setelah tanggal ini tidak ikut. Kurs memakai kurs invoice (bukan kurs penutupan).
function arApAsOfDate(array $params): string {
    // BE-89: parameter 'as_of' dan 'as_of_date' sama artinya ('as_of' diutamakan).
    $raw   = $params['as_of'] ?? $params['as_of_date'] ?? '';
    $as_of = trim((string)$raw) !== '' ? trim((string)$raw) : date('Y-m-d');
    if (!isValidYmdDate($as_of)) {
        throw new InvalidArgumentException('as_of_date harus berformat YYYY-MM-DD');
    }
    return $as_of;
}

// Ringkasan aging: tidak ikut filter tipe, bucket, atau pencarian (sama seperti sebelumnya).
function arApSummary($conn, $company_id, ?string $as_of = null): array {
    $as_of = $as_of ?? date('Y-m-d');
    $receivables = array_fill_keys(AR_AP_BUCKETS, '0.00');
    $payables    = $receivables;

    $rows = dbAll($conn, "SELECT f.type, f.bucket, SUM(f.outstanding) AS total
        FROM (" . arApSourceSql($conn, $company_id, $as_of) . ") f
        GROUP BY f.type, f.bucket", [$company_id, $company_id]);
    foreach ($rows as $row) {
        if (!isset($receivables[$row['bucket']])) continue;
        $total = bcadd((string)$row['total'], '0', 2);
        if ($row['type'] === 'ar') {
            $receivables[$row['bucket']] = $total;
        } else {
            $payables[$row['bucket']] = $total;
        }
    }
    return ['receivables' => $receivables, 'payables' => $payables];
}

function arApRows($conn, $company_id, string $where_sql, array $filter_params, string $limit_sql = '', ?string $as_of = null): array {
    $as_of = $as_of ?? date('Y-m-d');
    $rows = dbAll($conn, "SELECT f.* FROM (" . arApSourceSql($conn, $company_id, $as_of) . ") f $where_sql
        ORDER BY f.days_overdue DESC, f.invoice_number ASC $limit_sql",
        [$company_id, $company_id, ...$filter_params]);
    foreach ($rows as &$row) {
        $row['outstanding']  = bcadd((string)$row['outstanding'], '0', 2);
        $row['days_overdue'] = (int)$row['days_overdue'];
    }
    return $rows;
}

function arApCount($conn, $company_id, string $where_sql, array $filter_params, ?string $as_of = null): int {
    $as_of = $as_of ?? date('Y-m-d');
    $row = dbOne($conn, "SELECT COUNT(*) AS total FROM (" . arApSourceSql($conn, $company_id, $as_of) . ") f $where_sql",
        [$company_id, $company_id, ...$filter_params]);
    return (int)($row['total'] ?? 0);
}

function getArApReport($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];
    [$type, $bucket, $search] = arApParseFilters($params);
    [$where_sql, $filter_params] = arApFilter($type, $bucket, $search);

    $as_of       = arApAsOfDate($params);
    $total       = arApCount($conn, $company_id, $where_sql, $filter_params, $as_of);
    $total_pages = (int)ceil($total / $limit);
    // $limit dan $page sudah di-cast dan di-clamp di atas, jadi aman disisipkan sebagai angka.
    $offset      = ($page - 1) * $limit;
    $data        = arApRows($conn, $company_id, $where_sql, $filter_params, "LIMIT $limit OFFSET $offset", $as_of);

    jsonResponse(200, 'AR/AP report found', [
        'data'       => $data,
        'pagination' => [
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => $total_pages,
            'truncated'   => $paging['all'] && $total > $limit, // BE-95: limit=all dipotong di LIST_ALL_MAX_ROWS
        ],
        'summary' => arApSummary($conn, $company_id, $as_of),
        'as_of_date' => $as_of,
    ]);
}

function exportArApReport($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$type, $bucket, $search] = arApParseFilters($params);
    [$where_sql, $filter_params] = arApFilter($type, $bucket, $search);
    $rows = arApRows($conn, $company_id, $where_sql, $filter_params, '', arApAsOfDate($params));

    $bucket_labels = ['current' => 'Current', '30' => '1-30 hari', '60' => '31-60 hari', '90' => '61-90 hari', '90+' => '> 90 hari'];

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'LAPORAN PIUTANG & HUTANG');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:K1');

    // Kolom I-K: mata uang asal invoice, sisa dalam valas, dan kurs yang dipakai untuk kolom F (IDR).
    $headers = ['No', 'Tipe', 'No Invoice', 'Partner', 'Tanggal Invoice', 'Outstanding (IDR)', 'Hari Terlambat', 'Aging', 'Mata Uang', 'Outstanding (valas)', 'Kurs'];
    $sheet->fromArray($headers, null, 'A3');
    $sheet->getStyle('A3:K3')->getFont()->setBold(true);
    $sheet->getStyle('A3:K3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle('A3:K3')->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $row              = 4;
    $no               = 1;
    $total_outstanding = '0.00';
    foreach ($rows as $item) {
        $sheet->setCellValue("A$row", $no);
        $sheet->setCellValue("B$row", $item['type'] === 'ar' ? 'Piutang' : 'Hutang');
        $sheet->setCellValue("C$row", $item['invoice_number']);
        $sheet->setCellValue("D$row", $item['partner_name'] ?? '-');
        $sheet->setCellValue("E$row", $item['invoice_date'] ?? '-');
        setNumericCell($sheet, "F$row", $item['outstanding'], 2);
        $sheet->setCellValue("G$row", $item['days_overdue']);
        $sheet->setCellValue("H$row", $bucket_labels[$item['bucket']]);
        $sheet->setCellValue("I$row", $item['currency_code']);
        setNumericCell($sheet, "J$row", (float)$item['outstanding_valas'], 2);
        setNumericCell($sheet, "K$row", (float)$item['kurs'], 2);
        $sheet->getStyle("A$row:K$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $total_outstanding = bcadd($total_outstanding, $item['outstanding'], 2);
        $row++;
        $no++;
    }

    $sheet->setCellValue("E$row", 'TOTAL');
    setNumericCell($sheet, "F$row", $total_outstanding, 2);
    $sheet->getStyle("E$row:F$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:K$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $summary = arApSummary($conn, $company_id, arApAsOfDate($params));
    $receivables = $summary['receivables'];
    $payables    = $summary['payables'];

    $row += 2;
    $sheet->setCellValue("A$row", 'RINGKASAN AGING (IDR)');
    $sheet->getStyle("A$row")->getFont()->setBold(true);
    $row++;
    $sheet->fromArray(['Aging', 'Piutang', 'Hutang'], null, "A$row");
    $sheet->getStyle("A$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;
    foreach ($bucket_labels as $key => $label) {
        $sheet->setCellValue("A$row", $label);
        setNumericCell($sheet, "B$row", $receivables[$key], 2);
        setNumericCell($sheet, "C$row", $payables[$key], 2);
        $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    foreach (range('A', 'H') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    streamXlsx($spreadsheet, 'piutang_hutang_' . sanitizeFilename(date('Y-m-d')) . '.xlsx');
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
    $company_id = (string)$company_id;

    if (!userHasPermission($conn, $app_role_id, 'reports.ar_ap_report.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportArApReport($conn, $company_id, $_GET);
    } elseif (route_action() === 'buckets') {
        jsonResponse(200, 'AR/AP aging buckets found', AR_AP_BUCKET_OPTIONS);
    } else {
        getArApReport($conn, $company_id, $_GET);
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
