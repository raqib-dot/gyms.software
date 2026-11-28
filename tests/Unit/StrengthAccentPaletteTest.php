<?php

namespace Tests\Unit;

use App\Support\Website\StrengthAccentPalette;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StrengthAccentPaletteTest extends TestCase
{
    public function test_it_leaves_the_template_default_lime_untouched(): void
    {
        $palette = StrengthAccentPalette::from('#d6ff3f');

        $this->assertSame('#d6ff3f', $palette['hex']);
        $this->assertSame([214, 255, 63], [$palette['r'], $palette['g'], $palette['b']]);
        $this->assertSame('#d6ff3f', $palette['fill']);
        $this->assertSame('#000000', $palette['ink']);
    }

    /**
     * A mid-tone accent is light enough to beat white ink on contrast alone, but
     * black text on it still reads as a dark bar — the fill has to be deepened
     * so the label can be white.
     *
     * @return array<string, array{0: string}>
     */
    public static function midToneBrandPrimaryProvider(): array
    {
        return [
            'emerald 600' => ['#059669'],
            'green 600' => ['#16a34a'],
            'teal 600' => ['#0d9488'],
            'yellow 600' => ['#ca8a04'],
            'orange 600' => ['#ea580c'],
            'green 500' => ['#22c55e'],
        ];
    }

    #[DataProvider('midToneBrandPrimaryProvider')]
    public function test_a_mid_tone_accent_is_deepened_for_fills_and_takes_white_ink(string $brandPrimary): void
    {
        $palette = StrengthAccentPalette::from($brandPrimary);

        $this->assertSame('#ffffff', $palette['ink'], "{$brandPrimary} should not take black ink on a dark fill");
        $this->assertNotSame($palette['hex'], $palette['fill'], "{$brandPrimary} should be deepened for fill use");

        $this->assertGreaterThanOrEqual(
            4.5,
            $this->contrast($this->toRgb($palette['fill']), [255, 255, 255]),
            "White ink is not readable on the {$brandPrimary} fill",
        );

        // The accent itself stays light, because it is also text on the black canvas.
        $this->assertGreaterThanOrEqual(
            4.5,
            $this->contrast([$palette['r'], $palette['g'], $palette['b']], [0, 0, 0]),
        );
    }

    public function test_a_genuinely_light_accent_keeps_black_ink_and_an_undimmed_fill(): void
    {
        foreach (['#d6ff3f', '#facc15', '#eab308', '#ffffff'] as $brandPrimary) {
            $palette = StrengthAccentPalette::from($brandPrimary);

            $this->assertSame('#000000', $palette['ink'], "{$brandPrimary} should keep black ink");
            $this->assertSame($palette['hex'], $palette['fill'], "{$brandPrimary} should not be deepened");
        }
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function brandPrimaryProvider(): array
    {
        return [
            'template default lime' => ['#d6ff3f'],
            'shorthand hex' => ['#123'],
            'uppercase with padding' => ['  #E11D48 '],
            'no leading hash' => ['1f2937'],
            'pure black' => ['#000000'],
            'near black' => ['#0a0a0a'],
            'pure white' => ['#ffffff'],
            'dark slate' => ['#1f2937'],
            'app brand blue' => ['#006bff'],
            'dark red' => ['#7f1d1d'],
            'deep purple' => ['#4c1d95'],
            'empty string' => [''],
            'null' => [null],
            'not a colour' => ['not-a-colour'],
        ];
    }

    #[DataProvider('brandPrimaryProvider')]
    public function test_every_brand_primary_stays_readable_on_the_black_canvas(?string $brandPrimary): void
    {
        $palette = StrengthAccentPalette::from($brandPrimary);

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $palette['hex']);

        $this->assertGreaterThanOrEqual(
            4.5,
            $this->contrast([$palette['r'], $palette['g'], $palette['b']], [0, 0, 0]),
            "Accent for {$brandPrimary} is not readable as text on #000000",
        );
    }

    #[DataProvider('brandPrimaryProvider')]
    #[DataProvider('midToneBrandPrimaryProvider')]
    public function test_the_ink_is_readable_on_a_surface_filled_with_the_accent(?string $brandPrimary): void
    {
        $palette = StrengthAccentPalette::from($brandPrimary);

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $palette['fill']);
        $this->assertContains($palette['ink'], ['#000000', '#ffffff']);

        $ink = $palette['ink'] === '#000000' ? [0, 0, 0] : [255, 255, 255];

        $this->assertGreaterThanOrEqual(
            4.5,
            $this->contrast($this->toRgb($palette['fill']), $ink),
            "Ink for {$brandPrimary} is not readable on the accent fill",
        );
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function toRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    public function test_a_dark_brand_primary_keeps_its_hue_when_lifted(): void
    {
        $palette = StrengthAccentPalette::from('#1f2937');

        // Same blue-grey family, just light enough to survive on black.
        $this->assertGreaterThan($palette['r'], $palette['b']);
        $this->assertGreaterThan(0x1f, $palette['r']);
        $this->assertSame('#ffffff', $palette['ink']);
    }

    public function test_an_unusable_brand_primary_falls_back_to_lawngreen(): void
    {
        foreach (['', null, 'not-a-colour', '#12345'] as $input) {
            $this->assertSame('#7cfc00', StrengthAccentPalette::from($input)['hex']);
        }
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $a
     * @param  array{0: int, 1: int, 2: int}  $b
     */
    private function contrast(array $a, array $b): float
    {
        $l1 = $this->luminance(...$a);
        $l2 = $this->luminance(...$b);

        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }

    private function luminance(int $r, int $g, int $b): float
    {
        $channel = static function (int $value): float {
            $v = $value / 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
    }
}
