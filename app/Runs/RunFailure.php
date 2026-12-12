<?php

namespace App\Runs;

use RuntimeException;

/**
 * Kegagalan run yang sudah diperkirakan, dengan kode aman (pesan di lang/id/runs.php `errors.*`).
 * Pesan exception hanya untuk log: jangan memuat isi gambar, teks OCR lengkap, atau rahasia.
 */
class RunFailure extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $reason = '')
    {
        parent::__construct($reason !== '' ? $reason : $errorCode);
    }
}
