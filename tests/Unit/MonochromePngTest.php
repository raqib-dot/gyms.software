<?php

namespace Tests\Unit;

use App\Support\Payments\MonochromePng;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Reducing a picture to the two colours a WisePad 3 screen can draw.
 *
 * Stripe accepts whatever file it is handed and warns that a reader given one
 * it cannot draw may stop connecting, so the picture never leaves here in a
 * shape the reader would struggle with. These tests read the converted bytes
 * back rather than trusting the converter's own word for it.
 */
class MonochromePngTest extends TestCase
{
    #[Test]
    public function every_pixel_comes_back_pure_black_or_pure_white(): void
    {
        // Near-black, near-white and a mid grey, left to right.
        $png = $this->png(3, 1, 8, 6, "\x00"."\x22\x22\x22\xff"."\xee\xee\xee\xff"."\x80\x80\x80\xff");

        $this->assertSame(['BWW'], $this->readBack(MonochromePng::convert($png)));
    }

    #[Test]
    public function the_shape_stripe_asks_for_is_what_comes_out(): void
    {
        $converted = MonochromePng::convert($this->png(2, 2, 8, 6, str_repeat("\x00"."\xff\xff\xff\xff\xff\xff\xff\xff", 2)));

        $header = unpack('Nwidth/Nheight/Cdepth/Ccolour/Ccompression/Cfilter/Cinterlace', substr($converted, 16, 13));

        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $converted);
        $this->assertSame(2, $header['width']);
        $this->assertSame(2, $header['height']);
        $this->assertSame(8, $header['depth'], 'Stripe asks for eight bits a channel.');
        $this->assertSame(6, $header['colour'], 'Stripe asks for RGBA.');
        $this->assertSame(0, $header['interlace']);
    }

    #[Test]
    public function a_see_through_pixel_becomes_the_background_rather_than_a_block_of_ink(): void
    {
        // Transparent black: reading only its colour would fill the screen.
        $png = $this->png(2, 1, 8, 6, "\x00"."\x00\x00\x00\x00"."\x00\x00\x00\xff");

        $this->assertSame(['WB'], $this->readBack(MonochromePng::convert($png)));
    }

    #[Test]
    public function a_picture_drawn_at_one_bit_a_pixel_keeps_its_shapes(): void
    {
        // At this depth white is 1, not 255, and a threshold meant for bytes
        // would call the whole row black.
        $this->assertSame(['WBWB'], $this->readBack(MonochromePng::convert($this->png(4, 1, 1, 0, "\x00\xa0"))));
    }

    #[Test]
    public function a_palette_picture_is_read_through_its_palette(): void
    {
        $palette = "\x00\x00\x00"."\xff\xff\xff"."\xff\x00\x00";
        $transparency = "\xff\xff\x00";

        // Entries 0, 1, 2 and 0 again, two to a byte. The red one is marked
        // see-through, so it lands on the background.
        $png = $this->png(4, 1, 4, 3, "\x00\x01\x20", $palette, $transparency);

        $this->assertSame(['BWWB'], $this->readBack(MonochromePng::convert($png)));
    }

    #[Test]
    public function rows_written_with_a_filter_are_undone_before_they_are_read(): void
    {
        // Row two is the Up filter: each byte is the difference from the byte
        // above it. Read without undoing that, the second row is nonsense.
        $png = $this->png(2, 2, 8, 0, "\x00"."\x00\xff"."\x02"."\xff\x01");

        $this->assertSame(['BW', 'WB'], $this->readBack(MonochromePng::convert($png)));
    }

    #[Test]
    public function a_file_that_is_not_a_readable_png_is_refused_with_something_to_do_about_it(): void
    {
        foreach ([
            'GIF89a not a png at all',
            $this->png(4, 1, 8, 6, "\x00", interlace: 1),
            $this->png(4, 4, 8, 6, "\x00\x00"),
        ] as $bytes) {
            try {
                MonochromePng::convert($bytes);
                $this->fail('A picture that cannot be read was converted anyway.');
            } catch (RuntimeException $e) {
                $this->assertMatchesRegularExpression('/upload it|Save it/i', $e->getMessage());
            }
        }
    }

    /**
     * Read a converted picture back as rows of B and W, failing on any pixel
     * that is neither.
     *
     * @return array<int, string>
     */
    private function readBack(string $png): array
    {
        $header = unpack('Nwidth/Nheight/Cdepth/Ccolour', substr($png, 16, 10));
        $offset = 8;
        $data = '';

        while ($offset + 8 <= strlen($png)) {
            $length = (int) unpack('N', substr($png, $offset, 4))[1];
            $type = substr($png, $offset + 4, 4);
            $body = substr($png, $offset + 8, $length);

            $this->assertSame(
                (int) unpack('N', substr($png, $offset + 8 + $length, 4))[1],
                crc32($type.$body),
                "The {$type} chunk's checksum does not match its contents."
            );

            if ($type === 'IDAT') {
                $data .= $body;
            }

            $offset += 12 + $length;
        }

        $raw = zlib_decode($data);
        $stride = $header['width'] * 4;
        $rows = [];

        for ($y = 0; $y < $header['height']; $y++) {
            $line = substr($raw, $y * ($stride + 1) + 1, $stride);
            $row = '';

            for ($x = 0; $x < $header['width']; $x++) {
                $pixel = bin2hex(substr($line, $x * 4, 4));
                $this->assertContains($pixel, ['000000ff', 'ffffffff'], "Pixel {$x},{$y} is {$pixel}, which the screen cannot draw.");
                $row .= $pixel === '000000ff' ? 'B' : 'W';
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * A PNG built from raw scanlines, each already carrying its filter byte.
     */
    private function png(int $width, int $height, int $depth, int $colour, string $raw, string $palette = '', string $transparency = '', int $interlace = 0): string
    {
        $chunk = static fn (string $type, string $body): string => pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, $depth, $colour, 0, 0, $interlace))
            .($palette === '' ? '' : $chunk('PLTE', $palette))
            .($transparency === '' ? '' : $chunk('tRNS', $transparency))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');
    }
}
