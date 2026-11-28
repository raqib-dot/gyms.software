<?php

namespace App\Http\Controllers;

use App\Services\KioskAppReleaseService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * The gym-facing Downloads page: the current Android kiosk app build for each
 * terminal type, ready to install on a tablet.
 */
class KioskAppDownloadController extends Controller
{
    public function __construct(
        private readonly KioskAppReleaseService $releases,
    ) {
    }

    public function index(Request $request): View
    {
        $releases = $this->releases->latestReleases();

        return view('kiosk-app.downloads', [
            'downloadsPayload' => [
                'releases' => array_map(
                    fn (array $release): array => [
                        ...$release,
                        'downloadUrl' => route('kiosk-app.download', ['release' => $release['uuid']]),
                    ],
                    $releases
                ),
                'routes' => [
                    'terminals' => route('settings.kiosk.links.index'),
                ],
            ],
        ]);
    }

    public function download(Request $request, string $release): Response
    {
        return $this->releases->download($release);
    }
}
