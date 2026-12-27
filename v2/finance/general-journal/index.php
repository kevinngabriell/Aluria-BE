<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/sql_numeric.php';
require_once __DIR__ . '/../../helpers/accounting_period.php';
require_once __DIR__ . '/../../helpers/general_journal.php';
require_once __DIR__ . '/../../helpers/manual_journal_rules.php';
require_once __DIR__ . '/../../helpers/tax_accounts.php';

// Jurnal yang dihasilkan sistem (approval faktur, pelunasan, pembalikan) tidak bisa diedit di sini.
// BE-TRX-21: jurnal manual dibuat lewat usulan (general_journal_request). Usulan tidak masuk buku besar
// sampai di-approve oleh user lain (maker-checker), sehingga laporan tidak melihat draft.
//   POST  /general-journal/manual                      -> buat usulan (general_journal.request)
//   GET   /general-journal/requests                    -> daftar usulan (general_journal.view)
//   GET   /general-journal/requests/{id}               -> detail usulan (general_journal.view)
//   PATCH /general-journal/requests/{id}/approve       -> approve & posting (general_journal.approve_manual)
//   PATCH /general-journal/requests/{id}/reject        -> tolak, wajib reason (general_journal.approve_manual)

// Nomor faktur yang bisa dibaca (invoice_display_number) dari dokumen sumber jurnal.
// Dibaca langsung dari tabel faktur, jadi jurnal lama yang memo-nya masih berisi UUID tetap tercocokkan.
function sourceDisplayNumberSql(): string {
    return "CASE gj.source_module
        WHEN 'sales_invoice' THEN (SELECT si.invoice_display_number FROM " . APP_SCHEMA . ".sales_invoice si WHERE si.id = gj.source_document_id LIMIT 1)
        WHEN 'purchase_invoice' THEN (SELECT pi.invoice_display_number FROM " . APP_SCHEMA . ".purchase_invoice pi WHERE pi.id = gj.source_document_id LIMIT 1)
        ELSE NULL END AS source_display_number";
}

function getAllGeneralJournalEntries($conn, $company_id, $params) {
    $paging = resolveListPaging($params);
    $page   = $paging['page'];
    $limit  = $paging['limit'];
    $offset = $paging['offset'];

    $where = "gj.company_id = '$company_id' AND gj.deleted_at IS NULL";
    if (isset($params['source_module']) && trim($params['source_module']) !== '') {
        $source_module = mysqli_real_escape_string($conn, $params['source_module']);
        $where .= " AND gj.source_module = '$source_module'";
    }
    if (isset($params['source_document_id']) && trim($params['source_document_id']) !== '') {
        $source_document_id = mysqli_real_escape_string($conn, $params['source_document_id']);
        $where .= " AND gj.source_document_id = '$source_document_id'";
    }
    // R2-FE-61: filter tanggal transaksi (inklusif). Format YYYY-MM-DD, selain itu diabaikan dengan 400.
    foreach (['date_from' => '>=', 'date_to' => '<='] as $param => $op) {
        if (isset($params[$param]) && trim((string)$params[$param]) !== '') {
            $val = trim((string)$params[$param]);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val) || !checkdate((int)substr($val, 5, 2), (int)substr($val, 8, 2), (int)substr($val, 0, 4))) {
                jsonResponse(400, "$param must be a valid date (YYYY-MM-DD)");
                return;
            }
            $where .= " AND gj.transaction_date $op '$val'";
        }
    }
    if (isset($params['date_from'], $params['date_to']) && $params['date_from'] !== '' && $params['date_to'] !== ''
        && $params['date_from'] > $params['date_to']) {
        jsonResponse(400, 'date_from must not be after date_to');
        return;
    }

    $from = APP_SCHEMA . ".general_journal gj
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = gj.created_by";

    $result       = mysqli_query($conn, "SELECT gj.*, " . sourceDisplayNumberSql() .  ", CONCAT(cu.first_name, ' ', cu.last_name) AS created_by
            FROM $from WHERE $where ORDER BY gj.transaction_date DESC, gj.created_at DESC LIMIT $limit OFFSET $offset");
    $count_result = mysqli_query($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".general_journal gj WHERE $where");
    $total        = $count_result ? (int)mysqli_fetch_assoc($count_result)['total'] : 0;

    if ($result && mysqli_num_rows($result) > 0) {
        jsonResponse(200, 'General journal entries found', [
            'data'       => mysqli_fetch_all($result, MYSQLI_ASSOC),
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    } else {
        jsonResponse(200, 'General journal entries found', [
            'data'       => [],
            'pagination' => [
                'total'       => $total,
                'truncated'   => listTruncated($paging, $total),
                'page'        => $page,
                'limit'       => $limit,
                'total_pages' => (int)ceil($total / $limit),
            ],
        ]);
    }
}

function getDetailGeneralJournalEntry($conn, $general_journal_id, $company_id) {
    $general_journal_id = mysqli_real_escape_string($conn, $general_journal_id);

    $from   = APP_SCHEMA . ".general_journal gj
            LEFT JOIN " . CORE_SCHEMA . ".app_user cu ON cu.user_id COLLATE utf8mb4_general_ci = gj.created_by";
    $result = mysqli_query($conn, "SELECT gj.*, " . sourceDisplayNumberSql() .  ", CONCAT(cu.first_name, ' ', cu.last_name) AS created_by
            FROM $from WHERE gj.id = '$general_journal_id' AND gj.company_id = '$company_id' AND gj.deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'General journal entry not found');
        return;
    }

    $general_journal = mysqli_fetch_assoc($result);

    $details_from   = APP_SCHEMA . ".general_journal_detail gjd
            LEFT JOIN " . APP_SCHEMA . ".account_code ac ON ac.id = gjd.account_code_id";
    $details_result = mysqli_query($conn, "SELECT gjd.id, gjd.account_code_id, ac.account_code, ac.account_code_name, gjd.amount, gjd.memo
            FROM $details_from WHERE gjd.general_journal_id = '$general_journal_id' AND gjd.deleted_at IS NULL ORDER BY gjd.created_at ASC");
    $general_journal['details'] = $details_result ? mysqli_fetch_all($details_result, MYSQLI_ASSOC) : [];

    jsonResponse(200, 'General journal entry found', $general_journal);
}

// ── Usulan jurnal manual (BE-TRX-21) ─────────────────────────────────────────

/** Map account_code_id => account_type untuk akun milik company yang aktif. */
function loadAccountTypesForJournal($conn, string $company_id, array $account_ids): array {
    $account_ids = array_values(array_unique($account_ids));
    if (empty($account_ids)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($account_ids), '?'));
    $rows = dbAll($conn, "SELECT id, account_type FROM " . APP_SCHEMA . ".account_code
        WHERE id IN ($placeholders) AND company_id = ? AND deleted_at IS NULL",
        [...$account_ids, $company_id]);
    $map = [];
    foreach ($rows as $row) {
        $map[$row['id']] = $row['account_type'];
    }
    return $map;
}

// BE-92 (D6): jurnal manual tidak boleh menyentuh akun kontrol (piutang, hutang, persediaan) yang
// saldonya dikelola dokumen, dan tidak boleh memakai akun nonaktif. Dicek saat usulan dibuat dan
// lagi saat diposting, karena status akun bisa berubah di antara keduanya.
// Akun kontrol: akun default piutang/hutang (is_default_receivable, is_default_payable), serta akun
// persediaan dan penerimaan barang belum ditagih yang dibuat sistem (lewat nama, lihat tax_accounts.php).
function assertManualJournalAccountsAllowed($conn, string $company_id, array $account_ids): void {
    $account_ids = array_values(array_unique($account_ids));
    if (empty($account_ids)) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($account_ids), '?'));
    $rows = dbAll($conn, "SELECT id, account_code, account_code_name, is_active, is_default_receivable, is_default_payable
        FROM " . APP_SCHEMA . ".account_code
        WHERE id IN ($placeholders) AND company_id = ? AND deleted_at IS NULL",
        [...$account_ids, $company_id]);

    $control_names = [
        strtoupper(trim(taxAccountSpec('inventory')['name'])),
        strtoupper(trim(taxAccountSpec('grni')['name'])),
    ];
    foreach ($rows as $row) {
        $label = "{$row['account_code']} {$row['account_code_name']}";
        if ((int)$row['is_active'] !== 1) {
            throw new BusinessRuleException("Akun $label nonaktif dan tidak bisa dipakai di jurnal manual", 422);
        }
        $is_control = (int)$row['is_default_receivable'] === 1
            || (int)$row['is_default_payable'] === 1
            || in_array(strtoupper(trim((string)$row['account_code_name'])), $control_names, true);
        if ($is_control) {
            throw new BusinessRuleException("Akun $label adalah akun kontrol (piutang, hutang, atau persediaan). Saldonya dikelola dokumen terkait, jadi tidak bisa dijurnal manual", 422);
        }
    }
}

// BE-91: jurnal manual yang menyentuh akun rekening valas WAJIB mencatat jumlah valasnya, supaya revaluasi
// kurs bisa ikut menghitungnya. Jumlah valas tidak boleh diisi untuk akun yang bukan rekening valas.
// Dicek saat usulan dibuat dan lagi saat diposting (sama seperti assertManualJournalAccountsAllowed).
function assertManualJournalForeignAmounts($conn, string $company_id, array $lines): void {
    $account_ids = array_values(array_unique(array_column($lines, 'account_code_id')));
    if (empty($account_ids)) {
        return;
    }
    $placeholders = implode(',', array_fill(0, count($account_ids), '?'));
    $rows = dbAll($conn, "SELECT ba.account_code_id, cur.currency_name
        FROM " . APP_SCHEMA . ".bank_account ba
        LEFT JOIN " . APP_SCHEMA . ".currency cur ON cur.id = ba.currency_id
        WHERE ba.company_id = ? AND ba.deleted_at IS NULL AND ba.account_code_id IN ($placeholders)",
        [$company_id, ...$account_ids]);

    $valas = [];
    foreach ($rows as $row) {
        $code = strtoupper(trim((string)($row['currency_name'] ?? '')));
        if ($code !== '' && $code !== 'IDR') {
            $valas[$row['account_code_id']] = $code;
        }
    }

    foreach (array_values($lines) as $i => $line) {
        $n  = $i + 1;
        $fa = $line['foreign_amount'] ?? null;
        $code = $valas[$line['account_code_id']] ?? null;
        if ($code !== null && $fa === null) {
            throw new BusinessRuleException("Baris $n: jumlah valas wajib diisi untuk rekening $code", 422);
        }
        if ($code === null && $fa !== null) {
            throw new BusinessRuleException("Baris $n: jumlah valas hanya boleh diisi untuk akun rekening valas", 422);
        }
    }
}

function createManualJournalRequest($conn, $input, string $username, string $company_id): void {
    $memo = trim((string)($input['memo'] ?? ''));
    if ($memo === '') {
        jsonResponse(400, 'memo wajib diisi');
        return;
    }
    if (!isset($input['transaction_date'])) {
        jsonResponse(400, 'transaction_date wajib diisi');
        return;
    }
    $date = sqlDate($input['transaction_date'], 'transaction_date');
    // Draft pun tidak boleh dibuat dengan tanggal di periode tertutup.
    assertAccountingPeriodOpen($conn, $company_id, $date);

    $lines = normalizeManualJournalLines(is_array($input['lines'] ?? null) ? $input['lines'] : []);
    $types = loadAccountTypesForJournal($conn, $company_id, array_column($lines, 'account_code_id'));
    buildPostableManualJournalLines($lines, $types); // memastikan semua akun ada
    assertManualJournalAccountsAllowed($conn, $company_id, array_column($lines, 'account_code_id'));
    assertManualJournalForeignAmounts($conn, $company_id, $lines);

    $id  = generateUUID();
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".general_journal_request
            (id, company_id, transaction_date, memo, `lines`, status, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, 'submitted', ?, ?)",
            [$id, $company_id, $date, $memo, json_encode($lines, JSON_UNESCAPED_UNICODE), $username, $now]);

    jsonResponse(201, 'Manual journal request submitted', ['id' => $id, 'status' => 'submitted']);
}

function getManualJournalRequests($conn, string $company_id, array $params): void {
    $page   = max(1, (int)($params['page'] ?? 1));
    $limit  = min(50, max(1, (int)($params['limit'] ?? 15)));
    $offset = ($page - 1) * $limit;

    $where  = "r.company_id = ? AND r.deleted_at IS NULL";
    $bind   = [$company_id];
    if (isset($params['status']) && in_array($params['status'], ['submitted', 'posted', 'rejected'], true)) {
        $where .= " AND r.status = ?";
        $bind[] = $params['status'];
    }

    $total = dbOne($conn, "SELECT COUNT(*) AS total FROM " . APP_SCHEMA . ".general_journal_request r WHERE $where", $bind);
    $rows  = dbAll($conn, "SELECT r.id, r.transaction_date, r.memo, r.status, r.created_by, r.created_at,
            r.approved_by, r.approved_at, r.reject_reason, r.general_journal_id
        FROM " . APP_SCHEMA . ".general_journal_request r WHERE $where
        ORDER BY r.created_at DESC LIMIT $limit OFFSET $offset", $bind);

    jsonResponse(200, 'Manual journal requests found', [
        'data'       => $rows,
        'pagination' => [
            'total'       => (int)($total['total'] ?? 0),
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int)ceil(((int)($total['total'] ?? 0)) / $limit),
        ],
    ]);
}

function getManualJournalRequest($conn, string $request_id, string $company_id): void {
    $row = dbOne($conn, "SELECT * FROM " . APP_SCHEMA . ".general_journal_request
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$request_id, $company_id]);
    if (!$row) {
        jsonResponse(404, 'Manual journal request not found');
        return;
    }
    $lines = json_decode((string)$row['lines'], true) ?: [];
    // Tampilkan kode dan nama akun, bukan hanya id (BE-TRX-21).
    $names = [];
    foreach (dbAll($conn, "SELECT id, account_code, account_code_name FROM " . APP_SCHEMA . ".account_code
        WHERE company_id = ? AND deleted_at IS NULL", [$company_id]) as $a) {
        $names[$a['id']] = $a;
    }
    foreach ($lines as &$line) {
        $a = $names[$line['account_code_id']] ?? null;
        $line['account_code']      = $a['account_code'] ?? null;
        $line['account_code_name'] = $a['account_code_name'] ?? null;
    }
    unset($line);
    $row['lines'] = $lines;
    jsonResponse(200, 'Manual journal request found', $row);
}

function approveManualJournalRequest($conn, string $request_id, string $username, string $company_id): void {
    $general_journal_id = null;

    txBegin($conn);
    try {
        $req = dbOne($conn, "SELECT * FROM " . APP_SCHEMA . ".general_journal_request
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$request_id, $company_id]);
        if (!$req) {
            throw new BusinessRuleException('Manual journal request not found', 404);
        }
        if ($req['status'] !== 'submitted') {
            throw new BusinessRuleException("Usulan jurnal sudah {$req['status']}", 409);
        }
        if ((string)$req['created_by'] === $username) {
            throw new BusinessRuleException('Usulan jurnal tidak boleh di-approve oleh pembuatnya sendiri', 403);
        }

        $lines      = normalizeManualJournalLines(json_decode((string)$req['lines'], true) ?: []);
        $types      = loadAccountTypesForJournal($conn, $company_id, array_column($lines, 'account_code_id'));
        assertManualJournalAccountsAllowed($conn, $company_id, array_column($lines, 'account_code_id'));
        assertManualJournalForeignAmounts($conn, $company_id, $lines);
        $postable   = buildPostableManualJournalLines($lines, $types);

        $general_journal_id = postGeneralJournalEntry($conn, $company_id, $req['transaction_date'], $req['memo'],
            'manual_journal', $request_id, $postable, $username);

        $now = date('Y-m-d H:i:s');
        dbExec($conn, "UPDATE " . APP_SCHEMA . ".general_journal_request
            SET status = 'posted', general_journal_id = ?, approved_by = ?, approved_at = ?, updated_by = ?, updated_at = ?
            WHERE id = ? AND company_id = ?",
            [$general_journal_id, $username, $now, $username, $now, $request_id, $company_id]);

        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }

    jsonResponse(200, 'Manual journal approved and posted', ['general_journal_id' => $general_journal_id]);
}

function rejectManualJournalRequest($conn, string $request_id, array $input, string $username, string $company_id): void {
    $reason = trim((string)($input['reason'] ?? ''));
    if ($reason === '') {
        jsonResponse(400, 'reason wajib diisi untuk menolak usulan jurnal');
        return;
    }

    txBegin($conn);
    try {
        $req = dbOne($conn, "SELECT status FROM " . APP_SCHEMA . ".general_journal_request
            WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1 FOR UPDATE", [$request_id, $company_id]);
        if (!$req) {
            throw new BusinessRuleException('Manual journal request not found', 404);
        }
        if ($req['status'] !== 'submitted') {
            throw new BusinessRuleException("Usulan jurnal sudah {$req['status']}", 409);
        }

        $now = date('Y-m-d H:i:s');
        dbExec($conn, "UPDATE " . APP_SCHEMA . ".general_journal_request
            SET status = 'rejected', reject_reason = ?, approved_by = ?, approved_at = ?, updated_by = ?, updated_at = ?
            WHERE id = ? AND company_id = ?",
            [$reason, $username, $now, $username, $now, $request_id, $company_id]);

        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }

    jsonResponse(200, 'Manual journal request rejected', ['id' => $request_id, 'status' => 'rejected']);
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

$route = route_action();

try {
    $conn       = getConn();
    $username   = (string)currentActorId($authUser);
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if ($route === 'manual') {
        if ($method !== 'POST') { methodNotAllowed(['POST']); exit; }
        if (!userHasPermission($conn, $app_role_id, 'general_journal.request')) {
            jsonResponse(403, 'You do not have permission to request manual journal entries');
            exit;
        }
        createManualJournalRequest($conn, input(), $username, $company_id);

    } elseif ($route === 'requests') {
        $request_id = route_param(4);
        $sub_action = route_param(5);

        if ($method !== 'GET' && !($request_id !== '' && in_array($sub_action, ['approve', 'reject'], true))) {
            methodNotAllowed(['GET']); exit;
        }
        if ($request_id !== '' && in_array($sub_action, ['approve', 'reject'], true)) {
            if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); exit; }
            if (!userHasPermission($conn, $app_role_id, 'general_journal.approve_manual')) {
                jsonResponse(403, 'You do not have permission to approve manual journal entries');
                exit;
            }
            if ($sub_action === 'approve') {
                approveManualJournalRequest($conn, $request_id, $username, $company_id);
            } else {
                rejectManualJournalRequest($conn, $request_id, input(), $username, $company_id);
            }
        } else {
            if (!userHasPermission($conn, $app_role_id, 'general_journal.view')) {
                jsonResponse(403, 'You do not have permission to view the general journal');
                exit;
            }
            if ($request_id !== '') {
                getManualJournalRequest($conn, $request_id, $company_id);
            } else {
                getManualJournalRequests($conn, $company_id, $_GET);
            }
        }

    } else {
        // BE-TRX-03: the General Journal exposes every posting of the company.
        if ($method !== 'GET') { methodNotAllowed(['GET']); exit; }
        if (!userHasPermission($conn, $app_role_id, 'general_journal.view')) {
            jsonResponse(403, 'You do not have permission to view the general journal');
            exit;
        }
        if ($route !== '') {
            getDetailGeneralJournalEntry($conn, $route, $company_id);
        } else {
            getAllGeneralJournalEntries($conn, $company_id, $_GET);
        }
    }
} catch (Exception $e) {
    handleModuleException($e);
}
