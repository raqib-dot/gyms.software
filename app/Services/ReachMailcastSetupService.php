<?php

namespace App\Services;

use App\Models\Gym;
use Illuminate\Support\Facades\Log;

class ReachMailcastSetupService
{
    public function __construct(
        private readonly ReachTemplateBootstrapper $bootstrapper,
        private readonly MailcastService $mailcast,
    ) {
    }

    public function provisionForGym(Gym $gym, ?int $creatorUserId = null): array
    {
        $warnings = [];

        try {
            $this->bootstrapper->ensureForGym($gym, $creatorUserId);
        } catch (\Throwable $e) {
            Log::warning('Reach template bootstrap failed during gym Mailcast setup', [
                'gym_id' => $gym->id,
                'gym_uuid' => $gym->uuid,
                'message' => $e->getMessage(),
            ]);

            $warnings[] = 'Reach templates could not be preloaded for this gym.';
        }

        if (!$this->mailcast->isConfigured()) {
            if ($this->mailcast->isEnabled()) {
                $warnings[] = 'Mailcast is enabled, but the platform integration is not fully configured yet.';
            }

            return [
                'configured' => false,
                'warnings' => $warnings,
            ];
        }

        $workspaceResult = $this->mailcast->ensureWorkspaceForGym($gym);
        if (!($workspaceResult['success'] ?? false)) {
            $warnings[] = (string) ($workspaceResult['message'] ?? 'Mailcast workspace provisioning failed.');

            return [
                'configured' => true,
                'warnings' => $warnings,
            ];
        }

        try {
            $templates = $this->bootstrapper->templatesForGym($gym);
        } catch (\Throwable $e) {
            Log::warning('Reach template fetch failed during Mailcast sync', [
                'gym_id' => $gym->id,
                'gym_uuid' => $gym->uuid,
                'message' => $e->getMessage(),
            ]);

            $warnings[] = 'Reach templates were created, but Mailcast template syncing could not start.';

            return [
                'configured' => true,
                'warnings' => $warnings,
            ];
        }

        $syncResult = $this->mailcast->syncTemplatesForGym(
            $gym,
            $templates,
            $this->mailcast->gymPreviewTokens($gym),
        );
        if (!($syncResult['success'] ?? false)) {
            $warnings[] = (string) ($syncResult['message'] ?? 'Mailcast template syncing failed.');

            return [
                'configured' => true,
                'warnings' => $warnings,
            ];
        }

        foreach ((array) ($syncResult['failed'] ?? []) as $failure) {
            $templateName = trim((string) data_get($failure, 'template_name', 'Template'));
            $message = trim((string) data_get($failure, 'message', 'sync failed'));
            $warnings[] = "{$templateName}: {$message}";
        }

        return [
            'configured' => true,
            'warnings' => $warnings,
        ];
    }
}
