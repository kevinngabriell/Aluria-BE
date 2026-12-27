<?php

require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/otp.php'; // normalizePhoneNumber()

// R2-BE-37 / D5: a bank transfer stays confirmable for 7 days. After that the payment becomes
// 'expired', and staff may still confirm it with a written note (subscription/manual_reconcile.php).
const SUBSCRIPTION_PAYMENT_EXPIRES_IN_DAYS = 7;

// R2-BE-38 / D3: after the subscription ends (app_company.expired_at), the company keeps full access for
// this many days (grace). Then it is read-only: GET works, writes return 403 SUB_READ_ONLY, except the
// subscription and auth endpoints (paying must stay possible). See subscriptionAccessMode().
const SUBSCRIPTION_GRACE_DAYS = 7;
const SUBSCRIPTION_READ_ONLY_ERROR_CODE = 'SUB_READ_ONLY';

// Clamps the day-of-month so Jan 31 + 1 month = Feb 28/29, not Mar 3.
function addBillingCycle(string $date, string $billing_cycle): string {
    $base = new DateTime($date);
    $day  = (int)$base->format('j');
    $base->modify('first day of this month');
    $base->modify($billing_cycle === 'yearly' ? '+1 year' : '+1 month');
    $base->setDate((int)$base->format('Y'), (int)$base->format('n'), min($day, (int)$base->format('t')));
    return $base->format('Y-m-d');
}

// BE-CORE-21: schema-feature probes (information_schema lookups) were run again on every request that
// needed them. Results are cached per request and, when APCu is available, across requests for a short
// TTL, so a migration applied at deploy time is still picked up within minutes. A failed probe (null)
// is never cached.
const CORE_SCHEMA_PROBE_TTL_SECONDS = 300;

function coreSchemaProbe(string $key, callable $probe): bool {
    static $local = [];
    if (isset($local[$key])) return $local[$key];

    $apcu_key = 'aluria:core_schema:' . CORE_SCHEMA . ':' . $key;
    if (function_exists('apcu_fetch')) {
        $hit = false;
        $cached = apcu_fetch($apcu_key, $hit);
        if ($hit) return $local[$key] = (bool)$cached;
    }

    $result = $probe();
    if ($result === null) return false; // not cached: the next call may succeed

    if (function_exists('apcu_store')) {
        apcu_store($apcu_key, $result, CORE_SCHEMA_PROBE_TTL_SECONDS);
    }
    return $local[$key] = $result;
}

// Caller owns the transaction. Core stays the source of truth for access:
// login reads app_subscription.next_billing_date, app_company.expired_at mirrors current_period_end.
function activateSubscriptionFromPayment($conn, array $payment, string $now): string {
    $company_id    = mysqli_real_escape_string($conn, $payment['company_id']);
    $service_id    = mysqli_real_escape_string($conn, $payment['service_id']);
    $billing_cycle = $payment['billing_cycle'] === 'yearly' ? 'yearly' : 'monthly';
    $amount        = (int)$payment['amount'];
    $today         = date('Y-m-d');

    $company_result = mysqli_query($conn, "SELECT customer_id FROM " . CORE_SCHEMA . ".app_company
        WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "' LIMIT 1");
    $company = $company_result ? mysqli_fetch_assoc($company_result) : null;
    if (!$company) {
        throw new Exception('Company not found for subscription activation');
    }
    $customer_id_sql = $company['customer_id'] !== null ? "'" . mysqli_real_escape_string($conn, $company['customer_id']) . "'" : 'NULL';

    $trial_support = coreTrialSupportAvailable($conn);
    $trial_select  = $trial_support ? ', is_trial' : ', 0 AS is_trial';
    $existing_result = mysqli_query($conn, "SELECT subscription_id, subscription_status, current_period_end, next_billing_date$trial_select
        FROM " . CORE_SCHEMA . ".app_subscription
        WHERE app_company_id = '$company_id' AND app_id = '" . APP_ID . "'
          AND subscription_status IN ('active', 'paused', 'pending', 'expired')
        ORDER BY created_at DESC LIMIT 1 FOR UPDATE");
    $existing = $existing_result ? mysqli_fetch_assoc($existing_result) : null;

    $period_start = $today;
    // Paying during (or after) the trial starts the paid period today; the unused trial days are not stacked.
    if ($existing && $existing['subscription_status'] === 'active' && !(int)$existing['is_trial']) {
        $current_end = $existing['current_period_end'] ?? $existing['next_billing_date'];
        if ($current_end && $current_end > $today) {
            $period_start = $current_end;
        }
    }
    $period_end = addBillingCycle($period_start, $billing_cycle);

    if ($existing) {
        $subscription_id = $existing['subscription_id'];
        mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_subscription SET
                service_id = '$service_id', billing_cycle = '$billing_cycle',
                subscription_status = 'active', payment_status = 'paid',
                current_period_start = '$period_start', current_period_end = '$period_end',
                next_billing_date = '$period_end',
                pricing_model_snapshot = 'fixed', price_snapshot = $amount" . ($trial_support ? ', is_trial = 0' : '') . "
            WHERE subscription_id = '$subscription_id'");
    } else {
        $subscription_id = generateUUID();
        mysqli_query($conn, "INSERT INTO " . CORE_SCHEMA . ".app_subscription
            (subscription_id, customer_id, app_company_id, app_id, service_id, start_date, next_billing_date,
             billing_cycle, subscription_status, payment_status, current_period_start, current_period_end,
             pricing_model_snapshot, price_snapshot, created_at)
            VALUES ('$subscription_id', $customer_id_sql, '$company_id', '" . APP_ID . "', '$service_id', '$today', '$period_end',
                    '$billing_cycle', 'active', 'paid', '$period_start', '$period_end',
                    'fixed', $amount, '$now')");
    }

    mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_company SET expired_at = '$period_end 23:59:59'
        WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "'");

    // First payment of an owner sign-up: the company was created 'inactive' and the owner
    // 'waiting_payment' (see auth/register-owner.php). Only a company with no earlier subscription
    // is opened here, so a payment can never re-activate a company Movira suspended on purpose.
    if (!$existing) {
        mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_company SET status = 'active'
            WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "' AND status = 'inactive'");
        mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET account_status = 'verified'
            WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "' AND account_status = 'waiting_payment'");
    }

    return $subscription_id;
}


// R2-BE-50: satu nomor HP hanya mendapat satu trial. NPWP belum diisi saat daftar, jadi nomor HP yang dipakai.
// Nomor dianggap sudah dipakai bila ada pengguna dengan nomor itu di perusahaan yang pernah punya langganan
// apa pun (trial atau berbayar; is_trial berubah ke 0 saat dibayar, jadi bukan penanda yang cukup).
// Caller harus berada di transaksi. Kunci baris pengguna dengan nomor itu dulu, supaya dua permintaan
// paralel tidak sama-sama lolos: permintaan kedua menunggu commit permintaan pertama lalu melihat langganannya.
// Tanpa nomor, trial ditolak (fail closed).
function phoneTrialAvailable($conn, string $phone): bool {
    $digits = preg_replace('/[^0-9]/', '', $phone);
    if ($digits === '') {
        return false;
    }
    $canonical = normalizePhoneNumber($phone);
    if (str_starts_with($canonical, '+')) {
        // International number: stored only in its canonical "+" form.
        $variants = [$canonical];
    } else {
        // Baris baru selalu tersimpan 08..., baris lama bisa 62... atau +62...: cocokkan ketiga bentuknya.
        $rest = str_starts_with($digits, '0') ? substr($digits, 1)
              : (str_starts_with($digits, '62') ? substr($digits, 2) : $digits);
        $variants = ['0' . $rest, '62' . $rest, '+62' . $rest];
    }
    $marks    = implode(',', array_fill(0, count($variants), '?'));

    dbAll($conn, "SELECT user_id FROM " . CORE_SCHEMA . ".app_user
        WHERE app_id = ? AND phone_number IN ($marks) FOR UPDATE", [APP_ID, ...$variants]);

    $used = dbOne($conn, "SELECT s.subscription_id FROM " . CORE_SCHEMA . ".app_subscription s
        JOIN " . CORE_SCHEMA . ".app_user u ON u.company_id = s.app_company_id AND u.app_id = s.app_id
        WHERE s.app_id = ? AND u.phone_number IN ($marks)
        LIMIT 1 FOR UPDATE", [APP_ID, ...$variants]);

    return $used === null;
}

// Owner sign-up with a free trial: same end state as a paid first activation (company active, owner
// verified) but the subscription is flagged is_trial and runs $trial_days. Caller owns the transaction.
function activateTrialSubscription($conn, string $company_id, array $package, int $trial_days, string $now): string {
    $company_id    = mysqli_real_escape_string($conn, $company_id);
    $service_id    = mysqli_real_escape_string($conn, $package['service_id']);
    $billing_cycle = $package['billing_cycle'] === 'yearly' ? 'yearly' : 'monthly';
    $amount        = (int)$package['service_price'];
    $today         = date('Y-m-d');
    $trial_end     = date('Y-m-d', strtotime("+{$trial_days} days"));
    $subscription_id = generateUUID();

    mysqli_query($conn, "INSERT INTO " . CORE_SCHEMA . ".app_subscription
        (subscription_id, customer_id, app_company_id, app_id, service_id, start_date, next_billing_date,
         billing_cycle, subscription_status, payment_status, current_period_start, current_period_end,
         pricing_model_snapshot, price_snapshot, is_trial, created_at)
        VALUES ('$subscription_id', NULL, '$company_id', '" . APP_ID . "', '$service_id', '$today', '$trial_end',
                '$billing_cycle', 'active', 'unpaid', '$today', '$trial_end',
                'fixed', $amount, 1, '$now')");
    mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_company SET status = 'active', expired_at = '$trial_end 23:59:59'
        WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "'");
    mysqli_query($conn, "UPDATE " . CORE_SCHEMA . ".app_user SET account_status = 'verified'
        WHERE company_id = '$company_id' AND app_id = '" . APP_ID . "' AND account_status = 'waiting_payment'");

    return $subscription_id;
}

// R2-BE-38 / D3: access mode of a company from app_company.expired_at (trial end or paid period end).
//   'full'      until the end date (inclusive), and also when expired_at is NULL (no end date set)
//   'grace'     for SUBSCRIPTION_GRACE_DAYS after the end date: full access, UI should warn
//   'read_only' after that: reads only (requireAuth blocks writes)
// Returns the mode plus the dates, so login and the subscription screens can show them.
function subscriptionAccessMode($conn, string $company_id, ?int $now = null): array {
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $app_id     = mysqli_real_escape_string($conn, APP_ID);
    $result     = mysqli_query($conn, "SELECT expired_at FROM " . CORE_SCHEMA . ".app_company
        WHERE company_id = '$company_id' AND app_id = '$app_id' LIMIT 1");
    $row        = $result ? mysqli_fetch_assoc($result) : null;
    if ($row === null) {
        throw new Exception('Company not found for subscription access check');
    }
    $now = $now ?? time();
    if ($row['expired_at'] === null) {
        return ['mode' => 'full', 'expired_at' => null, 'read_only_at' => null];
    }
    $end       = strtotime((string)$row['expired_at']);
    $read_only = $end + SUBSCRIPTION_GRACE_DAYS * 86400;
    $mode      = $now <= $end ? 'full' : ($now <= $read_only ? 'grace' : 'read_only');
    return [
        'mode'         => $mode,
        'expired_at'   => (string)$row['expired_at'],
        'read_only_at' => date('Y-m-d H:i:s', $read_only),
    ];
}

// R2-BE-118: sisa hari langganan aktif dibaca dari database. Token berumur 10 jam dan tidak ikut
// berubah saat langganan diperpanjang, jadi tidak boleh jadi sumbernya.
function subscriptionDaysRemaining($conn, string $company_id): int {
    $row = dbOne($conn, "SELECT GREATEST(COALESCE(DATEDIFF(s.next_billing_date, NOW()), 0), 0) AS days_remaining
        FROM " . CORE_SCHEMA . ".app_subscription s
        WHERE s.app_company_id = ? AND s.app_id = ? AND s.subscription_status = 'active'
        ORDER BY s.created_at DESC LIMIT 1", [$company_id, APP_ID]);
    return $row ? (int)$row['days_remaining'] : 0;
}

// True when the company's latest subscription is an unpaid trial whose last day has passed.
function isTrialLapsed($conn, string $company_id): bool {
    if (!coreTrialSupportAvailable($conn)) return false;
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $result = mysqli_query($conn, "SELECT is_trial, next_billing_date FROM " . CORE_SCHEMA . ".app_subscription
        WHERE app_company_id = '$company_id' AND app_id = '" . APP_ID . "'
        ORDER BY created_at DESC LIMIT 1");
    $sub = $result ? mysqli_fetch_assoc($result) : null;
    return $sub && (int)$sub['is_trial'] === 1 && $sub['next_billing_date'] !== null && $sub['next_billing_date'] < date('Y-m-d');
}


// ── Packages (Movira app_services) ───────────────────────────────────────────
// Packages are owned by Movira. Booku-era pricing columns (list_price/tagline/features) and
// campaigns (app_service_campaign) come from movira_api migration 2026_11_16; fall back to the
// plain service_price when a core DB doesn't have them yet.

function corePricingExtensionsAvailable($conn): bool {
    return coreSchemaProbe('pricing_extensions', function () use ($conn) {
        $result = mysqli_query($conn, "SELECT
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . CORE_SCHEMA . "' AND TABLE_NAME = 'app_services' AND COLUMN_NAME = 'list_price')
              + (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA = '" . CORE_SCHEMA . "' AND TABLE_NAME = 'app_service_campaign') AS n");
        $row = $result ? mysqli_fetch_assoc($result) : null;
        return $row ? (int)$row['n'] === 2 : null;
    });
}

// Free trial (movira_api migration 2026_11_22): app_services.trial_days is the length Movira configures
// per package, app_subscription.is_trial marks a subscription that has not been paid yet. Without the
// columns every package simply has no trial and sign-up stays pay-first.
function coreTrialSupportAvailable($conn): bool {
    return coreSchemaProbe('trial', function () use ($conn) {
        $result = mysqli_query($conn, "SELECT
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . CORE_SCHEMA . "' AND TABLE_NAME = 'app_services' AND COLUMN_NAME = 'trial_days')
              + (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '" . CORE_SCHEMA . "' AND TABLE_NAME = 'app_subscription' AND COLUMN_NAME = 'is_trial') AS n");
        $row = $result ? mysqli_fetch_assoc($result) : null;
        return $row ? (int)$row['n'] === 2 : null;
    });
}

// Card label (movira_api migration 2026_11_23): app_services.badge, e.g. "Paling populer".
function coreBadgeSupportAvailable($conn): bool {
    return coreSchemaProbe('badge', function () use ($conn) {
        $result = mysqli_query($conn, "SELECT COUNT(*) AS n FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = '" . CORE_SCHEMA . "' AND TABLE_NAME = 'app_services' AND COLUMN_NAME = 'badge'");
        $row = $result ? mysqli_fetch_assoc($result) : null;
        return $row ? (int)$row['n'] === 1 : null;
    });
}

// Same rule as Booku: a running campaign only applies when cheaper than the base price; the strike
// price is list_price when higher than the selling price, else the base price while a campaign runs.
function effectivePackagePrice(int $base, ?int $list, ?int $campaign): array {
    $price = $base;
    $list  = $list ?? 0;
    if ($campaign !== null && $campaign < $base) {
        $price = $campaign;
        if ($list <= $price) $list = $base;
    }
    return [$price, $list > $price ? $list : null];
}

function splitPackageFeatures(?string $features): array {
    if ($features === null || trim($features) === '') return [];
    return array_values(array_filter(array_map('trim', preg_split('/\R/', $features))));
}

// Active fixed-price packages for Aluria (monthly/yearly, plus one_time when $include_one_time): public ones plus, when $customer_id is
// given, that customer's private offers. Packages whose effective price is 0 are not sold online.
function fetchPurchasablePackages($conn, ?string $customer_id, ?string $only_service_id = null, bool $include_one_time = false): array {
    $has_extensions = corePricingExtensionsAvailable($conn);

    $private_sql = '';
    if ($customer_id !== null) {
        $private_sql = " OR s.customer_id = '" . mysqli_real_escape_string($conn, $customer_id) . "'";
    }
    $only_sql = $only_service_id !== null
        ? " AND s.service_id = '" . mysqli_real_escape_string($conn, $only_service_id) . "'"
        : '';

    $extension_columns = $has_extensions
        ? ", s.list_price, s.tagline, s.features,
           (SELECT MIN(c.campaign_price) FROM " . CORE_SCHEMA . ".app_service_campaign c
             WHERE c.service_id = s.service_id AND c.is_active = 1 AND c.starts_at <= NOW()
               AND (c.ends_at IS NULL OR c.ends_at > NOW())) AS campaign_price"
        : ", NULL AS list_price, NULL AS tagline, NULL AS features, NULL AS campaign_price";

    $trial_column = coreTrialSupportAvailable($conn) ? ', s.trial_days' : ', NULL AS trial_days';
    $badge_column = coreBadgeSupportAvailable($conn) ? ', s.badge' : ', NULL AS badge';
    // One-time ("beli putus") plans are quoted by sales: only the public catalog lists them, never checkout.
    $cycles_sql = $include_one_time ? "'monthly', 'yearly', 'one_time'" : "'monthly', 'yearly'";

    $result = mysqli_query($conn, "SELECT s.service_id, s.service_name, s.service_description, s.service_price,
            s.billing_cycle, s.customer_id $trial_column $badge_column $extension_columns
        FROM " . CORE_SCHEMA . ".app_services s
        WHERE s.app_id = '" . APP_ID . "' AND s.is_active = 1 AND s.pricing_model = 'fixed'
          AND s.billing_cycle IN ($cycles_sql) AND (s.customer_id IS NULL$private_sql) $only_sql
        ORDER BY s.sort_order ASC, s.service_price ASC");

    $packages = [];
    while ($row = $result ? mysqli_fetch_assoc($result) : null) {
        [$price, $strike] = effectivePackagePrice(
            (int)$row['service_price'],
            $row['list_price'] !== null ? (int)$row['list_price'] : null,
            $row['campaign_price'] !== null ? (int)$row['campaign_price'] : null
        );
        if ($price <= 0) continue;
        $packages[] = [
            'service_id'          => $row['service_id'],
            'service_name'        => $row['service_name'],
            'service_description' => $row['service_description'],
            'service_price'       => $price,
            'list_price'          => $strike,
            'billing_cycle'       => $row['billing_cycle'],
            'tagline'             => $row['tagline'],
            'features'            => splitPackageFeatures($row['features']),
            'is_private'          => $row['customer_id'] !== null,
            'trial_days'          => max(0, min(90, (int)($row['trial_days'] ?? 0))),
            'badge'               => $row['badge'] !== null && trim((string)$row['badge']) !== '' ? trim((string)$row['badge']) : null,
        ];
    }
    return $packages;
}

// ── Checkout (bank transfer) ─────────────────────────────────────────────────
// The owner transfers to Movira's bank account (core system_setting 'billing.bank_account'), then
// confirms over WhatsApp. Nothing here activates a subscription: staff match the transfer on the
// bank statement and resolve the payment with subscription/manual_reconcile.php.

const BANK_ACCOUNT_SETTING_KEY = 'billing.bank_account';

// { bank_name, account_holder, account_number } from core, or null when the setting is missing or
// incomplete. Checkout is refused in that case rather than showing an empty account to the owner.
function getBillingBankAccount($conn): ?array {
    $key    = mysqli_real_escape_string($conn, BANK_ACCOUNT_SETTING_KEY);
    $result = mysqli_query($conn, "SELECT setting_value FROM " . CORE_SCHEMA . ".system_setting
        WHERE setting_key = '$key' LIMIT 1");
    $row     = $result ? mysqli_fetch_assoc($result) : null;
    $account = $row ? json_decode((string)$row['setting_value'], true) : null;
    if (!is_array($account)) return null;

    $fields = [];
    foreach (['bank_name', 'account_holder', 'account_number'] as $field) {
        $value = trim((string)($account[$field] ?? ''));
        if ($value === '') return null;
        $fields[$field] = $value;
    }
    return $fields;
}

// wa.me link prefilled with the order, so staff can match the transfer. Null when
// PAYMENT_CONFIRMATION_WHATSAPP is not configured; the frontend then hides the button.
function buildPaymentConfirmationWhatsAppUrl(string $order_id, int $amount, string $company_name): ?string {
    $number = preg_replace('/\D/', '', PAYMENT_CONFIRMATION_WHATSAPP);
    if ($number === '') return null;

    $text = "Halo, saya sudah melakukan transfer pembayaran langganan Aluria.\n"
        . "No. order: {$order_id}\n"
        . "Perusahaan: {$company_name}\n"
        . "Nominal: Rp " . number_format($amount, 0, ',', '.') . "\n"
        . "Mohon dikonfirmasi. Terima kasih.";
    return 'https://wa.me/' . $number . '?text=' . rawurlencode($text);
}

// Where and how much to transfer for one pending payment, or null when the account is not configured.
function paymentTransferDetails($conn, string $company_id, string $order_id, int $amount): ?array {
    $bank = getBillingBankAccount($conn);
    if ($bank === null) return null;

    $company_id_sql = mysqli_real_escape_string($conn, $company_id);
    $result = mysqli_query($conn, "SELECT company_name FROM " . CORE_SCHEMA . ".app_company
        WHERE company_id = '$company_id_sql' AND app_id = '" . APP_ID . "' LIMIT 1");
    $company = $result ? mysqli_fetch_assoc($result) : null;

    return $bank + [
        'amount'       => $amount,
        'order_id'     => $order_id,
        'whatsapp_url' => buildPaymentConfirmationWhatsAppUrl($order_id, $amount, (string)($company['company_name'] ?? '')),
    ];
}

// A payment as the API returns it: amount as int, and while it is pending the transfer details.
// Used by every endpoint that shows a payment (checkout, resume, status, latest).
function subscriptionPaymentResponse($conn, string $company_id, array $payment): array {
    $payment['amount']   = (int)$payment['amount'];
    $payment['transfer'] = $payment['status'] === 'pending'
        ? paymentTransferDetails($conn, $company_id, (string)$payment['order_id'], $payment['amount'])
        : null;
    return $payment;
}

function expireStaleSubscriptionPayments($conn, $company_id) {
    $now = date('Y-m-d H:i:s');
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".subscription_payment SET status = 'expired', updated_at = '$now'
        WHERE company_id = '$company_id' AND status = 'pending' AND expires_at IS NOT NULL AND expires_at < '$now'");
}

// Creates the pending subscription_payment row and returns the transfer details.
// $package comes from fetchPurchasablePackages(), so the amount is Movira's current effective price.
// Returns ['code' => int, 'message' => string, 'data' => array]; the caller renders it.
function startSubscriptionPayment($conn, string $company_id, array $package, ?string $username): array {
    $company_id       = mysqli_real_escape_string($conn, $company_id);
    $service_id       = mysqli_real_escape_string($conn, $package['service_id']);
    $amount           = (int)$package['service_price'];
    $billing_cycle    = $package['billing_cycle'] === 'yearly' ? 'yearly' : 'monthly';
    $username_escaped = mysqli_real_escape_string($conn, (string)$username);

    expireStaleSubscriptionPayments($conn, $company_id);

    if (getBillingBankAccount($conn) === null) {
        return ['code' => 503, 'message' => 'Rekening pembayaran belum tersedia. Hubungi tim Movira.', 'data' => []];
    }

    $now        = date('Y-m-d H:i:s');
    $expires_at = date('Y-m-d H:i:s', time() + SUBSCRIPTION_PAYMENT_EXPIRES_IN_DAYS * 86400);
    // random_bytes, not uniqid(): uniqid() collides across parallel PHP-FPM workers and is guessable.
    // The ALU-SUB- prefix is kept so existing order lookups and Movira-side reports still match it.
    $payment_id = 'spy_' . bin2hex(random_bytes(10));
    $order_id   = 'ALU-SUB-' . strtoupper(bin2hex(random_bytes(10)));

    $conn->begin_transaction();
    try {
        $dup_result = mysqli_query($conn, "SELECT id AS payment_id, order_id, service_id, amount, expires_at, created_at
            FROM " . APP_SCHEMA . ".subscription_payment
            WHERE company_id = '$company_id' AND status = 'pending' LIMIT 1 FOR UPDATE");
        $dup = $dup_result ? mysqli_fetch_assoc($dup_result) : null;
        if ($dup) {
            $conn->rollback();
            return ['code' => 409, 'message' => 'A payment is already pending for this company',
                'data' => subscriptionPaymentResponse($conn, $company_id, $dup + ['status' => 'pending'])];
        }

        mysqli_query($conn, "INSERT INTO " . APP_SCHEMA . ".subscription_payment
            (id, company_id, service_id, order_id, amount, billing_cycle, status, expires_at, created_by, created_at, updated_at)
            VALUES ('$payment_id', '$company_id', '$service_id', '$order_id', $amount, '$billing_cycle', 'pending', '$expires_at', '$username_escaped', '$now', '$now')");

        $conn->commit();
    } catch (mysqli_sql_exception $e) {
        $conn->rollback();
        if ($e->getCode() === 1062) {
            return ['code' => 409, 'message' => 'A payment is already pending for this company', 'data' => []];
        }
        throw $e;
    } catch (Exception $e) {
        $conn->rollback();
        throw $e;
    }

    insertAuditLog($conn, $company_id, 'subscription', $payment_id, 'checkout_created', $username, "order_id=$order_id service_id=$service_id amount=$amount");

    return ['code' => 201, 'message' => 'Payment created', 'data' => subscriptionPaymentResponse($conn, $company_id, [
        'payment_id'   => $payment_id,
        'order_id'     => $order_id,
        'service_id'   => $package['service_id'],
        'service_name' => $package['service_name'],
        'amount'       => $amount,
        'status'       => 'pending',
        'expires_at'   => $expires_at,
    ])];
}
