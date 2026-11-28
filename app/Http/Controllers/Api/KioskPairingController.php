<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\KioskPairingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the kiosk app talks to on gyms.software while it is being set up:
 * ask for a three-word key, then poll until a gym has linked it.
 */
class KioskPairingController extends Controller
{
    public function __construct(private readonly KioskPairingService $pairings) {}

    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'kiosk_type' => ['required', 'string', 'max:32'],
            'device' => ['nullable', 'array'],
            'device.model' => ['nullable', 'string', 'max:120'],
            'device.manufacturer' => ['nullable', 'string', 'max:120'],
            'device.serial' => ['nullable', 'string', 'max:120'],
            'device.android_version' => ['nullable', 'string', 'max:40'],
            'device.app_version' => ['nullable', 'string', 'max:60'],
            'device.app_id' => ['nullable', 'string', 'max:120'],
        ]);

        if ($this->pairings->normalizeType((string) $validated['kiosk_type']) === null) {
            return response()->json(['message' => 'Unknown kiosk type.'], 422);
        }

        $pairing = $this->pairings->start((string) $validated['kiosk_type'], (array) ($validated['device'] ?? []));

        return response()->json($pairing, 201);
    }

    public function poll(Request $request, string $code): JsonResponse
    {
        $token = trim((string) ($request->query('poll_token') ?? $request->header('X-Kiosk-Poll-Token') ?? ''));
        if ($token === '') {
            return response()->json(['status' => KioskPairingService::RESULT_NOT_FOUND], 404);
        }

        $result = $this->pairings->poll($code, $token);

        return response()->json($result, $result['status'] === KioskPairingService::RESULT_NOT_FOUND ? 404 : 200);
    }
}
