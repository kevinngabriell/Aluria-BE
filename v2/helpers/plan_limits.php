<?php
// R2-BE-50 / K7: batas jumlah pengguna aktif per paket langganan. SATU-SATUNYA tempat angka batas ini.
//
// Keputusan pemilik (K7, dari gambar paket): Starter = 5 user aktif, Business = 15, Enterprise = tidak terbatas (null).
// Paket yang tersimpan: app_subscription.service_id (sumber kebenaran; app_company tidak punya kolom paket).
// service_id di bawah adalah id dari movira_core_dev.app_services (dicek lewat SELECT). Pastikan id yang sama
// di prod sebelum rilis; bila berbeda, isi id prod di sini. Paket yang tidak terdaftar memakai PLAN_USER_LIMIT_DEFAULT (null).
//
// Dibaca saat menyetujui karyawan (hr/employee: approve) lewat assertUserLimitAvailable().

require_once __DIR__ . '/subscription.php';

// Batas bila paket tidak ada di PLAN_USER_LIMITS. null = tidak dibatasi.
const PLAN_USER_LIMIT_DEFAULT = null;

// service_id => jumlah maksimal pengguna berstatus 'verified' (termasuk owner). null = tidak terbatas.
const PLAN_USER_LIMITS = [
    'appservice_alu_starter'                => 5,
    'appservice_alu_business'               => 15,
    '01a23019-935e-7160-906f-33e1b897aee8'  => null, // Enterprise
];

/**
 * Batas pengguna untuk perusahaan ini, dari paket langganan yang aktif (atau trial terakhir).
 * Null berarti tidak dibatasi.
 */
function planUserLimit($conn, string $company_id): ?int {
    $company_sql = mysqli_real_escape_string($conn, $company_id);
    $app_sql     = mysqli_real_escape_string($conn, APP_ID);
    $result = mysqli_query($conn, "SELECT service_id FROM " . CORE_SCHEMA . ".app_subscription
        WHERE app_company_id = '$company_sql' AND app_id = '$app_sql'
        ORDER BY created_at DESC LIMIT 1");
    $row        = $result ? mysqli_fetch_assoc($result) : null;
    $service_id = $row['service_id'] ?? null;
    if ($service_id !== null && array_key_exists($service_id, PLAN_USER_LIMITS)) {
        return PLAN_USER_LIMITS[$service_id];
    }
    return PLAN_USER_LIMIT_DEFAULT;
}

/**
 * Menjawab 409 bila menambah satu pengguna lagi akan melewati batas paket. Tanpa batas (null) tidak
 * melakukan apa pun. Pemanggil harus sudah berada di transaksi yang sama dengan penulisan status.
 */
function assertUserLimitAvailable($conn, string $company_id): void {
    $limit = planUserLimit($conn, $company_id);
    if ($limit === null) {
        return;
    }
    $company_sql = mysqli_real_escape_string($conn, $company_id);
    $app_sql     = mysqli_real_escape_string($conn, APP_ID);
    $result = mysqli_query($conn, "SELECT COUNT(*) AS n FROM " . CORE_SCHEMA . ".app_user
        WHERE company_id = '$company_sql' AND app_id = '$app_sql' AND account_status = 'verified' FOR UPDATE");
    $active = $result ? (int)mysqli_fetch_assoc($result)['n'] : 0;
    if ($active + 1 > $limit) {
        $conn->rollback(); // pemanggil membuka transaksi; tutup dulu sebelum menjawab
        // i18n: hanya kode error yang dikirim. FE menerjemahkan USER_LIMIT_REACHED dan memakai limit/active.
        respond(409, 'USER_LIMIT_REACHED', ['limit' => $limit, 'active' => $active], 'USER_LIMIT_REACHED');
    }
}
