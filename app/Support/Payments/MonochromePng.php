<?php

namespace App\Support\Payments;

use RuntimeException;

/**
 * Turn a PNG into the only kind of PNG a two-colour reader screen can draw:
 * every pixel pure black or pure white, eight bits a channel, RGBA.
 *
 * Stripe warns that a WisePad 3 given anything else may stop connecting, and
 * nobody uploads a hand-built two-colour file, so the reduction happens here
 * rather than being asked of the person at the desk.
 *
 * It is written against the PNG bytes instead of GD because GD is not on every
 * machine this runs on, and a picture that only converts on some of them is
 * worse than one that converts on none.
 */
final class MonochromePng
{
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** Samples a pixel carries, by PNG colour type. */
    private const CHANNELS = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];

    /**
     * Anything at least this bright becomes white, everything else black.
     * Halfway, so a picture drawn for a white background keeps its shapes.
     */
    private const THRESHOLD = 128;

    /**
     * @return string PNG bytes of the same size, in black and white
     *
     * @throws RuntimeException when the picture is not a PNG this can read
     */
    public static function convert(string $png): string
    {
        [$header, $palette, $transparency, $data] = self::readChunks($png);

        $pixels = self::decode($header, $palette, $transparency, $data);

        return self::encode((int) $header['width'], (int) $header['height'], $pixels);
    }

    /**
     * Walk the chunks once, keeping the four that decide what the pixels are.
     *
     * @return array{0: array<string, int>, 1: string, 2: string, 3: string}
     */
    private static function readChunks(string $png): array
    {
        if (! str_starts_with($png, self::SIGNATURE)) {
            throw new RuntimeException('That file is not a PNG. Save the picture as a PNG and upload it again.');
        }

        $header = [];
        $palette = '';
        $transparency = '';
        $data = '';
        $offset = strlen(self::SIGNATURE);
        $length = strlen($png);

        while ($offset + 8 <= $length) {
            $size = (int) unpack('N', substr($png, $offset, 4))[1];
            $type = substr($png, $offset + 4, 4);
            $body = substr($png, $offset + 8, $size);
            $offset += 12 + $size;

            if ($type === 'IHDR') {
                $header = self::readHeader($body);
            } elseif ($type === 'PLTE') {
                $palette = $body;
            } elseif ($type === 'tRNS') {
                $transparency = $body;
            } elseif ($type === 'IDAT') {
                $data .= $body;
            } elseif ($type === 'IEND') {
                break;
            }
        }

        if ($header === [] || $data === '') {
            throw new RuntimeException('That PNG is damaged. Save it again and upload it.');
        }

        return [$header, $palette, $transparency, $data];
    }

    /**
     * @return array<string, int>
     */
    private static function readHeader(string $body): array
    {
        if (strlen($body) < 13) {
            throw new RuntimeException('That PNG is damaged. Save it again and upload it.');
        }

        $fields = unpack('Nwidth/Nheight/Cdepth/Ccolour/Ccompression/Cfilter/Cinterlace', $body);

        if ($fields['width'] < 1 || $fields['height'] < 1) {
            throw new RuntimeException('That PNG is damaged. Save it again and upload it.');
        }

        if ($fields['interlace'] !== 0) {
            throw new RuntimeException('That PNG is saved in interlaced form, which the reader cannot use. Save it again with interlacing switched off.');
        }

        if (! isset(self::CHANNELS[$fields['colour']]) || ! in_array($fields['depth'], [1, 2, 4, 8, 16], true)) {
            throw new RuntimeException('That PNG is saved in a way that cannot be read here. Save it as a standard PNG and upload it again.');
        }

        return array_map(intval(...), $fields);
    }

    /**
     * Inflate the pixel data, undo the per-row filter, and reduce each pixel
     * to one bit.
     *
     * @return array<int, array<int, bool>> rows of pixels, true where black
     */
    private static function decode(array $header, string $palette, string $transparency, string $data): array
    {
        $raw = @zlib_decode($data);
        if (! is_string($raw) || $raw === '') {
            throw new RuntimeException('That PNG is damaged. Save it again and upload it.');
        }

        $width = $header['width'];
        $height = $header['height'];
        $depth = $header['depth'];
        $colour = $header['colour'];
        $channels = self::CHANNELS[$colour];

        // Filtering works on whole bytes, so a pixel narrower than a byte
        // counts as one byte back rather than a fraction of one.
        $step = max(1, intdiv($depth * $channels, 8));
        $stride = intdiv($width * $channels * $depth + 7, 8);

        if (strlen($raw) < ($stride + 1) * $height) {
            throw new RuntimeException('That PNG is damaged. Save it again and upload it.');
        }

        $rows = [];
        $previous = array_fill(0, $stride, 0);
        $offset = 0;

        for ($y = 0; $y < $height; $y++) {
            $filter = ord($raw[$offset]);
            $line = array_values(unpack('C*', substr($raw, $offset + 1, $stride)));
            $offset += $stride + 1;

            self::unfilter($filter, $line, $previous, $step);

            $rows[] = self::rowToBlackAndWhite($line, $width, $depth, $colour, $channels, $palette, $transparency);
            $previous = $line;
        }

        return $rows;
    }

    /**
     * Undo one row's filter in place. Each is defined against the byte one
     * pixel to the left and the same byte on the row above.
     *
     * @param  array<int, int>  $line
     * @param  array<int, int>  $previous
     */
    private static function unfilter(int $filter, array &$line, array $previous, int $step): void
    {
        $count = count($line);

        for ($i = 0; $i < $count; $i++) {
            $left = $i >= $step ? $line[$i - $step] : 0;
            $up = $previous[$i] ?? 0;

            $line[$i] = match ($filter) {
                0 => $line[$i],
                1 => ($line[$i] + $left) & 0xFF,
                2 => ($line[$i] + $up) & 0xFF,
                3 => ($line[$i] + intdiv($left + $up, 2)) & 0xFF,
                4 => ($line[$i] + self::paeth($left, $up, $i >= $step ? ($previous[$i - $step] ?? 0) : 0)) & 0xFF,
                default => throw new RuntimeException('That PNG is damaged. Save it again and upload it.'),
            };
        }
    }

    /**
     * The PNG spec's predictor: whichever neighbour the gradient points at.
     */
    private static function paeth(int $left, int $up, int $corner): int
    {
        $estimate = $left + $up - $corner;
        $toLeft = abs($estimate - $left);
        $toUp = abs($estimate - $up);
        $toCorner = abs($estimate - $corner);

        if ($toLeft <= $toUp && $toLeft <= $toCorner) {
            return $left;
        }

        return $toUp <= $toCorner ? $up : $corner;
    }

    /**
     * @param  array<int, int>  $line
     * @return array<int, bool> true where the pixel becomes black
     */
    private static function rowToBlackAndWhite(array $line, int $width, int $depth, int $colour, int $channels, string $palette, string $transparency): array
    {
        $pixels = [];

        for ($x = 0; $x < $width; $x++) {
            $samples = [];
            for ($c = 0; $c < $channels; $c++) {
                $raw = self::sample($line, $x * $channels + $c, $depth);

                // A palette entry is a position in a list, so it is the one
                // sample that must not be stretched onto a 0-255 scale.
                $samples[] = $colour === 3 ? $raw : self::toByte($raw, $depth);
            }

            [$red, $green, $blue, $alpha] = match ($colour) {
                0 => [$samples[0], $samples[0], $samples[0], self::greyAlpha($samples[0], $transparency, $depth)],
                2 => [$samples[0], $samples[1], $samples[2], 255],
                3 => self::fromPalette($samples[0], $palette, $transparency),
                4 => [$samples[0], $samples[0], $samples[0], $samples[1]],
                default => [$samples[0], $samples[1], $samples[2], $samples[3]],
            };

            // A see-through pixel becomes the screen's own background rather
            // than a block of ink.
            $brightness = $alpha < self::THRESHOLD
                ? 255
                : (0.2126 * $red) + (0.7152 * $green) + (0.0722 * $blue);

            $pixels[] = $brightness < self::THRESHOLD;
        }

        return $pixels;
    }

    /**
     * One sample as the file states it. Sixteen-bit samples keep their high
     * byte, which is all a two-colour screen could use of them.
     *
     * @param  array<int, int>  $line
     */
    private static function sample(array $line, int $index, int $depth): int
    {
        if ($depth === 8) {
            return $line[$index] ?? 0;
        }

        if ($depth === 16) {
            return $line[$index * 2] ?? 0;
        }

        $perByte = intdiv(8, $depth);
        $byte = $line[intdiv($index, $perByte)] ?? 0;
        $shift = (($perByte - 1) - ($index % $perByte)) * $depth;

        return ($byte >> $shift) & ((1 << $depth) - 1);
    }

    /**
     * Stretch a sample onto 0-255. White is 1 at one bit a pixel and 15 at
     * four, and the threshold has to mean the same thing for both.
     */
    private static function toByte(int $sample, int $depth): int
    {
        if ($depth >= 8) {
            return $sample;
        }

        return (int) round($sample * 255 / ((1 << $depth) - 1));
    }

    /**
     * Greyscale transparency names one shade as see-through rather than
     * giving every pixel an alpha of its own.
     */
    private static function greyAlpha(int $grey, string $transparency, int $depth): int
    {
        if (strlen($transparency) < 2) {
            return 255;
        }

        // The shade is stated at the file's own depth, and $grey has already
        // been stretched to 0-255, so the shade is stretched the same way
        // before the two are compared.
        $clear = (int) unpack('n', substr($transparency, 0, 2))[1];
        $scaled = $depth === 16 ? ($clear >> 8) : self::toByte($clear, $depth);

        return $grey === $scaled ? 0 : 255;
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: int}
     */
    private static function fromPalette(int $index, string $palette, string $transparency): array
    {
        $at = $index * 3;

        if ($at + 2 >= strlen($palette)) {
            return [255, 255, 255, 255];
        }

        return [
            ord($palette[$at]),
            ord($palette[$at + 1]),
            ord($palette[$at + 2]),
            $index < strlen($transparency) ? ord($transparency[$index]) : 255,
        ];
    }

    /**
     * Write the plainest PNG there is: eight-bit RGBA, no interlacing, every
     * row unfiltered. Stripe asks for exactly this shape.
     *
     * @param  array<int, array<int, bool>>  $pixels
     */
    private static function encode(int $width, int $height, array $pixels): string
    {
        $black = "\x00\x00\x00\xFF";
        $white = "\xFF\xFF\xFF\xFF";
        $raw = '';

        for ($y = 0; $y < $height; $y++) {
            $row = "\x00";
            for ($x = 0; $x < $width; $x++) {
                $row .= ($pixels[$y][$x] ?? false) ? $black : $white;
            }
            $raw .= $row;
        }

        $header = pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);

        return self::SIGNATURE
            .self::chunk('IHDR', $header)
            .self::chunk('IDAT', (string) gzcompress($raw, 9))
            .self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $body): string
    {
        return pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));
    }
}
