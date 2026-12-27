<?php
// Impor hari libur nasional (SKB 3 Menteri) sebagai data GLOBAL (public_holiday.company_id IS NULL).
// Dipakai bersama oleh CLI scripts/import_national_holidays.php dan endpoint POST
// /notification-settings/public-holidays/national-import, supaya aturannya hanya ada di satu tempat.
//
// Aturan:
// - setiap tanggal harus berada di tahun yang diminta, dan label 1..255 karakter
// - tanggal yang sudah punya libur global aktif dilewati (idempotent, tidak menimpa)
// - seluruh batch dalam satu transaksi: kalau satu baris gagal, tidak ada yang tersimpan

require_once __DIR__ . '/uuid.php';

const NATIONAL_HOLIDAY_LABEL_MAX = 255;

function nationalHolidayLabel(string $type, string $name): string {
    $prefix = $type === 'cuti' ? 'Cuti Bersama' : 'Libur Nasional';
    return "$prefix: " . trim($name);
}

function isNationalHolidayDate(string $value, int $year): bool {
    $date = DateTime::createFromFormat('Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value && (int)$date->format('Y') === $year;
}

// Membaca file SKB di scripts/data/national-holidays/skb-YYYY.json dan mengubahnya ke bentuk baris DB.
function loadNationalHolidayFile(string $path): array {
    if (!is_file($path)) {
        throw new InvalidArgumentException("File tidak ditemukan: $path");
    }
    $data = json_decode((string)file_get_contents($path), true);
    if (!is_array($data) || !isset($data['year'], $data['holidays']) || !is_array($data['holidays'])) {
        throw new InvalidArgumentException("Format file SKB tidak valid: $path");
    }
    $year = (int)$data['year'];
    $rows = [];
    foreach ($data['holidays'] as $h) {
        $type = $h['type'] ?? 'national';
        if (!in_array($type, ['national', 'cuti'], true)) {
            throw new InvalidArgumentException("Tipe libur tidak dikenal: $type");
        }
        $rows[] = [
            'holiday_date' => (string)($h['date'] ?? ''),
            'label'        => nationalHolidayLabel($type, (string)($h['name'] ?? '')),
        ];
    }
    return ['year' => $year, 'rows' => $rows];
}

// Mengembalikan ['inserted' => n, 'skipped' => [tanggal...]]. Melempar InvalidArgumentException bila data tidak valid.
function importNationalHolidays(mysqli $conn, int $year, array $rows, string $username): array {
    $seen = [];
    foreach ($rows as $i => $row) {
        $date  = (string)($row['holiday_date'] ?? '');
        $label = trim((string)($row['label'] ?? ''));
        if (!isNationalHolidayDate($date, $year)) {
            throw new InvalidArgumentException("Baris " . ($i + 1) . ": holiday_date '$date' harus YYYY-MM-DD di tahun $year");
        }
        if ($label === '' || mb_strlen($label) > NATIONAL_HOLIDAY_LABEL_MAX) {
            throw new InvalidArgumentException("Baris " . ($i + 1) . ": label wajib diisi (maks " . NATIONAL_HOLIDAY_LABEL_MAX . " karakter)");
        }
        if (isset($seen[$date])) {
            throw new InvalidArgumentException("Tanggal $date muncul lebih dari sekali dalam batch");
        }
        $seen[$date] = true;
    }

    $inserted = 0;
    $skipped  = [];
    $conn->begin_transaction();
    try {
        $exists = $conn->prepare("SELECT 1 FROM " . APP_SCHEMA . ".public_holiday
                WHERE company_id IS NULL AND holiday_date = ? AND deleted_at IS NULL LIMIT 1");
        $insert = $conn->prepare("INSERT INTO " . APP_SCHEMA . ".public_holiday
                (id, company_id, holiday_date, label, created_by, created_at) VALUES (?, NULL, ?, ?, ?, NOW())");
        foreach ($rows as $row) {
            $date  = $row['holiday_date'];
            $label = trim($row['label']);
            $exists->bind_param('s', $date);
            $exists->execute();
            if ($exists->get_result()->num_rows > 0) {
                $skipped[] = $date;
                continue;
            }
            $id = generateUUID();
            $insert->bind_param('ssss', $id, $date, $label, $username);
            $insert->execute();
            $inserted++;
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        throw $e;
    }
    return ['inserted' => $inserted, 'skipped' => $skipped];
}
