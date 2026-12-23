<?php

// Error aturan bisnis (BE-TRX-16, BE-TRX-21): induk belum Approved, qty melebihi sisa dokumen,
// periode akuntansi sudah ditutup, dan sejenisnya. Kode exception = kode HTTP yang dikembalikan
// ke client. Ditangkap di withDocumentLock() dan handleModuleException(), jadi tidak berubah
// menjadi 500 generik.
class BusinessRuleException extends RuntimeException {
    public function __construct(string $message, int $http_code = 409) {
        parent::__construct($message, $http_code);
    }
}
