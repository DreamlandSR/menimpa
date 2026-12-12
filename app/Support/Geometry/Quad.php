<?php

namespace App\Support\Geometry;

/**
 * Poligon 4 titik area teks (urutan tl, tr, br, bl; koordinat piksel gambar asli).
 */
final class Quad
{
    /** Luas minimum (px²) agar area tidak berupa garis/titik. */
    public const MIN_AREA = 16.0;

    /**
     * Masalah geometri pertama, atau null bila valid: `out_of_bounds`, `too_small`, `self_intersecting`.
     *
     * @param  list<array{0: float|int, 1: float|int}>  $points
     */
    public static function problem(array $points, int $width, int $height): ?string
    {
        foreach ($points as [$x, $y]) {
            if ($x < 0 || $y < 0 || $x > $width || $y > $height) {
                return 'out_of_bounds';
            }
        }
        if (self::intersects($points[0], $points[1], $points[2], $points[3])
            || self::intersects($points[1], $points[2], $points[3], $points[0])) {
            return 'self_intersecting';
        }
        if (abs(self::signedArea($points)) < self::MIN_AREA) {
            return 'too_small';
        }

        return null;
    }

    /**
     * @param  list<array{0: float|int, 1: float|int}>  $points
     */
    public static function signedArea(array $points): float
    {
        $sum = 0.0;
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $n];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return $sum / 2;
    }

    /**
     * Persegi panjang berotasi terkecil yang memuat semua titik (rotating calipers pada convex hull),
     * diurutkan tl, tr, br, bl dan dijepit ke batas gambar. Dipakai untuk poligon blok gabungan.
     *
     * @param  list<array{0: float|int, 1: float|int}>  $points
     * @return list<array{0: float, 1: float}>
     */
    public static function minAreaRect(array $points, int $width, int $height): array
    {
        $hull = self::hull($points);
        $best = null;
        $count = count($hull);
        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $hull[$i];
            [$x2, $y2] = $hull[($i + 1) % $count];
            $len = hypot($x2 - $x1, $y2 - $y1);
            if ($len < 1e-9) {
                continue;
            }
            $ux = ($x2 - $x1) / $len;
            $uy = ($y2 - $y1) / $len;
            $minA = $minB = INF;
            $maxA = $maxB = -INF;
            foreach ($hull as [$x, $y]) {
                $a = $x * $ux + $y * $uy;
                $b = -$x * $uy + $y * $ux;
                $minA = min($minA, $a);
                $maxA = max($maxA, $a);
                $minB = min($minB, $b);
                $maxB = max($maxB, $b);
            }
            $area = ($maxA - $minA) * ($maxB - $minB);
            // Utamakan sisi mendatar bila luasnya setara (blok teks lurus tetap tegak lurus sumbu).
            $tilt = abs($uy);
            if ($best === null || $area < $best['area'] - 1e-6 || (abs($area - $best['area']) <= 1e-6 && $tilt < $best['tilt'])) {
                $best = compact('area', 'tilt', 'ux', 'uy', 'minA', 'maxA', 'minB', 'maxB');
            }
        }
        if ($best === null) {
            $x = (float) ($points[0][0] ?? 0);
            $y = (float) ($points[0][1] ?? 0);

            return [[$x, $y], [$x, $y], [$x, $y], [$x, $y]];
        }

        $corner = fn (float $a, float $b): array => [
            $a * $best['ux'] - $b * $best['uy'],
            $a * $best['uy'] + $b * $best['ux'],
        ];
        $corners = [
            $corner($best['minA'], $best['minB']),
            $corner($best['maxA'], $best['minB']),
            $corner($best['maxA'], $best['maxB']),
            $corner($best['minA'], $best['maxB']),
        ];

        return array_map(
            fn (array $p): array => [round(min(max($p[0], 0.0), $width), 1), round(min(max($p[1], 0.0), $height), 1)],
            self::order($corners),
        );
    }

    /**
     * Urutkan 4 titik menjadi tl, tr, br, bl (sama dengan order_quad di vision).
     *
     * @param  list<array{0: float, 1: float}>  $pts
     * @return list<array{0: float, 1: float}>
     */
    public static function order(array $pts): array
    {
        $sum = array_map(fn ($p) => $p[0] + $p[1], $pts);
        $diff = array_map(fn ($p) => $p[1] - $p[0], $pts);

        return [
            $pts[array_keys($sum, min($sum))[0]],
            $pts[array_keys($diff, min($diff))[0]],
            $pts[array_keys($sum, max($sum))[0]],
            $pts[array_keys($diff, max($diff))[0]],
        ];
    }

    /**
     * Convex hull (monotone chain).
     *
     * @param  list<array{0: float|int, 1: float|int}>  $points
     * @return list<array{0: float, 1: float}>
     */
    private static function hull(array $points): array
    {
        $pts = array_map(fn ($p) => [(float) $p[0], (float) $p[1]], $points);
        usort($pts, fn ($a, $b) => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        if (count($pts) < 3) {
            return $pts;
        }
        $cross = fn ($o, $a, $b) => ($a[0] - $o[0]) * ($b[1] - $o[1]) - ($a[1] - $o[1]) * ($b[0] - $o[0]);
        $lower = [];
        foreach ($pts as $p) {
            while (count($lower) >= 2 && $cross($lower[count($lower) - 2], $lower[count($lower) - 1], $p) <= 0) {
                array_pop($lower);
            }
            $lower[] = $p;
        }
        $upper = [];
        foreach (array_reverse($pts) as $p) {
            while (count($upper) >= 2 && $cross($upper[count($upper) - 2], $upper[count($upper) - 1], $p) <= 0) {
                array_pop($upper);
            }
            $upper[] = $p;
        }
        array_pop($lower);
        array_pop($upper);

        return array_merge($lower, $upper);
    }

    /**
     * Apakah ruas p1–p2 dan p3–p4 saling memotong (tidak termasuk hanya bersentuhan di ujung).
     *
     * @param  array{0: float|int, 1: float|int}  $p1
     * @param  array{0: float|int, 1: float|int}  $p2
     * @param  array{0: float|int, 1: float|int}  $p3
     * @param  array{0: float|int, 1: float|int}  $p4
     */
    private static function intersects(array $p1, array $p2, array $p3, array $p4): bool
    {
        $d = fn ($a, $b, $c) => ($b[0] - $a[0]) * ($c[1] - $a[1]) - ($b[1] - $a[1]) * ($c[0] - $a[0]);
        $d1 = $d($p3, $p4, $p1);
        $d2 = $d($p3, $p4, $p2);
        $d3 = $d($p1, $p2, $p3);
        $d4 = $d($p1, $p2, $p4);

        return (($d1 > 0 && $d2 < 0) || ($d1 < 0 && $d2 > 0)) && (($d3 > 0 && $d4 < 0) || ($d3 < 0 && $d4 > 0));
    }
}
