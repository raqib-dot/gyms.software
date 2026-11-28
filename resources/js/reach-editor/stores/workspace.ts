import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import api from '../utils/api';

export interface BlockDef {
  type: string;
  label: string;
  icon: string;
  category: string;
  default_values: Record<string, any>;
}

export interface EditorCapabilities {
  plan: string;
  attribution_required: boolean;
  allowed_block_types: string[] | null;
  co_editing: boolean;
  custom_blocks: boolean;
  custom_css: boolean;
  merge_tags: boolean;
  saved_rows: boolean;
  webhooks: boolean;
  locked_rows: boolean;
  contract_version: number;
  features: Record<string, boolean>;
}

export interface LinkTypeDefinition {
  key: string;
  label: string;
  placeholder: string;
  requires_value: boolean;
}

const LEGACY_CAPABILITY_FLAGS: Array<keyof Pick<EditorCapabilities,
  'attribution_required' |
  'co_editing' |
  'custom_blocks' |
  'custom_css' |
  'merge_tags' |
  'saved_rows' |
  'webhooks' |
  'locked_rows'
>> = [
  'attribution_required',
  'co_editing',
  'custom_blocks',
  'custom_css',
  'merge_tags',
  'saved_rows',
  'webhooks',
  'locked_rows',
];

const DEFAULT_FEATURES: Record<string, boolean> = {
  image_editing: false,
  stock_images: false,
  dark_mode_preview: false,
  send_test_email: false,
  inbox_preview: false,
  amp_email: false,
  smart_merge_tags: false,
  mobile_design_mode: false,
  tablet_preview: false,
  audit_tab: false,
  synced_blocks: false,
  special_links: false,
  dynamic_images: false,
  custom_tabs: false,
  version_history: false,
  custom_link_types: false,
  columns_block: false,
  localization: false,
  custom_themes: false,
  custom_loading_spinner: false,
  multiple_editor_instances: false,
  template_permissions: false,
  server_side_rendering: false,
  merge_tag_loops: false,
  sso: false,
  audit_log: false,
  custom_domain: false,
  self_hosted: false,
  pdf_export: false,
};

function normalizeFeatureFlags(features: Record<string, any> | null | undefined): Record<string, boolean> {
  const incoming = features ?? {};
  const normalized: Record<string, boolean> = {};

  for (const [key, defaultValue] of Object.entries(DEFAULT_FEATURES)) {
    normalized[key] = typeof incoming[key] === 'boolean'
      ? incoming[key]
      : Boolean(incoming[key] ?? defaultValue);
  }

  return normalized;
}

const DEFAULT_CAPABILITIES: EditorCapabilities = {
  plan: 'starter',
  attribution_required: true,
  allowed_block_types: null,
  co_editing: false,
  custom_blocks: false,
  custom_css: false,
  merge_tags: false,
  saved_rows: false,
  webhooks: false,
  locked_rows: false,
  contract_version: 2,
  features: { ...DEFAULT_FEATURES },
};

function normalizeCapabilities(input: Partial<EditorCapabilities> | null | undefined): EditorCapabilities {
  const capabilities = input ?? {};

  return {
    ...DEFAULT_CAPABILITIES,
    ...capabilities,
    contract_version: typeof capabilities.contract_version === 'number'
      ? capabilities.contract_version
      : DEFAULT_CAPABILITIES.contract_version,
    features: normalizeFeatureFlags(capabilities.features),
  };
}

export const useWorkspaceStore = defineStore('workspace', () => {
  const ready        = ref(false);
  const workspace    = ref<any>(null);
  const blocks       = ref<BlockDef[]>([]);   // already filtered to allowed types by API
  const fonts        = ref<any[]>([]);
  const categories   = ref<any[]>([]);
  const permissions  = ref<any>({});
  const mergeTags    = ref<any[]>([]);
  const savedRows    = ref<any[]>([]);
  const token        = ref<string>('');
  const capabilities = ref<EditorCapabilities>({ ...DEFAULT_CAPABILITIES });
  const linkTypes = ref<LinkTypeDefinition[]>([]);

  async function initialize() {
    const [wsRes, tagsRes, rowsRes] = await Promise.all([
      api.get('/api/editor/workspace'),
      api.get('/api/editor/merge-tags'),
      api.get('/api/editor/saved-rows'),
    ]);

    workspace.value    = wsRes.data.workspace;
    blocks.value       = wsRes.data.blocks;          // already plan-filtered
    capabilities.value = normalizeCapabilities(wsRes.data.capabilities);
    fonts.value        = wsRes.data.fonts;
    categories.value   = wsRes.data.categories;
    permissions.value  = wsRes.data.permissions;
    linkTypes.value    = Array.isArray(wsRes.data.link_types) ? wsRes.data.link_types : [];
    mergeTags.value    = tagsRes.data;
    savedRows.value    = rowsRes.data;
    ready.value        = true;
  }

  function can(permission: string): boolean {
    const parts = permission.split('.');
    let scope: any = permissions.value;
    for (const part of parts) {
      if (scope == null) return true;
      scope = scope[part];
    }
    return scope !== false;
  }

  /** Check a plan capability flag */
  function hasCapability(key: keyof EditorCapabilities | string): boolean {
    if (key === 'allowed_block_types') {
      return Array.isArray(capabilities.value.allowed_block_types)
        ? capabilities.value.allowed_block_types.length > 0
        : capabilities.value.allowed_block_types === null;
    }

    if ((LEGACY_CAPABILITY_FLAGS as string[]).includes(key)) {
      return Boolean((capabilities.value as Record<string, any>)[key]);
    }

    const feature = capabilities.value.features?.[key];
    if (typeof feature === 'boolean') return feature;
    return false;
  }

  async function refreshSavedRows() {
    const { data } = await api.get('/api/editor/saved-rows');
    savedRows.value = data;
  }

  function getBlockDef(type: string): BlockDef | undefined {
    return blocks.value.find(b => b.type === type);
  }

  function getBlockDefaults(type: string): Record<string, any> {
    return getBlockDef(type)?.default_values ?? {};
  }

  // Computed shorthand flags used by components
  const showAttribution  = computed(() => capabilities.value.attribution_required);
  const canCoEdit        = computed(() => capabilities.value.co_editing);
  const canUseCustomCSS  = computed(() => capabilities.value.custom_css);
  const currentPlan      = computed(() => capabilities.value.plan);
  const canSaveEditorContent = computed(() => can('template.save'));
  const editorLogoUrl = computed(() => {
    const branding = workspace.value?.settings?.branding ?? {};
    const candidates = [
      branding.editor_logo_url,
      branding.effective_editor_logo_url,
    ];

    for (const candidate of candidates) {
      if (typeof candidate === 'string' && candidate.trim().length > 0) {
        return candidate.trim();
      }
    }

    return '/images/logo-black.png';
  });

  return {
    ready, workspace, blocks, fonts, categories, permissions,
    mergeTags, savedRows, token, capabilities, linkTypes,
    // computed
    showAttribution, canCoEdit, canUseCustomCSS, currentPlan, canSaveEditorContent, editorLogoUrl,
    // methods
    initialize, can, hasCapability, refreshSavedRows, getBlockDef, getBlockDefaults,
  };
});
