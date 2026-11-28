<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\ServerNode;
use App\Services\SecurityAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

use function Illuminate\Support\defer;

/**
 * Client node → admin node: a suspicious login or a role change happened on
 * a gym hosted on a client node. The alert switches, the alerts address and
 * the webhook are kept on the admin node only, so the admin node checks them
 * here and sends the alert.
 */
class SecurityAlertClusterController extends Controller
{
    private const MAX_CONTEXT_FIELDS = 20;

    public function __construct(private readonly SecurityAlertService $alerts) {}

    public function store(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Security alerts are only sent from the admin node.',
            ], 409);
        }

        $validated = $request->validate([
            'event' => ['required', 'string', Rule::in(array_keys(SecurityAlertService::OPT_IN_EVENTS))],
            'title' => ['required', 'string', 'max:255'],
            'context' => ['nullable', 'array'],
        ]);

        // Plain values only, few and short: they go into an email and a
        // webhook. "node" is left out here and set below.
        $context = [];
        foreach ((array) ($validated['context'] ?? []) as $key => $value) {
            if (count($context) >= self::MAX_CONTEXT_FIELDS) {
                break;
            }

            if (! is_string($key) || $key === 'node' || ! (is_scalar($value) || $value === null)) {
                continue;
            }

            $context[mb_substr($key, 0, 64)] = is_string($value) ? mb_substr($value, 0, 500) : $value;
        }

        // Say which node it came from; the node cannot set this itself.
        $caller = app()->has('cluster_caller') ? app('cluster_caller') : null;
        if ($caller instanceof ServerNode) {
            $context['node'] = (string) ($caller->name ?: $caller->url ?: $caller->uuid);
        }

        $event = (string) $validated['event'];
        $title = (string) $validated['title'];
        $enabled = $this->alerts->optInEnabled($event);

        // Send it after answering. The email and the webhook can take several
        // seconds, and the client node gives up and moves on after five.
        if ($enabled) {
            defer(fn () => $this->alerts->deliverOptIn($event, $title, $context));
        }

        return response()->json([
            'success' => true,
            'enabled' => $enabled,
        ]);
    }
}
