<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\MailcowProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Client node → admin node: a gym hosted on a client node wants its custom
 * domain set up in Mailcow. Mailcow only accepts API calls from whitelisted
 * IPs, which is the admin node's, so the admin does the work against its copy
 * of the gym and hands the provisioning record back for the node to store.
 */
class MailcowProvisioningClusterController extends Controller
{
    public function __construct(private readonly MailcowProvisioningService $mailcowProvisioning) {}

    public function provisionTenantDomain(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Mailcow provisioning runs on the admin node.'], 409);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'string', 'max:36'],
            'custom_domain' => ['required', 'string', 'max:253'],
            'reply_local_part' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9._+-]+$/i'],
        ]);

        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        if (! $callerNode instanceof ServerNode) {
            return response()->json(['success' => false, 'message' => 'The calling node could not be resolved from the registry.'], 403);
        }

        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym instanceof Gym) {
            return response()->json(['success' => false, 'message' => 'This gym is not in the admin node directory yet.'], 404);
        }

        if ((int) $gym->server_node_id !== (int) $callerNode->id) {
            return response()->json(['success' => false, 'message' => 'This gym is hosted on a different node.'], 403);
        }

        // The hosting node owns the gym's domain; the admin copy can lag behind.
        $domain = strtolower(trim((string) $validated['custom_domain'], ". \t\n\r\0\x0B"));
        if ($domain !== strtolower(trim((string) $gym->custom_domain, '.'))) {
            try {
                $gym->forceFill(['custom_domain' => $domain])->saveQuietly();
            } catch (\Throwable $exception) {
                return response()->json([
                    'success' => false,
                    'message' => 'The admin node could not record '.$domain.' for this gym: '.$exception->getMessage(),
                ], 422);
            }
        }

        $provisioning = $this->mailcowProvisioning->provisionTenantDomain(
            $gym->fresh(),
            $validated['reply_local_part'] ?? null,
        );

        return response()->json([
            'success' => (string) ($provisioning['status'] ?? '') === 'provisioned',
            'message' => $provisioning['message'] ?? null,
            'provisioning' => $provisioning,
        ]);
    }
}
