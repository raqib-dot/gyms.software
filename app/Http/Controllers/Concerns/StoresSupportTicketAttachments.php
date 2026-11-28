<?php

namespace App\Http\Controllers\Concerns;

use App\Models\SupportTicket;
use App\Support\SupportTicketAttachments;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

trait StoresSupportTicketAttachments
{
    /**
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return array<int, array<string, mixed>>
     */
    protected function storeUploadedAttachments(array $uploadedFiles, SupportTicket $ticket, int $messageId): array
    {
        $stored = [];

        foreach ($uploadedFiles as $uploadedFile) {
            if (!$uploadedFile instanceof UploadedFile || !$uploadedFile->isValid()) {
                continue;
            }

            // The saved extension decides the Content-Type the public disk
            // serves, so it must come from the allow-list, never from an
            // .html or .svg upload that would run script on our origin.
            $extension = SupportTicketAttachments::storedExtension($uploadedFile);
            if ($extension === null) {
                continue;
            }

            $path = $uploadedFile->storeAs(
                'support-tickets/' . $ticket->id . '/messages/' . $messageId,
                Str::random(40) . '.' . $extension,
                'public',
            );

            $size = (int) ($uploadedFile->getSize() ?? 0);

            $stored[] = [
                'disk' => 'public',
                'path' => $path,
                'url' => Storage::disk('public')->url($path),
                'filename' => basename($path),
                'original_name' => (string) $uploadedFile->getClientOriginalName(),
                'mime_type' => (string) ($uploadedFile->getClientMimeType() ?: $uploadedFile->getMimeType() ?: 'application/octet-stream'),
                'size' => $size,
                'human_size' => $this->formatBytes($size),
                'uploaded_at' => now()->toIso8601String(),
            ];
        }

        return $stored;
    }

    protected function formatBytes(int $size): string
    {
        if ($size < 1024) {
            return $size . ' B';
        }

        if ($size < 1024 * 1024) {
            return round($size / 1024, 1) . ' KB';
        }

        return round($size / (1024 * 1024), 1) . ' MB';
    }
}
