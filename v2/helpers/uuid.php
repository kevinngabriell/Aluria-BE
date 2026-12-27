<?php
// RFC 4122 version 4 UUID. Moved out of general.php so helpers can use it without loading the
// HTTP entry point (general.php opens a DB connection and starts the request logger on include).

function generateUUID(): string {
    $bytes = random_bytes(16);
    $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
}
