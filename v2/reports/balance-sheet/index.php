<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/excel_export.php';
require_once __DIR__ . '/../../helpers/period_compare.php'; // R2-BE-97

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// Sumber ledger neraca dan laba berjalan: postedLedgerSubquery() dari helpers/posted_ledger.php,
// sama dengan laba rugi dan buku besar. Sisi bank voucher sudah ada di jurnal (v77).
// Akun dan rekening yang sudah dihapus tetap dihitung. Saldonya tidak boleh hilang diam-diam.
// $company_id harus sudah di-escape oleh pemanggil, sama seperti report lain.
// Ledger sampai as_of_date. Batas tanggal ada di dalam subquery (BE-RPT-06), bukan di join luar.
function balanceSheetLedgerSql(string $company_id, string $as_of_date): string {
    return "SELECT pl.account_code_id, pl.amount, pl.transaction_date FROM " . postedLedgerSubquery($company_id, null, $as_of_date) . " pl";
}

// BE-RPT-06: satu query untuk semua akun neraca dan akun laba rugi. Sebelumnya ada tiga query akun
// (aset, liabilitas, ekuitas) dan satu query laba, masing-masing memindai ledger yang sama.
// Akun dihapus tetap ikut, supaya saldonya tidak hilang diam-diam.
// total_before_year = mutasi sebelum 1 Januari tahun as_of_date. Dipakai untuk memisahkan laba ditahan
// dari laba tahun berjalan (BE-88).
function fetchBalanceSheetTotals($conn, $company_id, $as_of_date): array {
    $year_start = substr($as_of_date, 0, 4) . '-01-01';
    return dbAll($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name, ac.account_type,
            (ac.deleted_at IS NOT NULL) AS is_deleted,
            COALESCE(SUM(l.amount), 0) AS total,
            COALESCE(SUM(CASE WHEN l.transaction_date < ? THEN l.amount ELSE 0 END), 0) AS total_before_year
        FROM " . APP_SCHEMA . ".account_code ac
        LEFT JOIN (" . balanceSheetLedgerSql($company_id, $as_of_date) . ") l ON l.account_code_id = ac.id
        WHERE ac.company_id = ? AND ac.account_type IN ('asset', 'liability', 'equity', 'revenue', 'expense')
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.account_type, ac.deleted_at
        ORDER BY ac.account_code ASC",
        [$year_start, $company_id]);
}

// Label baris virtual ekuitas untuk laba (BE-88). Laba ditahan = laba sampai 31 Desember tahun sebelumnya.
// Laba tahun berjalan = laba sejak 1 Januari tahun as_of_date sampai as_of_date.
const BALANCE_SHEET_RETAINED_EARNINGS_LABEL = 'Laba Ditahan';
const BALANCE_SHEET_CURRENT_EARNINGS_LABEL  = 'Laba Tahun Berjalan';

// Memisahkan hasil fetchBalanceSheetTotals() per tipe. Akun aset/liabilitas/ekuitas dengan saldo nol
// tidak ditampilkan (HAVING total != 0 seperti sebelumnya). Tanpa LIMIT (BE-RPT-02 poin 4).
// Laba (rugi) = pendapatan - beban (BE-88). Dipisah dua:
//  - retained: laba sebelum 1 Januari tahun as_of_date (laba ditahan).
//  - earnings: laba sejak 1 Januari tahun as_of_date sampai as_of_date (laba tahun berjalan).
// Tidak ada jurnal penutup tahunan, jadi laba ditahan dihitung langsung dari mutasi pendapatan dan beban.
// Kalau nanti ada jurnal penutup tahunan, rumus ini harus diubah.
function splitBalanceSheetTotals(array $rows): array {
    $by_type  = ['asset' => [], 'liability' => [], 'equity' => []];
    $earnings = '0.00';
    $retained = '0.00';

    foreach ($rows as $row) {
        $total  = bcadd((string)$row['total'], '0', 2);
        $before = bcadd((string)($row['total_before_year'] ?? '0'), '0', 2);
        $current = bcsub($total, $before, 2);
        if ($row['account_type'] === 'revenue') {
            $retained = bcadd($retained, $before, 2);
            $earnings = bcadd($earnings, $current, 2);
            continue;
        }
        if ($row['account_type'] === 'expense') {
            $retained = bcsub($retained, $before, 2);
            $earnings = bcsub($earnings, $current, 2);
            continue;
        }
        if (bccomp($total, '0', 2) === 0) continue;

        $by_type[$row['account_type']][] = [
            'account_code_id'   => $row['account_code_id'],
            'account_code'      => $row['account_code'],
            'account_code_name' => $row['account_code_name'],
            'total'             => $total,
            'is_deleted'        => (bool)$row['is_deleted'],
            'is_virtual'        => false,
        ];
    }

    return ['by_type' => $by_type, 'retained' => $retained, 'earnings' => $earnings];
}

// Satu-satunya tempat neraca dihitung. Layar dan export memakai hasil yang sama.
function buildBalanceSheetData($conn, $company_id, $params): array {
    $as_of_date = isset($params['as_of_date']) && trim($params['as_of_date']) !== ''
        ? trim($params['as_of_date'])
        : date('Y-m-d');
    $parsed = DateTime::createFromFormat('Y-m-d', $as_of_date);
    if (!$parsed || $parsed->format('Y-m-d') !== $as_of_date) {
        throw new InvalidArgumentException('as_of_date harus berformat YYYY-MM-DD');
    }

    $split = splitBalanceSheetTotals(fetchBalanceSheetTotals($conn, $company_id, $as_of_date));
    $asset_by_account     = $split['by_type']['asset'];
    $liability_by_account = $split['by_type']['liability'];
    $equity_by_account    = $split['by_type']['equity'];

    // Baris virtual di ekuitas (BE-RPT-02 poin 2, BE-88). Selalu tampil, walau nolnya.
    $equity_by_account[] = [
        'account_code_id'   => null,
        'account_code'      => '',
        'account_code_name' => BALANCE_SHEET_RETAINED_EARNINGS_LABEL,
        'total'             => $split['retained'],
        'is_deleted'        => false,
        'is_virtual'        => true,
    ];
    $equity_by_account[] = [
        'account_code_id'   => null,
        'account_code'      => '',
        'account_code_name' => BALANCE_SHEET_CURRENT_EARNINGS_LABEL,
        'total'             => $split['earnings'],
        'is_deleted'        => false,
        'is_virtual'        => true,
    ];

    $asset_total     = '0.00';
    foreach ($asset_by_account as $account) $asset_total     = bcadd($asset_total, $account['total'], 2);
    $liability_total = '0.00';
    foreach ($liability_by_account as $account) $liability_total = bcadd($liability_total, $account['total'], 2);
    $equity_total    = '0.00';
    foreach ($equity_by_account as $account) $equity_total    = bcadd($equity_total, $account['total'], 2);

    // BE-RPT-02 poin 3: cek keseimbangan eksplisit, bukan asumsi.
    $liabilities_and_equity = bcadd($liability_total, $equity_total, 2);
    $difference             = bcsub($asset_total, $liabilities_and_equity, 2);

    return [
        'as_of_date'              => $as_of_date,
        'asset'                   => ['total' => $asset_total, 'by_account' => $asset_by_account],
        'liability'               => ['total' => $liability_total, 'by_account' => $liability_by_account],
        'equity'                  => ['total' => $equity_total, 'by_account' => $equity_by_account],
        'liabilities_and_equity'  => $liabilities_and_equity,
        'is_balanced'             => bccomp($difference, '0', 2) === 0,
        'difference'              => $difference,
    ];
}

function getBalanceSheetReport($conn, $company_id, $params) {
    $data = buildBalanceSheetData($conn, $company_id, $params);
    jsonResponse(200, 'Balance sheet report found', $data);
}

function writeBalanceSheetSection($sheet, $row, $title, $accounts, $total) {
    $sheet->setCellValue("A$row", $title);
    $sheet->getStyle("A$row")->getFont()->setBold(true);
    $row++;

    $sheet->fromArray(['Kode Akun', 'Nama Akun', 'Jumlah'], null, "A$row");
    $sheet->getStyle("A$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("A$row:C$row")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    foreach ($accounts as $account) {
        $name = $account['account_code_name'] . ($account['is_deleted'] ? ' (dihapus)' : '');
        $sheet->setCellValue("A$row", $account['account_code'] ?? '');
        $sheet->setCellValue("B$row", $name);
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

function exportBalanceSheetReport($conn, $company_id, $params) {
    // Export returns binary .xlsx content — bypasses jsonResponse()
    $data = buildBalanceSheetData($conn, $company_id, $params);

    $spreadsheet = new Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();

    $sheet->setCellValue('A1', 'NERACA');
    $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
    $sheet->mergeCells('A1:C1');

    $sheet->setCellValue('A2', 'Per Tanggal: ' . formatIndonesianDate($data['as_of_date']));
    $sheet->mergeCells('A2:C2');

    $row = 4;
    $row = writeBalanceSheetSection($sheet, $row, 'ASET', $data['asset']['by_account'], $data['asset']['total']);
    $row++;
    $row = writeBalanceSheetSection($sheet, $row, 'LIABILITAS', $data['liability']['by_account'], $data['liability']['total']);
    $row++;
    $row = writeBalanceSheetSection($sheet, $row, 'EKUITAS', $data['equity']['by_account'], $data['equity']['total']);
    $row++;

    $sheet->setCellValue("B$row", 'TOTAL LIABILITAS + EKUITAS');
    setNumericCell($sheet, "C$row", $data['liabilities_and_equity'], 2);
    $sheet->getStyle("B$row:C$row")->getFont()->setBold(true);
    $sheet->getStyle("B$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    $row++;

    $sheet->setCellValue("B$row", 'SELISIH (ASET - (L + E))');
    setNumericCell($sheet, "C$row", $data['difference'], 2);
    $sheet->setCellValue("A$row", $data['is_balanced'] ? 'SEIMBANG' : 'TIDAK SEIMBANG');
    $sheet->getStyle("A$row:C$row")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

    $sheet->getColumnDimension('A')->setWidth(15);
    $sheet->getColumnDimension('B')->setWidth(40);
    $sheet->getColumnDimension('C')->setWidth(20);

    streamXlsx($spreadsheet, 'neraca_' . sanitizeFilename($data['as_of_date']) . '.xlsx');
}

// R2-BE-97: perbandingan neraca dua tanggal (GET /balance-sheet/compare, /balance-sheet/compare-export).
// Periode A dari as_of_date (default hari ini), periode B dari compare_as_of_date (wajib).
function buildBalanceSheetComparison($conn, $company_id, $params): array {
    $a_date = trim((string)($params['as_of_date'] ?? '')) ?: date('Y-m-d');
    $b_date = trim((string)($params['compare_as_of_date'] ?? ''));
    if ($b_date === '') {
        throw new InvalidArgumentException('compare_as_of_date wajib diisi');
    }
    foreach (['as_of_date' => $a_date, 'compare_as_of_date' => $b_date] as $field => $value) {
        $parsed = DateTime::createFromFormat('Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException("$field harus berformat YYYY-MM-DD");
        }
    }

    $A = buildBalanceSheetData($conn, $company_id, ['as_of_date' => $a_date]);
    $B = buildBalanceSheetData($conn, $company_id, ['as_of_date' => $b_date]);

    $lines = [
        periodCompareLine('asset', 'Total aset', (string)$A['asset']['total'], (string)$B['asset']['total']),
        periodCompareLine('liability', 'Total kewajiban', (string)$A['liability']['total'], (string)$B['liability']['total']),
        periodCompareLine('equity', 'Total modal', (string)$A['equity']['total'], (string)$B['equity']['total']),
        periodCompareLine('liabilities_and_equity', 'Kewajiban dan modal', (string)$A['liabilities_and_equity'], (string)$B['liabilities_and_equity']),
    ];

    $accounts = [];
    foreach ([['a', $A], ['b', $B]] as [$side, $d]) {
        foreach (['asset', 'liability', 'equity'] as $type) {
            foreach ($d[$type]['by_account'] as $r) {
                // Baris virtual ekuitas (laba ditahan, laba tahun berjalan) tidak punya id akun: pakai nama sebagai kunci.
                $id = $r['account_code_id'] ?? ('virtual:' . $r['account_code_name']);
                $accounts[$id] ??= ['account_code_id' => $id, 'account_code' => $r['account_code'], 'account_code_name' => $r['account_code_name'], 'a' => '0.00', 'b' => '0.00'];
                $accounts[$id][$side] = bcadd($accounts[$id][$side], (string)$r['total'], 2);
            }
        }
    }
    $by_account = [];
    foreach ($accounts as $r) {
        $line = periodCompareLine($r['account_code_id'], $r['account_code_name'], $r['a'], $r['b']);
        $by_account[] = $r + ['delta' => $line['delta'], 'pct' => $line['pct']];
    }
    usort($by_account, fn($x, $y) => strcmp((string)$x['account_code'], (string)$y['account_code']));

    return [
        'period_a'   => ['as_of_date' => $a_date],
        'period_b'   => ['as_of_date' => $b_date],
        'balanced'   => ['a' => $A['is_balanced'], 'b' => $B['is_balanced']],
        'lines'      => $lines,
        'by_account' => $by_account,
    ];
}

function getBalanceSheetComparison($conn, $company_id, $params) {
    jsonResponse(200, 'Balance sheet comparison found', buildBalanceSheetComparison($conn, $company_id, $params));
}

function exportBalanceSheetComparison($conn, $company_id, $params): void {
    $d = buildBalanceSheetComparison($conn, $company_id, $params);
    periodCompareXlsx('Perbandingan Neraca', $d['period_a']['as_of_date'], $d['period_b']['as_of_date'], $d['lines'], $d['by_account'],
        'perbandingan_neraca_' . sanitizeFilename($d['period_a']['as_of_date'] . '_' . $d['period_b']['as_of_date']) . '.xlsx');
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

    if (!userHasPermission($conn, $app_role_id, 'reports.balance_sheet.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportBalanceSheetReport($conn, $company_id, $_GET);
    } elseif (route_action() === 'compare') {
        getBalanceSheetComparison($conn, $company_id, $_GET);
    } elseif (route_action() === 'compare-export') {
        exportBalanceSheetComparison($conn, $company_id, $_GET);
    } else {
        getBalanceSheetReport($conn, $company_id, $_GET);
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
