<?php
// Guard status dokumen untuk setiap mutasi (BE-TRX-04) dan approve/reject yang atomik (BE-TRX-05).
//
// withDocumentLock() membuka transaksi, mengunci baris dokumen dengan SELECT ... FOR UPDATE,
// memeriksa status saat ini, lalu menjalankan $mutate. Dua request paralel ke dokumen yang sama
// antre di lock; request kedua membaca status hasil request pertama dan ditolak dengan 409.
//
// Aturan status yang dipakai di seluruh modul:
//   Dokumen purchase/sales (status_id -> status_name): Draft -> Approved | Rejected; Rejected -> Draft (revise).
//     - update, item CRUD, approve, reject : hanya Draft
//     - delete                             : Draft atau Rejected (Approved tidak boleh dihapus)
//   Finance transaction / payment (transaction_status): draft -> posted via dual approval.
//     - update / detail CRUD               : draft atau partially_approved (approval direset ke draft)
//     - delete                             : draft atau rejected
//   Dokumen posted/Approved hanya boleh dikoreksi lewat mekanisme void/reversal (BE-TRX-21).

require_once __DIR__ . '/general_journal.php';   // txBegin / txCommit / txRollback
require_once __DIR__ . '/document_links.php';    // BusinessRuleException (BE-TRX-16)
// jsonResponse() dimuat oleh general.php; modul pemanggil sudah memuatnya.

/**
 * Jalankan mutasi pada dokumen dengan kunci baris dan pemeriksaan status.
 *
 * @param string      $table        Nama tabel lengkap, mis. APP_SCHEMA . '.purchase_invoice'.
 * @param string|null $status_table Tabel status lookup (kolom status_id -> status_name). Null bila
 *                                  status tersimpan langsung di kolom transaction_status.
 * @param string[]    $allowed      Status yang boleh dimutasi.
 * @param string      $doc_label    Nama dokumen untuk pesan, mis. 'Purchase invoice'.
 * @param string      $action       Kata kerja untuk pesan, mis. 'update', 'delete', 'approve'.
 * @param callable    $mutate       fn(string $status): array. Mengembalikan:
 *                                    code     int (>= 400 membatalkan transaksi)
 *                                    message  string
 *                                    data     mixed (opsional)
 *                                    after_commit callable (opsional, dijalankan setelah commit,
 *                                                          mis. notifikasi)
 *                                  Boleh memakai txBegin/txCommit bersarang.
 */
function withDocumentLock($conn, string $table, ?string $status_table, string $id, string $company_id, array $allowed, string $doc_label, string $action, callable $mutate, ?string $actor = null): void {
    $id_sql  = mysqli_real_escape_string($conn, $id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);

    // BE-TRX-24: $allowed holds logical labels ('Draft', 'Approved', ...) for status tables. They are
    // compared with the stable status_code, so renaming a label in master data does not break approval.
    if ($status_table !== null) {
        // R2-BE-57: FOR UPDATE OF d hanya mengunci baris dokumen. Tanpa OF, baris status (global untuk
        // semua tenant) ikut terkunci dan approval satu perusahaan menunggu perusahaan lain.
        $select = "SELECT st.status_code AS status, d.created_by AS created_by, d.updated_by AS updated_by
                   FROM $table d
                   LEFT JOIN $status_table st ON st.id = d.status_id
                   WHERE d.id = '$id_sql' AND d.company_id = '$cid_sql' AND d.deleted_at IS NULL
                   LIMIT 1 FOR UPDATE OF d";
    } else {
        $select = "SELECT d.transaction_status AS status, d.created_by AS created_by, d.updated_by AS updated_by
                   FROM $table d
                   WHERE d.id = '$id_sql' AND d.company_id = '$cid_sql' AND d.deleted_at IS NULL
                   LIMIT 1 FOR UPDATE OF d";
    }

    txBegin($conn);
    try {
        $res = mysqli_query($conn, $select);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        if (!$row) {
            txRollback($conn);
            jsonResponse(404, "$doc_label not found");
            return;
        }

        $status = (string)($row['status'] ?? '');
        $allowed_values = $status_table !== null ? array_map('documentStatusCode', $allowed) : $allowed;
        if (!in_array($status, $allowed_values, true)) {
            txRollback($conn);
            $current = $status === '' ? 'unknown' : $status;
            jsonResponse(409, "$doc_label is $current; cannot $action (allowed: " . implode(', ', $allowed) . ')');
            return;
        }

        // BE-TRX-24: maker-checker. The creator of a document cannot approve it. $actor is passed only
        // by approve callers, so reject and other mutations are unaffected.
        if ($action === 'approve' && $actor !== null && SOD_MAKER_CHECKER_ENABLED
            && ($row['created_by'] ?? null) === $actor) {
            txRollback($conn);
            jsonResponse(403, "Maker cannot approve their own $doc_label");
            return;
        }
        // R2-BE-27: orang yang terakhir mengubah isi dokumen (termasuk lewat revisi) juga tidak boleh menyetujui.
        // updated_by ditulis setiap perubahan status dan isi, jadi nilainya adalah perevisi terakhir.
        if ($action === 'approve' && $actor !== null && SOD_MAKER_CHECKER_ENABLED
            && ($row['updated_by'] ?? null) !== null && $row['updated_by'] === $actor) {
            txRollback($conn);
            jsonResponse(403, "Cannot approve a $doc_label that you last edited or revised");
            return;
        }

        $result = $mutate($status);
        $code   = (int)($result['code'] ?? 200);
        if ($code >= 400) {
            txRollback($conn);
            jsonResponse($code, $result['message'] ?? 'Request failed', $result['data'] ?? []);
            return;
        }

        txCommit($conn);
    } catch (BusinessRuleException $e) {
        // Aturan bisnis (induk belum Approved, qty melebihi PO, dst.): balas dengan kode aslinya (BE-TRX-16).
        txRollback($conn);
        jsonResponse($e->getCode() ?: 409, $e->getMessage());
        return;
    } catch (InternalResponseSignal $e) {
        throw $e; // BE-NTF-03: respons internal, bukan error
    } catch (Throwable $e) {
        // BE-TRX-28: samakan dengan modul create (safeErrorResponse). Detail hanya tampil di APP_ENV=development.
        txRollback($conn);
        jsonResponse(500, "Failed to $action $doc_label", safeErrorResponse($e));
        return;
    }

    // Dokumen sudah ter-commit di titik ini. Kegagalan efek samping (notifikasi) tidak boleh
    // membalas 500 seolah approval gagal (BE-TRX-19).
    if (!empty($result['after_commit']) && is_callable($result['after_commit'])) {
        try {
            $result['after_commit']();
        } catch (Throwable $e) {
            error_log("withDocumentLock after_commit [$doc_label/$action]: " . $e->getMessage());
        }
    }

    jsonResponse($code, $result['message'] ?? 'OK', $result['data'] ?? []);
}

/**
 * Kembalikan status dokumen finance ke draft dan hapus semua tanda tangan approval.
 * Dipakai saat dokumen partially_approved berubah: tanda tangan lama tidak lagi berlaku
 * untuk nominal/isi yang baru. Wajib dipanggil di dalam withDocumentLock() / transaksi.
 */
function resetFinanceApprovalSignatures($conn, string $table, string $id, string $company_id, string $username, string $now, array $from_statuses = ['partially_approved']): void {
    $id_sql  = mysqli_real_escape_string($conn, $id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    $user_sql = mysqli_real_escape_string($conn, $username);
    $from_sql = implode(',', array_map(fn($s) => "'" . mysqli_real_escape_string($conn, $s) . "'", $from_statuses));
    mysqli_query($conn, "UPDATE $table
        SET transaction_status = 'draft',
            approved_by_owner_id = NULL, approved_by_owner_at = NULL,
            approved_by_treasury_id = NULL, approved_by_treasury_at = NULL,
            updated_by = '$user_sql', updated_at = '$now'
        WHERE id = '$id_sql' AND company_id = '$cid_sql' AND transaction_status IN ($from_sql)");
}

/**
 * BE-TRX-23: satu jalur untuk approve / reject / revise dokumen purchase dan sales.
 *
 * Bagian yang sama di setiap fungsi ada di sini: kunci baris (withDocumentLock), lookup id status
 * target, UPDATE status + cap approver (opsional), dan urutan hook. Yang berbeda per dokumen
 * (validasi, fetch data, jurnal, stok, body notifikasi) tetap di fungsi pemanggil sebagai hook.
 *
 * $cfg:
 *   table         'purchase_order' (tanpa schema)
 *   status_table  'purchase_status' | 'sales_status'
 *   status_word   'Purchase' | 'Sales'         (untuk pesan "status ... is not configured")
 *   label         'Purchase order'              (untuk pesan 409/404 dari withDocumentLock)
 *   action        'approve' | 'reject' | 'revise'
 *   allowed       status logis yang boleh di-mutasi, mis. ['Draft']
 *   target        status logis tujuan, mis. 'Approved'
 *   stamp         'approved' => set approved_by/approved_at; null => tidak ada cap
 *   success       pesan sukses
 *   pre           fn(array &$ctx): ?array   dijalankan sebelum UPDATE, di dalam lock. Boleh set
 *                                           $ctx['doc'] dan mengembalikan error (code >= 400) untuk membatalkan.
 *   post          fn(array $ctx): void      dijalankan setelah UPDATE, di dalam lock (jurnal, stok, audit).
 *   after         fn(array $ctx): void      dijalankan setelah commit (audit, token, notifikasi). Error-nya
 *                                           dicatat, tidak membalas 500 (BE-TRX-19).
 *
 * $ctx berisi: id, company_id, username, notes, id_sql, cid_sql, user_sql, now, status_id, doc.
 */
function transitionDocumentStatus($conn, array $cfg, string $id, string $company_id, string $username, ?string $notes): void {
    $table_sql  = APP_SCHEMA . '.' . $cfg['table'];
    $status_sql = APP_SCHEMA . '.' . $cfg['status_table'];

    withDocumentLock($conn, $table_sql, $status_sql, $id, $company_id, $cfg['allowed'], $cfg['label'], $cfg['action'],
        function ($status) use ($conn, $id, $company_id, $username, $notes, $cfg, $table_sql, $status_sql) {
            $ctx = [
                'id'         => $id,
                'company_id' => $company_id,
                'username'   => $username,
                'notes'      => $notes,
                'id_sql'     => mysqli_real_escape_string($conn, $id),
                'cid_sql'    => mysqli_real_escape_string($conn, $company_id),
                'user_sql'   => mysqli_real_escape_string($conn, $username),
                'now'        => date('Y-m-d H:i:s'),
                'status'     => $status,
                'status_id'  => null,
                'doc'        => [],
            ];

            $ctx['status_id'] = getDocumentStatusId($conn, $status_sql, $cfg['target']);
            if (!$ctx['status_id']) {
                return ['code' => 500, 'message' => "{$cfg['status_word']} status \"{$cfg['target']}\" is not configured"];
            }

            if (!empty($cfg['pre'])) {
                $error = ($cfg['pre'])($ctx);
                if (is_array($error)) {
                    return $error;
                }
            }

            $set = ["status_id = '{$ctx['status_id']}'"];
            if (!empty($cfg['stamp'])) {
                $set[] = "{$cfg['stamp']}_by = '{$ctx['user_sql']}'";
                $set[] = "{$cfg['stamp']}_at = '{$ctx['now']}'";
            }
            $set[] = "updated_by = '{$ctx['user_sql']}'";
            $set[] = "updated_at = '{$ctx['now']}'";

            if (!mysqli_query($conn, "UPDATE $table_sql SET " . implode(', ', $set)
                    . " WHERE id = '{$ctx['id_sql']}' AND company_id = '{$ctx['cid_sql']}'")) {
                throw new Exception(mysqli_error($conn));
            }

            if (!empty($cfg['post'])) {
                ($cfg['post'])($ctx);
            }

            $after = $cfg['after'] ?? null;
            return [
                'code'    => 200,
                'message' => $cfg['success'],
                'data'    => $ctx['response_data'] ?? [], // FE-24: data tambahan respons (mis. skipped_products)
                'after_commit' => $after ? function () use ($after, $ctx) { $after($ctx); } : null,
            ];
        }, $cfg['action'] === 'approve' ? $username : null); // maker-checker (BE-TRX-24) hanya untuk approve
}
