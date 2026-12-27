<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/posted_ledger.php';
require_once __DIR__ . '/../../helpers/budget_totals.php';
require_once __DIR__ . '/../../helpers/audit_log.php';
require_once __DIR__ . '/../../helpers/uuid.php';
require_once __DIR__ . '/../../helpers/excel_export.php'; // R2-BE-97: export xlsx

// R2-BE-97: anggaran per akun per bulan untuk laba rugi (akun revenue dan expense).
//
//   GET  /budget?year=YYYY                       -> anggaran tahun itu + baris per akun (12 bulan)   (reports.general_ledger.view)
//   POST /budget  {year, name, lines:[{account_code_id, period_month 1-12, amount}]}
//                                                 -> simpan anggaran; baris tahun itu diganti semua  (accounting_period.manage)
//   GET  /budget/vs-actual?year=YYYY&month_from=1&month_to=12
//                                                 -> anggaran vs realisasi per akun untuk rentang bulan (reports.general_ledger.view)
//
// Realisasi memakai postedLedgerSubquery (jurnal posted). Saldo normal ditampilkan positif:
// revenue = kredit - debit, expense = debit - kredit. Tanda ini sudah tersimpan di amount, jadi tidak dibalik.

const BUDGET_ACCOUNT_TYPES = ['revenue', 'expense'];

function budgetYearOf($value): int {
    $year = (int)$value;
    if ($year < 2000 || $year > 2100) {
        throw new InvalidArgumentException('year harus antara 2000 dan 2100');
    }
    return $year;
}

function budgetFindHeader($conn, string $company_id, int $year): ?array {
    return dbOne($conn, "SELECT id, budget_year, budget_name, updated_at FROM " . APP_SCHEMA . ".budget
        WHERE company_id = ? AND budget_year = ? AND deleted_at IS NULL LIMIT 1", [$company_id, $year]);
}

function budgetGet($conn, string $company_id, $params): array {
    $year   = budgetYearOf($params['year'] ?? date('Y'));
    $header = budgetFindHeader($conn, $company_id, $year);
    $accounts = dbAll($conn, "SELECT id AS account_code_id, account_code, account_code_name, account_type
        FROM " . APP_SCHEMA . ".account_code
        WHERE company_id = ? AND account_type IN ('revenue', 'expense') AND deleted_at IS NULL
        ORDER BY account_code ASC", [$company_id]);

    $amounts = [];
    if ($header) {
        foreach (dbAll($conn, "SELECT account_code_id, period_month, amount FROM " . APP_SCHEMA . ".budget_line
                WHERE budget_id = ?", [$header['id']]) as $l) {
            $amounts[$l['account_code_id']][(int)$l['period_month']] = bcadd((string)$l['amount'], '0', 2);
        }
    }

    $lines = [];
    foreach ($accounts as $a) {
        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = $amounts[$a['account_code_id']][$m] ?? '0.00';
        }
        $lines[] = $a + ['months' => $months];
    }

    return [
        'year'   => $year,
        'budget' => $header ? ['id' => $header['id'], 'name' => $header['budget_name'], 'updated_at' => $header['updated_at']] : null,
        'lines'  => $lines,
    ];
}

function budgetSave($conn, string $company_id, array $input, string $username): array {
    $year = budgetYearOf($input['year'] ?? null);
    $name = trim((string)($input['name'] ?? ''));
    if ($name === '') {
        $name = "Anggaran $year";
    }
    $lines = $input['lines'] ?? [];
    if (!is_array($lines)) {
        throw new InvalidArgumentException('lines harus berupa daftar');
    }

    // Akun harus milik company dan bertipe revenue/expense. Bulan 1-12. Nominal tidak boleh negatif.
    $account_ids = array_values(array_unique(array_map(fn($l) => (string)($l['account_code_id'] ?? ''), $lines)));
    $valid = [];
    if ($account_ids) {
        $ph = implode(',', array_fill(0, count($account_ids), '?'));
        foreach (dbAll($conn, "SELECT id FROM " . APP_SCHEMA . ".account_code
                WHERE company_id = ? AND account_type IN ('revenue', 'expense') AND id IN ($ph)",
                [$company_id, ...$account_ids]) as $r) {
            $valid[$r['id']] = true;
        }
    }
    $clean = [];
    foreach ($lines as $l) {
        $account = (string)($l['account_code_id'] ?? '');
        $month   = (int)($l['period_month'] ?? 0);
        $raw     = trim((string)($l['amount'] ?? '0'));
        if ($raw === '') {
            $raw = '0';
        }
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException('amount anggaran harus angka');
        }
        $amount  = bcadd($raw, '0', 2);
        if (!isset($valid[$account])) {
            throw new InvalidArgumentException("account_code_id $account tidak valid untuk anggaran (harus revenue atau expense)");
        }
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('period_month harus 1 sampai 12');
        }
        if (bccomp($amount, '0', 2) < 0) {
            throw new InvalidArgumentException('amount anggaran tidak boleh negatif');
        }
        $clean[] = [$account, $month, $amount];
    }

    $header = budgetFindHeader($conn, $company_id, $year);
    if ($header) {
        $budget_id = $header['id'];
        dbExec($conn, "UPDATE " . APP_SCHEMA . ".budget SET budget_name = ?, updated_by = ? WHERE id = ?", [$name, $username, $budget_id]);
    } else {
        $budget_id = generateUUID();
        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".budget (id, company_id, budget_year, budget_name, created_by)
            VALUES (?, ?, ?, ?, ?)", [$budget_id, $company_id, $year, $name, $username]);
    }

    dbExec($conn, "DELETE FROM " . APP_SCHEMA . ".budget_line WHERE budget_id = ?", [$budget_id]);
    foreach ($clean as [$account, $month, $amount]) {
        dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".budget_line (id, budget_id, account_code_id, period_month, amount)
            VALUES (?, ?, ?, ?, ?)", [generateUUID(), $budget_id, $account, $month, $amount]);
    }

    insertAuditLog($conn, $company_id, 'budget', $budget_id, 'save', $username, null,
        json_encode(['year' => $year, 'line_count' => count($clean)]));

    return ['id' => $budget_id, 'year' => $year, 'line_count' => count($clean)];
}

function budgetVsActual($conn, string $company_id, $params): array {
    $year = budgetYearOf($params['year'] ?? date('Y'));
    $from = max(1, min(12, (int)($params['month_from'] ?? 1)));
    $to   = max(1, min(12, (int)($params['month_to'] ?? 12)));
    if ($from > $to) {
        throw new InvalidArgumentException('month_from harus sebelum atau sama dengan month_to');
    }
    $date_from = sprintf('%04d-%02d-01', $year, $from);
    $date_to   = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $to)));

    $header = budgetFindHeader($conn, $company_id, $year);
    $budget = [];
    if ($header) {
        foreach (dbAll($conn, "SELECT account_code_id, SUM(amount) AS total FROM " . APP_SCHEMA . ".budget_line
                WHERE budget_id = ? AND period_month BETWEEN ? AND ? GROUP BY account_code_id", [$header['id'], $from, $to]) as $r) {
            $budget[$r['account_code_id']] = bcadd((string)$r['total'], '0', 2);
        }
    }

    $ledger = postedLedgerSubquery($company_id, $date_from, $date_to);
    $actual_rows = dbAll($conn, "SELECT ac.id AS account_code_id, ac.account_code, ac.account_code_name, ac.account_type,
            COALESCE(SUM(l.amount), 0) AS net
        FROM " . APP_SCHEMA . ".account_code ac
        LEFT JOIN $ledger l ON l.account_code_id = ac.id
        WHERE ac.company_id = ? AND ac.account_type IN ('revenue', 'expense')
        GROUP BY ac.id, ac.account_code, ac.account_code_name, ac.account_type
        ORDER BY ac.account_code ASC", [$company_id]);

    $rows = [];
    foreach ($actual_rows as $r) {
        // amount di ledger sudah positif = menambah saldo normal akun, termasuk revenue.
        $actual = bcadd((string)$r['net'], '0', 2);
        $b      = $budget[$r['account_code_id']] ?? '0.00';
        if (bccomp($b, '0', 2) === 0 && bccomp($actual, '0', 2) === 0) {
            continue;
        }
        $rows[] = [
            'account_code_id'   => $r['account_code_id'],
            'account_code'      => $r['account_code'],
            'account_code_name' => $r['account_code_name'],
            'account_type'      => $r['account_type'],
            'budget'            => $b,
            'actual'            => $actual,
            'variance'          => bcsub($actual, $b, 2),
        ];
    }

    return [
        'year'      => $year,
        'month_from'=> $from,
        'month_to'  => $to,
        'has_budget'=> $header !== null,
        'rows'      => $rows,
        'totals'    => budgetProfitTotals($rows), // revenue, expense, profit (pendapatan - beban)
    ];
}

// R2-BE-97: export anggaran vs realisasi ke xlsx (GET /budget/vs-actual-export).
function exportBudgetVsActual($conn, string $company_id, $params): void {
    $d = budgetVsActual($conn, $company_id, $params);
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Anggaran vs Realisasi');
    $sheet->setCellValue('A1', 'ANGGARAN VS REALISASI ' . $d['year'] . ' (BULAN ' . $d['month_from'] . ' s.d. ' . $d['month_to'] . ')');
    $sheet->getStyle('A1')->getFont()->setBold(true);
    $sheet->fromArray(['Kode Akun', 'Nama Akun', 'Tipe', 'Anggaran', 'Realisasi', 'Selisih'], null, 'A3');
    $sheet->getStyle('A3:F3')->getFont()->setBold(true);
    $row = 4;
    foreach ($d['rows'] as $r) {
        $sheet->setCellValue("A$row", $r['account_code']);
        $sheet->setCellValue("B$row", $r['account_code_name']);
        $sheet->setCellValue("C$row", $r['account_type']);
        setNumericCell($sheet, "D$row", $r['budget'], 2);
        setNumericCell($sheet, "E$row", $r['actual'], 2);
        setNumericCell($sheet, "F$row", $r['variance'], 2);
        $row++;
    }
    foreach (['revenue' => 'Total Pendapatan', 'expense' => 'Total Beban', 'profit' => 'Laba (Rugi)'] as $key => $label) {
        $sheet->setCellValue("C$row", $label);
        setNumericCell($sheet, "D$row", $d['totals'][$key]['budget'], 2);
        setNumericCell($sheet, "E$row", $d['totals'][$key]['actual'], 2);
        setNumericCell($sheet, "F$row", $d['totals'][$key]['variance'], 2);
        $sheet->getStyle("C$row:F$row")->getFont()->setBold(true);
        $row++;
    }
    foreach (range('A', 'F') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    streamXlsx($spreadsheet, 'anggaran_vs_realisasi_' . $d['year'] . '_' . $d['month_from'] . '_' . $d['month_to'] . '.xlsx');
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

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username   = (string)currentActorId($authUser);

    if ($method === 'GET') {
        if (!userHasPermission($conn, $app_role_id, 'reports.general_ledger.view')) {
            jsonResponse(403, 'You do not have permission to view this report');
            exit;
        }
        if (route_action() === 'vs-actual') {
            jsonResponse(200, 'Budget vs actual found', budgetVsActual($conn, $company_id, $_GET));
        } elseif (route_action() === 'vs-actual-export') {
            exportBudgetVsActual($conn, $company_id, $_GET);
        } else {
            jsonResponse(200, 'Budget found', budgetGet($conn, $company_id, $_GET));
        }
    } elseif ($method === 'POST') {
        if (!userHasPermission($conn, $app_role_id, 'accounting_period.manage')) {
            jsonResponse(403, 'You do not have permission to change the budget');
            exit;
        }
        jsonResponse(200, 'Budget saved', budgetSave($conn, $company_id, input(), $username));
    } else {
        methodNotAllowed(['GET', 'POST']);
        exit;
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
