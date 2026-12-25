<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/landed_cost.php';
require_once __DIR__ . '/../../helpers/period_compare.php'; // R2-BE-97

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// ── Struktur laporan laba rugi ────────────────────────────────────────────────
// Setiap akun revenue/expense masuk tepat satu kelompok (account_code.report_group, migrasi v83):
//   pendapatan_usaha : penjualan bersih (retur/potongan ikut di sini sebagai saldo negatif)
//   hpp              : harga pokok penjualan
//   beban_usaha      : beban operasional
//   pendapatan_lain  : pendapatan di luar usaha (bunga, selisih kurs, dst.)
//   beban_lain       : beban di luar usaha (bunga, selisih kurs, dst.)
//   beban_pajak      : beban pajak penghasilan
// Kelompok yang tidak cocok dengan tipe akun (atau NULL) jatuh ke default, jadi total revenue dan expense
// tetap sama dengan sebelumnya, dan laba bersih tetap = revenue - expense.
const PL_REVENUE_GROUPS = ['pendapatan_usaha', 'pendapatan_lain'];
const PL_EXPENSE_GROUPS = ['hpp', 'beban_usaha', 'beban_lain', 'beban_pajak'];
const PL_SECTION_ORDER  = ['pendapatan_usaha', 'hpp', 'beban_usaha', 'pendapatan_lain', 'beban_lain', 'beban_pajak'];
const PL_SECTION_TITLES = [
    'pendapatan_usaha' => 'PENDAPATAN USAHA',
    'hpp'              => 'HARGA POKOK PENJUALAN (HPP)',
    'beban_usaha'      => 'BEBAN USAHA',
    'pendapatan_lain'  => 'PENDAPATAN LAIN-LAIN',
    'beban_lain'       => 'BEBAN LAIN-LAIN',
    'beban_pajak'      => 'BEBAN PAJAK PENGHASILAN',
];

function profitLossGroupFor(string $account_type, ?string $report_group): string {
    $allowed = $account_type === 'revenue' ? PL_REVENUE_GROUPS : PL_EXPENSE_GROUPS;
    if ($report_group !== null && in_array($report_group, $allowed, true)) {
        return $report_group;
    }
    return $account_type === 'revenue' ? 'pendapatan_usaha' : 'beban_usaha';
}

function fetchAccountBreakdown($conn, $company_id, $account_type, $date_from, $date_to) {
    $result = mysqli_query($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name,
            ac.report_group, COALESCE(SUM(combined.amount), 0) AS total
        FROM " . APP_SCHEMA . ".account_code ac
        LEFT JOIN " . postedLedgerSubquery($company_id, $date_from, $date_to) . " combined ON combined.account_code_id = ac.id
        WHERE ac.company_id = '$company_id' AND ac.account_type = '$account_type'
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.report_group, ac.deleted_at
        HAVING total != 0
        ORDER BY ac.account_code ASC");
    // BE-MST-02: akun yang sudah dihapus tetap dihitung kalau punya saldo periode ini, supaya laba rugi
    // sama dengan laba berjalan di neraca. Tanpa LIMIT, supaya akun tidak terpotong diam-diam (sama seperti BE-RPT-02).

    $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
    foreach ($rows as &$row) {
        $row['total']        = bcadd($row['total'], '0', 2);
        $row['account_type'] = $account_type;
    }
    unset($row);
    return $rows;
}

// Metode HPP perusahaan (sales_company_setting.landed_cost_method). Default 'manual' kalau belum diatur.
// D1: dibaca lewat helper yang sama dengan transaksi lain (getLandedCostMethod).
function fetchLandedCostMethod($conn, $company_id): string {
    return getLandedCostMethod($conn, (string)$company_id);
}

// Menyusun laporan per kelompok dan ringkasan laba kotor → laba bersih.
// Semua angka string bcmath (2 desimal), sama seperti perhitungan lain di modul ini.
function buildProfitLossStatement(array $rows): array {
    $sections = [];
    foreach (PL_SECTION_ORDER as $key) {
        $sections[$key] = ['key' => $key, 'title' => PL_SECTION_TITLES[$key], 'total' => '0.00', 'by_account' => []];
    }
    foreach ($rows as $row) {
        $key = profitLossGroupFor($row['account_type'], $row['report_group'] ?? null);
        $sections[$key]['by_account'][] = $row;
        $sections[$key]['total'] = bcadd($sections[$key]['total'], $row['total'], 2);
    }

    $penjualan       = $sections['pendapatan_usaha']['total'];
    $hpp             = $sections['hpp']['total'];
    $beban_usaha     = $sections['beban_usaha']['total'];
    $pendapatan_lain = $sections['pendapatan_lain']['total'];
    $beban_lain      = $sections['beban_lain']['total'];
    $beban_pajak     = $sections['beban_pajak']['total'];

    $laba_kotor            = bcsub($penjualan, $hpp, 2);
    $laba_usaha            = bcsub($laba_kotor, $beban_usaha, 2);
    $laba_sebelum_pajak    = bcsub(bcadd($laba_usaha, $pendapatan_lain, 2), $beban_lain, 2);
    $laba_bersih           = bcsub($laba_sebelum_pajak, $beban_pajak, 2);
    $margin_persen         = bccomp($penjualan, '0', 2) > 0 ? round((float)bcdiv($laba_kotor, $penjualan, 8) * 100, 2) : 0;

    return [
        'sections' => array_values($sections),
        'summary'  => [
            'penjualan_bersih'     => $penjualan,
            'hpp'                  => $hpp,
            'laba_kotor'           => $laba_kotor,
            'margin_persen'        => $margin_persen,
            'beban_usaha'          => $beban_usaha,
            'laba_usaha'           => $laba_usaha,
            'pendapatan_lain'      => $pendapatan_lain,
            'beban_lain'           => $beban_lain,
            'laba_sebelum_pajak'   => $laba_sebelum_pajak,
            'beban_pajak'          => $beban_pajak,
            'laba_bersih'          => $laba_bersih,
        ],
    ];
}

function getProfitLossReport($conn, $company_id, $params) {
    [$date_from, $date_to] = resolveReportDateRange($params);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $revenue_by_account = fetchAccountBreakdown($conn, $company_id, 'revenue', $date_from, $date_to);
    $expense_by_account = fetchAccountBreakdown($conn, $company_id, 'expense', $date_from, $date_to);

    $revenue_total = '0.00';
    foreach ($revenue_by_account as $account) $revenue_total = bcadd($revenue_total, $account['total'], 2);
    $expense_total = '0.00';
    foreach ($expense_by_account as $account) $expense_total = bcadd($expense_total, $account['total'], 2);

    $statement = buildProfitLossStatement(array_merge($revenue_by_account, $expense_by_account));
    $hpp_method = fetchLandedCostMethod($conn, $company_id);

    jsonResponse(200, 'Profit and loss report found', [
        'date_from'  => $date_from,
        'date_to'    => $date_to,
        'revenue'    => ['total' => $revenue_total, 'by_account' => $revenue_by_account],
        'expense'    => ['total' => $expense_total, 'by_account' => $expense_by_account],
        'net_profit' => bcsub($revenue_total, $expense_total, 2),
        'sections'   => $statement['sections'],
        'summary'    => $statement['summary'],
        'hpp_method' => $hpp_method,
        // Dengan metode manual, pembelian langsung dianggap HPP. Persediaan awal dan akhir tidak dihitung.
        'hpp_is_purchase_based' => $hpp_method === 'manual',
    ]);
}

function writeAccountBreakdownSection($sheet, $row, $title, $accounts, $total) {
    $sheet->setCellValue("A$row", $title);
    $sheet->getStyle("A$row")->getFont()->setBold(true);
    $row++;

    $sheet->fromArray(['Kode Akun', 'Nama Akun', 'Jumlah'], null, "A$row");
    $sheet->getStyle("A$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:C$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    foreach ($accounts as $account) {
        $sheet->setCellValue("A$row", $account['account_code']);
        $sheet->setCellValue("B$row", $account['account_code_name']);
        setNumericCell($sheet, "C$row", $account['total'], 2);
        $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $row++;
    }

    $sheet->setCellValue("B$row", 'TOTAL ' . $title);
    setNumericCell($sheet, "C$row", $total, 2);
    $sheet->getStyle("B$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    return $row;
}

function writeSummaryLine($sheet, $row, $label, $value, $bold = false) {
    $sheet->setCellValue("B$row", $label);
    setNumericCell($sheet, "C$row", $value, 2);
    $style = $sheet->getStyle("B$row:C$row");
    $style->getFont()->setBold($bold);
    $style->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    return $row + 1;
}

function exportProfitLossReport($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    [$date_from, $date_to] = resolveReportDateRange($params);
    enforceExportDateRange($date_from, $date_to);
    $date_from = mysqli_real_escape_string($conn, $date_from);
    $date_to   = mysqli_real_escape_string($conn, $date_to);

    $revenue_by_account = fetchAccountBreakdown($conn, $company_id, 'revenue', $date_from, $date_to);
    $expense_by_account = fetchAccountBreakdown($conn, $company_id, 'expense', $date_from, $date_to);
    $statement          = buildProfitLossStatement(array_merge($revenue_by_account, $expense_by_account));
    $s                  = $statement['summary'];

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'LAPORAN LABA RUGI');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:C1');

    $sheet->setCellValue('A2', 'Periode: ' . formatIndonesianDate($date_from) . ' - ' . formatIndonesianDate($date_to));
    $sheet->mergeCells('A2:C2');

    $row = 4;
    foreach ($statement['sections'] as $section) {
        $row = writeAccountBreakdownSection($sheet, $row, $section['title'], $section['by_account'], $section['total']);
        $row++;
        // Ringkasan ditulis setelah HPP (laba kotor) dan setelah beban usaha (laba usaha).
        if ($section['key'] === 'hpp') {
            $row = writeSummaryLine($sheet, $row, 'PENJUALAN BERSIH', $s['penjualan_bersih'], true);
            $row = writeSummaryLine($sheet, $row, 'LABA KOTOR', $s['laba_kotor'], true);
            $row++;
        }
        if ($section['key'] === 'beban_usaha') {
            $row = writeSummaryLine($sheet, $row, 'LABA USAHA', $s['laba_usaha'], true);
            $row++;
        }
    }

    $row = writeSummaryLine($sheet, $row, 'LABA SEBELUM PAJAK', $s['laba_sebelum_pajak'], true);
    $row++;
    $sheet->setCellValue("B$row", 'LABA/RUGI BERSIH');
    setNumericCell($sheet, "C$row", $s['laba_bersih'], 2);
    $sheet->getStyle("B$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("B$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $sheet->getColumnDimension('A')->setWidth(15);
    $sheet->getColumnDimension('B')->setWidth(40);
    $sheet->getColumnDimension('C')->setWidth(20);

    streamXlsx($spreadsheet, 'laba_rugi_' . sanitizeFilename("{$date_from}_{$date_to}") . '.xlsx');
}

// R2-BE-97: perbandingan laba rugi dua periode (GET /profit-loss/compare, /profit-loss/compare-export).
// Periode A dari date_from/date_to, periode B dari compare_from/compare_to. Bentuk hasil: lihat helpers/period_compare.php.
const PL_COMPARE_LINES = [
    'penjualan_bersih' => 'Penjualan bersih', 'hpp' => 'HPP', 'laba_kotor' => 'Laba kotor', 'beban_usaha' => 'Beban usaha',
    'laba_usaha' => 'Laba usaha', 'pendapatan_lain' => 'Pendapatan lain', 'beban_lain' => 'Beban lain',
    'laba_sebelum_pajak' => 'Laba sebelum pajak', 'beban_pajak' => 'Beban pajak', 'laba_bersih' => 'Laba bersih',
    'margin_persen' => 'Margin laba kotor',
];

function buildProfitLossComparison($conn, $company_id, $params): array {
    [$from_a, $to_a] = resolveReportDateRange($params);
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

    $period = function (string $from, string $to) use ($conn, $company_id): array {
        $from = mysqli_real_escape_string($conn, $from);
        $to   = mysqli_real_escape_string($conn, $to);
        $rows = array_merge(
            fetchAccountBreakdown($conn, $company_id, 'revenue', $from, $to),
            fetchAccountBreakdown($conn, $company_id, 'expense', $from, $to)
        );
        return ['rows' => $rows, 'summary' => buildProfitLossStatement($rows)['summary']];
    };
    $a = $period($from_a, $to_a);
    $b = $period($from_b, $to_b);

    $lines = [];
    foreach (PL_COMPARE_LINES as $key => $label) {
        $va = $a['summary'][$key] ?? '0.00';
        $vb = $b['summary'][$key] ?? '0.00';
        if ($key === 'margin_persen') {
            $lines[] = ['key' => $key, 'label' => $label, 'a' => null, 'b' => null, 'delta' => null, 'pct' => null,
                'a_value' => (string)$va, 'b_value' => (string)$vb];
            continue;
        }
        $lines[] = periodCompareLine($key, $label, (string)$va, (string)$vb);
    }

    $accounts = [];
    foreach ([['a', $a['rows']], ['b', $b['rows']]] as [$side, $rows]) {
        foreach ($rows as $r) {
            $id = $r['account_code_id'];
            $accounts[$id] ??= ['account_code_id' => $id, 'account_code' => $r['account_code'], 'account_code_name' => $r['account_code_name'],
                'account_type' => $r['account_type'], 'a' => '0.00', 'b' => '0.00'];
            $accounts[$id][$side] = $r['total'];
        }
    }
    $by_account = [];
    foreach ($accounts as $r) {
        $line = periodCompareLine($r['account_code_id'], $r['account_code_name'], $r['a'], $r['b']);
        $by_account[] = $r + ['delta' => $line['delta'], 'pct' => $line['pct']];
    }
    usort($by_account, fn($x, $y) => strcmp((string)$x['account_code'], (string)$y['account_code']));

    return [
        'period_a'   => ['date_from' => $from_a, 'date_to' => $to_a],
        'period_b'   => ['date_from' => $from_b, 'date_to' => $to_b],
        'lines'      => $lines,
        'by_account' => $by_account,
    ];
}

function getProfitLossComparison($conn, $company_id, $params) {
    jsonResponse(200, 'Profit and loss comparison found', buildProfitLossComparison($conn, $company_id, $params));
}

function exportProfitLossComparison($conn, $company_id, $params): void {
    $d = buildProfitLossComparison($conn, $company_id, $params);
    // Baris margin tidak punya nilai rupiah; di xlsx ditampilkan sebagai persen di kolom periode.
    $lines = array_map(function ($l) {
        if ($l['key'] === 'margin_persen') {
            return ['label' => $l['label'], 'a' => null, 'b' => null, 'delta' => null, 'pct' => null];
        }
        return $l;
    }, $d['lines']);
    periodCompareXlsx('Perbandingan Laba Rugi', $d['period_a']['date_from'] . ' s.d. ' . $d['period_a']['date_to'],
        $d['period_b']['date_from'] . ' s.d. ' . $d['period_b']['date_to'], $lines, $d['by_account'],
        'perbandingan_laba_rugi_' . sanitizeFilename($d['period_a']['date_from'] . '_' . $d['period_b']['date_from']) . '.xlsx');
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

    if (!userHasPermission($conn, $app_role_id, 'reports.profit_loss.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportProfitLossReport($conn, $company_id, $_GET);
    } elseif (route_action() === 'compare') {
        getProfitLossComparison($conn, $company_id, $_GET);
    } elseif (route_action() === 'compare-export') {
        exportProfitLossComparison($conn, $company_id, $_GET);
    } else {
        getProfitLossReport($conn, $company_id, $_GET);
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
