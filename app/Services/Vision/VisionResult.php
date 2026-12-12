<?php

namespace App\Services\Vision;

/**
 * Jawaban vision yang sudah diperiksa bentuknya: JSON (`data`) atau berkas biner (`body`, mis. PNG)
 * dengan ringkasan di header `X-Result` (`data`). ARSITEKTUR §6.3 "Format pertukaran".
 */
final readonly class VisionResult
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public array $data,
        public ?string $body = null,
        public string $contentType = 'application/json',
        public int $durationMs = 0,
    ) {}

    public function isBinary(): bool
    {
        return $this->body !== null;
    }
}
