<?php

namespace App\Support;

use App\Services\MemberCsvService;

/**
 * Where a member's files are allowed to be.
 *
 * users.photo_path is free text: the member CSV import stores whatever the
 * file says. The private disk it points into also holds every other gym's
 * files at paths anyone can guess, such as gym logos under gyms/{id}/ and
 * data exports under gdpr-exports/. So a path is only trusted when it sits
 * where the app itself writes that kind of file, and, when the path names a
 * gym, only for a member of that gym.
 *
 * Each method returns the clean relative path, or null when the path must
 * not be read or deleted for this member.
 */
final class MemberFilePaths
{
    /**
     * A profile photo on the private local disk: member-photos/{gym id}/...,
     * or directly in member-photos/ for photos uploaded before the gym folder.
     */
    public static function memberPhoto(?string $path, int|string|null $gymId): ?string
    {
        $path = self::clean($path);
        if ($path === null || $path === MemberCsvService::REQUEST_ON_NEXT_SIGNON_TOKEN) {
            return null;
        }

        if (! str_starts_with($path, 'member-photos/')) {
            return null;
        }

        if (preg_match('#^member-photos/(\d+)/#', $path, $matches) === 1
            && (int) $matches[1] !== (int) $gymId) {
            return null;
        }

        return $path;
    }

    /** A portal avatar on the public disk. */
    public static function avatar(?string $path): ?string
    {
        $path = self::clean($path);

        return $path !== null && str_starts_with($path, 'avatars/') ? $path : null;
    }

    /** An ID, waiver or medical document on the private local disk. */
    public static function userDocument(?string $path): ?string
    {
        $path = self::clean($path);

        return $path !== null && str_starts_with($path, 'user-documents/') ? $path : null;
    }

    /**
     * A check-in photo of this gym: gyms/{gym id}/check-in-captures/... now,
     * webcam-captures/{gym id}/... for older ones.
     */
    public static function checkInCapture(?string $path, int|string|null $gymId): ?string
    {
        $path = self::clean($path);
        $gymId = (int) $gymId;

        if ($path === null || $gymId <= 0) {
            return null;
        }

        return str_starts_with($path, "gyms/{$gymId}/check-in-captures/")
            || str_starts_with($path, "webcam-captures/{$gymId}/")
            ? $path
            : null;
    }

    /**
     * A plain relative path inside the disk: never a URL, and never anything
     * that could step outside the folder it names.
     */
    private static function clean(?string $path): ?string
    {
        $path = ltrim(trim((string) $path), '/');

        if ($path === ''
            || str_contains($path, '..')
            || str_contains($path, '://')
            || str_contains($path, '\\')
            || str_contains($path, "\0")) {
            return null;
        }

        return $path;
    }
}
