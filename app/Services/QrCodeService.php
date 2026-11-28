<?php

namespace App\Services;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;

class QrCodeService
{
    /**
     * Raw PNG bytes, for surfaces that strip inline SVG (email clients like
     * Gmail). Returns null when PNG rendering is unavailable (no GD).
     */
    public function png(string $data, int $size = 160, int $margin = 1): ?string
    {
        $data = trim($data);
        if ($data === '') {
            return '';
        }

        try {
            $result = Builder::create()
                ->writer(new PngWriter())
                ->data($data)
                ->size($size)
                ->margin($margin)
                ->build();

            return $result->getString();
        } catch (\Throwable) {
            return null;
        }
    }

    public function svg(string $data, int $size = 160, int $margin = 1): ?string
    {
        $data = trim($data);
        if ($data === '') {
            return '';
        }

        try {
            $result = Builder::create()
                ->writer(new SvgWriter())
                ->data($data)
                ->size($size)
                ->margin($margin)
                ->build();

            return $result->getString();
        } catch (\Throwable) {
            // Production can temporarily have an incomplete vendor/ tree (deploy order, failed composer install, etc.).
            // Return null so the UI can show "QR unavailable" instead of 500'ing.
            return null;
        }
    }
}
