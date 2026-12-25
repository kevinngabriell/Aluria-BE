<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/notification.php';

// BE-NTF-03: setiap modul yang bisa di-approve lewat link. 'perm' = key yang dicek di case approve/reject
// router modul (null = router tidak mengecek, fungsi approve yang memutuskan). 'finance' = fungsi menerima app_role_id.
const APPROVAL_DISPATCH = [
    'sales_order' => [
        'file' => 'sales/sales-order/index.php', 'perm' => 'sales.so.approve', 'finance' => false,
        'approve' => 'approveSalesOrder', 'reject' => 'rejectSalesOrder',
    ],
    'purchase_order' => [
        'file' => 'purchase/purchase-order/index.php', 'perm' => 'purchase_order.approve', 'finance' => false,
        'approve' => 'approvePurchaseOrder', 'reject' => 'rejectPurchaseOrder',
    ],
    'purchase_invoice' => [
        'file' => 'purchase/purchase-invoice/index.php', 'perm' => 'purchase_invoice.approve', 'finance' => false,
        'approve' => 'approvePurchaseInvoice', 'reject' => 'rejectPurchaseInvoice',
    ],
    'purchase_receive' => [
        'file' => 'purchase/purchase-receive/index.php', 'perm' => 'purchase_receive.approve', 'finance' => false,
        'approve' => 'approvePurchaseReceive', 'reject' => 'rejectPurchaseReceive',
    ],
    'finance_transaction' => [
        'file' => 'finance/finance-transaction/index.php', 'perm' => null, 'finance' => true,
        'approve' => 'approveFinanceTransaction', 'reject' => 'rejectFinanceTransaction',
    ],
    'finance_payment' => [
        'file' => 'finance/finance-payment/index.php', 'perm' => null, 'finance' => true,
        'approve' => 'approveFinancePayment', 'reject' => 'rejectFinancePayment',
    ],
];

function getApprovalToken($conn, $token, $company_id, $username) {
    $token = mysqli_real_escape_string($conn, $token);

    $result = mysqli_query($conn, "SELECT * FROM " . APP_SCHEMA . ".approval_action_token
            WHERE id = '$token' AND company_id = '$company_id' AND deleted_at IS NULL LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Approval link not found');
    }

    $row = mysqli_fetch_assoc($result);

    if ($row['target_user_id'] !== $username) {
        jsonResponse(403, 'This approval link was not issued to your account');
    }
    if ($row['used_at'] !== null) {
        jsonResponse(409, 'This approval link has already been used');
    }
    if (strtotime($row['expires_at']) < time()) {
        jsonResponse(410, 'This approval link has expired');
    }

    return $row;
}

// R2-BE-112: nama pihak, total baris, jumlah item, dan 5 item pertama untuk halaman approval (dan WhatsApp).
// Total SO = qty x harga satuan (sebelum pajak, SO tidak menyimpan total per baris). Total PO = kolom total per baris.
function approvalPartyAndItems($conn, string $module, string $document_id, string $company_id): array {
    $doc_sql = mysqli_real_escape_string($conn, $document_id);
    $cid_sql = mysqli_real_escape_string($conn, $company_id);
    if ($module === 'sales_order') {
        $party_result = mysqli_query($conn, "SELECT c.customer_name AS party_name FROM " . APP_SCHEMA . ".sales_order so
            LEFT JOIN " . APP_SCHEMA . ".customer c ON c.id = so.customer_id
            WHERE so.id = '$doc_sql' AND so.company_id = '$cid_sql' LIMIT 1");
        $items_table = 'sales_order_item';
        $fk          = 'sales_order_id';
        $total_sql   = 'SUM(i.quantity * i.unit_price)';
    } else {
        $party_result = mysqli_query($conn, "SELECT s.supplier_name AS party_name FROM " . APP_SCHEMA . ".purchase_order po
            LEFT JOIN " . APP_SCHEMA . ".supplier s ON s.id = po.supplier_id
            WHERE po.id = '$doc_sql' AND po.company_id = '$cid_sql' LIMIT 1");
        $items_table = 'purchase_order_item';
        $fk          = 'purchase_order_id';
        $total_sql   = 'SUM(i.total)';
    }
    $party_row = $party_result ? mysqli_fetch_assoc($party_result) : null;

    $totals_result = mysqli_query($conn, "SELECT COUNT(*) AS item_count, COALESCE($total_sql, 0) AS items_total
        FROM " . APP_SCHEMA . ".$items_table i WHERE i.$fk = '$doc_sql' AND i.deleted_at IS NULL");
    $totals = $totals_result ? mysqli_fetch_assoc($totals_result) : ['item_count' => 0, 'items_total' => 0];

    $items_result = mysqli_query($conn, "SELECT i.product_name, i.quantity, i.unit_price
        FROM " . APP_SCHEMA . ".$items_table i WHERE i.$fk = '$doc_sql' AND i.deleted_at IS NULL
        ORDER BY i.created_at ASC LIMIT 5");

    return [
        'party_name'  => $party_row['party_name'] ?? null,
        'item_count'  => (int)$totals['item_count'],
        'items_total' => bcadd((string)$totals['items_total'], '0', 2),
        'items'       => $items_result ? mysqli_fetch_all($items_result, MYSQLI_ASSOC) : [],
    ];
}

function getApprovalDocumentSummary($conn, $source_module, $source_document_id, $company_id) {
    $source_document_id = mysqli_real_escape_string($conn, $source_document_id);

    switch ($source_module) {
        case 'sales_order':
            $result = mysqli_query($conn, "SELECT so.id, so.so_display_number AS document_number, so.so_date AS document_date,
                    ss.status_name, so.created_by, so.created_at
                    FROM " . APP_SCHEMA . ".sales_order so
                    LEFT JOIN " . APP_SCHEMA . ".sales_status ss ON ss.id = so.status_id
                    WHERE so.id = '$source_document_id' AND so.company_id = '$company_id' AND so.deleted_at IS NULL LIMIT 1");
            break;
        case 'purchase_order':
            $result = mysqli_query($conn, "SELECT po.id, po.po_display_number AS document_number, po.po_date AS document_date,
                    ps.status_name, po.created_by, po.created_at
                    FROM " . APP_SCHEMA . ".purchase_order po
                    LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = po.status_id
                    WHERE po.id = '$source_document_id' AND po.company_id = '$company_id' AND po.deleted_at IS NULL LIMIT 1");
            break;
        case 'purchase_invoice':
            $result = mysqli_query($conn, "SELECT pi.id, pi.invoice_display_number AS document_number, pi.invoice_date AS document_date,
                    ps.status_name, pi.created_by, pi.created_at
                    FROM " . APP_SCHEMA . ".purchase_invoice pi
                    LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pi.status_id
                    WHERE pi.id = '$source_document_id' AND pi.company_id = '$company_id' AND pi.deleted_at IS NULL LIMIT 1");
            break;
        case 'purchase_receive':
            $result = mysqli_query($conn, "SELECT pr.id, po.po_display_number AS document_number, pr.receiving_date AS document_date,
                    ps.status_name, pr.created_by, pr.created_at
                    FROM " . APP_SCHEMA . ".purchase_receive pr
                    LEFT JOIN " . APP_SCHEMA . ".purchase_order po ON po.id = pr.purchase_order_id
                    LEFT JOIN " . APP_SCHEMA . ".purchase_status ps ON ps.id = pr.status_id
                    WHERE pr.id = '$source_document_id' AND pr.company_id = '$company_id' AND pr.deleted_at IS NULL LIMIT 1");
            break;
        case 'finance_transaction':
            $result = mysqli_query($conn, "SELECT ft.id, ft.voucher_number AS document_number, ft.transaction_date AS document_date,
                    ft.transaction_status AS status_name, ft.created_by, ft.created_at,
                    ft.approved_by_owner_id, ft.approved_by_owner_at, ft.approved_by_treasury_id, ft.approved_by_treasury_at
                    FROM " . APP_SCHEMA . ".finance_transaction ft
                    WHERE ft.id = '$source_document_id' AND ft.company_id = '$company_id' AND ft.deleted_at IS NULL LIMIT 1");
            break;
        case 'finance_payment':
            $result = mysqli_query($conn, "SELECT fp.id, fp.invoice_number AS document_number, fp.payment_date AS document_date,
                    fp.transaction_status AS status_name, fp.created_by, fp.created_at,
                    fp.approved_by_owner_id, fp.approved_by_owner_at, fp.approved_by_treasury_id, fp.approved_by_treasury_at
                    FROM " . APP_SCHEMA . ".finance_payment fp
                    WHERE fp.id = '$source_document_id' AND fp.company_id = '$company_id' AND fp.deleted_at IS NULL LIMIT 1");
            break;
        default:
            return null;
    }

    if (!$result || mysqli_num_rows($result) === 0) return null;

    $document = mysqli_fetch_assoc($result);
    $document['created_by_name'] = resolveDisplayName($conn, $document['created_by']);

    // R2-BE-112: penyetuju perlu tahu pihak, total, dan isi dokumen tanpa membuka aplikasi.
    if (in_array($source_module, ['sales_order', 'purchase_order'], true)) {
        $document = array_merge($document, approvalPartyAndItems($conn, $source_module, $source_document_id, $company_id));
    }

    if (in_array($source_module, ['finance_transaction', 'finance_payment'], true)) {
        $owner_signed    = $document['approved_by_owner_id'] !== null;
        $treasury_signed = $document['approved_by_treasury_id'] !== null;
        $document['dual_approval_progress'] = [
            'owner_signed'      => $owner_signed,
            'owner_name'        => $owner_signed ? resolveDisplayName($conn, $document['approved_by_owner_id']) : null,
            'treasury_signed'   => $treasury_signed,
            'treasury_name'     => $treasury_signed ? resolveDisplayName($conn, $document['approved_by_treasury_id']) : null,
            'summary'           => (($owner_signed ? 1 : 0) + ($treasury_signed ? 1 : 0)) . '/2 approvers signed',
        ];
    }

    return $document;
}

function viewApproval($conn, $token, $company_id, $username) {
    $token_row = getApprovalToken($conn, $token, $company_id, $username);

    $document = getApprovalDocumentSummary($conn, $token_row['source_module'], $token_row['source_document_id'], $company_id);
    if (!$document) {
        jsonResponse(404, 'The document this link points to no longer exists');
        return;
    }

    $terminal_statuses = ['Approved', 'Rejected', 'posted', 'rejected'];
    if (in_array($document['status_name'], $terminal_statuses, true)) {
        jsonResponse(409, "This document has already been {$document['status_name']} — nothing left to do here", [
            'source_module'      => $token_row['source_module'],
            'source_document_id' => $token_row['source_document_id'],
            'document'           => $document,
        ]);
        return;
    }

    jsonResponse(200, 'Approval link is valid', [
        'source_module'      => $token_row['source_module'],
        'source_document_id' => $token_row['source_document_id'],
        'document'           => $document,
    ]);
}

// BE-NTF-03: klaim token secara atomik SEBELUM endpoint approval dipanggil. Hanya satu request yang
// bisa mengklaim (UPDATE ... WHERE used_at IS NULL, lalu cek affected_rows). Dua klik cepat atau dua
// tab tidak bisa sama-sama mengeksekusi approval. Klaim dilepas lagi kalau approval gagal.
function claimApprovalToken($conn, $token, $company_id, $username): bool {
    $token_sql = mysqli_real_escape_string($conn, $token);
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".approval_action_token SET used_at = NOW()
            WHERE id = '$token_sql' AND company_id = '$company_id' AND target_user_id = '$username'
              AND used_at IS NULL AND deleted_at IS NULL AND expires_at > NOW()");
    return mysqli_affected_rows($conn) === 1;
}

function releaseApprovalToken($conn, $token): void {
    $token_sql = mysqli_real_escape_string($conn, $token);
    mysqli_query($conn, "UPDATE " . APP_SCHEMA . ".approval_action_token SET used_at = NULL
            WHERE id = '$token_sql'");
}

// BE-NTF-03: approve/reject dipanggil langsung di proses ini, tanpa HTTP ke diri sendiri (dulu curl ke
// /api/v2/<modul>). Modul dimuat sebagai library (router-nya di-skip), lalu fungsi approve/reject-nya
// dipanggil. Respons modul ditangkap sebagai InternalResponseSignal, jadi audit, notifikasi, dan kode
// status tetap sama seperti jalur form.
function runApprovalInternal(array $spec, string $sub_action, string $document_id, array $input, $conn,
                             string $company_id, string $username, $app_role_id): array {
    $GLOBALS['aluria_internal_call'] = true;
    try {
        require_once __DIR__ . '/../' . $spec['file'];

        try {
            if ($spec['perm'] !== null && !userHasPermission($conn, $app_role_id, $spec['perm'])) {
                jsonResponse(403, "You do not have permission to $sub_action this record");
            }
            $fn = $spec[$sub_action];
            if ($spec['finance']) {
                $fn($conn, $document_id, $input, $username, $app_role_id, $company_id);
            } else {
                $fn($conn, $document_id, $input, $username, $company_id);
            }
        } catch (Exception $e) {
            handleModuleException($e);
        }

        jsonResponse(500, 'Approval produced no response');
    } catch (InternalResponseSignal $signal) {
        // Setiap jalur error di modul sudah rollback sebelum membalas. Ini jaring pengaman supaya
        // klaim token dan invalidasi di bawah tidak ikut berada di transaksi yang masih terbuka.
        if ($signal->status >= 400) {
            mysqli_rollback($conn);
        }
        return ['code' => $signal->status, 'message' => $signal->responseMessage, 'data' => $signal->payload];
    } finally {
        $GLOBALS['aluria_internal_call'] = false;
    }
}

function executeApproval($conn, $token, $sub_action, $input, $company_id, $username, $app_role_id) {
    $token_row = getApprovalToken($conn, $token, $company_id, $username);

    $spec = APPROVAL_DISPATCH[$token_row['source_module']] ?? null;
    if (!$spec) {
        jsonResponse(500, 'Unsupported source_module on this token');
        return;
    }

    if (!claimApprovalToken($conn, $token, $company_id, $username)) {
        jsonResponse(409, 'This approval link has already been used');
        return;
    }

    // approval_otp ikut diteruskan supaya MFA step-up (helpers/approval_step_up.php) bisa diselesaikan dari link.
    $result = runApprovalInternal($spec, $sub_action, $token_row['source_document_id'], [
        'notes'        => $input['notes'] ?? $input['reason'] ?? null,
        'approval_otp' => $input['approval_otp'] ?? null,
    ], $conn, $company_id, $username, $app_role_id);

    if ($result['code'] >= 200 && $result['code'] < 300) {
        // Token sudah terklaim di atas. Token lain untuk dokumen yang sama ikut ditutup.
        invalidateApprovalTokens($conn, $token_row['source_module'], $token_row['source_document_id'], $token);
    } else {
        // Approval tidak terjadi, jadi klaim dilepas. Pengguna bisa mencoba lagi dengan link yang sama.
        releaseApprovalToken($conn, $token);
    }

    jsonResponse($result['code'] ?: 500, $result['message'], $result['data'] ?? []);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;
$username   = currentActorId($authUser);
$app_role_id = $authUser['app_role_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

$token      = !empty(route_action()) ? route_action() : null;
$sub_action = route_param(4);

if (!$token) {
    jsonResponse(404, 'Route not found');
    exit;
}

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);
    $username = mysqli_real_escape_string($conn, $username);

    if ($sub_action === '') {
        if ($method !== 'GET') { methodNotAllowed(['GET']); }
        viewApproval($conn, $token, $company_id, $username);

    } elseif (in_array($sub_action, ['approve', 'reject'], true)) {
        if ($method !== 'PATCH') { methodNotAllowed(['PATCH']); }
        $input = json_decode(file_get_contents('php://input'), true) ?? [];
        executeApproval($conn, $token, $sub_action, $input, $company_id, $username, $app_role_id);

    } else {
        jsonResponse(404, 'Route not found');
    }

} catch (Exception $e) {
    handleModuleException($e);
}
