<?php

namespace App\Support\Website;

/**
 * Derives the accent tokens for the Strength & Conditioning template.
 *
 * The template paints a pure black canvas, and the accent is whatever brand
 * primary the gym has chosen. A dark brand colour therefore has to be lifted
 * before it is used as text, or it disappears into the background, and any
 * surface filled with the accent needs an ink colour picked to match rather
 * than a hardcoded black.
 */
final class StrengthAccentPalette
{
    /** Lawngreen — used when the gym has not set a usable brand primary. */
    private const FALLBACK = '7cfc00';

    /** Relative luminance needed for 4.5:1 against #000000 — and for black ink at 4.5:1. */
    private const MIN_LUMINANCE_ON_BLACK = 0.175;

    /**
     * A fill at least this light carries black ink comfortably (10:1 or better),
     * which is the shipped lime's treatment. Anything below reads as a dark bar,
     * so it takes white ink instead and is deepened until white is readable.
     */
    private const MIN_LUMINANCE_FOR_BLACK_INK = 0.45;

    /** Relative luminance a fill must sit under for white ink to clear 4.5:1. */
    private const MAX_LUMINANCE_FOR_WHITE_INK = 0.178;

    /**
     * @return array{hex: string, r: int, g: int, b: int, fill: string, ink: string}
     */
    public static function from(?string $brandPrimary): array
    {
        [$r, $g, $b] = self::toRgb($brandPrimary);

        if (self::luminance($r, $g, $b) < self::MIN_LUMINANCE_ON_BLACK) {
            [$r, $g, $b] = self::retargetLuminance($r, $g, $b, self::MIN_LUMINANCE_ON_BLACK);
        }

        [$fr, $fg, $fb] = self::fill($r, $g, $b);

        return [
            'hex' => sprintf('#%02x%02x%02x', $r, $g, $b),
            'r' => $r,
            'g' => $g,
            'b' => $b,
            'fill' => sprintf('#%02x%02x%02x', $fr, $fg, $fb),
            'ink' => self::ink($fr, $fg, $fb),
        ];
    }

    /**
     * The accent has two conflicting jobs. As text on the black canvas it has to
     * be light. As a solid fill it has to sit clearly on one side of its own
     * label: light enough for black ink, or deep enough for white ink. A
     * mid-tone accent satisfies neither, so it is deepened for fill use only.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function fill(int $r, int $g, int $b): array
    {
        $luminance = self::luminance($r, $g, $b);

        if ($luminance >= self::MIN_LUMINANCE_FOR_BLACK_INK) {
            return [$r, $g, $b];
        }

        if ($luminance <= self::MAX_LUMINANCE_FOR_WHITE_INK) {
            return [$r, $g, $b];
        }

        return self::retargetLuminance($r, $g, $b, self::MAX_LUMINANCE_FOR_WHITE_INK, atOrAbove: false);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function toRgb(?string $brandPrimary): array
    {
        $hex = strtolower(ltrim(trim((string) $brandPrimary), '#'));

        if (strlen($hex) === 3 && ctype_xdigit($hex)) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        if (strlen($hex) !== 6 || ! ctype_xdigit($hex)) {
            $hex = self::FALLBACK;
        }

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    /**
     * Moves HSL lightness — keeping hue and saturation — until the colour clears
     * the target luminance on the requested side. Luminance rises monotonically
     * with lightness for a fixed hue and saturation, so a binary search lands on
     * the nearest colour that qualifies rather than overshooting by a fixed step.
     *
     * The search runs in continuous space but the result is rounded to 8-bit
     * channels, which can nudge it back across the target, so the rounded colour
     * is checked and walked one step at a time until it genuinely qualifies.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function retargetLuminance(int $r, int $g, int $b, float $target, bool $atOrAbove = true): array
    {
        [$h, $s] = self::rgbToHsl($r, $g, $b);

        $low = 0.0;
        $high = 1.0;

        for ($i = 0; $i < 24; $i++) {
            $mid = ($low + $high) / 2;
            [$mr, $mg, $mb] = self::hslToRgb($h, $s, $mid);

            if (self::luminance($mr, $mg, $mb) < $target) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        $lightness = $atOrAbove ? $high : $low;
        $step = $atOrAbove ? 0.002 : -0.002;
        $qualifies = static fn (float $l): bool => $atOrAbove
            ? self::luminance(...self::hslToRgb($h, $s, $l)) >= $target
            : self::luminance(...self::hslToRgb($h, $s, $l)) <= $target;

        while (! $qualifies($lightness) && $lightness > 0.0 && $lightness < 1.0) {
            $lightness = max(0.0, min(1.0, $lightness + $step));
        }

        return self::hslToRgb($h, $s, $lightness);
    }

    private static function ink(int $r, int $g, int $b): string
    {
        return self::luminance($r, $g, $b) >= self::MIN_LUMINANCE_FOR_BLACK_INK
            ? '#000000'
            : '#ffffff';
    }

    private static function luminance(int $r, int $g, int $b): float
    {
        $channel = static function (int $value): float {
            $v = $value / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
    }

    /**
     * @return array{0: float, 1: float, 2: float}
     */
    private static function rgbToHsl(int $r, int $g, int $b): array
    {
        $rf = (float) $r / 255;
        $gf = (float) $g / 255;
        $bf = (float) $b / 255;

        $max = max($rf, $gf, $bf);
        $min = min($rf, $gf, $bf);
        $l = ($max + $min) / 2;
        $delta = $max - $min;

        // Greyscale — hue and saturation are undefined, and the saturation
        // divisor below would be zero for pure black or pure white.
        if ($delta < 1e-9) {
            return [0.0, 0.0, $l];
        }

        $s = $l > 0.5
            ? $delta / (2 - $max - $min)
            : $delta / ($max + $min);

        $h = match ($max) {
            $rf => fmod(($gf - $bf) / $delta + ($gf < $bf ? 6 : 0), 6),
            $gf => ($bf - $rf) / $delta + 2,
            default => ($rf - $gf) / $delta + 4,
        };

        return [$h / 6, $s, $l];
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function hslToRgb(float $h, float $s, float $l): array
    {
        if ($s < 1e-9) {
            $value = (int) round($l * 255);

            return [$value, $value, $value];
        }

        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;

        $toChannel = static function (float $t) use ($p, $q): int {
            $t = fmod($t, 1.0);

            if ($t < 0) {
                $t += 1;
            }

            $value = match (true) {
                $t < 1 / 6 => $p + ($q - $p) * 6 * $t,
                $t < 1 / 2 => $q,
                $t < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t) * 6,
                default => $p,
            };

            return (int) round($value * 255);
        };

        return [
            $toChannel($h + 1 / 3),
            $toChannel($h),
            $toChannel($h - 1 / 3),
        ];
    }
}
