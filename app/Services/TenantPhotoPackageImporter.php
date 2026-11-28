<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * Saves the photo package a gym move carries (member photos, check-in
 * pictures, logos and banner, support attachments) on this node and points
 * the gym's rows at the saved files.
 *
 * Two callers: the internal import endpoint on a client node that is the
 * target of a move (ClusterController::importTenantPhotos), and the admin
 * node itself when a gym moves back onto it (TenantMigrationService), which
 * cannot post a request to itself.
 */
class TenantPhotoPackageImporter
{
    /**
     * @return array{member_photos_imported:int, webcam_photos_imported:int, gym_media_imported:int, support_attachments_imported:int}
     *
     * @throws InvalidArgumentException the data cannot be a photo package (the endpoint answers 400)
     * @throws RuntimeException this node cannot decode it (the endpoint answers 500)
     */
    public function import(Gym $gym, string $encoding, string $rawData): array
    {
        $json = $rawData;
        if ($encoding === 'gzip+base64') {
            if (! function_exists('gzdecode')) {
                throw new RuntimeException('gzdecode is not available on this node.');
            }

            $binary = base64_decode($rawData, true);
            if ($binary === false) {
                throw new InvalidArgumentException('Invalid base64 data.');
            }

            $decoded = gzdecode($binary);
            if ($decoded === false) {
                throw new InvalidArgumentException('Failed to gzdecode data.');
            }

            $json = $decoded;
        }

        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new InvalidArgumentException('Malformed photo payload.');
        }

        $disk = Storage::disk('local');
        $memberImported = 0;
        $webcamImported = 0;

        // 1) Member photos.
        foreach ($payload['member_photos'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $userUuid = (string) ($entry['user_uuid'] ?? '');
            $path = (string) ($entry['path'] ?? '');
            $data = (string) ($entry['data'] ?? '');

            if ($userUuid === '' || $path === '' || $data === '') {
                continue;
            }

            $imageData = base64_decode($data, true);
            if ($imageData === false) {
                continue;
            }

            // Rewrite the path to use the target gym's ID to keep the
            // convention member-photos/{gymId}/... consistent.
            $filename = basename($path);
            $newPath = 'member-photos/'.$gym->id.'/'.$filename;

            $disk->put($newPath, $imageData);

            // Update the user's photo_path to the new location.
            User::query()
                ->where('uuid', $userUuid)
                ->where('gym_id', $gym->id)
                ->update(['photo_path' => $newPath]);

            $memberImported++;
        }

        // 2) Webcam captures.
        foreach ($payload['webcam_photos'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $path = (string) ($entry['path'] ?? '');
            $data = (string) ($entry['data'] ?? '');

            if ($path === '' || $data === '') {
                continue;
            }

            $imageData = base64_decode($data, true);
            if ($imageData === false) {
                continue;
            }

            // The path names the gym's id on the old node. Put the picture in
            // this gym's own folder, as member photos are, and point its rows
            // there: a member purge only deletes check-in pictures in the
            // gym's own folder, so pictures kept under the old id outlived
            // the members they show.
            $newPath = str_contains($path, '..') ? $path : (string) preg_replace(
                ['#^gyms/\d+/check-in-captures/#', '#^webcam-captures/\d+/#'],
                ['gyms/'.$gym->id.'/check-in-captures/', 'webcam-captures/'.$gym->id.'/'],
                $path,
                1
            );

            $disk->put($newPath, $imageData);

            if ($newPath !== $path) {
                foreach (['local_path', 's3_key'] as $column) {
                    DB::table('webcam_captures')
                        ->where('gym_id', $gym->id)
                        ->where($column, $path)
                        ->update([$column => $newPath]);
                }
            }

            $webcamImported++;
        }

        // 3) Gym media (logo + banner).
        $gymMediaImported = 0;
        foreach ($payload['gym_media'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $field = (string) ($entry['field'] ?? '');
            $path = (string) ($entry['path'] ?? '');
            $data = (string) ($entry['data'] ?? '');

            if ($field === '' || $path === '' || $data === '') {
                continue;
            }

            if (! in_array($field, ['logo_path', 'logo_light_path', 'banner_path'], true)) {
                continue;
            }

            $imageData = base64_decode($data, true);
            if ($imageData === false) {
                continue;
            }

            // Rewrite the path to use the target gym's ID.
            $filename = basename($path);
            $newPath = 'gyms/'.$gym->id.'/'.$filename;

            $disk->put($newPath, $imageData);

            // Update the gym's media path.
            $gym->update([$field => $newPath]);

            $gymMediaImported++;
        }

        // 4) Support ticket attachment files.
        $supportAttachmentImported = 0;
        foreach ($payload['support_attachments'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $diskName = is_string($entry['disk'] ?? null) && trim((string) $entry['disk']) !== ''
                ? trim((string) $entry['disk'])
                : 'public';
            $path = (string) ($entry['path'] ?? '');
            $data = (string) ($entry['data'] ?? '');

            if ($path === '' || $data === '') {
                continue;
            }

            $fileData = base64_decode($data, true);
            if ($fileData === false) {
                continue;
            }

            try {
                Storage::disk($diskName)->put($path, $fileData);
            } catch (\Throwable) {
                continue;
            }
            $supportAttachmentImported++;
        }

        return [
            'member_photos_imported' => $memberImported,
            'webcam_photos_imported' => $webcamImported,
            'gym_media_imported' => $gymMediaImported,
            'support_attachments_imported' => $supportAttachmentImported,
        ];
    }
}
