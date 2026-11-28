<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StoredFileDownloadResponder
{
    public function streamDownload(
        string $disk,
        string $path,
        string $filename,
        ?string $mimeType = null,
        ?int $size = null,
    ): StreamedResponse {
        $storage = Storage::disk($disk);
        $stream = $storage->readStream($path);

        if (! is_resource($stream)) {
            throw new \RuntimeException(sprintf('Unable to open stored file stream for %s on disk %s.', $path, $disk));
        }

        $headers = [
            'Content-Type' => $mimeType ?: 'application/octet-stream',
        ];

        if (is_int($size) && $size > 0) {
            $headers['Content-Length'] = (string) $size;
        }

        return response()->streamDownload(function () use ($stream): void {
            while (! feof($stream)) {
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    break;
                }

                echo $chunk;
            }

            fclose($stream);
        }, $filename, $headers);
    }
}
