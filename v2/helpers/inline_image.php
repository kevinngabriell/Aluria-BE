<?php
// Gambar base64 yang dikirim langsung di JSON (BE-MST-08). Data URI dan MIME dari klien tidak
// dipercaya: panjang dicek sebelum decode, lalu isi bytes dicek dengan finfo. SVG dan HTML ditolak
// karena bisa membawa script yang tersimpan lalu disajikan ke browser (stored XSS).

const INLINE_IMAGE_MAX_BYTES = 2 * 1024 * 1024;
const INLINE_IMAGE_MIME_TYPES = ['image/png', 'image/jpeg', 'image/webp'];

/**
 * Decode dan validasi satu gambar base64.
 * Hasil: ['data' => string] bila valid, atau ['code' => int, 'error' => string] untuk jsonResponse().
 */
function decodeInlineImage($value, string $field, int $max_bytes = INLINE_IMAGE_MAX_BYTES): array {
    $invalid = ['code' => 400, 'error' => "$field must be a valid base64 encoded string"];
    if (!is_string($value) || $value === '') {
        return $invalid;
    }

    // Base64 memakai 4 karakter per 3 byte. Tolak sebelum decode agar payload besar tidak mengisi memori.
    $max_chars = (int)ceil($max_bytes / 3) * 4;
    if (strlen($value) > $max_chars) {
        return ['code' => 413, 'error' => "$field must be " . intdiv($max_bytes, 1024 * 1024) . ' MB or smaller'];
    }

    $data = base64_decode($value, true);
    if ($data === false || $data === '') {
        return $invalid;
    }
    if (strlen($data) > $max_bytes) {
        return ['code' => 413, 'error' => "$field must be " . intdiv($max_bytes, 1024 * 1024) . ' MB or smaller'];
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data);
    if (!in_array($mime, INLINE_IMAGE_MIME_TYPES, true)) {
        return ['code' => 400, 'error' => "$field must be a PNG, JPEG or WebP image"];
    }

    return ['data' => $data];
}
