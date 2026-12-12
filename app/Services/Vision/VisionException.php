<?php

namespace App\Services\Vision;

use RuntimeException;

/**
 * Galat dari layanan vision dengan kode aman untuk diteruskan ke pengguna (tanpa rincian internal).
 *
 * `errorCode` = kode untuk pengguna (pesan di lang/id/runs.php `errors.*` atau lang/id/upload.php);
 * pesan exception (`getMessage()`) = alasan teknis singkat untuk log (mis. `http_401`, `connection`),
 * tidak pernah berisi isi gambar, teks OCR, atau token.
 */
class VisionException extends RuntimeException
{
    /** Kode aman yang dapat dihasilkan VisionClient selain kode penolakan 422. */
    public const UNAVAILABLE = 'vision_unavailable';

    public const AUTH = 'vision_auth';

    public const BUSY = 'vision_busy';

    public const TIMEOUT = 'vision_timeout';

    public const FAILED = 'vision_error';

    public const BAD_RESPONSE = 'vision_bad_response';

    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        string $reason = '',
        public readonly bool $retryable = false,
    ) {
        parent::__construct($reason !== '' ? $reason : $errorCode);
    }

    /** Vision menolak masukan (422): gambar/parameter tidak valid. Tidak dicoba ulang. */
    public static function rejected(string $code): self
    {
        return new self($code, 422);
    }

    /** Vision tidak berjalan (koneksi ditolak). Dicoba ulang sekali: mungkin sedang dinyalakan. */
    public static function unavailable(string $reason): self
    {
        return new self(self::UNAVAILABLE, 503, $reason, retryable: true);
    }

    /** Token Laravel ≠ token vision (401/403). Tidak dicoba ulang: perlu perbaikan konfigurasi. */
    public static function auth(int $httpStatus): self
    {
        return new self(self::AUTH, 503, 'http_'.$httpStatus);
    }

    /** Vision menolak karena batas permintaan paralel (503). Dicoba ulang. */
    public static function busy(): self
    {
        return new self(self::BUSY, 503, 'http_503', retryable: true);
    }

    public static function timeout(): self
    {
        return new self(self::TIMEOUT, 504, 'timeout', retryable: true);
    }

    /** Galat internal vision (5xx lain). */
    public static function failed(int $httpStatus): self
    {
        return new self(self::FAILED, 502, 'http_'.$httpStatus, retryable: true);
    }

    /** Jawaban vision tidak sesuai kontrak (bukan PNG, JSON rusak, ukuran tak cocok). */
    public static function badResponse(string $reason = 'bad_response'): self
    {
        return new self(self::BAD_RESPONSE, 502, $reason);
    }

    public function isRejection(): bool
    {
        return $this->status === 422;
    }
}
