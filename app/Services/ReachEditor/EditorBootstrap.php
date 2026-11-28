<?php

namespace App\Services\ReachEditor;

/**
 * Shared bootstrap payload for the self-hosted Reach email editor
 * (admin and gym-owner islands both consume this shape).
 */
class EditorBootstrap
{
    public function __construct(protected LinkTypeService $linkTypes)
    {
    }

    public function workspacePayload(): array
    {
        return [
            'workspace' => [
                'id' => 0,
                'name' => config('app.name', 'Gyms Software'),
                'settings' => [
                    'branding' => [
                        'editor_logo_url' => '/images/logo-black.png',
                    ],
                ],
            ],
            'blocks' => array_values(config('reach_editor.blocks', [])),
            'capabilities' => $this->capabilities(),
            'fonts' => [],
            'categories' => [],
            'permissions' => ['template' => ['save' => true]],
            'link_types' => $this->linkTypes->publicDefinitions(),
            'theme_variables' => [],
            'environment' => (string) config('app.env', 'production'),
        ];
    }

    /**
     * @param  array<string, scalar|null>  $tokens  preview token => sample value
     */
    public function mergeTagsFromTokens(array $tokens): array
    {
        $keys = array_values(array_filter(
            array_keys($tokens),
            fn (mixed $key): bool => is_string($key) && trim($key) !== ''
        ));
        sort($keys);

        return array_map(static fn (string $key): array => [
            'name' => $key,
            'value' => '{{' . $key . '}}',
            'preview_value' => (string) ($tokens[$key] ?? ''),
        ], $keys);
    }

    public function capabilities(): array
    {
        $features = [
            'image_editing' => false,
            'stock_images' => false,
            'dark_mode_preview' => true,
            'send_test_email' => true,
            'inbox_preview' => false,
            'amp_email' => false,
            'smart_merge_tags' => true,
            'mobile_design_mode' => true,
            'tablet_preview' => true,
            'audit_tab' => true,
            'synced_blocks' => false,
            'special_links' => true,
            'dynamic_images' => false,
            'custom_tabs' => false,
            'version_history' => false,
            'custom_link_types' => false,
            'columns_block' => true,
            'localization' => false,
            'custom_themes' => false,
            'custom_loading_spinner' => false,
            'multiple_editor_instances' => false,
            'template_permissions' => false,
            'server_side_rendering' => true,
            'merge_tag_loops' => false,
            'sso' => false,
            'audit_log' => false,
            'custom_domain' => false,
            'self_hosted' => true,
            'pdf_export' => false,
        ];

        return [
            'plan' => 'platform',
            'attribution_required' => false,
            'allowed_block_types' => null,
            'co_editing' => false,
            'custom_blocks' => false,
            'custom_css' => false,
            'merge_tags' => true,
            'saved_rows' => false,
            'webhooks' => false,
            'locked_rows' => false,
            'contract_version' => 2,
            'features' => $features,
        ];
    }
}
