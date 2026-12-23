<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';

// BE-GAP-01: rekap PPN per bulan untuk dasar SPT Masa PPN.
//  - PPN keluaran  = saldo akun PPN KELUARAN (liabilitas) dari jurnal posted, per bulan. Retur penjualan
//                    otomatis mengurangi angka karena masuk ke jurnal yang sama.
//  - PPN masukan   = saldo akun PPN MASUKAN (aset) dari jurnal posted, per bulan.
//  - Selisih       = keluaran - masukan. Positif berarti kurang bayar, negatif berarti lebih bayar (kredit).
// Angka ini bersumber dari buku besar, jadi cocok dengan neraca saldo. Rincian per faktur pajak
// (nomor seri, NPWP lawan) belum ada di Aluria dan tidak dihasilkan di sini.
// Permission memakai reports.general_ledger.view (tidak ada key baru).

function fetchVatMonthlyNet($conn, string $company_id, array $account_ids, string $date_from, string $date_to): array {
    if (!$account_ids) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($account_ids), '?'));
    return dbAll($conn, "SELECT DATE_FORMAT(l.transaction_date, '%Y-%m') AS ym, l.account_code_id,
            SUM(l.amount) AS net
        FROM " . postedLedgerSubquery($company_id, $date_from, $date_to) . " l
        WHERE l.account_code_id IN ($placeholders)
        GROUP BY ym, l.account_code_id
        ORDER BY ym ASC", $account_ids);
}

function buildVatReportData($conn, string $company_id, $params): array {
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

    $output_account = findAccountByRole($conn, $company_id, 'ppn_output');
    $input_account  = findAccountByRole($conn, $company_id, 'ppn_input');
    $output_id      = $output_account['id'] ?? null;
    $input_id       = $input_account['id'] ?? null;

    $ids = array_values(array_filter([$output_id, $input_id]));
    $by_month = [];
    foreach (fetchVatMonthlyNet($conn, $company_id, $ids, $date_from, $date_to) as $row) {
        $ym = $row['ym'];
        $by_month[$ym] ??= ['month' => $ym, 'ppn_keluaran' => '0.00', 'ppn_masukan' => '0.00'];
        $net = bcadd((string)$row['net'], '0', 2);
        if ($row['account_code_id'] === $output_id) {
            $by_month[$ym]['ppn_keluaran'] = bcadd($by_month[$ym]['ppn_keluaran'], $net, 2); // liabilitas: normal kredit
        } elseif ($row['account_code_id'] === $input_id) {
            $by_month[$ym]['ppn_masukan'] = bcadd($by_month[$ym]['ppn_masukan'], $net, 2);   // aset: normal debit
        }
    }

    $months = [];
    $total_output = '0.00';
    $total_input  = '0.00';
    foreach ($by_month as $m) {
        $m['selisih'] = bcsub($m['ppn_keluaran'], $m['ppn_masukan'], 2);
        $total_output = bcadd($total_output, $m['ppn_keluaran'], 2);
        $total_input  = bcadd($total_input, $m['ppn_masukan'], 2);
        $months[] = $m;
    }

    return [
        'date_from'        => $date_from,
        'date_to'          => $date_to,
        'accounts_found'   => ['ppn_keluaran' => $output_id !== null, 'ppn_masukan' => $input_id !== null],
        'data'             => $months,
        'totals'           => [
            'ppn_keluaran' => $total_output,
            'ppn_masukan'  => $total_input,
            'selisih'      => bcsub($total_output, $total_input, 2),
        ],
    ];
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

    jsonResponse(200, 'VAT report found', buildVatReportData($conn, $company_id, $_GET));
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
