<?php

namespace App\Support;

use App\Models\WebcamCapture;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streams a webcam capture image from private local storage (or the S3
 * fallback) with no-store headers. Authorization is the caller's job.
 */
class WebcamCaptureStream
{
    public static function response(WebcamCapture $webcamCapture): Response
    {
        if ($webcamCapture->local_path) {
            $disk = Storage::disk('local');

            if (!$disk->exists($webcamCapture->local_path)) {
                abort(404);
            }

            $absolutePath = $disk->path($webcamCapture->local_path);
            $ext = strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION));
            $contentType = match ($ext) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                default => 'image/jpeg',
            };

            return response()->stream(function () use ($absolutePath) {
                $handle = fopen($absolutePath, 'rb');

                if ($handle === false) {
                    return;
                }

                while (! feof($handle)) {
                    echo fread($handle, 1024 * 128);
                }

                fclose($handle);
            }, 200, [
                'Content-Type' => $contentType,
                'Cache-Control' => 'private, no-store, max-age=0',
            ]);
        }

        if ($webcamCapture->s3_key) {
            $disk = Storage::disk('s3');
            if (!$disk->exists($webcamCapture->s3_key)) {
                abort(404);
            }

            $stream = $disk->readStream($webcamCapture->s3_key);
            if ($stream === false) {
                abort(404);
            }

            $mime = $disk->mimeType($webcamCapture->s3_key) ?? 'image/jpeg';

            return response()->stream(function () use ($stream) {
                fpassthru($stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }, 200, [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store, max-age=0',
            ]);
        }

        abort(404);
    }
}
