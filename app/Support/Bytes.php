<?php

namespace App\Support;

final class Bytes
{
    /** Ukuran berkas yang mudah dibaca, format Indonesia (koma desimal). */
    public static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $value = (float) $bytes;
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return $i === 0 ? "{$bytes} B" : number_format($value, 1, ',', '.').' '.$units[$i];
    }
}
