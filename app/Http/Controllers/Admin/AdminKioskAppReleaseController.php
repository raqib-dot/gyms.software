<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KioskAppRelease;
use App\Services\KioskAppReleaseService;
use App\Services\KioskDownloadAccess;
use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Where software admins upload the Android kiosk app builds gyms download.
 *
 * Only the admin node holds the files; the routes are already restricted to
 * that node by the cluster.role middleware on the admin route group.
 */
class AdminKioskAppReleaseController extends Controller
{
    public function __construct(
        private readonly KioskAppReleaseService $releases,
        private readonly KioskDownloadAccess $downloadAccess,
    ) {
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        $releases = KioskAppRelease::query()
            ->newestFirst()
            ->get()
            ->groupBy('terminal_type');

        $terminalTypes = collect(KioskAppFlavors::types())
            ->map(fn (string $type): array => [
                'type' => $type,
                'label' => KioskAppFlavors::appName($type),
                'flavor' => KioskAppFlavors::gradleFlavor($type),
                'releases' => $releases->get($type, collect()),
            ])
            ->all();

        return view('admin.kiosk-app.index', [
            'terminalTypes' => $terminalTypes,
            'releaseCount' => $releases->flatten()->count(),
            'downloadPasswordConfigured' => $this->downloadAccess->isConfigured(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'terminal_type' => ['required', 'string', Rule::in(KioskAppFlavors::types())],
            'version_name' => ['required', 'string', 'max:40'],
            // Android refuses a versionCode above 2100000000, and a larger number
            // overflowed the unsigned int column into a 500.
            'version_code' => ['required', 'integer', 'min:1', 'max:2100000000'],
            'release_notes' => ['nullable', 'string', 'max:2000'],
            'min_android_version' => ['nullable', 'string', 'max:20'],
            // Browsers send an APK as either of these two content types.
            'apk' => ['required', 'file', 'mimetypes:application/vnd.android.package-archive,application/octet-stream', 'max:204800'],
        ]);

        $duplicate = KioskAppRelease::query()
            ->where('terminal_type', $validated['terminal_type'])
            ->where('version_code', $validated['version_code'])
            ->exists();

        if ($duplicate) {
            return back()
                ->withInput()
                ->withErrors(['version_code' => 'That version code is already uploaded for this terminal type.']);
        }

        $file = $request->file('apk');

        if (strtolower((string) $file->getClientOriginalExtension()) !== 'apk') {
            return back()
                ->withInput()
                ->withErrors(['apk' => 'Upload the .apk file Gradle produced.']);
        }

        $path = $file->store(KioskAppRelease::STORAGE_DIRECTORY, KioskAppRelease::STORAGE_DISK);
        $disk = Storage::disk(KioskAppRelease::STORAGE_DISK);

        try {
            KioskAppRelease::create([
                'terminal_type' => $validated['terminal_type'],
                'version_name' => $validated['version_name'],
                'version_code' => $validated['version_code'],
                'file_path' => $path,
                'file_name' => $file->getClientOriginalName(),
                'file_size' => $disk->size($path),
                'file_hash' => hash_file('sha256', $disk->path($path)),
                'release_notes' => $validated['release_notes'] ?? null,
                'min_android_version' => $validated['min_android_version'] ?? null,
                'is_published' => false,
                'uploaded_by_user_id' => $request->user()?->id,
            ]);
        } catch (\Throwable $exception) {
            // The APK is already on disk. Without a row nothing points at it
            // and nothing ever cleans it up, so remove it before failing.
            $disk->delete($path);

            throw $exception;
        }

        return back()->with('success', 'Build uploaded. Publish it when you want gyms to see it.');
    }

    public function updateDownloadPassword(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $validated = $request->validate([
            'password' => ['bail', 'required', 'string', 'min:12', 'max:72', 'confirmed', function (string $attribute, mixed $value, \Closure $fail): void {
                if (strlen($value) > 72) {
                    $fail('This password is too long. Use a shorter password (up to 72 bytes).');
                }
            }],
        ]);
        $this->downloadAccess->setPassword($validated['password']);

        return redirect()->route('admin.kiosk-app.index')->with('success', 'Download password saved. Visitors must use the new password to unlock the Downloads area.');
    }

    public function publish(Request $request, KioskAppRelease $release): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $publish = $request->boolean('publish', true);

        $release->forceFill([
            'is_published' => $publish,
            'published_at' => $publish ? now() : null,
        ])->save();

        $this->releases->forgetCachedCatalog();

        return back()->with(
            'success',
            $publish
                ? 'Build published. Gyms can download it now.'
                : 'Build hidden. Gyms can no longer download it.'
        );
    }

    public function destroy(Request $request, KioskAppRelease $release): RedirectResponse
    {
        $this->authorizeAdmin($request);

        Storage::disk(KioskAppRelease::STORAGE_DISK)->delete((string) $release->file_path);
        $release->delete();

        $this->releases->forgetCachedCatalog();

        return back()->with('success', 'Build deleted.');
    }

    public function download(Request $request, KioskAppRelease $release): StreamedResponse
    {
        $this->authorizeAdmin($request);

        return $this->releases->streamLocalFile($release);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'software_admin', 403);
    }
}
