<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\KioskAppReleaseService;
use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Build machine → admin node: publish a freshly compiled kiosk APK.
 *
 * This is how `php artisan kiosk:publish-app` reaches a remote site. It is
 * authenticated by a single shared token rather than a user session, because
 * the caller is Gradle on a developer machine, not a person in a browser.
 */
class KioskAppReleaseUploadController extends Controller
{
    public function __construct(
        private readonly KioskAppReleaseService $releases,
    ) {
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid publish token.',
            ], 401);
        }

        $validated = $request->validate([
            'terminal_type' => ['required', 'string', Rule::in(KioskAppFlavors::types())],
            'version_name' => ['required', 'string', 'max:40'],
            'version_code' => ['required', 'integer', 'min:1', 'max:2100000000'],
            'release_notes' => ['nullable', 'string', 'max:2000'],
            'min_android_version' => ['nullable', 'string', 'max:20'],
            'publish' => ['nullable', 'boolean'],
            'apk' => ['required', 'file', 'mimetypes:application/vnd.android.package-archive,application/octet-stream', 'max:204800'],
        ]);

        $file = $request->file('apk');

        if (strtolower((string) $file->getClientOriginalExtension()) !== 'apk') {
            return response()->json([
                'success' => false,
                'message' => 'Only .apk files can be published.',
            ], 422);
        }

        $release = $this->releases->importBuild(
            [
                'terminal_type' => $validated['terminal_type'],
                'version_name' => $validated['version_name'],
                'version_code' => (int) $validated['version_code'],
                'source_path' => $file->getRealPath(),
                'file_name' => $file->getClientOriginalName(),
                'release_notes' => $validated['release_notes'] ?? null,
                'min_android_version' => $validated['min_android_version'] ?? null,
            ],
            publish: $request->boolean('publish', true),
        );

        return response()->json([
            'success' => true,
            'release' => [
                'uuid' => $release->uuid,
                'terminalType' => $release->terminal_type,
                'versionName' => $release->version_name,
                'versionCode' => $release->version_code,
                'published' => (bool) $release->is_published,
            ],
        ]);
    }

    /**
     * A blank configured token means the endpoint is switched off, so an
     * unconfigured site can never be published to by accident.
     */
    private function tokenIsValid(Request $request): bool
    {
        $expected = (string) config('kiosk_app.publish_token', '');

        if (trim($expected) === '') {
            return false;
        }

        $provided = (string) ($request->bearerToken() ?? '');

        return $provided !== '' && hash_equals($expected, $provided);
    }
}
