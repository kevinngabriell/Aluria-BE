<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/excel_export.php'; // BE-97: export xlsx

// BE-GAP-01: Neraca Saldo (trial balance). Alat verifikasi untuk mendeteksi ketidakseimbangan (BE-RPT-02).
// Sumber sama dengan neraca dan buku besar: postedLedgerSubquery(), jadi hanya jurnal berstatus posted.
// Permission memakai reports.general_ledger.view, karena neraca saldo diturunkan dari buku besar.
//
// Konvensi amount di general_journal_detail: nilai menambah saldo normal akun (akun asset/expense normal
// debit, akun lain normal kredit). Jadi saldo debit-equivalent = net untuk asset/expense, dan -net untuk sisanya.
// Neraca seimbang bila jumlah debit-equivalent seluruh akun = 0, dan tidak ada baris ledger tanpa akun.

// BE-89: saldo awal (mutasi sebelum date_from), mutasi (date_from sampai date_to), dan saldo akhir
// (saldo awal + mutasi) per akun dalam satu query. Ledger dibatasi sampai date_to, jadi saldo akhir
// tidak ikut jurnal yang dibuat setelah tanggal laporan.
function fetchTrialBalanceRows($conn, string $company_id, string $date_from, string $date_to): array {
    $ledger = postedLedgerSubquery($company_id, null, $date_to);
    return dbAll($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name, ac.account_type,
            (ac.deleted_at IS NOT NULL) AS is_deleted,
            COALESCE(SUM(CASE WHEN l.transaction_date < ? THEN l.amount ELSE 0 END), 0) AS opening_net,
            COALESCE(SUM(CASE WHEN l.transaction_date >= ? THEN l.amount ELSE 0 END), 0) AS movement_net,
            COALESCE(SUM(l.amount), 0) AS net_normal
        FROM " . APP_SCHEMA . ".account_code ac
        JOIN $ledger l ON l.account_code_id = ac.id
        WHERE ac.company_id = ?
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.account_type, ac.deleted_at
        ORDER BY ac.account_code ASC", [$date_from, $date_from, $company_id]);
}

// Memisahkan net normal akun menjadi kolom debit dan kredit (debit-equivalent).
function trialBalanceSplitSide(string $account_type, string $net): array {
    $dr_eq = trialBalanceDebitEquivalent($account_type, bcadd($net, '0', 2));
    return [
        'debit'  => bccomp($dr_eq, '0', 2) > 0 ? $dr_eq : '0.00',
        'credit' => bccomp($dr_eq, '0', 2) < 0 ? bcmul($dr_eq, '-1', 2) : '0.00',
    ];
}

// Pemeriksaan di tingkat baris ledger, tidak lewat akun. Menangkap baris yang akunnya tidak ada di perusahaan ini.
function fetchTrialBalanceLedgerCheck($conn, string $company_id, string $date_from, string $date_to): array {
    $row = dbOne($conn, "SELECT
            COALESCE(SUM(CASE WHEN ac.account_type IN ('asset', 'expense') THEN l.amount ELSE -l.amount END), 0) AS gap,
            COALESCE(SUM(CASE WHEN ac.id IS NULL THEN 1 ELSE 0 END), 0) AS unmapped_lines
        FROM " . postedLedgerSubquery($company_id, $date_from, $date_to) . " l
        LEFT JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = l.account_code_id AND ac.company_id = ?", [$company_id]);
    return [
        'gap'            => bcadd((string)($row['gap'] ?? '0'), '0', 2),
        'unmapped_lines' => (int)($row['unmapped_lines'] ?? 0),
    ];
}

// BE-89: as_of = tanggal posisi neraca (saldo per tanggal itu). Jika diisi, menggantikan date_to, sehingga
// jurnal setelah tanggal itu tidak ikut. date_from tetap default awal bulan dari tanggal tersebut.
function buildTrialBalanceData($conn, string $company_id, $params): array {
    $as_of = isset($params['as_of']) && trim((string)$params['as_of']) !== '' ? trim((string)$params['as_of']) : null;
    if ($as_of !== null && !isValidYmdDate($as_of)) {
        throw new InvalidArgumentException('as_of harus berformat YYYY-MM-DD');
    }
    $date_to   = $as_of ?? (isset($params['date_to']) && trim($params['date_to']) !== '' ? trim($params['date_to']) : date('Y-m-d'));
    $date_from = isset($params['date_from']) && trim($params['date_from']) !== ''
        ? trim($params['date_from'])
        : ($as_of !== null ? date('Y-m-01', strtotime($as_of)) : date('Y-m-01'));
    foreach (['date_from' => $date_from, 'date_to' => $date_to] as $field => $value) {
        if (!isValidYmdDate($value)) {
            throw new InvalidArgumentException("$field harus berformat YYYY-MM-DD");
        }
    }
    if ($date_from > $date_to) {
        throw new InvalidArgumentException('date_from harus sebelum atau sama dengan date_to');
    }

    $rows = [];
    $totals = [
        'opening'  => ['debit' => '0.00', 'credit' => '0.00'],
        'movement' => ['debit' => '0.00', 'credit' => '0.00'],
        'closing'  => ['debit' => '0.00', 'credit' => '0.00'],
    ];
    foreach (fetchTrialBalanceRows($conn, $company_id, $date_from, $date_to) as $row) {
        $opening  = trialBalanceSplitSide($row['account_type'], (string)$row['opening_net']);
        $movement = trialBalanceSplitSide($row['account_type'], (string)$row['movement_net']);
        $closing  = trialBalanceSplitSide($row['account_type'], (string)$row['net_normal']);
        if (bccomp($movement['debit'], '0', 2) === 0 && bccomp($movement['credit'], '0', 2) === 0
            && bccomp($opening['debit'], '0', 2) === 0 && bccomp($opening['credit'], '0', 2) === 0) {
            continue;
        }
        foreach (['opening' => $opening, 'movement' => $movement, 'closing' => $closing] as $key => $side) {
            $totals[$key]['debit']  = bcadd($totals[$key]['debit'], $side['debit'], 2);
            $totals[$key]['credit'] = bcadd($totals[$key]['credit'], $side['credit'], 2);
        }
        $rows[] = [
            'account_code_id'   => $row['account_code_id'],
            'account_code'      => $row['account_code'],
            'account_code_name' => $row['account_code_name'],
            'account_type'      => $row['account_type'],
            'is_deleted'        => (bool)$row['is_deleted'],
            // debit/credit = mutasi periode (kompatibel dengan layar lama).
            'debit'             => $movement['debit'],
            'credit'            => $movement['credit'],
            'opening'           => $opening,
            'closing'           => $closing,
        ];
    }

    $check       = fetchTrialBalanceLedgerCheck($conn, $company_id, $date_from, $date_to);
    $is_balanced = bccomp($totals['movement']['debit'], $totals['movement']['credit'], 2) === 0
        && bccomp($totals['opening']['debit'], $totals['opening']['credit'], 2) === 0
        && bccomp($totals['closing']['debit'], $totals['closing']['credit'], 2) === 0
        && bccomp($check['gap'], '0', 2) === 0
        && $check['unmapped_lines'] === 0;

    return [
        'date_from'    => $date_from,
        'date_to'      => $date_to,
        'as_of'        => $date_to,
        'data'         => $rows,
        'totals'       => ['debit' => $totals['movement']['debit'], 'credit' => $totals['movement']['credit']],
        'totals_by_period' => $totals,
        'is_balanced'  => $is_balanced,
        'ledger_check' => $check,
    ];
}

// BE-97: export neraca saldo ke xlsx (saldo awal, mutasi, dan saldo akhir per sisi debit dan kredit).
function exportTrialBalance($conn, string $company_id, $params): void {
    $data = buildTrialBalanceData($conn, $company_id, $params);

    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Neraca Saldo');
    $sheet->setCellValue('A1', 'NERACA SALDO (' . $data['date_from'] . ' s.d. ' . $data['date_to'] . ')');
    $sheet->getStyle('A1')->getFont()->setBold(true);

    $headers = ['Kode Akun', 'Nama Akun', 'Tipe', 'Saldo Awal Debit', 'Saldo Awal Kredit', 'Mutasi Debit', 'Mutasi Kredit', 'Saldo Akhir Debit', 'Saldo Akhir Kredit'];
    $sheet->fromArray($headers, null, 'A3');
    $sheet->getStyle('A3:I3')->getFont()->setBold(true);

    $row = 4;
    foreach ($data['data'] as $r) {
        $sheet->setCellValue("A$row", $r['account_code']);
        $sheet->setCellValue("B$row", $r['account_code_name']);
        $sheet->setCellValue("C$row", $r['account_type']);
        setNumericCell($sheet, "D$row", $r['opening']['debit'], 2);
        setNumericCell($sheet, "E$row", $r['opening']['credit'], 2);
        setNumericCell($sheet, "F$row", $r['debit'], 2);
        setNumericCell($sheet, "G$row", $r['credit'], 2);
        setNumericCell($sheet, "H$row", $r['closing']['debit'], 2);
        setNumericCell($sheet, "I$row", $r['closing']['credit'], 2);
        $row++;
    }
    $t = $data['totals_by_period'];
    $sheet->setCellValue("C$row", 'Total');
    setNumericCell($sheet, "D$row", $t['opening']['debit'], 2);
    setNumericCell($sheet, "E$row", $t['opening']['credit'], 2);
    setNumericCell($sheet, "F$row", $t['movement']['debit'], 2);
    setNumericCell($sheet, "G$row", $t['movement']['credit'], 2);
    setNumericCell($sheet, "H$row", $t['closing']['debit'], 2);
    setNumericCell($sheet, "I$row", $t['closing']['credit'], 2);
    $sheet->getStyle("C$row:I$row")->getFont()->setBold(true);

    foreach (range('A', 'I') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    streamXlsx($spreadsheet, 'neraca_saldo_' . sanitizeFilename($data['date_from'] . '_' . $data['date_to']) . '.xlsx');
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

    if (!userHasPermission($conn, $app_role_id, 'reports.general_ledger.view')) {
        jsonResponse(403, 'You do not have permission to view this report');
        return;
    }

    if (route_action() === 'export') {
        exportTrialBalance($conn, $company_id, $_GET);
    } else {
        jsonResponse(200, 'Trial balance report found', buildTrialBalanceData($conn, $company_id, $_GET));
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
