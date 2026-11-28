<?php

namespace App\Http\Controllers;

use App\Services\KioskAppReleaseService;
use App\Services\KioskDownloadAccess;
use App\Services\LocaleResolver;
use App\Support\Kiosk\KioskAppFlavors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class PublicKioskAppDownloadController extends Controller
{
    public function __construct(
        private readonly KioskAppReleaseService $releases,
        private readonly KioskDownloadAccess $access,
    ) {}

    public function index(Request $request): View
    {
        $unlocked = $this->access->isUnlocked($request);
        $releases = $unlocked ? collect($this->releases->latestReleases())->keyBy('terminalType') : collect();

        return view('marketing.downloads', [
            'unlocked' => $unlocked,
            'passwordConfigured' => $this->access->isConfigured(),
            'kiosks' => $unlocked ? collect(KioskAppFlavors::types())->map(fn (string $type): array => [
                'type' => $type,
                'appName' => KioskAppFlavors::appName($type),
                'description' => KioskAppFlavors::description($type),
                'release' => $releases->get($type),
            ])->all() : [],
        ]);
    }

    public function unlock(Request $request): RedirectResponse
    {
        $copy = __('resources-page.text');
        $text = static fn (string $source): string => is_array($copy) ? ($copy[$source] ?? $source) : $source;
        $key = 'kiosk-downloads:'.hash('sha256', (string) $request->ip());
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, $text('Too many password attempts. Please try again in a minute.'));
        RateLimiter::hit($key, 60);

        $validated = $request->validate(['password' => ['required', 'string', 'max:72']], [
            'password.required' => $text('Please enter the download password.'),
            'password.string' => $text('The download password must be text.'),
            'password.max' => $text('The download password must not exceed :max characters.'),
        ]);
        if (! $this->access->unlock($request, $validated['password'])) {
            throw ValidationException::withMessages(['password' => $text('The download password is incorrect. Please try again.')]);
        }

        RateLimiter::clear($key);

        return $this->catalogRedirect();
    }

    public function lock(Request $request): RedirectResponse
    {
        $this->access->lock($request);

        return $this->catalogRedirect();
    }

    public function latest(string $type): Response
    {
        $release = collect($this->releases->latestReleases())->firstWhere('terminalType', $type);
        abort_if($release === null, 404);

        return $this->releases->download($release['uuid']);
    }

    public function download(string $release): Response
    {
        return $this->releases->download($release);
    }

    private function catalogRedirect(): RedirectResponse
    {
        return redirect()->route('resources.downloads.localized', [
            'locale' => app(LocaleResolver::class)->toUrlSegment(app()->getLocale()),
        ]);
    }
}
