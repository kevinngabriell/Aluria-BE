<?php

require_once __DIR__ . '/../../general.php';
require_once __DIR__ . '/../../connection/db.php';
require_once __DIR__ . '/../../helpers/db.php';
require_once __DIR__ . '/../../helpers/permission.php';
require_once __DIR__ . '/../../helpers/report_dates.php';
require_once __DIR__ . '/../../helpers/bank_reconciliation.php';
require_once __DIR__ . '/../../helpers/general_journal.php'; // txBegin / txCommit / txRollback
require_once __DIR__ . '/../../helpers/audit_log.php';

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

// ── Rekonsiliasi tersimpan (R2-BE-96) ──────────────────────────────────────────
// Baris rekening koran disimpan di bank_statement_line, lalu dicocokkan satu per satu ke mutasi buku
// (voucher, kaki transfer masuk, atau pelunasan). Satu mutasi buku hanya bisa dicocokkan sekali per rekening.
//   POST  /bank-reconciliation/statement               impor baris (duplikat tanggal+jumlah+keterangan dilewati)
//   GET   /bank-reconciliation/statement               daftar baris per rekening dan rentang tanggal
//   PATCH /bank-reconciliation/statement/{id}/match     cocokkan ke dokumen (tanggal dan jumlah harus sama)
//   PATCH /bank-reconciliation/statement/{id}/unmatch   lepas pencocokan atau batalkan abaikan
//   PATCH /bank-reconciliation/statement/{id}/ignore    tandai baris yang tidak perlu dicocokkan
//   GET   /bank-reconciliation/book-items               mutasi buku satu rekening, dengan status cocok

// 'general_journal' (retur tunai, jurnal manual) butuh migrasi 2026-12-27_bank_recon_journal_documents.sql untuk disimpan.
const STATEMENT_DOCUMENT_TYPES = ['finance_transaction', 'finance_payment', 'general_journal'];

function assertStatementBankAccount($conn, string $company_id, string $bank_account_id): void {
    $bank = dbOne($conn, "SELECT id FROM " . APP_SCHEMA . ".bank_account WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1",
        [$bank_account_id, $company_id]);
    if (!$bank) {
        throw new InvalidArgumentException('Bank account not found');
    }
}

function importBankStatementLines($conn, string $company_id, string $username, array $input): void {
    $bank_account_id = trim((string)($input['bank_account_id'] ?? ''));
    if ($bank_account_id === '') {
        jsonResponse(400, 'bank_account_id is required');
        return;
    }
    assertStatementBankAccount($conn, $company_id, $bank_account_id);

    $lines = is_array($input['lines'] ?? null) ? array_values($input['lines']) : [];
    if (count($lines) === 0 || count($lines) > 5000) {
        jsonResponse(400, 'lines harus berisi 1 sampai 5000 baris rekening koran');
        return;
    }
    $clean = [];
    foreach ($lines as $i => $line) {
        $n    = $i + 1;
        $date = (string)($line['date'] ?? '');
        $amt  = trim((string)($line['amount'] ?? ''));
        if (!isValidYmdDate($date)) { jsonResponse(400, "Baris $n: date harus YYYY-MM-DD"); return; }
        if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $amt) || bccomp($amt, '0', 2) === 0) {
            jsonResponse(400, "Baris $n: amount harus angka bertanda dan tidak boleh 0");
            return;
        }
        $clean[] = ['date' => $date, 'amount' => bcadd($amt, '0', 2), 'description' => substr((string)($line['description'] ?? ''), 0, 255)];
    }

    // Duplikat: baris dengan tanggal, jumlah, dan keterangan yang sama sudah ada di rekening ini.
    $dates    = array_column($clean, 'date');
    $existing = dbAll($conn, "SELECT line_date, amount, COALESCE(description, '') AS description FROM " . APP_SCHEMA . ".bank_statement_line
        WHERE company_id = ? AND bank_account_id = ? AND deleted_at IS NULL AND line_date BETWEEN ? AND ?",
        [$company_id, $bank_account_id, min($dates), max($dates)]);
    $seen = [];
    foreach ($existing as $e) {
        $seen[$e['line_date'] . '|' . bcadd((string)$e['amount'], '0', 2) . '|' . $e['description']] = true;
    }

    $now      = date('Y-m-d H:i:s');
    $inserted = 0;
    $skipped  = 0;
    txBegin($conn);
    try {
        foreach ($clean as $row) {
            $key = $row['date'] . '|' . $row['amount'] . '|' . $row['description'];
            if (isset($seen[$key])) { $skipped++; continue; }
            $seen[$key] = true;
            dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".bank_statement_line
                (id, company_id, bank_account_id, line_date, amount, description, match_status, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 'unmatched', ?, ?)",
                [generateUUID(), $company_id, $bank_account_id, $row['date'], $row['amount'], $row['description'] ?: null, $username, $now]);
            $inserted++;
        }
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    jsonResponse(201, 'Bank statement lines imported', ['inserted' => $inserted, 'skipped_duplicates' => $skipped]);
}

function listBankStatementLines($conn, string $company_id, array $params): void {
    $bank_account_id = trim((string)($params['bank_account_id'] ?? ''));
    $date_from       = (string)($params['date_from'] ?? '');
    $date_to         = (string)($params['date_to'] ?? '');
    if ($bank_account_id === '' || !isValidYmdDate($date_from) || !isValidYmdDate($date_to) || $date_from > $date_to) {
        jsonResponse(400, 'bank_account_id, date_from, dan date_to (YYYY-MM-DD) wajib diisi');
        return;
    }
    $status = trim((string)($params['status'] ?? ''));
    $sql    = "SELECT id, line_date AS date, amount, description, match_status, matched_document_type, matched_document_id, matched_at
        FROM " . APP_SCHEMA . ".bank_statement_line
        WHERE company_id = ? AND bank_account_id = ? AND line_date BETWEEN ? AND ? AND deleted_at IS NULL";
    $bind   = [$company_id, $bank_account_id, $date_from, $date_to];
    if (in_array($status, ['unmatched', 'matched', 'ignored'], true)) {
        $sql    .= ' AND match_status = ?';
        $bind[]  = $status;
    }
    $rows   = dbAll($conn, $sql . ' ORDER BY line_date ASC, created_at ASC', $bind);
    $counts = ['unmatched' => 0, 'matched' => 0, 'ignored' => 0];
    foreach ($rows as $r) { $counts[$r['match_status']]++; }
    jsonResponse(200, 'Bank statement lines found', ['data' => $rows, 'counts' => $counts]);
}

// Mutasi kas satu pembayaran: penerimaan = paid − biaya bank, pengeluaran = −(paid + biaya bank).
function financePaymentBookAmount(array $row): string {
    $paid = bcadd((string)$row['paid_amount'], '0', 2);
    $fee  = bcadd((string)($row['bank_fee_amount'] ?? '0'), '0', 2);
    return !empty($row['customer_id'])
        ? bcsub($paid, $fee, 2)
        : bcmul(bcadd($paid, $fee, 2), '-1', 2);
}

// Tanggal dan jumlah bertanda satu dokumen dari sisi rekening yang diberikan. Null kalau dokumen tidak menyentuh rekening itu.
function bookAmountForDocument($conn, string $company_id, string $bank_account_id, string $document_type, string $document_id): ?array {
    if ($document_type === 'finance_transaction') {
        $row = dbOne($conn, "SELECT ft.transaction_date AS date, ft.bank_account_id, ft.transfer_to_bank_account_id, ft.amount, fc.category_type
            FROM " . APP_SCHEMA . ".finance_transaction ft
            LEFT JOIN " . APP_SCHEMA . ".finance_category fc ON fc.id = ft.finance_category_id
            WHERE ft.id = ? AND ft.company_id = ? AND ft.transaction_status = 'posted' AND ft.deleted_at IS NULL LIMIT 1",
            [$document_id, $company_id]);
        if (!$row) return null;
        $date = substr((string)$row['date'], 0, 10);
        if ($row['transfer_to_bank_account_id'] === $bank_account_id) {
            return ['date' => $date, 'amount' => bcadd((string)$row['amount'], '0', 2)];
        }
        if ($row['bank_account_id'] !== $bank_account_id) return null;
        $sign = $row['category_type'] === 'debit' ? '1' : '-1';
        return ['date' => $date, 'amount' => bcmul(bcadd((string)$row['amount'], '0', 2), $sign, 2)];
    }
    if ($document_type === 'general_journal') {
        $row = fetchBankJournalRows($conn, $company_id, $bank_account_id, null, null, $document_id)[0] ?? null;
        return $row ? ['date' => substr((string)$row['date'], 0, 10), 'amount' => bcadd((string)$row['amount'], '0', 2)] : null;
    }
    $row = dbOne($conn, "SELECT fp.payment_date AS date, fp.bank_account_id, fp.customer_id, fp.paid_amount, fp.bank_fee_amount
        FROM " . APP_SCHEMA . ".finance_payment fp
        WHERE fp.id = ? AND fp.company_id = ? AND fp.transaction_status = 'posted' AND fp.deleted_at IS NULL LIMIT 1",
        [$document_id, $company_id]);
    if (!$row || $row['bank_account_id'] !== $bank_account_id) return null;
    return ['date' => substr((string)$row['date'], 0, 10), 'amount' => financePaymentBookAmount($row)];
}

function matchBankStatementLine($conn, string $company_id, string $line_id, array $input, string $username): void {
    $line = dbOne($conn, "SELECT id, bank_account_id, line_date, amount, match_status FROM " . APP_SCHEMA . ".bank_statement_line
        WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$line_id, $company_id]);
    if (!$line) { jsonResponse(404, 'Statement line not found'); return; }
    if ($line['match_status'] === 'matched') { jsonResponse(409, 'Baris ini sudah dicocokkan. Lepas pencocokan dulu.'); return; }
    if ($line['match_status'] === 'ignored') { jsonResponse(409, 'Baris ini diabaikan. Batalkan abaikan dulu.'); return; }

    // Bentuk lama: satu dokumen (document_type, document_id). Bentuk baru: documents[] (pecahan).
    $raw_docs = is_array($input['documents'] ?? null) ? $input['documents'] : [];
    if (count($raw_docs) === 0 && isset($input['document_id'])) {
        $raw_docs = [['document_type' => $input['document_type'] ?? '', 'document_id' => $input['document_id']]];
    }
    $tolerance = $input['tolerance_days'] ?? 0;
    if (!is_int($tolerance) && !(is_string($tolerance) && ctype_digit($tolerance))) {
        jsonResponse(400, 'tolerance_days harus bilangan bulat');
        return;
    }
    $tolerance = (int)$tolerance;

    $docs = [];
    foreach ($raw_docs as $raw) {
        $document_type = trim((string)($raw['document_type'] ?? ''));
        $document_id   = trim((string)($raw['document_id'] ?? ''));
        if (!in_array($document_type, STATEMENT_DOCUMENT_TYPES, true) || $document_id === '') {
            jsonResponse(400, 'document_type (finance_transaction|finance_payment|general_journal) dan document_id wajib diisi untuk setiap dokumen');
            return;
        }
        $book = bookAmountForDocument($conn, $company_id, $line['bank_account_id'], $document_type, $document_id);
        if ($book === null) {
            jsonResponse(422, 'Dokumen tidak ditemukan, belum posted, atau tidak menyentuh rekening ini');
            return;
        }
        $docs[] = ['document_type' => $document_type, 'document_id' => $document_id, 'date' => $book['date'], 'amount' => $book['amount']];
    }

    $problem = bankMatchProblem(substr((string)$line['line_date'], 0, 10), (string)$line['amount'], $tolerance, $docs);
    if ($problem !== null) {
        jsonResponse($problem['code'], $problem['message']);
        return;
    }
    foreach ($docs as $doc) {
        $taken = dbOne($conn, "SELECT statement_line_id FROM " . APP_SCHEMA . ".bank_statement_match
            WHERE company_id = ? AND bank_account_id = ? AND document_type = ? AND document_id = ? AND statement_line_id <> ? LIMIT 1",
            [$company_id, $line['bank_account_id'], $doc['document_type'], $doc['document_id'], $line_id]);
        if ($taken) { jsonResponse(409, 'Dokumen ini sudah dicocokkan ke baris rekening koran lain'); return; }
    }

    $now = date('Y-m-d H:i:s');
    txBegin($conn);
    try {
        foreach ($docs as $doc) {
            dbExec($conn, "INSERT INTO " . APP_SCHEMA . ".bank_statement_match
                (id, company_id, statement_line_id, bank_account_id, document_type, document_id, book_date, book_amount, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [generateUUID(), $company_id, $line_id, $line['bank_account_id'], $doc['document_type'], $doc['document_id'], $doc['date'], $doc['amount'], $username, $now]);
        }
        dbExec($conn, "UPDATE " . APP_SCHEMA . ".bank_statement_line
            SET match_status = 'matched', matched_document_type = ?, matched_document_id = ?, matched_by = ?, matched_at = ?, updated_at = ?
            WHERE id = ? AND company_id = ?",
            [$docs[0]['document_type'], $docs[0]['document_id'], $username, $now, $now, $line_id, $company_id]);
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        // uq_bsm_document: dokumen yang sama dicocokkan bersamaan oleh permintaan lain.
        if (str_contains($e->getMessage(), 'Duplicate entry')) {
            jsonResponse(409, 'Dokumen ini sudah dicocokkan ke baris rekening koran lain');
            return;
        }
        // Kolom ENUM document_type belum mengenal general_journal.
        if (str_contains($e->getMessage(), 'Data truncated')) {
            jsonResponse(409, 'Retur dan jurnal manual belum bisa dicocokkan. Jalankan migrasi 2026-12-27_bank_recon_journal_documents.sql dulu');
            return;
        }
        throw $e;
    }
    insertAuditLog($conn, $company_id, 'bank_statement_line', $line_id, 'matched', $username, count($docs) . ' dokumen');
    jsonResponse(200, 'Statement line matched', ['match_status' => 'matched', 'documents' => count($docs)]);
}

// Lepas pencocokan: hapus semua dokumen yang terhubung (matched → unmatched), atau batalkan abaikan (ignored → unmatched).
function unmatchBankStatementLine($conn, string $company_id, string $line_id, string $username): void {
    $line = dbOne($conn, "SELECT match_status FROM " . APP_SCHEMA . ".bank_statement_line WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$line_id, $company_id]);
    if (!$line) { jsonResponse(404, 'Statement line not found'); return; }
    if ($line['match_status'] === 'unmatched') { jsonResponse(409, 'Baris ini belum dicocokkan'); return; }
    $now = date('Y-m-d H:i:s');
    txBegin($conn);
    try {
        dbExec($conn, "DELETE FROM " . APP_SCHEMA . ".bank_statement_match WHERE statement_line_id = ? AND company_id = ?", [$line_id, $company_id]);
        dbExec($conn, "UPDATE " . APP_SCHEMA . ".bank_statement_line
            SET match_status = 'unmatched', matched_document_type = NULL, matched_document_id = NULL, matched_by = NULL, matched_at = NULL, updated_at = ?
            WHERE id = ? AND company_id = ?", [$now, $line_id, $company_id]);
        txCommit($conn);
    } catch (Throwable $e) {
        txRollback($conn);
        throw $e;
    }
    insertAuditLog($conn, $company_id, 'bank_statement_line', $line_id, 'unmatched', $username);
    jsonResponse(200, 'Statement line unmatched', ['match_status' => 'unmatched']);
}

function ignoreBankStatementLine($conn, string $company_id, string $line_id, string $username): void {
    $line = dbOne($conn, "SELECT match_status FROM " . APP_SCHEMA . ".bank_statement_line WHERE id = ? AND company_id = ? AND deleted_at IS NULL LIMIT 1", [$line_id, $company_id]);
    if (!$line) { jsonResponse(404, 'Statement line not found'); return; }
    if ($line['match_status'] !== 'unmatched') { jsonResponse(409, 'Hanya baris yang belum dicocokkan yang bisa diabaikan'); return; }
    $now = date('Y-m-d H:i:s');
    dbExec($conn, "UPDATE " . APP_SCHEMA . ".bank_statement_line SET match_status = 'ignored', updated_at = ? WHERE id = ? AND company_id = ?",
        [$now, $line_id, $company_id]);
    insertAuditLog($conn, $company_id, 'bank_statement_line', $line_id, 'ignored', $username);
    jsonResponse(200, 'Statement line ignored', ['match_status' => 'ignored']);
}

// Mutasi buku satu rekening, dengan tanda sudah cocok atau belum. Dipakai layar rekonsiliasi.
function listBankBookItems($conn, string $company_id, array $params): void {
    $bank_account_id = trim((string)($params['bank_account_id'] ?? ''));
    $date_from       = (string)($params['date_from'] ?? '');
    $date_to         = (string)($params['date_to'] ?? '');
    if ($bank_account_id === '' || !isValidYmdDate($date_from) || !isValidYmdDate($date_to) || $date_from > $date_to) {
        jsonResponse(400, 'bank_account_id, date_from, dan date_to (YYYY-MM-DD) wajib diisi');
        return;
    }
    assertStatementBankAccount($conn, $company_id, $bank_account_id);
    $book = fetchBankBookRows($conn, $company_id, $bank_account_id, $date_from, $date_to);

    // Dokumen yang sudah terhubung ke baris rekening koran (termasuk pecahan).
    $matched_keys = [];
    foreach (dbAll($conn, "SELECT m.document_type, m.document_id FROM " . APP_SCHEMA . ".bank_statement_match m
        JOIN " . APP_SCHEMA . ".bank_statement_line l ON l.id = m.statement_line_id AND l.deleted_at IS NULL
        WHERE m.company_id = ? AND l.bank_account_id = ?", [$company_id, $bank_account_id]) as $m) {
        $matched_keys[$m['document_type'] . '|' . $m['document_id']] = true;
    }
    foreach ($book as &$row) {
        $type                 = match ($row['source']) {
            'payment'                => 'finance_payment',
            'voucher', 'transfer_in' => 'finance_transaction',
            default                  => 'general_journal',
        };
        $row['document_type'] = $type;
        $row['matched']       = isset($matched_keys[$type . '|' . $row['id']]);
    }
    unset($row);
    jsonResponse(200, 'Book items found', ['data' => $book]);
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

$route_segment = route_action();   // '' (hitung), 'statement', atau 'book-items'
$route_id      = route_param(4);   // id baris rekening koran
$route_sub     = route_param(5);   // match | unmatch | ignore

try {
    $conn       = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username   = mysqli_real_escape_string($conn, (string)currentActorId($authUser));

    if ($route_segment !== '' && in_array($method, ['POST', 'PATCH'], true)) {
        requireModuleWrite($conn, $app_role_id, 'finance_transaction', $method);
    }
    if (!userHasPermission($conn, $app_role_id, 'finance_transaction.view')) {
        jsonResponse(403, 'You do not have permission to view finance transactions');
        return;
    }

    $input = in_array($method, ['POST', 'PUT', 'PATCH'], true)
        ? (json_decode(file_get_contents('php://input'), true) ?? [])
        : [];
    if (!is_array($input)) $input = [];

    if ($route_segment === '') {
        if ($method !== 'POST') { methodNotAllowed(['POST']); }
        reconcileBankStatement($conn, $company_id, $input);
    } elseif ($route_segment === 'statement' && $route_id === '') {
        if ($method === 'POST')     { importBankStatementLines($conn, $company_id, $username, $input); }
        elseif ($method === 'GET')  { listBankStatementLines($conn, $company_id, $_GET); }
        else                        { methodNotAllowed(['GET', 'POST']); }
    } elseif ($route_segment === 'statement') {
        if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
        switch ($route_sub) {
            case 'match':   matchBankStatementLine($conn, $company_id, $route_id, $input, $username); break;
            case 'unmatch': unmatchBankStatementLine($conn, $company_id, $route_id, $username); break;
            case 'ignore':  ignoreBankStatementLine($conn, $company_id, $route_id, $username); break;
            default:        jsonResponse(404, 'Route not found');
        }
    } elseif ($route_segment === 'book-items') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        listBankBookItems($conn, $company_id, $_GET);
    } else {
        jsonResponse(404, 'Route not found');
    }
} catch (InvalidArgumentException $e) {
    jsonResponse(400, $e->getMessage());
} catch (Exception $e) {
    handleModuleException($e);
}
