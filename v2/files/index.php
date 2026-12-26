<?php

require_once __DIR__ . '/../general.php';
require_once __DIR__ . '/../connection/db.php';
require_once __DIR__ . '/../helpers/object_storage.php';
require_once __DIR__ . '/../helpers/permission.php';
require_once __DIR__ . '/../helpers/audit_log.php';
require_once __DIR__ . '/../helpers/file_keys.php';

const FILE_MAX_BYTES = 10 * 1024 * 1024;

// Total file aktif per perusahaan (R2-BE-120). Default 1 GB, bisa diubah lewat FILE_COMPANY_QUOTA_MB di .env.
const FILE_COMPANY_QUOTA_MB_DEFAULT = 1024;

function fileCompanyQuotaBytes(): int {
    $mb = (int)(getenv('FILE_COMPANY_QUOTA_MB') ?: ($_ENV['FILE_COMPANY_QUOTA_MB'] ?? FILE_COMPANY_QUOTA_MB_DEFAULT));
    return max(1, $mb) * 1024 * 1024;
}

// Jumlah byte file aktif (belum dihapus) milik perusahaan. Dipakai untuk memeriksa kuota sebelum upload.
function fileCompanyUsedBytes($conn, string $company_id): int {
    $row = dbOne($conn, "SELECT COALESCE(SUM(file_size), 0) AS used FROM " . APP_SCHEMA . ".file_object
        WHERE company_id = ? AND deleted_at IS NULL", [$company_id]);
    return (int)($row['used'] ?? 0);
}

// extension => [Content-Type stored on the object, MIME types libmagic may report for the real bytes].
// The extension alone is never trusted: the bytes must match one of the detected types (BE-CORE-13).
const FILE_ALLOWED_EXT = [
    'pdf'  => ['application/pdf', ['application/pdf']],
    'png'  => ['image/png', ['image/png']],
    'jpg'  => ['image/jpeg', ['image/jpeg']],
    'jpeg' => ['image/jpeg', ['image/jpeg']],
    'gif'  => ['image/gif', ['image/gif']],
    'webp' => ['image/webp', ['image/webp']],
    'doc'  => ['application/msword', ['application/msword', 'application/x-ole-storage', 'application/vnd.ms-office']],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['application/zip', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']],
    'xls'  => ['application/vnd.ms-excel', ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/vnd.ms-office']],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['application/zip', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']],
    'csv'  => ['text/csv', ['text/plain', 'text/csv', 'application/csv']],
    'txt'  => ['text/plain', ['text/plain']],
];

// Upload module => permission required to upload into it and to delete its files.
// null = any authenticated user of the company; only the uploader may delete.
const FILE_MODULES = [
    'general'            => null,
    'document_watermark' => 'master.document_watermark.manage',
    'document_signature' => 'master.document_signature.manage',
    'document_center'    => 'master.document_center.manage',
];

function actorName(array $authUser): string {
    return (string)(currentActorId($authUser));
}

function detectMimeType(string $path): string {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime  = $finfo ? (string)finfo_file($finfo, $path) : '';
    return strtolower($mime);
}

function uploadFile(array $authUser, string $company_id): void {
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        jsonResponse(400, 'file is required (multipart/form-data field "file")');
        return;
    }
    $file = $_FILES['file'];
    if ($file['size'] > FILE_MAX_BYTES) {
        jsonResponse(400, 'File is too large (max 10 MB)');
        return;
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!isset(FILE_ALLOWED_EXT[$ext])) {
        jsonResponse(400, 'File type is not allowed');
        return;
    }
    [$contentType, $detectedTypes] = FILE_ALLOWED_EXT[$ext];
    if (!in_array(detectMimeType($file['tmp_name']), $detectedTypes, true)) {
        jsonResponse(400, 'File content does not match its extension');
        return;
    }

    $conn     = getConn();
    $username = actorName($authUser);
    $module   = strtolower(trim((string)($_POST['module'] ?? 'general')));
    if (!array_key_exists($module, FILE_MODULES)) {
        jsonResponse(400, 'Unknown file module');
        return;
    }
    $perm = FILE_MODULES[$module];
    if ($perm !== null && !userHasPermission($conn, $authUser['app_role_id'] ?? null, $perm)) {
        jsonResponse(403, 'You do not have permission to upload files for this module');
        return;
    }
    $refId = trim((string)($_POST['ref_id'] ?? ''));
    if (strlen($refId) > 64) {
        jsonResponse(400, 'ref_id is too long (max 64 characters)');
        return;
    }
    $refId = $refId === '' ? null : $refId;

    $folder  = preg_replace('/[^a-z0-9_-]/', '', strtolower($_POST['folder'] ?? 'general')) ?: 'general';
    $key     = "$company_id/$folder/" . generateUUID() . ".$ext";
    $content = file_get_contents($file['tmp_name']);
    if ($content === false) {
        jsonResponse(400, 'File could not be read');
        return;
    }
    $size     = strlen($content);
    $sha256   = hash('sha256', $content);
    $fileName = substr(basename($file['name']), 0, 255);

    // R2-BE-120: kuota per perusahaan dicek sebelum objek ditulis. Cek dan tulis tidak dikunci bersama,
    // jadi dua upload paralel yang tepat di batas kuota bisa melewatinya sedikit.
    if (fileCompanyUsedBytes($conn, $company_id) + $size > fileCompanyQuotaBytes()) {
        jsonResponse(413, 'Storage quota for this company is full. Delete unused files or contact your administrator.');
        return;
    }

    s3PutObject($key, $content, $contentType);

    $fileId = generateUUID();
    try {
        $stmt = $conn->prepare("INSERT INTO " . APP_SCHEMA . ".file_object
            (id, company_id, file_key, file_name, content_type, file_size, sha256, module, ref_id, uploaded_by, uploaded_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param('sssssissss', $fileId, $company_id, $key, $fileName, $contentType, $size, $sha256, $module, $refId, $username);
        $stmt->execute();
        $stmt->close();
        insertAuditLog($conn, $company_id, 'files', $fileId, 'upload', $username, "module=$module key=$key");
    } catch (Throwable $e) {
        // No metadata row means no owner and no audit trail, so don't keep the object.
        try {
            s3DeleteObject($key);
        } catch (RuntimeException $cleanup) {
            error_log("files: orphan object $key after metadata failure: " . $cleanup->getMessage());
        }
        throw $e;
    }

    jsonResponse(201, 'File uploaded successfully', [
        'key'          => $key,
        'file_name'    => $fileName,
        'file_size'    => $size,
        'content_type' => $contentType,
        'module'       => $module,
        'ref_id'       => $refId,
    ]);
}

function deleteFile(array $authUser, string $company_id): void {
    $key = (string)($_GET['key'] ?? '');
    if (!validOwnedKey($key, $company_id)) {
        jsonResponse(400, 'A valid key is required');
        return;
    }

    $conn     = getConn();
    $username = actorName($authUser);

    // Objects uploaded before file_object existed have no row and cannot be deleted through this endpoint.
    $stmt = $conn->prepare("SELECT id, module, uploaded_by FROM " . APP_SCHEMA . ".file_object
        WHERE company_id = ? AND file_key = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->bind_param('ss', $company_id, $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        jsonResponse(404, 'File not found');
        return;
    }

    $perm       = FILE_MODULES[$row['module']] ?? null;
    $isUploader = $row['uploaded_by'] === $username;
    $canManage  = $perm !== null && userHasPermission($conn, $authUser['app_role_id'] ?? null, $perm);
    if (!$isUploader && !$canManage) {
        jsonResponse(403, 'You do not have permission to delete this file');
        return;
    }

    // Storage first: if it fails the row stays live and the caller can retry.
    s3DeleteObject($key);

    $stmt = $conn->prepare("UPDATE " . APP_SCHEMA . ".file_object SET deleted_by = ?, deleted_at = NOW() WHERE id = ?");
    $stmt->bind_param('ss', $username, $row['id']);
    $stmt->execute();
    $stmt->close();
    insertAuditLog($conn, $company_id, 'files', $row['id'], 'delete', $username, "module={$row['module']} key=$key");

    jsonResponse(200, 'File deleted successfully');
}

// R2-BE-120: izin GET mengikuti modul asal file, bukan hanya kepemilikan perusahaan.
// File tanpa baris file_object tidak bisa dicek modulnya, jadi ditolak (fail closed), sama seperti delete.
function issueFileUrl(array $authUser, string $company_id): void {
    $key = (string)($_GET['key'] ?? '');
    if (!validOwnedKey($key, $company_id)) {
        jsonResponse(400, 'A valid key is required');
        return;
    }

    $conn = getConn();
    $stmt = $conn->prepare("SELECT module FROM " . APP_SCHEMA . ".file_object
        WHERE company_id = ? AND file_key = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->bind_param('ss', $company_id, $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        jsonResponse(404, 'File not found');
        return;
    }

    $module = (string)$row['module'];
    if (!array_key_exists($module, FILE_MODULES)) {
        jsonResponse(403, 'You do not have permission to access this file');
        return;
    }
    $perm = FILE_MODULES[$module];
    if ($perm !== null && !userHasPermission($conn, $authUser['app_role_id'] ?? null, $perm)) {
        jsonResponse(403, 'You do not have permission to access this file');
        return;
    }

    jsonResponse(200, 'File URL generated', ['url' => s3PresignGetUrl($key), 'expires_in' => 300]);
}

// ── Dispatch ──────────────────────────────────────────────────────────────────

$authUser   = requireAuth();
$method     = $_SERVER['REQUEST_METHOD'];
$company_id = $authUser['company_id'] ?? null;

if (!$company_id) {
    jsonResponse(400, 'company_id is required');
    exit;
}

try {
    switch ($method) {
        case 'POST':
            uploadFile($authUser, $company_id);
            break;
        case 'GET':
            issueFileUrl($authUser, $company_id);
            break;
        case 'DELETE':
            deleteFile($authUser, $company_id);
            break;
        default:
            methodNotAllowed(['GET', 'POST', 'DELETE']);
    }
} catch (RuntimeException $e) {
    error_log('files endpoint: ' . $e->getMessage());
    jsonResponse(503, 'File storage is temporarily unavailable. Please try again.');
}
