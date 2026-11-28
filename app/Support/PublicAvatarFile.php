<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Profile pictures (users.avatar_path) are stored on the public disk, where
 * anyone who has the link can download them without signing in. A picture
 * that was replaced, or whose member was deleted or erased, used to stay
 * there for good. These helpers take it down.
 */
final class PublicAvatarFile
{
    /**
     * Delete the picture unless another account still points at it.
     *
     * $connection is the database holding the users table, for callers that
     * work on a gym's own database rather than the default one.
     */
    public static function deleteUnlessShared(?string $path, ?string $connection = null): void
    {
        $path = self::ownedPath($path);
        if ($path === null) {
            return;
        }

        try {
            // Soft-deleted rows count too: a deleted account can be restored.
            $stillUsed = DB::connection($connection)
                ->table('users')
                ->where('avatar_path', $path)
                ->exists();

            if (! $stillUsed) {
                Storage::disk('public')->delete($path);
            }
        } catch (\Throwable $e) {
            // Losing the clean-up must never undo the delete or upload that
            // asked for it.
            Log::warning('Could not delete an old profile picture.', [
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Take down a deleted member's picture and clear it from their row, so a
     * restored account shows no picture rather than a broken one.
     */
    public static function forgetFor(User $user): void
    {
        $path = self::ownedPath($user->avatar_path);
        if ($path === null) {
            return;
        }

        try {
            User::query()
                ->withoutGlobalScopes()
                ->whereKey($user->getKey())
                ->where('avatar_path', $user->avatar_path)
                ->update(['avatar_path' => null]);
            $user->forceFill(['avatar_path' => null])->syncOriginalAttribute('avatar_path');
        } catch (\Throwable $e) {
            Log::warning('Could not clear a deleted member\'s profile picture.', [
                'user_id' => $user->getKey(),
                'error' => $e->getMessage(),
            ]);

            return;
        }

        self::deleteUnlessShared($path, $user->getConnectionName());
    }

    /**
     * Only files the upload screens wrote to the public disk. Anything else
     * in the column (a path from an import, a link) is not ours to delete.
     */
    private static function ownedPath(?string $path): ?string
    {
        $path = ltrim(trim((string) $path), '/');

        if (! str_starts_with($path, 'avatars/') || str_contains($path, '..')) {
            return null;
        }

        return $path;
    }
}
