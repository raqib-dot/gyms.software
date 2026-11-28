<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\KioskLink;
use App\Services\KioskAppReleaseService;
use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * What an installed kiosk app asks to keep itself up to date.
 *
 * A tablet calls its own gym's address, never the platform's, so this works
 * the same on the admin node and on a client node — the release service
 * already relays the list and the bytes from wherever the builds live.
 *
 * The builds are not public: the marketing downloads page sits behind a
 * password and the owner page behind a sign-in. A tablet has neither, but it
 * does hold the secret of the licence it was linked to, so that is what it
 * proves itself with. The secret travels in a header and never in the URL.
 */
class KioskAppUpdateController extends Controller
{
    private const SECRET_HEADER = 'X-Kiosk-Secret';

    public function __construct(private readonly KioskAppReleaseService $releases) {}

    public function check(Request $request): JsonResponse
    {
        if (! $this->isLinkedTablet($request)) {
            return $this->unauthorized();
        }

        $validated = $request->validate([
            // The app says which build it is. The licence type is not used for
            // this: a tablet set up by hand can sit on a licence of another
            // type, and handing it that type's APK would install a second app
            // beside the one asking.
            'type' => ['required', 'string', Rule::in(KioskAppFlavors::types())],
            'version_code' => ['required', 'integer', 'min:0'],
        ]);

        $latest = $this->releases->latestReleaseFor((string) $validated['type']);

        if ($latest === null || (int) ($latest['versionCode'] ?? 0) <= (int) $validated['version_code']) {
            return response()->json(['update_available' => false]);
        }

        return response()->json([
            'update_available' => true,
            'release' => [
                'uuid' => (string) $latest['uuid'],
                'version_code' => (int) $latest['versionCode'],
                'version_name' => (string) ($latest['versionName'] ?? ''),
                'size_bytes' => (int) ($latest['sizeBytes'] ?? 0),
                'sha256' => (string) ($latest['sha256'] ?? ''),
                'release_notes' => $latest['releaseNotes'] ?? null,
                'download_url' => route('api.kiosk-app.update.download', ['release' => (string) $latest['uuid']]),
            ],
        ]);
    }

    public function download(Request $request, string $release): Response
    {
        if (! $this->isLinkedTablet($request)) {
            return $this->unauthorized();
        }

        return $this->releases->download($release);
    }

    /**
     * True when the request carries the secret of a licence that is still
     * active, for a gym that still exists.
     */
    private function isLinkedTablet(Request $request): bool
    {
        $secret = $request->header(self::SECRET_HEADER);
        if (! is_string($secret) || trim($secret) === '') {
            return false;
        }

        $link = KioskLink::resolveSecret($secret);

        return $link !== null && Gym::query()->whereKey((int) $link->gym_id)->exists();
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This tablet is not linked to a gym.',
        ], 401);
    }
}
