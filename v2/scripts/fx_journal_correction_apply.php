<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * F0-2 apply: corrects the General Journal entries found by
 * fx_journal_correction_dryrun.php (purchase_invoice recognition +
 * finance_payment settlement postings that skipped the kurs/exchange_rate
 * conversion — P0-1).
 *
 * For each affected journal, every one of its general_journal_detail lines is
 * rescaled by (corrected_idr / posted_idr). Both lines of a 2-line double-entry
 * journal get the same scale factor, so the entry stays balanced — no new
 * account is needed for this step; it only fixes each journal's own amount at
 * its own (now-confirmed) kurs. It does NOT reconcile a leftover Hutang Usaha
 * balance where an invoice's recognition kurs differs from its payment's
 * exchange_rate — that residual (realized FX gain/loss) is a separate, smaller
 * follow-up tracked in v55_fx_journal_correction_applied.md and is intentionally
 * out of scope here.
 *
 * Rows still flagged needs_review by fx_journal_correction_lib.php are skipped
 * no matter what — this script never guesses a kurs.
 *
 * Writes a timestamped backup table in APP_SCHEMA with every detail row's amount
 * before this script touches it, and one audit_log entry, before running the
 * UPDATEs inside a single transaction.
 *
 * Target DB = DB_HOST + APP_SCHEMA dari .env (BE-CORE-20). Tidak ada host atau schema
 * hardcoded. --host=<db_host> override DB_HOST untuk satu run. --execute meminta
 * konfirmasi interaktif: ketik persis label target yang dicetak (host/schema).
 *
 * Usage:
 *   php v2/scripts/fx_journal_correction_apply.php                          (preview only, no writes)
 *   php v2/scripts/fx_journal_correction_apply.php --host=<db_host> --execute  (writes after confirmation)
 */

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/fx_journal_correction_lib.php';

$opts    = getopt('', ['execute', 'company:', 'host:']);
$execute = isset($opts['execute']);
$company_id = $opts['company'] ?? null;

$conn = fxConnect($opts['host'] ?? null);
$conn->set_charset('utf8mb4');
$schema = APP_SCHEMA;
if (!preg_match('/^[A-Za-z0-9_]+$/', $schema)) {
    fwrite(STDERR, "APP_SCHEMA tidak valid: $schema\n");
    exit(1);
}
echo "Target DB: " . fxTargetLabel($conn) . " (" . ($execute ? 'EXECUTE' : 'preview') . ")\n\n";

$rows = computeFxMismatchRows($conn, $company_id);
$toApply = array_values(array_filter($rows, fn($r) => !str_starts_with($r['needs_review'], 'YA')));
$skipped = array_filter($rows, fn($r) => str_starts_with($r['needs_review'], 'YA'));

echo "Journals to correct: " . count($toApply) . "\n";
echo "Skipped (still needs_review, never auto-corrected): " . count($skipped) . "\n";
foreach ($skipped as $s) {
    echo "  SKIP {$s['no_invoice']} (journal {$s['journal_id']}): {$s['needs_review']}\n";
}
echo "\n";

if (empty($toApply)) {
    echo "Nothing to do.\n";
    exit(0);
}

// Pull the actual detail lines for every affected journal, and compute the
// per-journal scale factor from the dry-run's posted vs. corrected amount.
$journal_ids = array_map(fn($r) => $r['journal_id'], $toApply);
$scale_by_journal = [];
foreach ($toApply as $r) {
    $scale_by_journal[$r['journal_id']] = (float)$r['posted_idr'] != 0.0
        ? (float)$r['corrected_idr'] / (float)$r['posted_idr']
        : 1.0;
}

$id_list = implode(',', array_map(fn($id) => "'" . $conn->real_escape_string($id) . "'", $journal_ids));
$detail_result = $conn->query("
    SELECT id, general_journal_id, account_code_id, amount
    FROM `{$schema}`.`general_journal_detail`
    WHERE general_journal_id IN ($id_list)
    ORDER BY general_journal_id
");
$details_by_journal = [];
while ($d = $detail_result->fetch_assoc()) {
    $details_by_journal[$d['general_journal_id']][] = $d;
}

// Sanity check: postGeneralJournalEntry() stores every line of a 2-line entry
// with the SAME sign and the SAME magnitude — not opposite signs. Recognition
// entries (Dr Expense / Cr Hutang) store both lines positive (both increase
// their own natural balance); payment settlement entries (Dr Hutang / Cr Bank
// paying down) store both lines negative (both decrease their own natural
// balance). Balance is enforced separately via account_type at posting time,
// not by the raw amounts summing to 0. So the invariant to check here is:
// every line has the same sign and the same absolute value (== posted_idr).
// Scaling every line by the same factor preserves that invariant.
$updates = []; // [detail_id => new_amount]
foreach ($toApply as $r) {
    $jid = $r['journal_id'];
    $lines = $details_by_journal[$jid] ?? [];
    if (count($lines) < 2) {
        echo "  WARNING: journal $jid ({$r['no_invoice']}) has " . count($lines) . " detail line(s), expected >= 2 — skipping\n";
        continue;
    }
    $magnitudes = array_map(fn($l) => round(abs((float)$l['amount']), 2), $lines);
    $signs      = array_map(fn($l) => (float)$l['amount'] < 0 ? -1 : 1, $lines);
    $expected   = round((float)$r['posted_idr'], 2);
    if (count(array_unique($magnitudes)) > 1 || count(array_unique($signs)) > 1 || $magnitudes[0] !== $expected) {
        echo "  WARNING: journal $jid ({$r['no_invoice']}) lines aren't a uniform magnitude/sign pair matching posted_idr ("
            . json_encode($lines) . ") — skipping, needs manual handling\n";
        continue;
    }
    $scale = $scale_by_journal[$jid];
    foreach ($lines as $l) {
        $updates[$l['id']] = round((float)$l['amount'] * $scale, 2);
    }
}

echo "Detail lines to update: " . count($updates) . "\n\n";

if (!$execute) {
    echo "PREVIEW ONLY — no writes made. Re-run with --execute to apply.\n";
    exit(0);
}

// Konfirmasi target sebelum transaksi tulis (BE-CORE-20).
fxConfirmTarget($conn);

// ── Backup, then apply, inside one transaction ────────────────────────────────
$backup_table = 'fx_journal_correction_backup_' . date('Ymd_His');
$conn->begin_transaction();
try {
    $conn->query("
        CREATE TABLE `{$schema}`.`$backup_table` AS
        SELECT gjd.id, gjd.general_journal_id, gjd.account_code_id, gjd.amount AS amount_before, gjd.memo,
               gj.source_module, gj.source_document_id
        FROM `{$schema}`.`general_journal_detail` gjd
        JOIN `{$schema}`.`general_journal` gj ON gj.id = gjd.general_journal_id
        WHERE gjd.general_journal_id IN ($id_list)
    ");
    if ($conn->error) throw new Exception("Backup table failed: {$conn->error}");

    foreach ($updates as $detail_id => $new_amount) {
        $detail_id_sql = $conn->real_escape_string($detail_id);
        $conn->query("UPDATE `{$schema}`.`general_journal_detail` SET amount = $new_amount WHERE id = '$detail_id_sql'");
        if ($conn->error) throw new Exception("Update failed for detail $detail_id: {$conn->error}");
    }

    $log_id = $conn->query('SELECT UUID() AS id')->fetch_assoc()['id'];
    $notes = "P0-1 FX journal correction: " . count($updates) . " detail lines across " . count($toApply)
        . " journals rescaled by kurs/exchange_rate. Backup table: $backup_table.";
    $notes_sql = $conn->real_escape_string($notes);
    $now = date('Y-m-d H:i:s');
    $conn->query("
        INSERT INTO `{$schema}`.`audit_log` (id, company_id, module, reference_id, action, action_by, action_at, notes)
        VALUES ('$log_id', 'cmp7738323d94503bbc', 'general_journal', 'BULK', 'fx_journal_correction_applied', 'migration', '$now', '$notes_sql')
    ");

    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    fwrite(STDERR, "FAILED, rolled back: {$e->getMessage()}\n");
    exit(1);
}

echo "Applied. Backup table: {$schema}.$backup_table\n";
echo "Audit log written.\n\n";

echo "Re-checking...\n";
$remaining = computeFxMismatchRows($conn, $company_id);
$remaining_clean = array_filter($remaining, fn($r) => !str_starts_with($r['needs_review'], 'YA'));
echo "Mismatches remaining (should be 0 for corrected rows): " . count($remaining_clean) . "\n";
echo "Still needs_review (untouched, expected to remain): " . count($remaining) - count($remaining_clean) . "\n";
