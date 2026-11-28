<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\KioskPairingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Client node → admin node: a gym hosted on a client node has typed a kiosk's
 * pairing key into its Terminals page. Applies the claim to the pairing
 * record that lives here on the admin node.
 */
class KioskPairingClusterController extends Controller
{
    public function __construct(private readonly KioskPairingService $pairings) {}

    public function claim(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json(['result' => 'error', 'message' => 'Kiosk pairings are only held on the admin node.'], 409);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'gym_id' => ['nullable', 'integer'],
            'gym_uuid' => ['nullable', 'string', 'max:36'],
            'gym_name' => ['nullable', 'string', 'max:255'],
            'kiosk_link_id' => ['nullable', 'integer'],
            'kiosk_type' => ['required', 'string', 'max:32'],
            'url' => ['required', 'string', 'max:2048'],
            'secret' => ['required', 'string', 'max:500'],
            'relay' => ['nullable', 'array'],
        ]);

        $result = $this->pairings->claim((string) $validated['code'], $validated);

        return response()->json([
            'result' => $result['result'],
            'message' => $result['message'],
        ], $result['result'] === KioskPairingService::RESULT_OK ? 200 : 422);
    }
}
