<?php

// Daily digest — WhatsApp recap of everything still pending approval, sent
// once per working day at 08:00 WIB per Aluria-Notification-Module-Spec.md
// §4.6/§4.6a. Dual-mode script following the same pattern documented in
// v2/docs/WHATSAPP_WAHA_GUIDE.md §6: CLI (cron) runs unconditionally over
// every company; HTTP requires ?debug=1 (optionally scoped to one company
// with ?company_id=) since there's no time-window restriction to fall back
// on here — this script gates itself per-company via isSendableDigestDay().
//
// Crontab line (not installed by this script — see
// v2/docs/migrations/v23_notification_schema.md's post-migration checklist):
//   0 8 * * * flock -n /tmp/notification_digest.lock php /home/ubuntu/apps/erpAPI-dev/v2/notification/digest.php >> /var/log/notification_digest.log 2>&1
// flock -n stops a second run from starting while the first one is still going (R2-BE-110).

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/notification.php';
require_once __DIR__ . '/../helpers/permission.php';
require_once __DIR__ . '/../helpers/finance_payment.php';
require_once __DIR__ . '/../helpers/fx_rate.php';
require_once __DIR__ . '/../helpers/finance_invoice_match.php'; // BE-08: join faktur per pihak, bukan nomor saja
const DIGEST_MODULE_LABELS = [
    'sales_order'         => 'Sales',
    'purchase_order'      => 'Purchase',
    'finance_transaction' => 'Finance',
    'finance_payment'     => 'Finance',
];

/**
 * R2-BE-110: true when the user turned the daily digest off (APP_SCHEMA.notification_preference,
 * migration 2026-12-25_notification_digest_preference.sql). A missing row means the digest is sent.
 * If the table is not migrated yet, the query fails and the digest is still sent (no opt-out known).
 */
function digestOptedOut($conn, string $user_id): bool {
    try {
        $stmt = $conn->prepare("SELECT digest_opt_out FROM " . APP_SCHEMA . ".notification_preference WHERE user_id = ? LIMIT 1");
        $stmt->bind_param('s', $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['digest_opt_out'] ?? 0) === 1;
    } catch (Throwable $e) {
        error_log('[digest] opt-out lookup failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * R2-BE-110: true when a digest was already stored for this user today (cron run twice, or a ?debug=1
 * run after the cron). The date comes from PHP, the same clock that stamps created_at. On a lookup error
 * it returns true, so a failing check skips the send instead of risking a duplicate.
 */
function digestAlreadySentToday($conn, string $company_id, string $user_id): bool {
    try {
        $since = date('Y-m-d 00:00:00');
        $stmt  = $conn->prepare("SELECT 1 FROM " . APP_SCHEMA . ".notification WHERE company_id = ? AND target_user_id = ? AND type = 'digest_daily' AND created_at >= ? LIMIT 1");
        $stmt->bind_param('sss', $company_id, $user_id, $since);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        return $found;
    } catch (Throwable $e) {
        error_log('[digest] duplicate check failed: ' . $e->getMessage());
        return true;
    }
}

function getPendingDocuments($conn, $company_id, $module) {
    switch ($module) {
        case 'sales_order':
            $sql = "SELECT so.id, so.so_display_number AS document_number, so.created_at, NULL AS approved_by_owner_id, NULL AS approved_by_treasury_id
                    FROM " . APP_SCHEMA . ".sales_order so
                    LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = so.status_id
                    WHERE so.company_id = '$company_id' AND ss.status_code = 'DRAFT' AND so.deleted_at IS NULL";
            break;
        case 'purchase_order':
            $sql = "SELECT po.id, po.po_display_number AS document_number, po.created_at, NULL AS approved_by_owner_id, NULL AS approved_by_treasury_id
                    FROM " . APP_SCHEMA . ".purchase_order po
                    LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = po.status_id
                    WHERE po.company_id = '$company_id' AND ps.status_code = 'DRAFT' AND po.deleted_at IS NULL";
            break;
        case 'finance_transaction':
            $sql = "SELECT ft.id, COALESCE(ft.voucher_number, ft.id) AS document_number, ft.created_at, ft.approved_by_owner_id, ft.approved_by_treasury_id
                    FROM " . APP_SCHEMA . ".finance_transaction ft
                    WHERE ft.company_id = '$company_id' AND ft.transaction_status IN ('draft', 'partially_approved') AND ft.deleted_at IS NULL";
            break;
        case 'finance_payment':
            $sql = "SELECT fp.id, fp.invoice_number AS document_number, fp.created_at, fp.approved_by_owner_id, fp.approved_by_treasury_id
                    FROM " . APP_SCHEMA . ".finance_payment fp
                    WHERE fp.company_id = '$company_id' AND fp.transaction_status IN ('draft', 'partially_approved') AND fp.deleted_at IS NULL";
            break;
        default:
            return [];
    }

    $result = mysqli_query($conn, $sql);
    return $result ? mysqli_fetch_all($result, MYSQLI_ASSOC) : [];
}

// A Finance doc already signed by one slot holder shouldn't nag that same
// person again — only the still-open slot's holder(s) get it in the digest.
function documentRecipientsFor($all_recipients, $document) {
    return array_values(array_filter($all_recipients, function ($user_id) use ($document) {
        return $user_id !== $document['approved_by_owner_id'] && $user_id !== $document['approved_by_treasury_id'];
    }));
}

// Lightweight "due within N days" totals, same tables/joins as
// v2/reports/ar-ap-report/index.php's fetchArRows()/fetchApRows() but summed
// for a digest line instead of paginated for a report screen.
function getArApDueSoon($conn, $company_id, $days = 3) {
    // BE-08: faktur dicocokkan per pihak (atau invoice_id bila kolom sudah ada), supaya nomor kembar tidak tergabung.
    $ar_result = mysqli_query($conn, "SELECT " . fxSqlArOutstandingIdrJoined() . " AS outstanding,
            DATEDIFF(DATE_ADD(si.invoice_date, INTERVAL COALESCE(c.customer_top_days, 0) DAY), CURDATE()) AS days_until_due
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = fp.customer_id
        " . financeSalesInvoiceJoinSql($conn, $company_id) . "
        WHERE fp.company_id = '$company_id' AND fp.customer_id IS NOT NULL AND fp.deleted_at IS NULL
        GROUP BY fp.customer_id, fp.invoice_number, fp.company_id, si.invoice_date, c.customer_top_days
        HAVING outstanding > 0 AND days_until_due BETWEEN 0 AND $days");

    // BE-MST-06: total dijumlahkan dengan bcmath (string), bukan float.
    $ar_due = '0.00';
    while ($ar_result && ($row = mysqli_fetch_assoc($ar_result))) {
        $ar_due = bcadd($ar_due, (string)$row['outstanding'], 2);
    }

    $ap_result = mysqli_query($conn, "SELECT " . fxSqlApOutstandingIdrJoined() . " AS outstanding,
            DATEDIFF(DATE_ADD(pi.invoice_date, INTERVAL COALESCE(pt.days, 0) DAY), CURDATE()) AS days_until_due
        FROM " . APP_SCHEMA . ".finance_payment fp
        LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = fp.supplier_id
        LEFT JOIN " . APP_SCHEMA . ".payment_term pt ON pt.id = s.supplier_term_id
        " . financePurchaseInvoiceJoinSql($conn, $company_id) . "
        WHERE fp.company_id = '$company_id' AND fp.supplier_id IS NOT NULL AND fp.deleted_at IS NULL
        GROUP BY fp.supplier_id, fp.invoice_number, pi.invoice_date, pt.days
        HAVING outstanding > 0 AND days_until_due BETWEEN 0 AND $days");

    $ap_due = '0.00';
    while ($ap_result && ($row = mysqli_fetch_assoc($ap_result))) {
        $ap_due = bcadd($ap_due, (string)$row['outstanding'], 2);
    }

    return ['ar_due' => $ar_due, 'ap_due' => $ap_due];
}

function buildDigestMessage($items, $ar_ap_summary = null) {
    $lines = ['📋 Rekap Pending Approval — ' . date('d M Y')];
    $no    = 1;

    foreach ($items as $item) {
        $age_days = max(0, (int)floor((time() - strtotime($item['created_at'])) / 86400));
        $label    = DIGEST_MODULE_LABELS[$item['module']] ?? $item['module'];
        $lines[]  = "{$no}. {$item['document_number']} ($label, {$age_days} hari) → {$item['approve_link']}";
        $no++;
    }

    if ($ar_ap_summary !== null) {
        $lines[] = '';
        $lines[] = '💰 AR jatuh tempo 3 hari ke depan: Rp ' . number_format((float)$ar_ap_summary['ar_due'], 0, ',', '.');
        $lines[] = '💰 AP jatuh tempo 3 hari ke depan: Rp ' . number_format((float)$ar_ap_summary['ap_due'], 0, ',', '.');
    }

    return implode("\n", $lines);
}

function runDigestForCompany($conn, $company) {
    $company_id = $company['company_id'];
    $today      = new DateTime('now');

    if (!isSendableDigestDay($conn, $company_id, $today)) {
        return ['company_id' => $company_id, 'company_name' => $company['company_name'], 'sent' => false, 'reason' => 'not a sendable digest day'];
    }

    $perUser           = [];
    $userNotificationId = [];

    foreach (array_keys(DIGEST_MODULE_LABELS) as $module) {
        $documents = getPendingDocuments($conn, $company_id, $module);
        if (empty($documents)) continue;

        $all_recipients = resolveApprovalRecipients($conn, $company_id, $module);
        if (empty($all_recipients)) continue;

        foreach ($documents as $document) {
            $recipients = in_array($module, ['finance_transaction', 'finance_payment'], true)
                ? documentRecipientsFor($all_recipients, $document)
                : $all_recipients;

            foreach ($recipients as $user_id) {
                // One notification row per recipient per day holds the whole
                // digest — every token generated for that recipient today
                // points at the same (not-yet-inserted) notification_id,
                // which is created once below after the message is built.
                if (!isset($userNotificationId[$user_id])) {
                    $userNotificationId[$user_id] = generateUUID();
                }
                $notification_id = $userNotificationId[$user_id];
                $token = generateApprovalToken($conn, $company_id, $notification_id, $module, $document['id'], $user_id, 'system_digest_cron');

                $perUser[$user_id][] = [
                    'module'          => $module,
                    'document_number' => $document['document_number'],
                    'created_at'      => $document['created_at'],
                    'approve_link'    => rtrim(APPROVAL_BASE_URL, '/') . '/approve/' . $token,
                ];
            }
        }
    }

    $sent_count = 0;
    foreach ($perUser as $user_id => $items) {
        // One failing recipient must not stop the others (R2-BE-110). A user who turned the digest off is skipped.
        try {
        if (digestOptedOut($conn, (string)$user_id)) {
            continue;
        }
        // Pencegah kirim ganda: rekap yang sudah tersimpan hari ini tidak dikirim lagi (R2-BE-110).
        if (digestAlreadySentToday($conn, $company_id, (string)$user_id)) {
            continue;
        }
        $is_finance_holder = in_array($user_id, resolveApprovalRecipients($conn, $company_id, 'finance_transaction'), true);
        $ar_ap_summary     = $is_finance_holder ? getArApDueSoon($conn, $company_id) : null;

        $body = buildDigestMessage($items, $ar_ap_summary);
        $now  = date('Y-m-d H:i:s');

        $notification_id = $userNotificationId[$user_id];

        // Semua INSERT di sini memakai parameter terikat. Nomor HP, isi pesan, dan id tidak lagi disisipkan
        // ke SQL sebagai teks, jadi angka 0 di depan nomor tidak bisa hilang (R2-BE-110).
        $stmt = $conn->prepare("INSERT INTO " . APP_SCHEMA . ".notification
                (id, company_id, type, source_module, source_document_id, title, body, target_user_id, created_by, created_at)
                VALUES (?, ?, 'digest_daily', 'notification', 'digest', 'Rekap Pending Approval', ?, ?, 'system_digest_cron', ?)");
        $stmt->bind_param('sssss', $notification_id, $company_id, $body, $user_id, $now);
        $stmt->execute();
        $stmt->close();

        // The message goes to notification_outbox like every other WhatsApp notification (notifyNow() in
        // helpers/notification.php). The worker sends it, retries it, and sends each row only once. No WAHA
        // call happens inside this loop (R2-BE-110). Status 'queued' is what notifyNow() writes too.
        $phone       = getUserPhone($conn, $user_id);
        $delivery_id = generateUUID();
        $wa_status   = $phone ? 'queued' : 'skipped';
        $error       = $phone ? null : 'No phone number on file';
        $phone_db    = $phone ? (string)$phone : null;

        $stmt = $conn->prepare("INSERT INTO " . APP_SCHEMA . ".notification_delivery
                (id, notification_id, company_id, channel, recipient_user_id, recipient_phone, status, error_message, sent_at, created_by, created_at)
                VALUES (?, ?, ?, 'whatsapp', ?, ?, ?, ?, NULL, 'system_digest_cron', ?)");
        $stmt->bind_param('ssssssss', $delivery_id, $notification_id, $company_id, $user_id, $phone_db, $wa_status, $error, $now);
        $stmt->execute();
        $stmt->close();

        if ($wa_status === 'queued') {
            enqueueWhatsAppOutbox($conn, [[
                'company_id'         => $company_id,
                'notification_id'    => $notification_id,
                'delivery_id'        => $delivery_id,
                'recipient_user_id'  => $user_id,
                'phone'              => $phone,
                'recipient_name'     => '',
                'body'               => $body,
                'type'               => 'digest_daily',
                'source_module'      => 'notification',
                'source_document_id' => 'digest',
                'username'           => 'system_digest_cron',
            ]]);
            $sent_count++;
        }
        } catch (Throwable $e) {
            error_log('[digest] recipient ' . $user_id . ' failed: ' . $e->getMessage());
        }
    }

    return ['company_id' => $company_id, 'company_name' => $company['company_name'], 'sent' => true, 'recipients_notified' => $sent_count];
}

// ── Entry point ──────────────────────────────────────────────────────────────

$isCli  = php_sapi_name() === 'cli';
$isDebugHttp = !$isCli && ($_GET['debug'] ?? '') === '1';

if ($isDebugHttp) {
    $authUser = requireAuth();
    $company_id = $authUser['company_id'] ?? null;
    $app_role_id = $authUser['app_role_id'] ?? null;
    // BE-NTF-01: platform.digest.run is never granted to tenant roles (Business Owner is shared by
    // every self-registered tenant), so only platform operators can reach this HTTP path.
    if (!$app_role_id || !userHasPermission(getConn(), $app_role_id, 'platform.digest.run')) {
        jsonResponse(403, 'Platform permission required to trigger digest via HTTP');
    }
    // Role is a global catalog, so the permission alone does not mean cross-tenant access.
    // HTTP mode is always scoped to the caller's own company.
    if (empty($company_id)) {
        jsonResponse(403, 'Digest via HTTP requires a company-scoped user');
    }
}
if (!$isCli && !$isDebugHttp) {
    jsonResponse(403, 'This endpoint requires ?debug=1 or CLI invocation');
}

$conn = getConn();

// CLI (cron) sweeps every active company. HTTP ignores any company_id from the query
// string and is forced to the caller's own company, so a tenant never sees another tenant's data.
$company_id_filter = $isDebugHttp ? $company_id : null;
$where = "app_id = '" . mysqli_real_escape_string($conn, APP_ID) . "' AND status = 'active'";
if ($company_id_filter) {
    $where .= " AND company_id = '" . mysqli_real_escape_string($conn, $company_id_filter) . "'";
}

$companies_result = mysqli_query($conn, "SELECT company_id, company_name FROM " . CORE_SCHEMA . ".app_company WHERE $where");
$companies         = $companies_result ? mysqli_fetch_all($companies_result, MYSQLI_ASSOC) : [];

$results = [];
foreach ($companies as $company) {
    $results[] = runDigestForCompany($conn, $company);
}

if ($isCli) {
    echo json_encode(['status_code' => 200, 'status_message' => 'Daily digest processed', 'results' => $results], JSON_PRETTY_PRINT) . PHP_EOL;
} else {
    jsonResponse(200, 'Daily digest processed. Check per-company results.', ['results' => $results]);
}
