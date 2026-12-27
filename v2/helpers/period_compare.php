<?php

require_once __DIR__ . '/sql_numeric.php';
require_once __DIR__ . '/excel_export.php';

// R2-BE-97: perbandingan dua periode (laba rugi, arus kas, neraca). Setiap laporan menghasilkan 'lines':
// [{key, label, a, b, delta, pct}]. a = periode A, b = periode B, delta = a - b, pct = delta / b x 100.
// Format JSON dan xlsx memakai bentuk yang sama.
//
// pct hanya diisi bila b positif. Bila b nol, persen tidak terdefinisi. Bila b negatif (rugi, atau arus kas keluar),
// persen menyesatkan: dari rugi 100 ke laba 200 akan tampil +300%, seolah laba tumbuh tiga kali. Selisihnya tetap tampil.

const PERIOD_COMPARE_PCT_NOTE = 'Persen dihitung dari nilai periode B. Kosong bila periode B nol atau negatif, karena persennya tidak bermakna.';

function periodCompareLine(string $key, string $label, string $a, string $b): array {
    $delta = bcsub($a, $b, 2);
    $pct   = bccomp($b, '0', 2) > 0 ? bcdiv(bcmul($delta, '100', 4), $b, 2) : null;
    return ['key' => $key, 'label' => $label, 'a' => $a, 'b' => $b, 'delta' => $delta, 'pct' => $pct];
}

// Tulis hasil perbandingan ke xlsx: judul, dua periode, lalu baris per pos. $extra_rows opsional (mis. per akun).
function periodCompareXlsx(string $title, string $label_a, string $label_b, array $lines, array $extra, string $filename): void {
    $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet       = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Perbandingan');
    $sheet->setCellValue('A1', strtoupper($title));
    $sheet->getStyle('A1')->getFont()->setBold(true);
    $sheet->setCellValue('A2', 'Periode A: ' . $label_a);
    $sheet->setCellValue('A3', 'Periode B: ' . $label_b);

    $sheet->fromArray(['Pos', 'Periode A', 'Periode B', 'Selisih', '%'], null, 'A5');
    $sheet->getStyle('A5:E5')->getFont()->setBold(true);
    $row = 6;
    foreach ($lines as $l) {
        $sheet->setCellValue("A$row", $l['label']);
        if ($l['a'] === null) {
            $sheet->setCellValue("B$row", '-');
        } else {
            setNumericCell($sheet, "B$row", $l['a'], 2);
            setNumericCell($sheet, "C$row", $l['b'], 2);
            setNumericCell($sheet, "D$row", $l['delta'], 2);
        }
        if ($l['pct'] !== null) {
            setNumericCell($sheet, "E$row", $l['pct'], 2);
        }
        $row++;
    }
    if ($extra) {
        $row += 1;
        $sheet->fromArray(['Kode', 'Nama Akun', 'Periode A', 'Periode B', 'Selisih', '%'], null, "A$row");
        $sheet->getStyle("A$row:F$row")->getFont()->setBold(true);
        $row++;
        foreach ($extra as $x) {
            $sheet->setCellValue("A$row", $x['account_code']);
            $sheet->setCellValue("B$row", $x['account_code_name']);
            setNumericCell($sheet, "C$row", $x['a'], 2);
            setNumericCell($sheet, "D$row", $x['b'], 2);
            setNumericCell($sheet, "E$row", $x['delta'], 2);
            if ($x['pct'] !== null) {
                setNumericCell($sheet, "F$row", $x['pct'], 2);
            }
            $row++;
        }
    }
    $row += 1;
    $sheet->setCellValue("A$row", PERIOD_COMPARE_PCT_NOTE);
    $sheet->getStyle("A$row")->getFont()->setItalic(true);
    foreach (range('B', 'F') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    $sheet->getColumnDimension('A')->setWidth(36); // bukan autosize: catatan di atas lebih panjang dari label pos
    streamXlsx($spreadsheet, $filename);
}
