<?php
// Object-storage keys for uploaded files. Kept out of files/index.php so the tenant rule can be
// tested without running the endpoint (which dispatches on include).

// Keys are always "{company_id}/{folder}/{uuid}.{ext}" so a company can only ever touch its own
// objects. The trailing slash matters: company "comp-1" must not match a key for "comp-10".
// Satu-satunya definisi aturan ini (R2-BE-119): files/index.php dan master/document-watermark memakainya.
function validOwnedKey(string $key, string $company_id): bool {
    return $key !== ''
        && strlen($key) <= 512
        && $company_id !== ''
        && !str_contains($key, '..')
        && str_starts_with($key, $company_id . '/');
}
