<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\StageWebsiteMediaRequest;
use App\Models\Gym;
use App\Support\Website\WebsiteImageCatalog;
use App\Support\Website\WebsiteImageSlotRegistry;
use App\Support\Website\WebsiteMediaLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebsiteMediaController extends Controller
{
    public function __construct(
        private readonly WebsiteImageCatalog $catalog,
        private readonly WebsiteImageSlotRegistry $slotRegistry,
        private readonly WebsiteMediaLibrary $mediaLibrary,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $gym = $this->gymFromRequest($request);
        $this->ensureWebsiteEnabled($gym);

        $templateKey = $request->query('template_key');
        $slotId = (string) $request->query('slot_id', '');
        $slot = $slotId !== '' ? $this->slotRegistry->find($slotId) : null;
        $assets = $slotId !== ''
            ? $this->catalog->forSlot($slotId)
            : $this->catalog->all();
        $recommended = $slotId !== ''
            ? $this->catalog->recommendedForSlot($slotId, is_string($templateKey) ? $templateKey : null)
            : [];

        return response()->json([
            'template_key' => $templateKey,
            'slot' => $slot,
            'recommended' => $recommended,
            'assets' => $assets,
        ]);
    }

    public function library(Request $request): JsonResponse
    {
        $gym = $this->gymFromRequest($request);
        $this->ensureWebsiteEnabled($gym);

        return response()->json([
            'assets' => $this->mediaLibrary->library($gym),
        ]);
    }

    public function stage(StageWebsiteMediaRequest $request): JsonResponse
    {
        $gym = $this->gymFromRequest($request);
        $this->ensureWebsiteEnabled($gym);

        $asset = $this->mediaLibrary->stageUpload($gym, $request->file('file'));

        return response()->json($asset, 201);
    }

    public function destroy(Request $request, string $token): JsonResponse
    {
        // Same people who may stage an upload (StageWebsiteMediaRequest).
        abort_unless((bool) $request->user()?->canManageGym(), 403);

        $gym = $this->gymFromRequest($request);
        $this->ensureWebsiteEnabled($gym);

        $this->mediaLibrary->deleteStagedUpload($gym, $token);

        return response()->json([], 204);
    }

    private function gymFromRequest(Request $request): Gym
    {
        return Gym::query()->findOrFail($request->user()->gym_id);
    }

    private function ensureWebsiteEnabled(Gym $gym): void
    {
        abort_unless($gym->hasFeature('website'), 403);
    }
}
