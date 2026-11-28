<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\KioskAppReleaseService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Client node → admin node: the Android kiosk app builds. The APK files are
 * only stored here on the admin node, so a client node reads the list from
 * this endpoint and relays the bytes to its own gym owners.
 */
class KioskAppReleaseClusterController extends Controller
{
    public function __construct(
        private readonly KioskAppReleaseService $releases,
    ) {
    }

    public function index(): JsonResponse
    {
        if (! $this->isAdminNode()) {
            return response()->json([
                'success' => false,
                'message' => 'Kiosk app builds are only served by the admin node.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'releases' => $this->releases->localLatestReleases(),
        ]);
    }

    /**
     * Admin → Client: a new build was published, so drop the cached list and
     * pick it up on the next page load instead of waiting for the cache out.
     */
    public function refresh(): JsonResponse
    {
        $this->releases->forgetCachedCatalog();

        return response()->json(['success' => true]);
    }

    public function download(string $release): StreamedResponse|JsonResponse
    {
        if (! $this->isAdminNode()) {
            return response()->json([
                'success' => false,
                'message' => 'Kiosk app builds are only served by the admin node.',
            ], 403);
        }

        $model = $this->releases->findPublishedLocally($release);

        if ($model === null) {
            return response()->json([
                'success' => false,
                'message' => 'That kiosk app build is not available.',
            ], 404);
        }

        return $this->releases->streamLocalFile($model);
    }

    private function isAdminNode(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }
}
