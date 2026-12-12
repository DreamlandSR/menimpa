<?php

namespace App\Runs;

use RuntimeException;

/**
 * Dilempar handler saat hasilnya tidak lagi berlaku (mis. patch LaMa, tetapi area sudah diubah pengguna):
 * run berakhir `superseded` tanpa menyimpan apa pun. `$reason` = kode teknis singkat untuk result/log.
 */
final class RunSuperseded extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
