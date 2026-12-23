<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';

// BE-GAP-01: Neraca Saldo (trial balance). Alat verifikasi untuk mendeteksi ketidakseimbangan (BE-RPT-02).
// Sumber sama dengan neraca dan buku besar: postedLedgerSubquery(), jadi hanya jurnal berstatus posted.
// Permission memakai reports.general_ledger.view, karena neraca saldo diturunkan dari buku besar.
//
// Konvensi amount di general_journal_detail: nilai menambah saldo normal akun (akun asset/expense normal
// debit, akun lain normal kredit). Jadi saldo debit-equivalent = net untuk asset/expense, dan -net untuk sisanya.
// Neraca seimbang bila jumlah debit-equivalent seluruh akun = 0, dan tidak ada baris ledger tanpa akun.

function fetchTrialBalanceRows($conn, string $company_id, string $date_from, string $date_to): array {
    $ledger = postedLedgerSubquery($company_id, $date_from, $date_to);
    return dbAll($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name, ac.account_type,
            (ac.deleted_at IS NOT NULL) AS is_deleted,
            COALESCE(SUM(l.amount), 0) AS net_normal
        FROM " . APP_SCHEMA . ".account_code ac
        JOIN $ledger l ON l.account_code_id = ac.id
        WHERE ac.company_id = ?
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.account_type, ac.deleted_at
        ORDER BY ac.account_code ASC", [$company_id]);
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

function buildTrialBalanceData($conn, string $company_id, $params): array {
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

    $rows         = [];
    $total_debit  = '0.00';
    $total_credit = '0.00';
    foreach (fetchTrialBalanceRows($conn, $company_id, $date_from, $date_to) as $row) {
        $net   = bcadd((string)$row['net_normal'], '0', 2);
        $dr_eq = trialBalanceDebitEquivalent($row['account_type'], $net);
        $debit  = bccomp($dr_eq, '0', 2) > 0 ? $dr_eq : '0.00';
        $credit = bccomp($dr_eq, '0', 2) < 0 ? bcmul($dr_eq, '-1', 2) : '0.00';
        if (bccomp($debit, '0', 2) === 0 && bccomp($credit, '0', 2) === 0) {
            continue;
        }
        $total_debit  = bcadd($total_debit, $debit, 2);
        $total_credit = bcadd($total_credit, $credit, 2);
        $rows[] = [
            'account_code_id'   => $row['account_code_id'],
            'account_code'      => $row['account_code'],
            'account_code_name' => $row['account_code_name'],
            'account_type'      => $row['account_type'],
            'is_deleted'        => (bool)$row['is_deleted'],
            'debit'             => $debit,
            'credit'            => $credit,
        ];
    }

    $check       = fetchTrialBalanceLedgerCheck($conn, $company_id, $date_from, $date_to);
    $is_balanced = bccomp($total_debit, $total_credit, 2) === 0
        && bccomp($check['gap'], '0', 2) === 0
        && $check['unmapped_lines'] === 0;

    return [
        'date_from'    => $date_from,
        'date_to'      => $date_to,
        'data'         => $rows,
        'totals'       => ['debit' => $total_debit, 'credit' => $total_credit],
        'is_balanced'  => $is_balanced,
        'ledger_check' => $check,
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

    jsonResponse(200, 'Trial balance report found', buildTrialBalanceData($conn, $company_id, $_GET));
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
