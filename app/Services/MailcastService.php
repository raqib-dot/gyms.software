<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailTemplate;
use App\Models\Setting;
use App\Services\ReachEmailPersonalization;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MailcastService
{
    private bool $attemptedAdminConfigSync = false;

    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->isEnabled()
            && $this->baseUrl() !== ''
            && $this->platformApiToken() !== '';
    }

    public function isEnabled(): bool
    {
        return (bool) ($this->currentPlatformSettings()['enabled'] ?? false);
    }

    public function baseUrl(): string
    {
        return $this->normalizeBaseUrl((string) ($this->currentPlatformSettings()['base_url'] ?? ''));
    }

    public function scriptUrl(): string
    {
        $baseUrl = $this->baseUrl();

        return $baseUrl !== ''
            ? $baseUrl . '/build/editor/embed.js'
            : '';
    }

    public function ensureWorkspaceForGym(Gym $gym): array
    {
        if ($gym->hasMailcastWorkspace()) {
            return [
                'success' => true,
                'created' => false,
                'workspace_id' => (string) ($gym->mailcast_workspace_id ?? ''),
                'workspace_slug' => (string) ($gym->mailcast_workspace_slug ?? ''),
            ];
        }

        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Mailcast is not configured.',
            ];
        }

        $workspaceSlug = $this->workspaceSlugForGym($gym);
        $workspaceResult = $this->provisionWorkspace(
            (string) ($gym->name ?: 'Gym Workspace'),
            $workspaceSlug,
            [
                'gym_id' => $gym->id,
                'gym_uuid' => $gym->uuid,
            ]
        );

        if (!($workspaceResult['success'] ?? false)) {
            return $workspaceResult;
        }

        $workspaceId = $this->firstStringValue($workspaceResult['workspace_id'] ?? null);
        $workspaceToken = $this->firstStringValue($workspaceResult['workspace_api_token'] ?? null);

        $gym->forceFill([
            'mailcast_workspace_id' => $workspaceId,
            'mailcast_workspace_slug' => $this->firstStringValue(
                $workspaceResult['workspace_slug'] ?? null,
                $workspaceSlug,
            ),
        ]);
        if ($workspaceToken !== null) {
            $gym->setMailcastWorkspaceApiToken($workspaceToken);
        }
        $gym->save();

        return [
            'success' => true,
            'created' => true,
            'workspace_id' => (string) ($gym->mailcast_workspace_id ?? ''),
            'workspace_slug' => (string) ($gym->mailcast_workspace_slug ?? ''),
            'workspace_api_token' => $workspaceToken ?? '',
        ];
    }

    public function ensurePlatformWorkspace(): array
    {
        $workspace = $this->currentPlatformWorkspace();
        if ($workspace['has_workspace']) {
            return [
                'success' => true,
                'created' => false,
                'workspace_id' => $workspace['workspace_id'],
                'workspace_slug' => $workspace['workspace_slug'],
                'workspace_api_token' => $workspace['workspace_api_token'],
            ];
        }

        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'message' => 'Mailcast is not configured.',
            ];
        }

        $workspaceSlug = $this->platformWorkspaceSlug();
        $workspaceResult = $this->provisionWorkspace(
            $this->platformWorkspaceName(),
            $workspaceSlug,
            [
                'scope' => 'platform',
            ]
        );

        if (!($workspaceResult['success'] ?? false)) {
            return $workspaceResult;
        }

        Setting::set(
            'services.mailcast.platform_workspace_id',
            trim((string) ($workspaceResult['workspace_id'] ?? ''))
        );
        Setting::set(
            'services.mailcast.platform_workspace_slug',
            trim((string) ($workspaceResult['workspace_slug'] ?? $workspaceSlug))
        );

        $workspaceToken = $this->firstStringValue($workspaceResult['workspace_api_token'] ?? null);
        if ($workspaceToken !== null) {
            Setting::set('services.mailcast.platform_workspace_api_token', $workspaceToken, 'encrypted');
        }

        return [
            'success' => true,
            'created' => true,
            'workspace_id' => trim((string) ($workspaceResult['workspace_id'] ?? '')),
            'workspace_slug' => trim((string) ($workspaceResult['workspace_slug'] ?? $workspaceSlug)),
            'workspace_api_token' => $workspaceToken ?? '',
        ];
    }

    public function issueEditorTokenForGym(Gym $gym): array
    {
        $apiToken = $this->resolveEditorApiToken($gym->mailcastWorkspaceApiToken());
        if ($apiToken === null) {
            return [
                'success' => false,
                'message' => 'Mailcast editor authentication is not configured for this gym yet.',
            ];
        }

        return $this->exchangeEditorToken($apiToken, [
            'gym_id' => $gym->id,
            'gym_uuid' => $gym->uuid,
            'workspace_id' => $gym->mailcast_workspace_id,
            'workspace_slug' => $gym->mailcast_workspace_slug,
        ]);
    }

    public function issuePlatformEditorToken(): array
    {
        $workspaceResult = $this->ensurePlatformWorkspace();
        if (!($workspaceResult['success'] ?? false)) {
            return $workspaceResult;
        }

        $workspace = $this->currentPlatformWorkspace();
        $platformToken = $this->resolveEditorApiToken($workspace['workspace_api_token'] ?? null);

        if ($platformToken === null) {
            return [
                'success' => false,
                'message' => 'Mailcast platform workspace token is missing.',
            ];
        }

        return $this->exchangeEditorToken($platformToken, [
            'scope' => 'platform',
            'workspace_id' => $workspace['workspace_id'] ?? null,
            'workspace_slug' => $workspace['workspace_slug'] ?? null,
        ]);
    }

    public function syncTemplatesForGym(Gym $gym, iterable $templates, array $previewTokens = []): array
    {
        $workspaceResult = $this->ensureWorkspaceForGym($gym);
        if (!($workspaceResult['success'] ?? false)) {
            return $workspaceResult;
        }

        $tokenResult = $this->issueEditorTokenForGym($gym);
        if (!($tokenResult['success'] ?? false)) {
            return $tokenResult;
        }

        $accessToken = (string) ($tokenResult['access_token'] ?? '');
        $synced = 0;
        $failed = [];

        foreach ($templates as $template) {
            if (!$template instanceof ReachEmailTemplate) {
                continue;
            }

            $result = $this->ensureTemplateDesign($template, $accessToken, false, $previewTokens);
            if ($result['success'] ?? false) {
                if (!($result['cached'] ?? false)) {
                    $synced++;
                }
                continue;
            }

            $failed[] = [
                'template_id' => $template->id,
                'template_name' => $template->name,
                'message' => (string) ($result['message'] ?? 'unknown error'),
            ];
        }

        return [
            'success' => true,
            'synced' => $synced,
            'failed' => $failed,
        ];
    }

    public function ensureTemplateDesign(
        ReachEmailTemplate $template,
        string $accessToken,
        bool $force = false,
        array $previewTokens = []
    ): array
    {
        return $this->ensureStoredDesign($template, $accessToken, $force, 'Template', $previewTokens);
    }

    public function ensureCampaignDesign(
        ReachEmailCampaign $campaign,
        string $accessToken,
        bool $force = false,
        array $previewTokens = []
    ): array
    {
        return $this->ensureStoredDesign($campaign, $accessToken, $force, 'Campaign', $previewTokens);
    }

    public function buildDesignFromHtml(
        string $accessToken,
        string $html,
        string $label = 'Content',
        array $previewTokens = []
    ): array
    {
        $html = trim($html);
        if ($html === '') {
            return [
                'success' => false,
                'message' => "{$label} HTML is empty.",
            ];
        }

        $importHtml = $this->hydratePreviewTokens($html, $previewTokens);

        $importResult = $this->importHtmlDesign($accessToken, $importHtml);
        if (!($importResult['success'] ?? false)) {
            return $importResult;
        }

        return [
            'success' => true,
            'design' => $this->restoreStoredTokens($importResult['design'], $previewTokens),
        ];
    }

    private function ensureStoredDesign(
        ReachEmailTemplate|ReachEmailCampaign $record,
        string $accessToken,
        bool $force,
        string $label,
        array $previewTokens = []
    ): array {
        $replacementTemplateDefinition = null;
        if (
            $record instanceof ReachEmailTemplate
            && ReachEmailTemplateLibrary::defaultTemplateNeedsBlockUpgrade(
                $record->gym_id,
                trim((string) ($record->name ?? '')),
                (string) ($record->html ?? ''),
            )
        ) {
            $replacementTemplateDefinition = ReachEmailTemplateLibrary::defaultDefinitionForTemplateScope(
                $record->gym_id,
                trim((string) ($record->name ?? '')),
            );

            if ($replacementTemplateDefinition !== null) {
                $force = true;
            }
        }

        $existingDesign = $this->extractDesign($record->editor_state_json);
        if ($existingDesign !== null && !$force && !$this->designNeedsHtmlReimport($existingDesign, $previewTokens)) {
            return [
                'success' => true,
                'cached' => true,
                'design' => $existingDesign,
            ];
        }

        $html = trim((string) ($replacementTemplateDefinition['html'] ?? $record->html ?? ''));
        if ($html === '') {
            return [
                'success' => false,
                'message' => "{$label} HTML is empty.",
            ];
        }

        $importResult = $this->buildDesignFromHtml($accessToken, $html, $label, $previewTokens);
        if (!($importResult['success'] ?? false)) {
            return $importResult;
        }

        $record->forceFill([
            'subject' => $replacementTemplateDefinition['subject'] ?? $record->subject,
            'html' => $html,
            'editor_state_json' => $this->buildMailcastEditorState($importResult['design']),
        ])->save();

        return [
            'success' => true,
            'cached' => false,
            'design' => $importResult['design'],
        ];
    }

    public function extractDesign(mixed $editorState): ?array
    {
        $editorState = $this->normalizeEditorState($editorState);
        if ($editorState === null) {
            return null;
        }

        if (($editorState['provider'] ?? null) === 'mailcast' && is_array($editorState['design'] ?? null)) {
            return $editorState['design'];
        }

        if (isset($editorState['design']) && is_array($editorState['design'])) {
            return $editorState['design'];
        }

        return null;
    }

    private function normalizeEditorState(mixed $editorState): ?array
    {
        if (is_string($editorState)) {
            $decoded = json_decode($editorState, true);
            $editorState = is_array($decoded) ? $decoded : null;
        }

        return is_array($editorState) ? $editorState : null;
    }

    /**
     * @param  array<string, mixed>|null  $document
     * @return array<string, mixed>
     */
    private function buildMailcastEditorState(array $design, ?array $document = null): array
    {
        $state = [
            'provider' => 'mailcast',
            'design' => $design,
            'synced_at' => now()->toIso8601String(),
        ];

        if (is_array($document) && $document !== []) {
            $state['document'] = $document;
        }

        return $state;
    }

    public function buildMergeTags(array $previewTokens): array
    {
        $keys = array_values(array_filter(array_keys($previewTokens), fn (mixed $key): bool => is_string($key) && trim($key) !== ''));
        sort($keys);

        $previewableValues = $this->previewableMergeTagValues($previewTokens);

        return array_map(static fn (string $key): array => [
            'name' => $key,
            'value' => array_key_exists($key, $previewableValues)
                ? $previewableValues[$key]
                : '{{' . $key . '}}',
        ], $keys);
    }

    public function gymPreviewTokens(Gym $gym): array
    {
        $tokens = ReachEmailPersonalization::tokensForAutomation($gym, null, null);
        $tokens['member_first_name'] = 'Test';
        $tokens['member_full_name'] = 'Test Member';
        $tokens['membership_end_date'] = now()->addDays(30)->format('F j, Y');
        // platform_name, action_url and login_url keep the values a real send
        // uses (the gym's own site), so the preview shows where links go.
        $tokens['invited_first_name'] = 'Invited';
        $tokens['invited_full_name'] = 'Invited Staff';
        $tokens['invited_email'] = 'invited.staff@example.com';
        $tokens['invited_role'] = 'Trainer';
        $tokens['invited_by_email'] = 'owner@example.com';
        $tokens['invite_accept_url'] = rtrim((string) config('app.url'), '/') . '/staff/invitations/accept/example-token';
        $tokens['invite_expires_at'] = now()->addDays(3)->format('Y-m-d H:i');
        $tokens['temp_password'] = '';

        return $tokens;
    }

    /**
     * @param  array<string, scalar|null>  $previewTokens
     * @return array<string, string>
     */
    private function previewableMergeTagValues(array $previewTokens): array
    {
        $values = [];

        foreach ($previewTokens as $key => $value) {
            if (!is_string($key) || trim($key) === '' || !is_scalar($value)) {
                continue;
            }

            if (!preg_match('/(?:^|_)(url|website|color)$/', $key, $kind)) {
                continue;
            }

            $stringValue = trim((string) $value);
            if ($stringValue === '') {
                continue;
            }

            // The design coming back from Mailcast has every preview value
            // swapped back to its tag, so a value must be a real link or a
            // real colour. A bare "#" (the unsubscribe link in a preview)
            // turned every "#ffffff", "&#8226;" and href="#" in a new gym's
            // templates into "{{unsubscribe_url}}ffffff" and so on.
            $isPreviewable = $kind[1] === 'color'
                ? $this->looksLikeColour($stringValue)
                : $this->looksLikeLink($stringValue);

            if (!$isPreviewable) {
                continue;
            }

            $values[$key] = $stringValue;
        }

        return $values;
    }

    /**
     * An absolute link (https://…, //cdn…) or a bare host such as
     * www.example.com. Not "#", a relative path or other short text.
     */
    private function looksLikeLink(string $value): bool
    {
        return preg_match('~^(?:https?:)?//[^\s/?#]+~i', $value) === 1
            || preg_match('~^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+(?::\d+)?(?:[/?#]\S*)?$~i', $value) === 1;
    }

    private function looksLikeColour(string $value): bool
    {
        return preg_match('/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $value) === 1
            || preg_match('/^(?:rgb|hsl)a?\([^()]+\)$/i', $value) === 1;
    }

    /**
     * @param  array<string, scalar|null>  $previewTokens
     * @return array<int, array{token: string, preview: string}>
     */
    private function previewReplacementPairs(array $previewTokens): array
    {
        $pairs = [];

        foreach ($this->previewableMergeTagValues($previewTokens) as $key => $value) {
            $pairs[] = [
                'token' => '{{' . $key . '}}',
                'preview' => $value,
            ];
        }

        usort($pairs, static fn (array $left, array $right): int => strlen($right['preview']) <=> strlen($left['preview']));

        return $pairs;
    }

    private function designNeedsHtmlReimport(array $design, array $previewTokens): bool
    {
        $tokens = array_column($this->previewReplacementPairs($previewTokens), 'token');
        if ($tokens === []) {
            return false;
        }

        return $this->valueContainsEncodedTokens($design, $tokens);
    }

    private function hydratePreviewTokens(mixed $value, array $previewTokens): mixed
    {
        return $this->replaceTokenValues($value, $this->previewReplacementPairs($previewTokens), 'preview');
    }

    private function restoreStoredTokens(mixed $value, array $previewTokens): mixed
    {
        return $this->replaceTokenValues($value, $this->previewReplacementPairs($previewTokens), 'stored');
    }

    /**
     * @param  array<int, array{token: string, preview: string}>  $pairs
     */
    private function replaceTokenValues(mixed $value, array $pairs, string $direction): mixed
    {
        if ($pairs === []) {
            return $value;
        }

        if (is_string($value)) {
            $output = $value;

            foreach ($pairs as $pair) {
                $token = $pair['token'] ?? '';
                $preview = $pair['preview'] ?? '';

                if ($token === '' || $preview === '') {
                    continue;
                }

                if ($direction === 'preview') {
                    $output = str_replace($token, $preview, $output);
                } else {
                    $output = str_replace($preview, $token, $output);
                }
            }

            return $output;
        }

        if (is_array($value)) {
            $output = [];

            foreach ($value as $key => $item) {
                $output[$key] = $this->replaceTokenValues($item, $pairs, $direction);
            }

            return $output;
        }

        return $value;
    }

    /**
     * @param  array<int, string>  $tokens
     */
    private function valueContainsEncodedTokens(mixed $value, array $tokens): bool
    {
        if (is_string($value)) {
            foreach ($tokens as $token) {
                $encodedToken = rawurlencode($token);
                if ($encodedToken !== '' && stripos($value, $encodedToken) !== false) {
                    return true;
                }
            }

            return false;
        }

        if (!is_array($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ($this->valueContainsEncodedTokens($item, $tokens)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, scalar|null>  $context
     * @return array{
     *   success: bool,
     *   message?: string,
     *   workspace_id?: string,
     *   workspace_slug?: string,
     *   workspace_api_token?: ?string
     * }
     */
    private function provisionWorkspace(string $name, string $slug, array $context = []): array
    {
        $externalKey = $this->workspaceExternalKey($slug, $context);

        try {
            $response = $this->platformRequest()->post('/api/platform/workspaces', [
                'name' => $name,
                'slug' => $slug,
                'external_key' => $externalKey,
                'create_or_get' => true,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Mailcast workspace provisioning request failed', array_merge($context, [
                'message' => $e->getMessage(),
            ]));

            return [
                'success' => false,
                'message' => 'Could not connect to Mailcast while creating the workspace.',
            ];
        }

        if (!$response->successful()) {
            return [
                'success' => false,
                'message' => $this->workspaceProvisionMessage($response),
            ];
        }

        $payload = $response->json();
        if (!is_array($payload)) {
            return [
                'success' => false,
                'message' => 'Mailcast returned an invalid workspace response.',
            ];
        }

        return [
            'success' => true,
            'workspace_id' => $this->firstStringValue(
                data_get($payload, 'workspace.id'),
                data_get($payload, 'workspace.workspace_id'),
                data_get($payload, 'id'),
            ) ?? '',
            'workspace_slug' => $this->firstStringValue(
                data_get($payload, 'workspace.slug'),
                data_get($payload, 'slug'),
                $slug,
            ) ?? $slug,
            'workspace_api_token' => $this->firstStringValue(
                data_get($payload, 'workspace.api_token'),
                data_get($payload, 'workspace.apiToken'),
                data_get($payload, 'workspace.token'),
                data_get($payload, 'workspace.workspace_api_token'),
                data_get($payload, 'api_token'),
                data_get($payload, 'token'),
                $response->header('X-Workspace-Api-Token'),
            ),
        ];
    }

    private function exchangeEditorToken(string $apiToken, array $context = []): array
    {
        try {
            $payload = [
                'api_token' => $apiToken,
            ];

            $workspaceId = $this->firstStringValue($context['workspace_id'] ?? null);
            if ($workspaceId !== null) {
                $payload['workspace_id'] = $workspaceId;
            }

            $workspaceSlug = $this->firstStringValue($context['workspace_slug'] ?? null);
            if ($workspaceSlug !== null) {
                $payload['workspace_slug'] = $workspaceSlug;
            }

            $response = Http::acceptJson()
                ->timeout($this->timeout())
                ->post($this->baseUrl() . '/api/editor/auth/token', $payload);
        } catch (\Throwable $e) {
            Log::warning('Mailcast editor token exchange failed', array_merge($context, [
                'message' => $e->getMessage(),
            ]));

            return [
                'success' => false,
                'message' => 'Could not connect to Mailcast while requesting an editor token.',
            ];
        }

        if (!$response->successful()) {
            return [
                'success' => false,
                'message' => $this->responseMessage($response, 'Mailcast rejected the editor token request.'),
            ];
        }

        $payload = $response->json();
        $accessToken = is_array($payload)
            ? $this->firstStringValue(
                data_get($payload, 'access_token'),
                data_get($payload, 'token'),
            )
            : null;

        if ($accessToken === null) {
            return [
                'success' => false,
                'message' => 'Mailcast returned an invalid editor token response.',
            ];
        }

        return [
            'success' => true,
            'access_token' => $accessToken,
            'expires_in' => is_array($payload) ? (int) data_get($payload, 'expires_in', 0) : 0,
        ];
    }

    private function importHtmlDesign(string $accessToken, string $html): array
    {
        try {
            $response = Http::baseUrl($this->baseUrl())
                ->acceptJson()
                ->withToken($accessToken)
                ->timeout($this->timeout())
                ->post('/api/editor/templates/import-html', [
                    'html' => $html,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Mailcast HTML import request failed', [
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Could not connect to Mailcast while importing template HTML.',
            ];
        }

        if (!$response->successful()) {
            return [
                'success' => false,
                'message' => $this->responseMessage($response, 'Mailcast rejected the HTML import request.'),
            ];
        }

        $payload = $response->json();
        if (!is_array($payload)) {
            return [
                'success' => false,
                'message' => 'Mailcast returned an invalid HTML import response.',
            ];
        }

        $design = data_get($payload, 'design');
        if (!is_array($design)) {
            $design = data_get($payload, 'template.design');
        }
        if (!is_array($design)) {
            $design = data_get($payload, 'data.design');
        }

        if (!is_array($design)) {
            return [
                'success' => false,
                'message' => 'Mailcast did not return editable design JSON for the template HTML.',
            ];
        }

        return [
            'success' => true,
            'design' => $design,
        ];
    }

    private function platformRequest(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->acceptJson()
            ->withToken($this->platformApiToken())
            ->timeout($this->timeout());
    }

    private function platformApiToken(): string
    {
        return (string) ($this->currentPlatformSettings()['api_token'] ?? '');
    }

    private function timeout(): int
    {
        return (int) ($this->currentPlatformSettings()['timeout'] ?? 15);
    }

    /**
     * @return array{enabled: bool, base_url: string, api_token: string, timeout: int}
     */
    private function currentPlatformSettings(): array
    {
        $settings = $this->readPlatformSettings();

        if ($this->shouldPullConfigFromAdmin($settings) && $this->syncConfigFromAdmin()) {
            $settings = $this->readPlatformSettings();
        }

        return $settings;
    }

    /**
     * @return array{enabled: bool, base_url: string, api_token: string, timeout: int}
     */
    private function readPlatformSettings(): array
    {
        $baseUrl = $this->normalizeBaseUrl((string) Setting::get(
            'services.mailcast.base_url',
            config('services.mailcast.base_url', 'https://mailcast.co')
        ));

        return [
            'enabled' => filter_var(
                Setting::get('services.mailcast.enabled', config('services.mailcast.enabled', false)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'base_url' => $baseUrl,
            'api_token' => trim((string) (
                Setting::get('services.mailcast.api_token', config('services.mailcast.api_token', '')) ?? ''
            )),
            'timeout' => max(5, (int) Setting::get(
                'services.mailcast.timeout',
                config('services.mailcast.timeout', 15)
            )),
        ];
    }

    /**
     * @param  array{enabled: bool, base_url: string, api_token: string, timeout: int}  $settings
     */
    private function shouldPullConfigFromAdmin(array $settings): bool
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return false;
        }

        if ($this->attemptedAdminConfigSync) {
            return false;
        }

        foreach ([
            'services.mailcast.enabled',
            'services.mailcast.base_url',
            'services.mailcast.api_token',
            'services.mailcast.timeout',
        ] as $key) {
            if (!$this->hasStoredPlatformSetting($key)) {
                return true;
            }
        }

        return trim((string) ($settings['base_url'] ?? '')) === ''
            || ((bool) ($settings['enabled'] ?? false) && trim((string) ($settings['api_token'] ?? '')) === '');
    }

    private function syncConfigFromAdmin(): bool
    {
        $this->attemptedAdminConfigSync = true;

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/config/mailcast');
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch Mailcast config from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            Log::warning('Admin node returned non-success Mailcast config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);

            return false;
        }

        $settingsPayload = $response->json('settings');
        if (!is_array($settingsPayload)) {
            Log::warning('Admin node Mailcast config response missing settings payload');

            return false;
        }

        $settingsUpdates = $this->normalizePlatformSettingsPayload($settingsPayload);

        try {
            Setting::set('services.mailcast.enabled', $settingsUpdates['services.mailcast.enabled'] === '1', 'boolean');
            Setting::set('services.mailcast.base_url', $settingsUpdates['services.mailcast.base_url']);
            Setting::set('services.mailcast.api_token', $settingsUpdates['services.mailcast.api_token'], 'encrypted');
            Setting::set('services.mailcast.timeout', (int) $settingsUpdates['services.mailcast.timeout'], 'integer');

            config([
                'services.mailcast.enabled' => $settingsUpdates['services.mailcast.enabled'] === '1',
                'services.mailcast.base_url' => $settingsUpdates['services.mailcast.base_url'],
                'services.mailcast.api_token' => $settingsUpdates['services.mailcast.api_token'],
                'services.mailcast.timeout' => (int) $settingsUpdates['services.mailcast.timeout'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to persist Mailcast config fetched from admin node', [
                'message' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{services.mailcast.enabled: string, services.mailcast.base_url: string, services.mailcast.api_token: string, services.mailcast.timeout: string}
     */
    private function normalizePlatformSettingsPayload(array $payload): array
    {
        $enabled = array_key_exists('services.mailcast.enabled', $payload)
            ? $payload['services.mailcast.enabled']
            : data_get($payload, 'services.mailcast.enabled', '0');
        $baseUrl = array_key_exists('services.mailcast.base_url', $payload)
            ? $payload['services.mailcast.base_url']
            : data_get($payload, 'services.mailcast.base_url', 'https://mailcast.co');
        $apiToken = array_key_exists('services.mailcast.api_token', $payload)
            ? $payload['services.mailcast.api_token']
            : data_get($payload, 'services.mailcast.api_token', '');
        $timeout = array_key_exists('services.mailcast.timeout', $payload)
            ? $payload['services.mailcast.timeout']
            : data_get($payload, 'services.mailcast.timeout', '15');

        $normalizedBaseUrl = $this->normalizeBaseUrl(is_scalar($baseUrl) ? (string) $baseUrl : 'https://mailcast.co');

        $normalizedTimeout = max(5, min(120, (int) (is_scalar($timeout) ? (string) $timeout : '15')));

        return [
            'services.mailcast.enabled' => in_array(
                strtolower(trim(is_scalar($enabled) ? (string) $enabled : '0')),
                ['1', 'true', 'yes', 'on'],
                true
            ) ? '1' : '0',
            'services.mailcast.base_url' => $normalizedBaseUrl,
            'services.mailcast.api_token' => trim(is_scalar($apiToken) ? (string) $apiToken : ''),
            'services.mailcast.timeout' => (string) $normalizedTimeout,
        ];
    }

    private function hasStoredPlatformSetting(string $key): bool
    {
        try {
            return Setting::query()
                ->where('key', $key)
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private function workspaceSlugForGym(Gym $gym): string
    {
        $parts = array_filter([
            Str::slug((string) ($gym->slug ?: $gym->name ?: 'gym')),
            $gym->uuid,
        ]);

        return Str::limit(implode('-', $parts), 90, '');
    }

    private function resolveEditorApiToken(?string $workspaceToken = null): ?string
    {
        return $this->firstStringValue($workspaceToken, $this->platformApiToken());
    }

    private function workspaceProvisionMessage(\Illuminate\Http\Client\Response $response): string
    {
        $payload = $response->json();
        $errorCode = is_array($payload)
            ? $this->firstStringValue(
                data_get($payload, 'error'),
                data_get($payload, 'code'),
            )
            : null;

        if ($errorCode === 'plan_limit_reached') {
            return 'Mailcast workspace limit reached for the current plan.';
        }

        if ($errorCode === 'forbidden') {
            return 'Mailcast API token is missing the workspace:create permission.';
        }

        if ($errorCode === 'validation_error') {
            return $this->responseMessage($response, 'Mailcast rejected the workspace creation request.');
        }

        return $this->responseMessage($response, 'Mailcast rejected the workspace creation request.');
    }

    private function responseMessage(\Illuminate\Http\Client\Response $response, string $fallback): string
    {
        $payload = $response->json();

        $message = is_array($payload)
            ? $this->firstStringValue(
                data_get($payload, 'message'),
                data_get($payload, 'error'),
                data_get($payload, 'errors.0.message'),
                data_get($payload, 'errors.0'),
            )
            : null;

        if ($message !== null) {
            return $message;
        }

        $body = trim((string) $response->body());

        return $body !== ''
            ? Str::limit($body, 240)
            : $fallback;
    }

    private function firstStringValue(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (!is_scalar($value) || $value === null) {
                continue;
            }

            $resolved = trim((string) $value);
            if ($resolved !== '') {
                return $resolved;
            }
        }

        return null;
    }

    /**
     * @return array{has_workspace: bool, workspace_id: string, workspace_slug: string, workspace_api_token: string}
     */
    private function currentPlatformWorkspace(): array
    {
        $workspaceId = trim((string) (Setting::get('services.mailcast.platform_workspace_id', '') ?? ''));
        $workspaceSlug = trim((string) (Setting::get('services.mailcast.platform_workspace_slug', '') ?? ''));
        $workspaceToken = trim((string) (Setting::get('services.mailcast.platform_workspace_api_token', '') ?? ''));

        return [
            'has_workspace' => $workspaceId !== '' || $workspaceSlug !== '' || $workspaceToken !== '',
            'workspace_id' => $workspaceId,
            'workspace_slug' => $workspaceSlug,
            'workspace_api_token' => $workspaceToken,
        ];
    }

    private function platformWorkspaceName(): string
    {
        $appName = trim((string) config('app.name', 'Gyms Software'));

        return $appName !== ''
            ? $appName . ' Admin Reach'
            : 'Gyms Software Admin Reach';
    }

    private function platformWorkspaceSlug(): string
    {
        $slug = Str::slug($this->platformWorkspaceName());

        return $slug !== ''
            ? Str::limit($slug, 90, '')
            : 'gym-software-admin-reach';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function workspaceExternalKey(string $slug, array $context = []): string
    {
        if (isset($context['gym_uuid']) && trim((string) $context['gym_uuid']) !== '') {
            return 'gym_' . trim((string) $context['gym_uuid']);
        }

        if (($context['scope'] ?? null) === 'platform') {
            return 'platform_' . $slug;
        }

        return $slug;
    }

    private function normalizeBaseUrl(?string $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return 'https://mailcast.co';
        }

        if (!preg_match('#^https?://#i', $raw)) {
            $raw = 'https://' . ltrim($raw, '/');
        }

        $parts = parse_url($raw);
        if (!is_array($parts) || empty($parts['host'])) {
            return 'https://mailcast.co';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $scheme = 'https';
        }

        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';

        return rtrim($scheme . '://' . $host . $port, '/');
    }
}
