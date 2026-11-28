<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Support\Billing\EmailPackageAllowance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin → client: a gym's email-package allowance.
 *
 * Only settings.email_package changes. The full gym sync would also overwrite
 * billing fields this node keeps for itself, and it creates the gym when it
 * is missing, so it is not used for this.
 */
class EmailPackageAllowanceClusterController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'gym_uuid' => ['required', 'uuid'],
            'email_package' => ['required', 'array'],
            'email_package.assigned' => ['required', 'boolean'],
            'email_package.package_name' => ['nullable', 'string', 'max:255'],
            'email_package.package_status' => ['nullable', 'string', 'max:50'],
            // Always sent: a missing limit must not be read as unlimited.
            'email_package.monthly_email_limit' => ['present', 'nullable', 'integer', 'min:0'],
            'email_package.assignment_status' => ['nullable', 'string', 'max:50'],
            'email_package.trial_ends_at' => ['nullable', 'date'],
            'email_package.synced_at' => ['nullable', 'date'],
        ]);

        // Never create the gym here: a gym deleted on this node stays deleted.
        $gym = Gym::query()->where('uuid', (string) $validated['gym_uuid'])->first();
        if (! $gym instanceof Gym) {
            return response()->json([
                'success' => false,
                'message' => 'Gym not found on this node.',
            ], 404);
        }

        $snapshot = $validated['email_package'];
        $snapshot['assigned'] = (bool) $snapshot['assigned'];
        if (($snapshot['monthly_email_limit'] ?? null) !== null) {
            $snapshot['monthly_email_limit'] = (int) $snapshot['monthly_email_limit'];
        }

        $applied = EmailPackageAllowance::applyOnNode($gym, $snapshot);

        return response()->json([
            'success' => true,
            'applied' => $applied,
            'message' => $applied
                ? 'Email package allowance updated.'
                : 'This node already has a newer email package allowance for the gym.',
        ]);
    }
}
