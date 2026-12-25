<?php
// R2-BE-50: batas jumlah pengguna aktif per paket langganan. SATU-SATUNYA tempat angka batas ini.
//
// STATUS: TBD. Angka per paket belum ditetapkan pemilik. Selama nilainya null, batas tidak diberlakukan
// (perilaku sama seperti sebelum fitur ini). Setelah angka paket final, isi PLAN_USER_LIMITS dengan
// service_id paket dari app_services (Movira), mis. 'svc_xxx' => 5. Tidak perlu mengubah kode lain.
//
// Dibaca saat menyetujui karyawan (hr/employee: approve) lewat assertUserLimitAvailable().

require_once __DIR__ . '/subscription.php';

// Batas bila paket tidak ada di PLAN_USER_LIMITS. TBD: null = tidak dibatasi.
const PLAN_USER_LIMIT_DEFAULT = null;

// service_id => jumlah maksimal pengguna berstatus 'verified' (termasuk owner).
// TBD: isi setelah paket final. Contoh: 'service_id_contoh' => 5,
const PLAN_USER_LIMITS = [];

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
        jsonResponse(409, "Batas pengguna paket ini sudah tercapai ($limit pengguna aktif). Tingkatkan paket untuk menambah pengguna.",
            ['limit' => $limit, 'active' => $active]);
    }
}
