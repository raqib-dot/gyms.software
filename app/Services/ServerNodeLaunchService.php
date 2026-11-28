<?php

namespace App\Services;

use App\Models\ServerNodeLaunch;

class ServerNodeLaunchService
{
    /**
     * Ordered provisioning steps as LaunchServerNodeJob runs them, with the
     * labels the Node Launch page shows. NodeLaunchesPayload keeps its own
     * sentence-case copy for the list page.
     */
    public const STEP_LABELS = [
        'validate_settings' => 'Validate Settings',
        'create_server_node_record' => 'Create Cluster Node Record',
        'create_vultr_instance' => 'Create Vultr Instance',
        'wait_for_vultr_instance' => 'Wait for Vultr Networking',
        'create_nodepanel_server' => 'Register NodePanel Server',
        'install_nodepanel_agent' => 'Install NodePanel Agent',
        'create_nodepanel_database' => 'Create Database and DB User',
        'create_nodepanel_site' => 'Create NodePanel Site',
        'configure_nodepanel_git' => 'Configure App Git Binding',
        'configure_github_deploy_key' => 'Configure GitHub Deploy Key',
        'configure_deploy_commands' => 'Configure Deploy Commands',
        'configure_github_webhook' => 'Configure GitHub Auto-Deploy Webhook',
        'render_node_env' => 'Render and Upload Node .env',
        'ensure_php_cli_runtime' => 'Ensure PHP Runtime',
        'trigger_initial_deploy' => 'Trigger Initial Deploy',
        'wait_for_initial_deploy_artifacts' => 'Wait for Deploy Artifacts',
        'sync_node_cluster_registry' => 'Seed Node Cluster Registry',
        'create_cloudflare_hostname' => 'Create Cloudflare Hostname',
        'wait_for_cloudflare_hostname' => 'Wait for Cloudflare SSL Active',
        'configure_nodepanel_ingress_post_deploy' => 'Configure Ingress Hostnames and SSL',
        'verify_cluster_connectivity' => 'Verify Node Connectivity',
    ];

    public function stepLabel(?string $step): ?string
    {
        $step = trim((string) $step);
        if ($step === '') {
            return null;
        }

        return self::STEP_LABELS[$step] ?? ucfirst(str_replace('_', ' ', $step));
    }

    /**
     * Per-step state for the progress list. Completed steps come from
     * state_payload.steps (written by markStepCompleted); anything before the
     * current step also counts as completed so a launch that predates step
     * tracking still renders sensibly. An unknown current_step is appended so
     * it is never hidden.
     *
     * @return array<int, array{key: string, label: string, status: string, completed_at: string|null}>
     */
    public function stepStates(ServerNodeLaunch $launch): array
    {
        $status = (string) $launch->status;
        $current = trim((string) ($launch->current_step ?? ''));
        $keys = array_keys(self::STEP_LABELS);
        if ($current !== '' && !in_array($current, $keys, true)) {
            $keys[] = $current;
        }

        $currentIndex = array_search($current, $keys, true);
        $tracked = data_get($launch->state_payload, 'steps', []);
        $tracked = is_array($tracked) ? $tracked : [];

        $steps = [];
        foreach ($keys as $index => $key) {
            $meta = is_array($tracked[$key] ?? null) ? $tracked[$key] : [];
            $completedAt = isset($meta['completed_at']) && is_string($meta['completed_at']) ? $meta['completed_at'] : null;
            $trackedCompleted = ($meta['status'] ?? null) === 'completed';
            $beforeCurrent = $currentIndex !== false && $index < $currentIndex;

            if ($status === ServerNodeLaunch::STATUS_SUCCEEDED) {
                $state = 'completed';
            } elseif ($key === $current && $status === ServerNodeLaunch::STATUS_FAILED) {
                $state = 'failed';
            } elseif ($trackedCompleted || $beforeCurrent) {
                $state = 'completed';
            } elseif ($key === $current && $status === ServerNodeLaunch::STATUS_RUNNING) {
                $state = 'running';
            } else {
                $state = 'pending';
            }

            $steps[] = [
                'key' => $key,
                'label' => (string) $this->stepLabel($key),
                'status' => $state,
                'completed_at' => $state === 'completed' ? $completedAt : null,
            ];
        }

        return $steps;
    }

    public function appendDiagnostic(
        ServerNodeLaunch $launch,
        string $message,
        string $level = 'info',
        array $context = []
    ): ServerNodeLaunch {
        $state = is_array($launch->state_payload) ? $launch->state_payload : [];
        $events = data_get($state, 'diagnostic.events', []);
        $events = is_array($events) ? $events : [];

        $events[] = [
            'at' => now()->toIso8601String(),
            'level' => trim($level) !== '' ? mb_substr(trim($level), 0, 20) : 'info',
            'step' => (string) ($launch->current_step ?? ''),
            'message' => $this->trimMessage($message),
            'context' => $this->sanitize($context),
        ];

        if (count($events) > 400) {
            $events = array_slice($events, -400);
        }

        data_set($state, 'diagnostic.events', $events);
        $launch->state_payload = $state;
        $launch->save();

        return $launch->refresh();
    }

    public function markRunning(
        ServerNodeLaunch $launch,
        string $step,
        int $progressPercent,
        string $message
    ): ServerNodeLaunch {
        $launch->fill([
            'status' => ServerNodeLaunch::STATUS_RUNNING,
            'current_step' => $step,
            'progress_percent' => max(0, min(99, $progressPercent)),
            'message' => $this->trimMessage($message),
            'started_at' => $launch->started_at ?? now(),
            'failed_at' => null,
            'error_message' => null,
            'error_context' => null,
        ]);
        $launch->save();

        return $launch->refresh();
    }

    public function markStepCompleted(
        ServerNodeLaunch $launch,
        string $step,
        int $progressPercent,
        string $message
    ): ServerNodeLaunch {
        $state = is_array($launch->state_payload) ? $launch->state_payload : [];
        $steps = is_array($state['steps'] ?? null) ? $state['steps'] : [];
        $steps[$step] = [
            'status' => 'completed',
            'completed_at' => now()->toIso8601String(),
        ];
        $state['steps'] = $steps;

        $launch->fill([
            'status' => ServerNodeLaunch::STATUS_RUNNING,
            'current_step' => $step,
            'progress_percent' => max(0, min(99, $progressPercent)),
            'message' => $this->trimMessage($message),
            'state_payload' => $state,
        ]);
        $launch->save();

        return $launch->refresh();
    }

    public function putState(ServerNodeLaunch $launch, string $key, mixed $value): ServerNodeLaunch
    {
        $state = is_array($launch->state_payload) ? $launch->state_payload : [];
        data_set($state, $key, $value);
        $launch->state_payload = $state;
        $launch->save();

        return $launch->refresh();
    }

    public function setExternalId(ServerNodeLaunch $launch, string $column, mixed $value): ServerNodeLaunch
    {
        if (!in_array($column, $this->externalIdColumns(), true)) {
            return $launch;
        }

        $launch->forceFill([$column => $value])->save();
        return $launch->refresh();
    }

    public function markFailed(ServerNodeLaunch $launch, string $message, array $context = []): ServerNodeLaunch
    {
        $launch->fill([
            'status' => ServerNodeLaunch::STATUS_FAILED,
            'failed_at' => now(),
            'message' => $this->trimMessage($message),
            'error_message' => mb_substr($message, 0, 3000),
            'error_context' => $this->sanitize($context),
        ]);
        $launch->save();

        return $launch->refresh();
    }

    public function markSucceeded(ServerNodeLaunch $launch, string $message = 'Launch completed successfully.'): ServerNodeLaunch
    {
        $launch->fill([
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'message' => $this->trimMessage($message),
            'finished_at' => now(),
            'failed_at' => null,
            'error_message' => null,
            'error_context' => null,
        ]);
        $launch->save();

        return $launch->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    public function sanitizedStatusPayload(ServerNodeLaunch $launch): array
    {
        return [
            'id' => (int) $launch->id,
            'uuid' => (string) $launch->uuid,
            'status' => (string) $launch->status,
            'current_step' => (string) ($launch->current_step ?? ''),
            'current_step_label' => $this->stepLabel($launch->current_step),
            'progress_percent' => (int) ($launch->progress_percent ?? 0),
            'message' => (string) ($launch->message ?? ''),
            'error_message' => trim((string) ($launch->error_message ?? '')),
            'server_node_id' => $launch->server_node_id ? (int) $launch->server_node_id : null,
            'server_node' => $this->serverNodeSummary($launch),
            'created_at' => $launch->created_at?->toIso8601String(),
            'started_at' => $launch->started_at?->toIso8601String(),
            'updated_at' => $launch->updated_at?->toIso8601String(),
            'finished_at' => $launch->finished_at?->toIso8601String(),
            'failed_at' => $launch->failed_at?->toIso8601String(),
            'external_ids' => $launch->externalIds(),
            'steps' => $this->stepStates($launch),
            'error_context' => $this->sanitize(is_array($launch->error_context) ? $launch->error_context : []),
            'diagnostic_log' => $this->diagnosticEvents($launch),
            'completion_prompt' => $this->completionPrompt($launch),
        ];
    }

    /**
     * The node this launch created (appears mid-launch once the cluster row
     * exists), with the heartbeat facts the summary card shows.
     *
     * @return array<string, mixed>|null
     */
    private function serverNodeSummary(ServerNodeLaunch $launch): ?array
    {
        if (!$launch->server_node_id) {
            return null;
        }

        $node = $launch->relationLoaded('serverNode') ? $launch->serverNode : $launch->serverNode()->first();
        if (!$node) {
            return null;
        }

        $stats = is_array($node->stats) ? $node->stats : [];
        $environment = is_string($stats['app_env'] ?? null) ? strtolower(trim((string) $stats['app_env'])) : '';

        return [
            'id' => (int) $node->id,
            'uuid' => (string) $node->uuid,
            'name' => (string) $node->name,
            'url' => (string) $node->url,
            'status' => (string) $node->status,
            'health_status' => (string) ($node->health_status ?? ''),
            'region' => trim((string) ($node->region ?? '')) !== '' ? (string) $node->region : null,
            'show_url' => route('admin.servers.show', $node),
            'environment' => $environment !== '' ? $environment : null,
            'php_version' => is_string($stats['php_version'] ?? null) ? $stats['php_version'] : null,
            'laravel_version' => is_string($stats['laravel_version'] ?? null) ? $stats['laravel_version'] : null,
            'last_heartbeat_at' => $node->last_heartbeat_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function externalIdColumns(): array
    {
        return [
            'vultr_instance_id',
            'vultr_instance_ip',
            'nodepanel_server_id',
            'nodepanel_site_id',
            'nodepanel_database_id',
            'github_deploy_key_id',
            'cloudflare_hostname_id',
        ];
    }

    private function trimMessage(string $message): string
    {
        return mb_substr(trim($message), 0, 500);
    }

    /**
     * @return array{
     *     message: string,
     *     tone: string,
     *     hardware_required: bool,
     *     feedback_email: array{to: string, subject: string, body: string, mailto_url: string}|null
     * }|null
     */
    private function completionPrompt(ServerNodeLaunch $launch): ?array
    {
        if ($launch->status !== ServerNodeLaunch::STATUS_SUCCEEDED) {
            return null;
        }

        $hardwareRequired = $this->hardwareRequiredForLaunch($launch);

        return [
            'message' => 'done',
            'tone' => 'success',
            'hardware_required' => $hardwareRequired,
            'feedback_email' => $hardwareRequired ? $this->hardwareFeedbackEmail($launch) : null,
        ];
    }

    private function hardwareRequiredForLaunch(ServerNodeLaunch $launch): bool
    {
        $request = is_array($launch->request_payload) ? $launch->request_payload : [];

        foreach (['hardware_required', 'requires_hardware', 'needs_hardware', 'hardware.required'] as $key) {
            if ($this->truthy(data_get($request, $key))) {
                return true;
            }
        }

        foreach (['hardware_requirements', 'hardware_items', 'hardware.items', 'hardware.notes'] as $key) {
            if ($this->hasMeaningfulValue(data_get($request, $key))) {
                return true;
            }
        }

        return false;
    }

    private function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value !== 0;
        }

        if (!is_string($value)) {
            return false;
        }

        return in_array(mb_strtolower(trim($value)), ['1', 'true', 'yes', 'y', 'on', 'required'], true);
    }

    private function hasMeaningfulValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return trim((string) $value) !== '';
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ($this->hasMeaningfulValue($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{to: string, subject: string, body: string, mailto_url: string}
     */
    private function hardwareFeedbackEmail(ServerNodeLaunch $launch): array
    {
        $to = trim((string) config('mail.feedback.address', 'feedback@gyms.software'));
        if ($to === '') {
            $to = 'feedback@gyms.software';
        }

        $subject = 'Hardware required for launch #' . $launch->id;
        $body = $this->hardwareFeedbackBody($launch);

        return [
            'to' => $to,
            'subject' => $subject,
            'body' => $body,
            'mailto_url' => $this->mailtoUrl($to, $subject, $body),
        ];
    }

    private function hardwareFeedbackBody(ServerNodeLaunch $launch): string
    {
        $request = is_array($launch->request_payload) ? $launch->request_payload : [];
        $name = trim((string) data_get($request, 'name', ''));
        $subdomain = trim((string) data_get($request, 'node_subdomain', ''));
        $hardwareSummary = $this->hardwareRequirementSummary($request);

        $lines = [
            'A completed server node launch requires hardware follow-up.',
            '',
            'Launch ID: #' . $launch->id,
            'Launch UUID: ' . (string) $launch->uuid,
        ];

        if ($name !== '') {
            $lines[] = 'Node name: ' . $name;
        }

        if ($subdomain !== '') {
            $lines[] = 'Node subdomain: ' . $subdomain;
        }

        if ($hardwareSummary !== '') {
            $lines[] = 'Hardware details: ' . $hardwareSummary;
        }

        $lines[] = '';
        $lines[] = 'Please advise the operator on the required hardware and next steps.';

        return implode("\n", $lines);
    }

    private function hardwareRequirementSummary(array $request): string
    {
        foreach (['hardware_requirements', 'hardware_items', 'hardware.items', 'hardware.notes'] as $key) {
            $summary = $this->stringifyHardwareValue(data_get($request, $key));
            if ($summary !== '') {
                return $summary;
            }
        }

        return '';
    }

    private function stringifyHardwareValue(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return '';
        }

        if (is_scalar($value)) {
            return trim((string) $value);
        }

        if (!is_array($value)) {
            return '';
        }

        $parts = [];
        foreach ($value as $item) {
            $part = $this->stringifyHardwareValue($item);
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return implode(', ', $parts);
    }

    private function mailtoUrl(string $to, string $subject, string $body): string
    {
        $cleanTo = str_replace(["\r", "\n"], '', $to);

        return 'mailto:' . $cleanTo
            . '?subject=' . rawurlencode($subject)
            . '&body=' . rawurlencode($body);
    }

    /**
     * @return array<int, array{at: string, level: string, step: string, message: string, context: array<string, mixed>}>
     */
    private function diagnosticEvents(ServerNodeLaunch $launch, int $limit = 250): array
    {
        $events = data_get($launch->state_payload, 'diagnostic.events', []);
        if (!is_array($events)) {
            return [];
        }

        $normalized = [];
        foreach ($events as $event) {
            if (!is_array($event)) {
                continue;
            }

            $normalized[] = [
                'at' => (string) ($event['at'] ?? ''),
                'level' => (string) ($event['level'] ?? 'info'),
                'step' => (string) ($event['step'] ?? ''),
                'message' => (string) ($event['message'] ?? ''),
                'context' => $this->sanitize(is_array($event['context'] ?? null) ? $event['context'] : []),
            ];
        }

        if (count($normalized) > $limit) {
            $normalized = array_slice($normalized, -$limit);
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function sanitize(array $input): array
    {
        $output = [];
        foreach ($input as $key => $value) {
            $lower = strtolower((string) $key);
            if (
                str_contains($lower, 'token')
                || str_contains($lower, 'secret')
                || str_contains($lower, 'password')
                || str_contains($lower, 'private_key')
                || str_contains($lower, 'api_key')
                || str_contains($lower, 'apikey')
                || str_contains($lower, 'credential')
                || str_contains($lower, 'authorization')
            ) {
                $output[$key] = '[redacted]';
                continue;
            }

            if (is_array($value)) {
                $output[$key] = $this->sanitize($value);
                continue;
            }

            $output[$key] = $value;
        }

        return $output;
    }
}
