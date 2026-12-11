<?php

namespace App\Services\Vision;

use RuntimeException;

/**
 * Galat dari layanan vision dengan kode aman untuk diteruskan ke pengguna (tanpa rincian internal).
 */
class VisionException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    /** Vision menolak masukan (422): gambar tidak valid. */
    public static function rejected(string $code): self
    {
        return new self($code, 422);
    }

    /** Vision tidak berjalan, salah token, atau memberi jawaban tak terduga. */
    public static function unavailable(string $reason): self
    {
        return new self('vision_unavailable', 503, $reason);
    }

    public function isRejection(): bool
    {
        return $this->status === 422;
    }
}
