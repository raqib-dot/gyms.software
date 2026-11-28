<?php

namespace App\Support\Payments;

use RuntimeException;

/**
 * Draw a card reader's idle screen from a gym's logo: the logo centred on a
 * plain background, at the exact size that reader model takes.
 *
 * Stripe crops and scales nothing on a still picture, so the logo has to be
 * placed here. The background matches the logo it carries — dark behind the
 * gym's light logo, white behind its main one — so neither disappears into
 * the screen.
 *
 * This needs GD. {@see available()} says whether this machine has it, and
 * callers skip the logo rather than fail when it does not.
 */
final class ReaderScreenFromLogo
{
    /** Behind a light logo. Near black rather than black, which reads as a screen that is off. */
    private const DARK_BACKGROUND = [17, 17, 17];

    private const LIGHT_BACKGROUND = [255, 255, 255];

    /**
     * The share of the screen the logo may fill. It is kept well inside the
     * edges, where a reader's bezel and status bar sit.
     */
    private const MAX_WIDTH_SHARE = 0.7;

    private const MAX_HEIGHT_SHARE = 0.4;

    /**
     * On a two-colour screen, how far a pixel's brightness has to stand off
     * the background to be drawn as ink. Low on purpose: a brand colour such
     * as a light blue is well under half-way from white, and would vanish
     * under the half-way rule an uploaded picture gets.
     */
    private const INK_CONTRAST = 40;

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagepng');
    }

    /**
     * $monochrome gives a screen that draws two colours only: every pixel
     * comes out pure black or pure white, the logo in the opposite one to
     * the background.
     *
     * @return string PNG bytes, $width x $height, fully opaque
     *
     * @throws RuntimeException when the logo is not a picture GD can read
     */
    public static function draw(string $logo, int $width, int $height, bool $darkBackground, bool $monochrome = false): string
    {
        if (! self::available()) {
            throw new RuntimeException('This server cannot draw pictures, so the logo cannot be put on the reader.');
        }

        $source = @imagecreatefromstring($logo);
        if ($source === false) {
            throw new RuntimeException('The gym logo could not be read. Upload it again as a PNG or JPG.');
        }

        $canvas = imagecreatetruecolor($width, $height);
        [$red, $green, $blue] = $darkBackground ? self::DARK_BACKGROUND : self::LIGHT_BACKGROUND;
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, $red, $green, $blue));
        imagealphablending($canvas, true);

        $logoWidth = imagesx($source);
        $logoHeight = imagesy($source);
        $scale = min(
            ($width * self::MAX_WIDTH_SHARE) / $logoWidth,
            ($height * self::MAX_HEIGHT_SHARE) / $logoHeight
        );
        $drawWidth = max(1, (int) round($logoWidth * $scale));
        $drawHeight = max(1, (int) round($logoHeight * $scale));

        imagecopyresampled(
            $canvas,
            $source,
            intdiv($width - $drawWidth, 2),
            intdiv($height - $drawHeight, 2),
            0,
            0,
            $drawWidth,
            $drawHeight,
            $logoWidth,
            $logoHeight
        );

        if ($monochrome) {
            self::toTwoColours($canvas, $width, $height, $darkBackground);
        }

        ob_start();
        imagepng($canvas, null, 9);
        $png = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($canvas);

        return $png;
    }

    /**
     * Anything that stands off the background becomes ink, so a logo keeps
     * its whole shape whatever colours it was drawn in.
     */
    private static function toTwoColours(\GdImage $canvas, int $width, int $height, bool $darkBackground): void
    {
        $background = $darkBackground ? self::DARK_BACKGROUND[0] : self::LIGHT_BACKGROUND[0];
        $ink = (int) imagecolorallocate($canvas, ...($darkBackground ? [255, 255, 255] : [0, 0, 0]));
        $paper = (int) imagecolorallocate($canvas, ...($darkBackground ? [0, 0, 0] : [255, 255, 255]));

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($canvas, $x, $y);
                $brightness = (0.2126 * (($rgb >> 16) & 0xFF)) + (0.7152 * (($rgb >> 8) & 0xFF)) + (0.0722 * ($rgb & 0xFF));

                imagesetpixel($canvas, $x, $y, abs($brightness - $background) > self::INK_CONTRAST ? $ink : $paper);
            }
        }
    }
}
