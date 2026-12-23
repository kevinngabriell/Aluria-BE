<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';

// Minimal, read-only. Returns the caller's own company identity: company_code
// (the one thing an owner needs to invite an employee; auth/register.php takes
// company_code + OTP, no in-app "invite" exists), plus name and address for
// printed documents (PO detail header). Full company-profile
// editing is a separate, not-yet-built concern.
function getMyCompany($conn, $company_id) {
    $result = mysqli_query($conn, "SELECT company_code, company_name, company_address
        FROM " . CORE_SCHEMA . ".app_company WHERE company_id = '$company_id' LIMIT 1");
    if (!$result || mysqli_num_rows($result) === 0) {
        jsonResponse(404, 'Company not found');
        return;
    }
    jsonResponse(200, 'Company found', mysqli_fetch_assoc($result));
}

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    $conn = getConn();
    $company_id = mysqli_real_escape_string($conn, $company_id);

    if ($method !== 'GET') {
        methodNotAllowed(['GET']);
        exit;
    }

    getMyCompany($conn, $company_id);
} catch (Exception $e) {
    handleModuleException($e);
}
