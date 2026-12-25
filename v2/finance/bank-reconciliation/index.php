<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/bank_reconciliation.php';

// BE-96: rekonsiliasi rekening koran sederhana. Tidak menulis apa pun.
//   POST /bank-reconciliation
//   body: { bank_account_id, date_from, date_to, lines: [{ date, amount (bertanda: + masuk, - keluar), description }] }
// Izin: finance_transaction.view (sama dengan daftar voucher).

function reconcileBankStatement($conn, string $company_id, array $input): void {
    $bank_account_id = trim((string)($input['bank_account_id'] ?? ''));
    if ($bank_account_id === '') {
        jsonResponse(400, 'bank_account_id is required');
        return;
    }
    $date_from = (string)($input['date_from'] ?? '');
    $date_to   = (string)($input['date_to'] ?? '');
    foreach (['date_from' => $date_from, 'date_to' => $date_to] as $field => $value) {
        if (!isValidYmdDate($value)) {
            jsonResponse(400, "$field must be YYYY-MM-DD format");
            return;
        }
    }
    if ($date_from > $date_to) {
        jsonResponse(400, 'date_from must be before or equal to date_to');
        return;
    }
    if (reportRangeDays($date_from, $date_to) > REPORT_MAX_RANGE_DAYS) {
        jsonResponse(400, 'Rentang tanggal maksimal 24 bulan.');
        return;
    }

    $bank = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".bank_account WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1",
        [$bank_account_id, $company_id]);
    if (!$bank) {
        jsonResponse(404, 'Bank account not found');
        return;
    }

    $lines = is_array($input['lines'] ?? null) ? $input['lines'] : [];
    if (count($lines) === 0 || count($lines) > 5000) {
        jsonResponse(400, 'lines harus berisi 1 sampai 5000 baris rekening koran');
        return;
    }

    $statement = [];
    foreach (array_values($lines) as $i => $line) {
        $n    = $i + 1;
        $date = (string)($line['date'] ?? '');
        $amt  = trim((string)($line['amount'] ?? ''));
        if (!isValidYmdDate($date)) {
            jsonResponse(400, "Baris $n: date harus YYYY-MM-DD");
            return;
        }
        if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $amt)) {
            jsonResponse(400, "Baris $n: amount harus angka bertanda, maksimal 2 desimal");
            return;
        }
        if (bccomp($amt, '0', 2) === 0) {
            jsonResponse(400, "Baris $n: amount tidak boleh 0");
            return;
        }
        $statement[] = ['date' => $date, 'amount' => $amt, 'description' => substr((string)($line['description'] ?? ''), 0, 255)];
    }

    $book   = fetchBankBookRows($conn, $company_id, $bank_account_id, $date_from, $date_to);
    $result = matchBankStatement($statement, $book);

    jsonResponse(200, 'Bank reconciliation computed', [
        'bank_account_id' => $bank_account_id,
        'date_from'       => $date_from,
        'date_to'         => $date_to,
        'matched_count'   => count($result['matched']),
        'matched'         => $result['matched'],
        'unmatched_statement' => $result['unmatched_statement'],
        'unmatched_book'      => $result['unmatched_book'],
        'totals'          => $result['totals'],
    ]);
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
if ($method !== 'POST') {
    methodNotAllowed(['POST']);
    exit;
}

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if (!userHasPermission($conn, $app_role_id, 'finance_transaction.view')) {
        jsonResponse(403, 'You do not have permission to view finance transactions');
        return;
    }

    $input = json_decode(file_get_contents('php://input'), true) ?? [];
    reconcileBankStatement($conn, $company_id, is_array($input) ? $input : []);
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
