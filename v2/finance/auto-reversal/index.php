<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/auto_reversal.php';
require_once __DIR__ . '/../../helpers/report_dates.php';

// R2-BE-97: jurnal pembalik otomatis (lihat helpers/auto_reversal.php).
//
//   GET  /auto-reversal?as_of=YYYY-MM-DD            -> pembalikan terjadwal dan yang sudah jatuh tempo (general_journal.view)
//   POST /auto-reversal/schedule {journal_id, reverse_on}   -> jadwalkan pembalikan (accounting_period.manage)
//   POST /auto-reversal/run {as_of}                 -> posting pembalikan yang jatuh tempo (accounting_period.manage)
//
// Jadwal yang sama dijalankan otomatis tiap hari lewat scripts/run_auto_reversal.php.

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
    $action     = route_action();

    if ($method === 'GET') {
        if (!userHasPermission($conn, $app_role_id, 'general_journal.view')) {
            jsonResponse(403, 'You do not have permission to view auto reversals');
            exit;
        }
        $as_of = trim((string)($_GET['as_of'] ?? '')) ?: date('Y-m-d');
        if (!isValidYmdDate($as_of)) {
            throw new InvalidArgumentException('as_of harus berformat YYYY-MM-DD');
        }
        $rows = dbAll($conn, "SELECT id, journal_number, transaction_date, memo, auto_reverse_on, auto_reversed_journal_id
            FROM " . APP_SCHEMA . ".general_journal
            WHERE company_id = ? AND transaction_status = 'posted' AND deleted_at IS NULL AND auto_reverse_on IS NOT NULL
            ORDER BY auto_reverse_on, id", [$company_id]);
        foreach ($rows as &$r) {
            $r['state'] = $r['auto_reversed_journal_id'] !== null ? 'done' : ($r['auto_reverse_on'] <= $as_of ? 'due' : 'scheduled');
        }
        unset($r);
        jsonResponse(200, 'Auto reversals found', ['as_of' => $as_of, 'data' => $rows]);
    } elseif ($method === 'POST') {
        if (!userHasPermission($conn, $app_role_id, 'accounting_period.manage')) {
            jsonResponse(403, 'You do not have permission to manage auto reversals');
            exit;
        }
        $input = input();
        if ($action === 'schedule') {
            $reverse_on = trim((string)($input['reverse_on'] ?? ''));
            if (!isValidYmdDate($reverse_on)) {
                throw new InvalidArgumentException('reverse_on harus berformat YYYY-MM-DD');
            }
            // Jurnal bisa dipilih lewat id atau nomor jurnal (mis. JU-2025-0001).
            $journal_id = trim((string)($input['journal_id'] ?? ''));
            if ($journal_id === '' && trim((string)($input['journal_number'] ?? '')) !== '') {
                $found = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".general_journal
                    WHERE company_id = ? AND journal_number = ? AND deleted_at IS NULL LIMIT 1",
                    [$company_id, trim((string)$input['journal_number'])]);
                if (!$found) {
                    throw new InvalidArgumentException('Nomor jurnal tidak ditemukan');
                }
                $journal_id = $found['id'];
            }
            scheduleAutoReversal($conn, $company_id, $journal_id, $reverse_on, $username);
            jsonResponse(200, 'Auto reversal scheduled', ['journal_id' => $journal_id, 'reverse_on' => $reverse_on]);
        } elseif ($action === 'run') {
            $as_of = trim((string)($input['as_of'] ?? '')) ?: date('Y-m-d');
            if (!isValidYmdDate($as_of)) {
                throw new InvalidArgumentException('as_of harus berformat YYYY-MM-DD');
            }
            jsonResponse(200, 'Auto reversals processed', runAutoReversals($conn, $company_id, $as_of, $username));
        } else {
            jsonResponse(404, 'Route not found');
        }
    } else {
        methodNotAllowed(['GET', 'POST']);
        exit;
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
