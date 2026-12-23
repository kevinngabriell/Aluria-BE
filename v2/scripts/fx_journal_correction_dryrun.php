<?php
// CLI only: never run over HTTP (BE-CORE-01).
if (PHP_SAPI !== "cli") { http_response_code(404); exit; }
/**
 * F0-2 dry-run: finds General Journal entries posted before the P0-1 fix
 * (purchase_invoice recognition + finance_payment settlement) that were posted
 * at face value in the invoice/payment currency instead of being converted to
 * IDR by kurs/exchange_rate, and reports the correct amount vs. the diff.
 *
 * READ-ONLY. This script runs no INSERT/UPDATE/DELETE — it only SELECTs and
 * prints a report. See fx_journal_correction_apply.php for the script that
 * actually writes the correction.
 *
 * Usage: php v2/scripts/fx_journal_correction_dryrun.php [--csv=out.csv] [--xlsx=out.xlsx] [--company=<company_id>] [--host=<db_host>]
 *
 * Target DB = DB_HOST + APP_SCHEMA dari .env (BE-CORE-20). --host overrides DB_HOST for this run.
 * The target is printed before the report runs.
 */

require_once __DIR__ . '/../config.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../helpers/excel_export.php'; // BE-RPT-05: binder anti formula injection untuk xlsx
require __DIR__ . '/fx_journal_correction_lib.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

$opts = getopt('', ['csv:', 'xlsx:', 'company:', 'host:']);
$csv_path   = $opts['csv'] ?? null;
$xlsx_path  = $opts['xlsx'] ?? null;
$company_id = $opts['company'] ?? null;

$conn = fxConnect($opts['host'] ?? null);
echo "Target DB: " . fxTargetLabel($conn) . "\n\n";
$rows = computeFxMismatchRows($conn, $company_id);

// "clean" = safe to correct: either never flagged, or flagged but now confirmed by the client.
$clean   = array_filter($rows, fn($r) => !str_starts_with($r['needs_review'], 'YA'));
$flagged = array_filter($rows, fn($r) => str_starts_with($r['needs_review'], 'YA'));

printf("%-24s %-16s %-12s %10s %18s %18s %18s  %s\n",
    'no_invoice', 'no_po', 'raw_kurs', 'used_rate', 'posted_idr', 'corrected_idr', 'diff_idr', 'flag');
foreach ($rows as $r) {
    printf("%-24s %-16s %-12s %10s %18s %18s %18s  %s\n",
        mb_strimwidth($r['no_invoice'], 0, 24, ''), mb_strimwidth($r['no_po'], 0, 16, ''), $r['raw_kurs'], $r['used_rate'],
        moneyFmt($r['posted_idr']), moneyFmt($r['corrected_idr']), moneyFmt($r['diff_idr']), $r['needs_review']);
}

echo "\n== Summary ==\n";
echo 'Total GL entries examined with a currency mismatch: ' . count($rows) . "\n";
echo 'Ready to correct once approved (kurs/rate looks real): ' . count($clean) . "\n";
echo 'Needs manual kurs/rate review before correcting: ' . count($flagged) . "\n";
echo 'Total understatement on Hutang/Kas (corrected - posted), clean rows only: Rp '
    . moneyFmt(array_sum(array_column($clean, 'diff_idr'))) . "\n";

if ($csv_path) {
    $fh = fopen($csv_path, 'w');
    // Nilai teks dari database (nama partner, nomor invoice) bisa berupa formula; diberi prefix supaya tidak dieksekusi Excel.
    fputcsv($fh, array_keys($rows[0] ?? []), ',', '"', '\\');
    foreach ($rows as $r) fputcsv($fh, array_map('csvSafeValue', $r), ',', '"', '\\');
    fclose($fh);
    echo "\nCSV written to $csv_path\n";
}

if ($xlsx_path) {
    $headers = ['Keterangan', 'Source Module', 'No. Invoice Pembelian', 'No. PO', 'Journal ID', 'Kurs/Rate Tersimpan', 'Kurs yang Dipakai', 'Nilai Asli (mata uang invoice)', 'Ter-posting (IDR)', 'Seharusnya (IDR)', 'Selisih (IDR)', 'Perlu Review'];
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('FX Journal Correction');
    $sheet->fromArray($headers, null, 'A1');
    $sheet->getStyle('A1:L1')->getFont()->setBold(true);
    $sheet->getStyle('A1:L1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

    $row_num = 2;
    foreach ($rows as $r) {
        $sheet->fromArray([
            $r['keterangan'], $r['source_module'], $r['no_invoice'], $r['no_po'], $r['journal_id'],
            (float)$r['raw_kurs'], (float)$r['used_rate'], (float)$r['face_value'],
            (float)$r['posted_idr'], (float)$r['corrected_idr'], (float)$r['diff_idr'],
            $r['needs_review'] !== '' ? ($r['needs_review'][0] === 'Y' ? 'PERLU REVIEW' : $r['needs_review']) : '',
        ], null, "A$row_num");
        $row_num++;
    }

    foreach (['H', 'I', 'J', 'K'] as $col) {
        $sheet->getStyle("{$col}2:{$col}" . ($row_num - 1))->getNumberFormat()->setFormatCode('#,##0.00');
    }
    $sheet->getStyle('A1:L' . ($row_num - 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    foreach (range('A', 'L') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    $summary = $spreadsheet->createSheet();
    $summary->setTitle('Summary');
    $summary->fromArray([
        ['Total jurnal yang salah (nilai valas tidak dikali kurs)', count($rows)],
        ['Siap dikoreksi (kurs/rate terlihat valid)', count($clean)],
        ['Perlu review manual dulu (kurs/rate mencurigakan)', count($flagged)],
        ['Total understatement di Hutang/Kas, hanya baris yang siap dikoreksi (Rp)', array_sum(array_column($clean, 'diff_idr'))],
    ], null, 'A1');
    $summary->getStyle('A1:A4')->getFont()->setBold(true);
    $summary->getStyle('B4')->getNumberFormat()->setFormatCode('#,##0.00');
    foreach (['A', 'B'] as $col) {
        $summary->getColumnDimension($col)->setAutoSize(true);
    }

    $spreadsheet->setActiveSheetIndex(0);
    (new Xlsx($spreadsheet))->save($xlsx_path);
    echo "\nXLSX written to $xlsx_path\n";
}
