<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/cash_book.php';
require_once __DIR__ . '/../../helpers/excel_export.php'; // BE-97: export xlsx
require_once __DIR__ . '/../../helpers/period_compare.php'; // R2-BE-97
require_once __DIR__ . '/../../helpers/fx_rate.php'; // SQL_KURS_FINANCE_PAYMENT dipakai helpers/cash_book.php

// BE-GAP-01: laporan arus kas metode langsung. Sumbernya sama dengan buku kas (buildCashBookUnion),
// jadi saldo akhir kas di sini sama dengan saldo buku kas.
//
// Pengelompokan yang tersedia di data sekarang (kolom flow dari buildCashBookUnion):
//  - penerimaan / pembayaran pelunasan AR dan AP, termasuk pengembalian kas retur dan pembalikannya
//  - voucher kas/bank dan jurnal kas lainnya, dibedakan dari arah tanda
//  - revaluasi kurs rekening valas (bukan arus kas, tapi mengubah saldo kas dalam IDR)
// Transfer antar rekening sendiri bukan arus kas perusahaan: kedua kakinya (jumlahnya saling meniadakan)
// tidak dihitung sebagai penerimaan atau pengeluaran.
// Aliran belum dipisah menjadi operasi, investasi, dan pendanaan, karena account_code belum punya
// klasifikasi arus kas. Keputusan ini sengaja: klasifikasi perlu ditentukan pemilik bisnis dulu.
// Permission memakai reports.cash_book.view.

const CASH_FLOW_CATEGORIES = [
    'receipt_customer' => 'Penerimaan dari pelanggan (pelunasan AR)',
    'payment_supplier' => 'Pembayaran ke pemasok (pelunasan AP)',
    'other_receipt'    => 'Penerimaan kas lainnya (voucher)',
    'other_payment'    => 'Pengeluaran kas lainnya (voucher)',
    'fx_revaluation'   => 'Selisih kurs revaluasi rekening valas',
];

function buildCashFlowData($conn, string $company_id, $params): array {
    $date_from = isset($params['date_from']) && trim($params['date_from']) !== '' ? trim($params['date_from']) : date('Y-m-01');
    $date_to   = isset($params['date_to']) && trim($params['date_to']) !== '' ? trim($params['date_to']) : date('Y-m-d');
    foreach (['date_from' => $date_from, 'date_to' => $date_to] as $field => $value) {
        if (!isValidYmdDate($value)) {
            throw new InvalidArgumentException("$field harus berformat YYYY-MM-DD");
        }
    }
    if ($date_from > $date_to) {
        throw new InvalidArgumentException('date_from harus sebelum atau sama dengan date_to');
    }

    $union = buildCashBookUnion($company_id, null, $date_to); // BE-94: saldo awal (< date_from) dan periode (<= date_to)

    $opening = dbOne($conn, "SELECT COALESCE(SUM(cb.signed_amount), 0) AS total
        FROM ($union) cb WHERE cb.transaction_date < ?", [$date_from]);

    $lines = dbAll($conn, "SELECT cb.flow AS category, COALESCE(SUM(cb.signed_amount), 0) AS total
        FROM ($union) cb
        WHERE cb.transaction_date BETWEEN ? AND ? AND cb.flow <> 'transfer'
        GROUP BY cb.flow", [$date_from, $date_to]);

    $by_key = array_fill_keys(array_keys(CASH_FLOW_CATEGORIES), '0.00');
    foreach ($lines as $row) {
        $by_key[$row['category']] = bcadd((string)$row['total'], '0', 2);
    }

    $items = [];
    $net   = '0.00';
    foreach (CASH_FLOW_CATEGORIES as $key => $label) {
        $items[] = ['key' => $key, 'label' => $label, 'amount' => $by_key[$key]];
        $net = bcadd($net, $by_key[$key], 2);
    }

    $opening_cash = bcadd((string)($opening['total'] ?? '0'), '0', 2);
    return [
        'date_from'     => $date_from,
        'date_to'       => $date_to,
        'opening_cash'  => $opening_cash,
        'items'         => $items,
        'net_change'    => $net,
        'closing_cash'  => bcadd($opening_cash, $net, 2),
    ];
}

// BE-97: export arus kas metode langsung ke xlsx.
function exportCashFlow($conn, string $company_id, $params): void {
    $data = buildCashFlowData($conn, $company_id, $params);

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Arus Kas');
    $sheet->setCellValue('A1', 'LAPORAN ARUS KAS (' . $data['date_from'] . ' s.d. ' . $data['date_to'] . ')');
    $sheet->getStyle('A1')->getFont()->setBold(true);

    $sheet->fromArray(['Keterangan', 'Jumlah'], null, 'A3');
    $sheet->getStyle('A3:B3')->getFont()->setBold(true);

    $row = 4;
    setNumericCell($sheet, "B$row", $data['opening_cash'], 2);
    $sheet->setCellValue("A$row", 'Saldo kas awal');
    $row++;
    foreach ($data['items'] as $item) {
        $sheet->setCellValue("A$row", $item['label']);
        setNumericCell($sheet, "B$row", $item['amount'], 2);
        $row++;
    }
    $sheet->setCellValue("A$row", 'Kenaikan (penurunan) kas bersih');
    setNumericCell($sheet, "B$row", $data['net_change'], 2);
    $sheet->getStyle("A$row:B$row")->getFont()->setBold(true);
    $row++;
    $sheet->setCellValue("A$row", 'Saldo kas akhir');
    setNumericCell($sheet, "B$row", $data['closing_cash'], 2);
    $sheet->getStyle("A$row:B$row")->getFont()->setBold(true);

    foreach (['A', 'B'] as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    streamXlsx($spreadsheet, 'arus_kas_' . sanitizeFilename($data['date_from'] . '_' . $data['date_to']) . '.xlsx');
}

// R2-BE-97: perbandingan arus kas dua rentang (GET /cash-flow/compare, /cash-flow/compare-export).
// Periode A dari date_from/date_to, periode B dari compare_from/compare_to.
function buildCashFlowComparison($conn, $company_id, $params): array {
    $from_b = trim((string)($params['compare_from'] ?? ''));
    $to_b   = trim((string)($params['compare_to'] ?? ''));
    if ($from_b === '' || $to_b === '') {
        throw new InvalidArgumentException('compare_from dan compare_to wajib diisi');
    }
    foreach (['compare_from' => $from_b, 'compare_to' => $to_b] as $field => $value) {
        if (!isValidYmdDate($value)) {
            throw new InvalidArgumentException("$field harus berformat YYYY-MM-DD");
        }
    }
    if ($from_b > $to_b) {
        throw new InvalidArgumentException('compare_from harus sebelum atau sama dengan compare_to');
    }
    $A = buildCashFlowData($conn, $company_id, $params);
    $B = buildCashFlowData($conn, $company_id, ['date_from' => $from_b, 'date_to' => $to_b]);

    $lines = [periodCompareLine('opening_cash', 'Saldo kas awal', (string)$A['opening_cash'], (string)$B['opening_cash'])];
    foreach ($A['items'] as $i => $item) {
        $lines[] = periodCompareLine($item['key'], $item['label'], (string)$item['amount'], (string)$B['items'][$i]['amount']);
    }
    $lines[] = periodCompareLine('net_change', 'Kenaikan (penurunan) kas bersih', (string)$A['net_change'], (string)$B['net_change']);
    $lines[] = periodCompareLine('closing_cash', 'Saldo kas akhir', (string)$A['closing_cash'], (string)$B['closing_cash']);

    return [
        'period_a' => ['date_from' => $A['date_from'], 'date_to' => $A['date_to']],
        'period_b' => ['date_from' => $from_b, 'date_to' => $to_b],
        'lines'    => $lines,
    ];
}

function getCashFlowComparison($conn, $company_id, $params) {
    jsonResponse(200, 'Cash flow comparison found', buildCashFlowComparison($conn, $company_id, $params));
}

function exportCashFlowComparison($conn, $company_id, $params): void {
    $d = buildCashFlowComparison($conn, $company_id, $params);
    periodCompareXlsx('Perbandingan Arus Kas', $d['period_a']['date_from'] . ' s.d. ' . $d['period_a']['date_to'],
        $d['period_b']['date_from'] . ' s.d. ' . $d['period_b']['date_to'], $d['lines'], [],
        'perbandingan_arus_kas_' . sanitizeFilename($d['period_a']['date_from'] . '_' . $d['period_b']['date_from']) . '.xlsx');
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser    = requireAuth();
$method      = $_SERVER['REQUEST_METHOD'];
$company_id  = $authUser['company_id'] ?? null;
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
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'reports.cash_book.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportCashFlow($conn, $company_id, $_GET);
    } elseif (route_action() === 'compare') {
        getCashFlowComparison($conn, $company_id, $_GET);
    } elseif (route_action() === 'compare-export') {
        exportCashFlowComparison($conn, $company_id, $_GET);
    } else {
        jsonResponse(200, 'Cash flow report found', buildCashFlowData($conn, $company_id, $_GET));
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
