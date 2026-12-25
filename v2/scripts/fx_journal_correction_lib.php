<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * Shared logic for the P0-1 FX journal correction (dry-run + actual apply).
 * Kept in one place so the script that WRITES to prod computes the exact same
 * corrected amounts as the dry-run report that was reviewed before applying.
 */

require_once __DIR__ . '/../connection/db.php';

// A kurs/exchange_rate below this is almost certainly not a real IDR rate — it's
// either "not filled in" (0, meaning the invoice/payment really is in IDR) or a
// value mangled by the DetailPurchaseInvoice.js revise-kurs bug fixed alongside
// this script (typing "16.000" got parsed as 16 instead of 16000 by parseFloat).
const PLAUSIBLE_KURS_FLOOR = 100;

/**
 * Kurs yang dikonfirmasi klien (BE-CORE-20: data keuangan klien TIDAK disimpan di repo).
 * Dibaca dari file JSON di luar repo: env FX_CONFIRMED_KURS_FILE, atau default
 * ~/aluria-data/fx/confirmed_kurs_2026-12-02.json. Format:
 *   {"rates": {"<general_journal.id>": {"rate": 16397, "ref": "<no invoice / no jurnal>"}}}
 * Kalau file tidak ada, tidak ada kurs yang dikoreksi otomatis: baris yang butuh review
 * tetap di-skip (fail closed).
 * Keyed by general_journal.id. Journal yang ada di sini dianggap confirmed, bukan needs_review.
 */
function fxConfirmedKurs(): array {
    static $map = null;
    if ($map !== null) return $map;

    $map  = [];
    $path = getenv('FX_CONFIRMED_KURS_FILE') ?: (getenv('HOME') . '/aluria-data/fx/confirmed_kurs_2026-12-02.json');
    if (!is_file($path)) {
        fwrite(STDERR, "INFO: file kurs terkonfirmasi tidak ada di $path — tidak ada kurs yang dikoreksi otomatis.\n");
        return $map;
    }

    $data = json_decode((string)file_get_contents($path), true);
    if (!is_array($data) || !isset($data['rates']) || !is_array($data['rates'])) {
        fwrite(STDERR, "ERROR: format file kurs terkonfirmasi tidak valid: $path\n");
        exit(1);
    }
    foreach ($data['rates'] as $journal_id => $entry) {
        if (isset($entry['rate'])) $map[$journal_id] = (float)$entry['rate'];
    }
    return $map;
}

/**
 * Koneksi untuk script FX (BE-CORE-20). Memakai getConn() + APP_SCHEMA, jadi tidak ada
 * host atau schema hardcoded. Host default = DB_HOST dari .env yang sedang dipakai.
 * --host=<ip> override host itu secara eksplisit, dan target selalu dicetak.
 * Catatan: APP_ENV=production memaksa getConn() ke 127.0.0.1, jadi --host diabaikan di sana.
 */
function fxConnect(?string $host_override = null): mysqli {
    if ($host_override !== null && $host_override !== '') {
        if (APP_ENV === 'production') {
            fwrite(STDERR, "WARNING: --host diabaikan karena APP_ENV=production (getConn memakai 127.0.0.1).\n");
        }
        $_ENV['DB_HOST'] = $host_override;
    }
    $conn = getConn();
    if (!$conn->select_db(APP_SCHEMA)) {
        fwrite(STDERR, "Gagal memilih schema '" . APP_SCHEMA . "': {$conn->error}\n");
        exit(1);
    }
    return $conn;
}

/** Label target yang dipakai untuk cetakan dan konfirmasi, contoh: "<host>/<schema>". */
function fxTargetLabel(mysqli $conn): string {
    $host = explode(' ', (string)$conn->host_info)[0];
    return $host . '/' . APP_SCHEMA;
}

/**
 * Konfirmasi interaktif sebelum menulis ke DB. Pengguna harus mengetik persis label target.
 * Menolak kalau stdin bukan terminal, supaya tidak bisa lolos lewat pipeline.
 */
function fxConfirmTarget(mysqli $conn): void {
    $label = fxTargetLabel($conn);
    if (!stream_isatty(STDIN)) {
        fwrite(STDERR, "Ditolak: --execute butuh konfirmasi interaktif di terminal. Target: $label\n");
        exit(1);
    }
    fwrite(STDOUT, "\nAkan MENULIS ke target: $label\nKetik persis '$label' untuk lanjut: ");
    $answer = trim((string)fgets(STDIN));
    if ($answer !== $label) {
        fwrite(STDERR, "Dibatalkan: input tidak cocok dengan target.\n");
        exit(1);
    }
}

function effectiveRate(float $raw, ?string $journal_id = null): array {
    $confirmed_kurs = fxConfirmedKurs();
    if ($journal_id !== null && isset($confirmed_kurs[$journal_id])) {
        return [$confirmed_kurs[$journal_id], false, true]; // confirmed by client
    }
    if ($raw <= 0) return [1.0, false, false];              // not filled -> treated as IDR, not valas
    if ($raw < PLAUSIBLE_KURS_FLOOR) return [$raw, true, false]; // suspiciously small -> needs manual review
    return [$raw, false, false];
}

function moneyFmt($n): string {
    return number_format((float)$n, 2, '.', ',');
}

/**
 * Finds every General Journal entry (purchase_invoice recognition + finance_payment
 * settlement) posted at face value instead of converted by kurs/exchange_rate, and
 * returns one row per mismatched journal with the correct amount and the diff.
 * Read-only (SELECT only). Does not write anything.
 */
function computeFxMismatchRows(mysqli $conn, ?string $company_id = null): array {
    $rows = [];

    $company_filter = $company_id ? "AND pi.company_id = '" . $conn->real_escape_string($company_id) . "'" : '';
    $result = $conn->query("
        SELECT pi.id, pi.invoice_display_number, pi.kurs, gj.id AS journal_id, po.po_display_number, cur.currency_name AS currency_code,
               (SELECT SUM(pii.total) FROM purchase_invoice_item pii WHERE pii.purchase_invoice_id = pi.id AND pii.deleted_at IS NULL) AS total_fc,
               (SELECT ABS(gjd.amount) FROM general_journal_detail gjd WHERE gjd.general_journal_id = gj.id LIMIT 1) AS posted_amount
        FROM purchase_invoice pi
        JOIN general_journal gj ON gj.source_module = 'purchase_invoice' AND gj.source_document_id = pi.id AND gj.deleted_at IS NULL
        LEFT JOIN purchase_order po ON po.id = pi.purchase_order_id
        LEFT JOIN currency cur ON cur.id = po.currency_id
        WHERE pi.deleted_at IS NULL $company_filter
        ORDER BY pi.company_id, pi.created_at
    ");
    while ($r = $result->fetch_assoc()) {
        $total_fc = (float)($r['total_fc'] ?? 0);
        if ($total_fc <= 0) continue;
        [$rate, $needs_review, $confirmed] = effectiveRate((float)$r['kurs'], $r['journal_id']);
        $corrected = round($total_fc * $rate, 2);
        $posted    = (float)$r['posted_amount'];
        $diff      = round($corrected - $posted, 2);
        if (abs($diff) < 0.01) continue; // already correct (kurs is 1/unused, or already fixed)

        $rows[] = [
            'keterangan'    => 'Pengakuan Hutang (invoice pembelian disetujui)',
            'source_module' => 'purchase_invoice',
            'no_invoice'    => $r['invoice_display_number'],
            'no_po'         => $r['po_display_number'] ?? '-',
            'mata_uang'     => $r['currency_code'] ?? 'IDR',
            'journal_id'    => $r['journal_id'],
            'raw_kurs'      => $r['kurs'],
            'used_rate'     => $rate,
            'face_value'    => $total_fc,
            'posted_idr'    => $posted,
            'corrected_idr' => $corrected,
            'diff_idr'      => $diff,
            'needs_review'  => $needs_review ? 'YA - kurs terlihat salah ketik (kurang nol), konfirmasi kurs asli dulu' : ($confirmed ? 'Dikonfirmasi klien 2026-12-02' : ''),
        ];
    }

    $company_filter = $company_id ? "AND fp.company_id = '" . $conn->real_escape_string($company_id) . "'" : '';
    $result = $conn->query("
        SELECT fp.id, fp.invoice_number, fp.paid_amount, fp.exchange_rate, gj.id AS journal_id, po.po_display_number, cur.currency_name AS currency_code,
               (SELECT ABS(gjd.amount) FROM general_journal_detail gjd WHERE gjd.general_journal_id = gj.id LIMIT 1) AS posted_amount
        FROM finance_payment fp
        JOIN general_journal gj ON gj.source_module = 'finance_payment' AND gj.source_document_id = fp.id AND gj.deleted_at IS NULL
        -- BE-08: faktur dicocokkan per supplier (nomor faktur pembelian bisa kembar antar supplier). Satu baris per pembayaran.
        LEFT JOIN purchase_invoice pi ON pi.id = (
            SELECT px.id FROM purchase_invoice px
            WHERE px.company_id = fp.company_id AND px.supplier_id = fp.supplier_id
              AND px.invoice_display_number = fp.invoice_number AND px.deleted_at IS NULL
            ORDER BY px.created_at ASC LIMIT 1)
        LEFT JOIN purchase_order po ON po.id = pi.purchase_order_id
        LEFT JOIN currency cur ON cur.id = po.currency_id
        WHERE fp.deleted_at IS NULL $company_filter
        ORDER BY fp.company_id, fp.payment_date
    ");
    while ($r = $result->fetch_assoc()) {
        $paid_fc = (float)$r['paid_amount'];
        if ($paid_fc <= 0) continue;
        [$rate, $needs_review, $confirmed] = effectiveRate((float)($r['exchange_rate'] ?? 0), $r['journal_id']);
        $corrected = round($paid_fc * $rate, 2);
        $posted    = (float)($r['posted_amount'] ?? 0);
        $diff      = round($corrected - $posted, 2);
        if (abs($diff) < 0.01) continue;

        $rows[] = [
            'keterangan'    => 'Pembayaran ke Supplier',
            'source_module' => 'finance_payment',
            'no_invoice'    => $r['invoice_number'],
            'no_po'         => $r['po_display_number'] ?? '-',
            'mata_uang'     => $r['currency_code'] ?? 'IDR',
            'journal_id'    => $r['journal_id'],
            'raw_kurs'      => $r['exchange_rate'],
            'used_rate'     => $rate,
            'face_value'    => $paid_fc,
            'posted_idr'    => $posted,
            'corrected_idr' => $corrected,
            'diff_idr'      => $diff,
            'needs_review'  => $needs_review ? 'YA - kurs terlihat salah ketik (kurang nol), konfirmasi kurs asli dulu' : ($confirmed ? 'Dikonfirmasi klien 2026-12-02' : ''),
        ];
    }

    return $rows;
}
