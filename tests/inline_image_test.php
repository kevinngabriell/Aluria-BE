<?php
/**
 * Regression test for BE-MST-08: inline base64 images are size-checked and sniffed before storage.
 * Run: php tests/inline_image_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/v2/helpers/inline_image.php';

$failures = 0;
$passes   = 0;
$expect = function (bool $actual, bool $expected, string $label) use (&$failures, &$passes): void {
    if ($actual === $expected) {
        $passes++;
    } else {
        $failures++;
        echo "FAIL: $label (expected " . var_export($expected, true) . ")\n";
    }
};
$accepted = fn($value, int $max = INLINE_IMAGE_MAX_BYTES): bool => isset(decodeInlineImage($value, 'image', $max)['data']);

// 1x1 PNG
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
$expect($accepted($png), true, 'png: accepted');
$expect(decodeInlineImage($png, 'image')['data'] === base64_decode($png), true, 'png: decoded bytes returned');

// JPEG and WebP magic bytes
$expect($accepted(base64_encode("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00")), true, 'jpeg: accepted');
$expect($accepted(base64_encode("RIFF\x10\x00\x00\x00WEBPVP8 ")), true, 'webp: accepted');

// Rejected content, even though it is valid base64
$svg = base64_encode('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');
$expect($accepted($svg), false, 'svg: rejected (script-capable)');
$html = base64_encode('<html><script>alert(1)</script></html>');
$expect($accepted($html), false, 'html: rejected');
$expect($accepted(base64_encode('just some text')), false, 'plain text: rejected');

// MIME claimed by the client is never trusted: a data URI header does not change the result
$expect($accepted('data:image/png;base64,' . base64_encode('<html></html>')), false, 'data URI header ignored');

// Malformed and non-string input
$expect($accepted('@@@not base64@@@'), false, 'invalid base64: rejected');
$expect($accepted(''), false, 'empty string: rejected');
$expect($accepted(['x']), false, 'array input: rejected');
$expect($accepted(null), false, 'null: rejected');

// Size limit: checked before decode, and on the decoded length
$small_max = 30;
$expect($accepted($png, 10), false, 'size: over a 10-byte limit rejected');
$expect(decodeInlineImage(str_repeat('A', 1000), 'image', $small_max)['code'] === 413, true, 'size: oversized input gets 413');
$expect(decodeInlineImage(str_repeat('A', 4 * 1024 * 1024), 'image')['code'] === 413, true, 'size: 4 MB of base64 gets 413');
$expect($accepted($png, 1024), true, 'size: within limit accepted');

echo "inline_image_test: $passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
