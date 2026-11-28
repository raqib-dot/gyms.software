<template>
  <aside class="mc-props">
    <div class="mc-props-header">
      <strong>{{ panelTitle }}</strong>
    </div>

    <div class="mc-props-body">
      <template v-if="panelMode === 'body'">
        <ControlColor
          label="Background Color"
          :model-value="designStore.bodyValues.backgroundColor"
          @update:model-value="updateBody('backgroundColor', $event)"
        />
        <ControlText
          label="Content Width"
          :model-value="designStore.bodyValues.contentWidth"
          @update:model-value="updateBody('contentWidth', $event)"
        />
        <ControlText
          label="Font Family"
          :model-value="designStore.bodyValues.fontFamily"
          @update:model-value="updateBody('fontFamily', $event)"
        />
        <ControlColor
          label="Link Color"
          :model-value="designStore.bodyValues.linkColor"
          @update:model-value="updateBody('linkColor', $event)"
        />
        <ControlTextarea
          label="Preheader Text"
          :model-value="designStore.bodyValues.preheaderText"
          @update:model-value="updateBody('preheaderText', $event)"
        />
        <ControlSelect
          label="Direction"
          :model-value="designStore.bodyValues.direction"
          :options="[
            { label: 'Left to Right', value: 'ltr' },
            { label: 'Right to Left', value: 'rtl' },
          ]"
          @update:model-value="updateBody('direction', $event)"
        />
      </template>

      <template v-else-if="panelMode === 'row' && selectedRow">
        <ControlSelect
          v-if="canUseMobileDesignMode"
          label="Editing Device"
          :model-value="uiStore.editingDevice"
          :options="deviceOptions"
          @update:model-value="setEditingDevice"
        />
        <div v-if="canUseMobileDesignMode && uiStore.editingDevice === 'mobile'" class="mc-note">
          Editing mobile overrides for row background and padding. Other row settings apply to all devices.
        </div>
        <ControlColor
          label="Row Background"
          :model-value="getRowValue('backgroundColor', '')"
          @update:model-value="updateRow('backgroundColor', $event)"
        />
        <ControlText
          label="Row Padding"
          :model-value="getRowValue('padding', '10px')"
          @update:model-value="updateRow('padding', $event)"
        />
        <ControlToggle
          label="Full Width"
          :model-value="Boolean(selectedRow.values.fullWidth)"
          @update:model-value="updateRow('fullWidth', $event)"
        />
        <ControlToggle
          label="No Mobile Stack"
          :model-value="Boolean(selectedRow.values.noStackOnMobile)"
          @update:model-value="updateRow('noStackOnMobile', $event)"
        />
        <ControlToggle
          label="Reverse Stack"
          :model-value="Boolean(selectedRow.values.reverseStack)"
          @update:model-value="updateRow('reverseStack', $event)"
        />
      </template>

      <template v-else-if="panelMode === 'block' && selectedBlock">
        <ControlSelect
          v-if="canUseMobileDesignMode"
          label="Editing Device"
          :model-value="uiStore.editingDevice"
          :options="deviceOptions"
          @update:model-value="setEditingDevice"
        />
        <div v-if="canUseMobileDesignMode && uiStore.editingDevice === 'mobile'" class="mc-note">
          Editing mobile overrides for container padding. Other block settings apply to all devices.
        </div>
        <template v-if="selectedBlock.type === 'text'">
          <ControlTextarea
            ref="htmlContentControl"
            label="HTML Content"
            :model-value="selectedBlock.values.html"
            @update:model-value="updateBlock('html', $event)"
          />
          <div v-if="canUseSmartMergeTags && mergeTagChoices.length" class="mc-merge-tag-picker">
            <div class="mc-merge-tag-picker-label">Insert Merge Tag</div>
            <button
              v-for="tag in mergeTagChoices"
              :key="tag.raw"
              class="mc-merge-tag-chip-btn"
              type="button"
              :title="tag.raw"
              @mousedown.prevent
              @click="insertMergeTag('html', tag.raw, htmlContentControl)"
            >
              {{ tag.label }}
            </button>
          </div>
        </template>

        <template v-else-if="selectedBlock.type === 'html'">
          <ControlTextarea
            label="HTML Content"
            :model-value="selectedBlock.values.html"
            @update:model-value="updateBlock('html', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'heading'">
          <ControlText
            ref="headingContentControl"
            label="Text"
            :model-value="selectedBlock.values.text"
            @update:model-value="updateBlock('text', $event)"
          />
          <div v-if="canUseSmartMergeTags && mergeTagChoices.length" class="mc-merge-tag-picker">
            <div class="mc-merge-tag-picker-label">Insert Merge Tag</div>
            <button
              v-for="tag in mergeTagChoices"
              :key="tag.raw"
              class="mc-merge-tag-chip-btn"
              type="button"
              :title="tag.raw"
              @mousedown.prevent
              @click="insertMergeTag('text', tag.raw, headingContentControl)"
            >
              {{ tag.label }}
            </button>
          </div>
          <ControlSelect
            label="Heading Level"
            :model-value="selectedBlock.values.level || 'h2'"
            :options="headingLevels"
            @update:model-value="updateBlock('level', $event)"
          />
          <ControlText
            label="Font Size"
            :model-value="selectedBlock.values.fontSize"
            @update:model-value="updateBlock('fontSize', $event)"
          />
          <ControlColor
            label="Text Color"
            :model-value="selectedBlock.values.color"
            @update:model-value="updateBlock('color', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'left'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'image'">
          <div v-if="canUseStockImages" class="mc-stock-shortcut">
            <div class="mc-note">Browse stock images from the toolbox drawer and insert one into this image block.</div>
            <button class="mc-btn mc-btn-ghost mc-btn-sm" type="button" @click="openStockImages()">
              Browse Stock Images
            </button>
          </div>
          <ControlText
            label="Image URL"
            :model-value="selectedBlock.values.src"
            @update:model-value="updateBlock('src', $event)"
          />
          <ControlText
            label="Alt Text"
            :model-value="selectedBlock.values.alt"
            @update:model-value="updateBlock('alt', $event)"
          />
          <ControlText
            label="Width"
            :model-value="selectedBlock.values.width"
            @update:model-value="updateBlock('width', $event)"
          />
          <ControlText
            label="Border Radius"
            :model-value="selectedBlock.values.borderRadius"
            @update:model-value="updateBlock('borderRadius', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'center'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'button'">
          <ControlText
            label="Button Text"
            :model-value="selectedBlock.values.text"
            @update:model-value="updateBlock('text', $event)"
          />
          <ControlSelect
            label="Link Type"
            :model-value="buttonLinkType"
            :options="linkTypeOptions"
            @update:model-value="updateButtonLinkType"
          />
          <ControlText
            v-if="buttonLinkRequiresValue"
            :label="buttonLinkValueLabel"
            :placeholder="buttonLinkPlaceholder"
            :model-value="buttonLinkValue"
            @update:model-value="updateButtonLinkValue"
          />
          <div v-else class="mc-note">
            This link type uses a predefined destination and does not require a value.
          </div>
          <ControlColor
            label="Background"
            :model-value="selectedBlock.values.backgroundColor"
            @update:model-value="updateBlock('backgroundColor', $event)"
          />
          <ControlColor
            label="Text Color"
            :model-value="selectedBlock.values.textColor"
            @update:model-value="updateBlock('textColor', $event)"
          />
          <ControlText
            label="Border Radius"
            :model-value="selectedBlock.values.borderRadius"
            @update:model-value="updateBlock('borderRadius', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'center'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'divider'">
          <ControlColor
            label="Line Color"
            :model-value="selectedBlock.values.color"
            @update:model-value="updateBlock('color', $event)"
          />
          <ControlText
            label="Thickness"
            :model-value="selectedBlock.values.thickness"
            @update:model-value="updateBlock('thickness', $event)"
          />
          <ControlText
            label="Width"
            :model-value="selectedBlock.values.width"
            @update:model-value="updateBlock('width', $event)"
          />
          <ControlSelect
            label="Style"
            :model-value="selectedBlock.values.style || 'solid'"
            :options="dividerStyles"
            @update:model-value="updateBlock('style', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'spacer'">
          <ControlText
            label="Height"
            :model-value="selectedBlock.values.height"
            @update:model-value="updateBlock('height', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'social'">
          <ControlText
            label="Icon Size"
            :model-value="selectedBlock.values.size"
            @update:model-value="updateBlock('size', $event)"
          />
          <ControlText
            label="Spacing"
            :model-value="selectedBlock.values.spacing"
            @update:model-value="updateBlock('spacing', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'center'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'list'">
          <ControlSelect
            label="List Type"
            :model-value="selectedBlock.values.listType || 'ul'"
            :options="listTypeOptions"
            @update:model-value="updateBlock('listType', $event)"
          />
          <ControlColor
            label="Text Color"
            :model-value="selectedBlock.values.color"
            @update:model-value="updateBlock('color', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'left'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
          <ControlTextarea
            label="Items (one per line)"
            :model-value="listItemsText"
            @update:model-value="updateListItems($event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'timer'">
          <ControlText
            label="Deadline (ISO, UTC)"
            :model-value="selectedBlock.values.deadline"
            @update:model-value="updateBlock('deadline', $event)"
          />
          <ControlText
            label="Timezone"
            :model-value="selectedBlock.values.timezone || 'UTC'"
            @update:model-value="updateBlock('timezone', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'center'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
          <ControlTextarea
            label="Labels (one per line)"
            :model-value="timerLabelsText"
            @update:model-value="updateTimerLabels($event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'video'">
          <ControlText
            label="Video URL (YouTube / Vimeo)"
            :model-value="selectedBlock.values.url"
            @update:model-value="updateBlock('url', $event)"
          />
          <ControlText
            label="Thumbnail URL"
            :model-value="selectedBlock.values.thumbnailSrc"
            @update:model-value="updateBlock('thumbnailSrc', $event)"
          />
          <ControlText
            label="Alt Text"
            :model-value="selectedBlock.values.alt"
            @update:model-value="updateBlock('alt', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'menu'">
          <ControlTextarea
            label="Menu Items (one per line: Label|URL)"
            :model-value="menuItemsText"
            @update:model-value="updateMenuItems($event)"
          />
          <ControlText
            label="Separator"
            :model-value="selectedBlock.values.separator || '|'"
            @update:model-value="updateBlock('separator', $event)"
          />
          <ControlColor
            label="Link Color"
            :model-value="selectedBlock.values.color"
            @update:model-value="updateBlock('color', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'center'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'table'">
          <ControlToggle
            label="First Row is Header"
            :model-value="Boolean(selectedBlock.values.hasHeader)"
            @update:model-value="updateBlock('hasHeader', $event)"
          />
          <ControlColor
            label="Border Color"
            :model-value="selectedBlock.values.borderColor || '#e5e7eb'"
            @update:model-value="updateBlock('borderColor', $event)"
          />
          <ControlTextarea
            label="Table Data (CSV — each line is a row)"
            :model-value="tableDataText"
            @update:model-value="updateTableData($event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'icons'">
          <ControlTextarea
            label="Icons (one per line: ImageURL|LinkURL)"
            :model-value="iconItemsText"
            @update:model-value="updateIconItems($event)"
          />
          <ControlText
            label="Size"
            :model-value="selectedBlock.values.size || '48px'"
            @update:model-value="updateBlock('size', $event)"
          />
          <ControlText
            label="Spacing"
            :model-value="selectedBlock.values.spacing || '8px'"
            @update:model-value="updateBlock('spacing', $event)"
          />
          <ControlSelect
            label="Align"
            :model-value="selectedBlock.values.align || 'center'"
            :options="alignOptions"
            @update:model-value="updateBlock('align', $event)"
          />
        </template>

        <template v-else-if="selectedBlock.type === 'form'">
          <ControlTextarea
            label="Fields (one per line: type|Label|Placeholder|required)"
            :model-value="formFieldsText"
            @update:model-value="updateFormFields($event)"
          />
          <ControlText
            label="Submit Button Text"
            :model-value="selectedBlock.values.submitText || 'Submit'"
            @update:model-value="updateBlock('submitText', $event)"
          />
          <ControlSelect
            label="Action Link Type"
            :model-value="formActionType"
            :options="linkTypeOptions"
            @update:model-value="updateFormActionType"
          />
          <ControlText
            v-if="formActionRequiresValue"
            :label="formActionValueLabel"
            :placeholder="formActionPlaceholder"
            :model-value="formActionValue"
            @update:model-value="updateFormActionValue"
          />
          <div v-else class="mc-note">
            This link type uses a predefined destination and does not require a value.
          </div>
        </template>

        <template v-else-if="selectedBlock.type === 'dynamic'">
          <ControlTextarea
            label="Opening Condition"
            :model-value="selectedBlock.values.before || ''"
            @update:model-value="updateBlock('before', $event)"
          />
          <ControlTextarea
            label="HTML Content"
            :model-value="selectedBlock.values.html || ''"
            @update:model-value="updateBlock('html', $event)"
          />
          <ControlTextarea
            label="Closing Tag"
            :model-value="selectedBlock.values.after || ''"
            @update:model-value="updateBlock('after', $event)"
          />
        </template>

        <template v-else>
          <div class="mc-note">No properties available for this block type.</div>
        </template>

        <ControlText
          label="Container Padding"
          :model-value="getBlockValue('containerPadding', '10px')"
          @update:model-value="updateBlock('containerPadding', $event)"
        />
        <ControlToggle
          label="Hide On Mobile"
          :model-value="Boolean(selectedBlock.values.hideOnMobile)"
          @update:model-value="updateBlock('hideOnMobile', $event)"
        />
      </template>
    </div>
  </aside>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import ControlColor from '../controls/ControlColor.vue';
import ControlSelect from '../controls/ControlSelect.vue';
import ControlText from '../controls/ControlText.vue';
import ControlTextarea from '../controls/ControlTextarea.vue';
import ControlToggle from '../controls/ControlToggle.vue';
import { type BlockValues, useDesignStore } from '../../stores/design';
import { useWorkspaceStore } from '../../stores/workspace';
import { useUiStore } from '../../stores/ui';
import { normalizeMergeTagDescriptor } from '../../utils/mergeTagTokenizer';

const designStore = useDesignStore();
const workspaceStore = useWorkspaceStore();
const uiStore = useUiStore();

const alignOptions = [
  { label: 'Left', value: 'left' },
  { label: 'Center', value: 'center' },
  { label: 'Right', value: 'right' },
];

const headingLevels = [
  { label: 'H1', value: 'h1' },
  { label: 'H2', value: 'h2' },
  { label: 'H3', value: 'h3' },
  { label: 'H4', value: 'h4' },
];

const dividerStyles = [
  { label: 'Solid', value: 'solid' },
  { label: 'Dashed', value: 'dashed' },
  { label: 'Dotted', value: 'dotted' },
];

const canUseStockImages = computed(() => workspaceStore.hasCapability('stock_images'));
const canUseSmartMergeTags = computed(() => workspaceStore.hasCapability('smart_merge_tags'));
const defaultLinkType = 'url';

type LinkTypeEntry = {
  key: string;
  label: string;
  placeholder: string;
  requires_value: boolean;
};

const fallbackLinkTypes: LinkTypeEntry[] = [
  { key: 'url', label: 'URL', placeholder: 'https://example.com', requires_value: true },
  { key: 'unsubscribe', label: 'Unsubscribe', placeholder: '', requires_value: false },
  { key: 'mailto', label: 'Email', placeholder: 'name@example.com', requires_value: true },
  { key: 'tel', label: 'Phone', placeholder: '+15551234567', requires_value: true },
  { key: 'sms', label: 'SMS', placeholder: '+15551234567', requires_value: true },
];

const listTypeOptions = [
  { label: 'Bulleted', value: 'ul' },
  { label: 'Numbered', value: 'ol' },
];

const deviceOptions = [
  { label: 'Desktop', value: 'desktop' },
  { label: 'Mobile', value: 'mobile' },
];

const linkTypeEntries = computed<LinkTypeEntry[]>(() => {
  return Array.isArray(workspaceStore.linkTypes) && workspaceStore.linkTypes.length > 0
    ? workspaceStore.linkTypes
    : fallbackLinkTypes;
});

const linkTypeOptions = computed(() => {
  return linkTypeEntries.value.map((entry) => ({
    label: entry.label,
    value: entry.key,
  }));
});

const canUseMobileDesignMode = computed(() => workspaceStore.hasCapability('mobile_design_mode'));
const MOBILE_ROW_OVERRIDE_KEYS = new Set(['backgroundColor', 'padding']);
const MOBILE_BLOCK_OVERRIDE_KEYS = new Set(['containerPadding']);

const selectedRow = computed(() => {
  const selection = uiStore.selection;
  if (selection?.kind === 'row' || selection?.kind === 'block') {
    return designStore.rows.find((row) => row.id === selection.rowId) || null;
  }

  return null;
});

const selectedBlock = computed(() => {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block') {
    return null;
  }

  const row = designStore.rows.find((r) => r.id === selection.rowId);
  const col = row?.columns.find((c) => c.id === selection.colId);
  return col?.blocks.find((b) => b.id === selection.blockId) || null;
});

const buttonLinkType = computed(() => {
  if (selectedBlock.value?.type !== 'button') {
    return defaultLinkType;
  }

  const explicitType = selectedBlock.value.values.linkType;
  if (typeof explicitType === 'string' && explicitType.trim() !== '') {
    return explicitType.trim();
  }

  return inferLinkTypeFromHref(String(selectedBlock.value.values.href ?? ''));
});

const buttonLinkValue = computed(() => {
  if (selectedBlock.value?.type !== 'button') {
    return '';
  }

  const explicitValue = selectedBlock.value.values.linkValue;
  if (typeof explicitValue === 'string') {
    return explicitValue;
  }

  return extractValueFromHref(String(selectedBlock.value.values.href ?? ''), buttonLinkType.value);
});

const buttonLinkDefinition = computed(() => getLinkTypeEntry(buttonLinkType.value));
const buttonLinkRequiresValue = computed(() => Boolean(buttonLinkDefinition.value?.requires_value ?? true));
const buttonLinkPlaceholder = computed(() => buttonLinkDefinition.value?.placeholder ?? '');
const buttonLinkValueLabel = computed(() => {
  const type = buttonLinkType.value;

  if (type === 'mailto') return 'Email Address';
  if (type === 'tel') return 'Phone Number';
  if (type === 'sms') return 'SMS Number';

  return 'URL';
});

const formActionType = computed(() => {
  if (selectedBlock.value?.type !== 'form') {
    return defaultLinkType;
  }

  const explicitType = selectedBlock.value.values.actionType;
  if (typeof explicitType === 'string' && explicitType.trim() !== '') {
    return explicitType.trim();
  }

  return inferLinkTypeFromHref(String(selectedBlock.value.values.action ?? ''));
});

const formActionValue = computed(() => {
  if (selectedBlock.value?.type !== 'form') {
    return '';
  }

  const explicitValue = selectedBlock.value.values.actionValue;
  if (typeof explicitValue === 'string') {
    return explicitValue;
  }

  return extractValueFromHref(String(selectedBlock.value.values.action ?? ''), formActionType.value);
});

const formActionDefinition = computed(() => getLinkTypeEntry(formActionType.value));
const formActionRequiresValue = computed(() => Boolean(formActionDefinition.value?.requires_value ?? true));
const formActionPlaceholder = computed(() => formActionDefinition.value?.placeholder ?? '');
const formActionValueLabel = computed(() => {
  const type = formActionType.value;

  if (type === 'mailto') return 'Email Address';
  if (type === 'tel') return 'Phone Number';
  if (type === 'sms') return 'SMS Number';

  return 'URL';
});

type MergeTagChoice = {
  label: string;
  raw: string;
  key: string;
};

const mergeTagChoices = computed<MergeTagChoice[]>(() => {
  return workspaceStore.mergeTags
    .map((tag) => normalizeMergeTagDescriptor(tag))
    .filter((tag): tag is MergeTagChoice => Boolean(tag));
});

type MergeTagInputHandle = {
  insertTextAtCaret: (text: string) => void;
  focus: () => void;
};

const htmlContentControl = ref<MergeTagInputHandle | null>(null);
const headingContentControl = ref<MergeTagInputHandle | null>(null);

const listItemsText = computed(() => {
  if (selectedBlock.value?.type !== 'list') {
    return '';
  }

  const items = selectedBlock.value.values?.items;
  if (!Array.isArray(items)) {
    return '';
  }

  return items
    .map((entry: unknown) => (typeof entry === 'string' ? entry : String(entry ?? '')))
    .join('\n');
});

const menuItemsText = computed(() => {
  if (selectedBlock.value?.type !== 'menu') return '';
  const items = selectedBlock.value.values?.items;
  if (!Array.isArray(items)) return '';
  return items
    .map((item: any) => `${item.label || ''}|${item.href || '#'}`)
    .join('\n');
});

const tableDataText = computed(() => {
  if (selectedBlock.value?.type !== 'table') return '';
  const rows = selectedBlock.value.values?.rows;
  if (!Array.isArray(rows)) return '';
  return rows
    .map((row: any) => (Array.isArray(row.cells) ? row.cells.join(',') : ''))
    .join('\n');
});

const iconItemsText = computed(() => {
  if (selectedBlock.value?.type !== 'icons') return '';
  const icons = selectedBlock.value.values?.icons;
  if (!Array.isArray(icons)) return '';
  return icons
    .map((item: any) => `${item.src || ''}|${item.href || '#'}`)
    .join('\n');
});

const formFieldsText = computed(() => {
  if (selectedBlock.value?.type !== 'form') return '';
  const fields = selectedBlock.value.values?.fields;
  if (!Array.isArray(fields)) return '';
  return fields
    .map((f: any) => `${f.type || 'text'}|${f.label || ''}|${f.placeholder || ''}|${f.required ? 'required' : ''}`)
    .join('\n');
});

const timerLabelsText = computed(() => {
  if (selectedBlock.value?.type !== 'timer') {
    return '';
  }

  const labels = selectedBlock.value.values?.labels;
  if (!Array.isArray(labels)) {
    return '';
  }

  return labels
    .map((entry: unknown) => (typeof entry === 'string' ? entry : String(entry ?? '')))
    .join('\n');
});

const panelMode = computed<'body' | 'row' | 'block'>(() => {
  const selection = uiStore.selection;
  if (!selection || selection.kind === 'body') {
    return 'body';
  }

  return selection.kind;
});

const panelTitle = computed(() => {
  if (panelMode.value === 'body') return 'Body';
  if (panelMode.value === 'row') return 'Row';
  return selectedBlock.value ? `Block: ${selectedBlock.value.type}` : 'Block';
});

function setEditingDevice(device: string) {
  if (device === 'desktop' || device === 'mobile') {
    uiStore.setEditingDevice(device);
  }
}

watch(canUseMobileDesignMode, (enabled) => {
  if (!enabled && uiStore.editingDevice === 'mobile') {
    uiStore.setEditingDevice('desktop');
  }
}, { immediate: true });

function getResponsiveValue(values: BlockValues | undefined, key: string, fallback: string) {
  if (!values) {
    return fallback;
  }

  if (canUseMobileDesignMode.value && uiStore.editingDevice === 'mobile') {
    const mobile = values.mobile;
    if (mobile && typeof mobile === 'object' && !Array.isArray(mobile) && Object.prototype.hasOwnProperty.call(mobile, key)) {
      return mobile[key];
    }
  }

  return values[key] ?? fallback;
}

function getRowValue(key: string, fallback: string) {
  return selectedRow.value ? getResponsiveValue(selectedRow.value.values, key, fallback) : fallback;
}

function getBlockValue(key: string, fallback: string) {
  return selectedBlock.value ? getResponsiveValue(selectedBlock.value.values, key, fallback) : fallback;
}

function updateResponsiveValue(
  scope: 'row' | 'block',
  key: string,
  value: string | boolean,
) {
  const canEditMobileForKey = canUseMobileDesignMode.value
    && uiStore.editingDevice === 'mobile'
    && (
      (scope === 'row' && MOBILE_ROW_OVERRIDE_KEYS.has(key))
      || (scope === 'block' && MOBILE_BLOCK_OVERRIDE_KEYS.has(key))
    );

  if (scope === 'row') {
    if (!selectedRow.value) {
      return;
    }

    if (!canEditMobileForKey) {
      designStore.updateRowValues(selectedRow.value.id, { [key]: value });
      return;
    }

    const currentMobile =
      selectedRow.value.values.mobile && typeof selectedRow.value.values.mobile === 'object' && !Array.isArray(selectedRow.value.values.mobile)
        ? { ...selectedRow.value.values.mobile }
        : {};

    if (value === '' || value === null || value === undefined) {
      delete currentMobile[key];
    } else {
      currentMobile[key] = value;
    }

    designStore.updateRowValues(selectedRow.value.id, Object.keys(currentMobile).length > 0
      ? { mobile: currentMobile }
      : { mobile: null });
    return;
  }

  if (!selectedBlock.value || !uiStore.selection || uiStore.selection.kind !== 'block') {
    return;
  }

  if (!canEditMobileForKey) {
    designStore.updateBlockValues(uiStore.selection.rowId, uiStore.selection.colId, uiStore.selection.blockId, { [key]: value });
    return;
  }

  const currentMobile =
    selectedBlock.value.values.mobile && typeof selectedBlock.value.values.mobile === 'object' && !Array.isArray(selectedBlock.value.values.mobile)
      ? { ...selectedBlock.value.values.mobile }
      : {};

  if (value === '' || value === null || value === undefined) {
    delete currentMobile[key];
  } else {
    currentMobile[key] = value;
  }

  designStore.updateBlockValues(uiStore.selection.rowId, uiStore.selection.colId, uiStore.selection.blockId, Object.keys(currentMobile).length > 0
    ? { mobile: currentMobile }
    : { mobile: null });
}

function updateBody(key: string, value: string) {
  designStore.updateBodyValues({ [key]: value });
}

function updateRow(key: string, value: string | boolean) {
  updateResponsiveValue('row', key, value);
}

function updateBlock(key: string, value: string | boolean) {
  updateResponsiveValue('block', key, value);
}

function getLinkTypeEntry(key: string): LinkTypeEntry | null {
  return linkTypeEntries.value.find((entry) => entry.key === key) || null;
}

function inferLinkTypeFromHref(rawHref: string): string {
  const href = rawHref.trim();
  if (href === '{{unsubscribe_url}}') return 'unsubscribe';
  if (/^mailto:/i.test(href)) return 'mailto';
  if (/^tel:/i.test(href)) return 'tel';
  if (/^sms:/i.test(href)) return 'sms';
  return defaultLinkType;
}

function extractValueFromHref(rawHref: string, type: string): string {
  const href = rawHref.trim();

  if (type === 'unsubscribe') {
    return '';
  }

  if (type === 'mailto') {
    return href.replace(/^mailto:/i, '');
  }

  if (type === 'tel') {
    return href.replace(/^tel:/i, '');
  }

  if (type === 'sms') {
    return href.replace(/^sms:/i, '');
  }

  return href;
}

function normalizePhone(value: string): string {
  const cleaned = value.replace(/[^0-9+]/g, '');
  if (!cleaned) return '';

  if (cleaned.startsWith('+')) {
    return `+${cleaned.slice(1).replace(/\+/g, '')}`;
  }

  return cleaned.replace(/\+/g, '');
}

function resolveSpecialLink(type: string, rawValue: string): string {
  const value = rawValue.trim();

  if (type === 'unsubscribe') {
    return '{{unsubscribe_url}}';
  }

  if (type === 'mailto') {
    return value ? `mailto:${value.replace(/\s+/g, '')}` : '#';
  }

  if (type === 'tel') {
    const normalized = normalizePhone(value);
    return normalized ? `tel:${normalized}` : '#';
  }

  if (type === 'sms') {
    const normalized = normalizePhone(value);
    return normalized ? `sms:${normalized}` : '#';
  }

  return value || '#';
}

function updateButtonLinkType(nextTypeRaw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || selectedBlock.value?.type !== 'button') {
    return;
  }

  const nextType = getLinkTypeEntry(nextTypeRaw)?.key ?? defaultLinkType;
  const nextValue = nextType === 'unsubscribe' ? '' : buttonLinkValue.value;
  const href = resolveSpecialLink(nextType, nextValue);

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, {
    linkType: nextType,
    linkValue: nextValue,
    href,
  });
}

function updateButtonLinkValue(nextValueRaw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || selectedBlock.value?.type !== 'button') {
    return;
  }

  const currentType = buttonLinkType.value;
  const nextValue = currentType === 'unsubscribe' ? '' : nextValueRaw;
  const href = resolveSpecialLink(currentType, nextValue);

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, {
    linkType: currentType,
    linkValue: nextValue,
    href,
  });
}

function updateFormActionType(nextTypeRaw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || selectedBlock.value?.type !== 'form') {
    return;
  }

  const nextType = getLinkTypeEntry(nextTypeRaw)?.key ?? defaultLinkType;
  const nextValue = nextType === 'unsubscribe' ? '' : formActionValue.value;
  const action = resolveSpecialLink(nextType, nextValue);

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, {
    actionType: nextType,
    actionValue: nextValue,
    action,
  });
}

function updateFormActionValue(nextValueRaw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || selectedBlock.value?.type !== 'form') {
    return;
  }

  const currentType = formActionType.value;
  const nextValue = currentType === 'unsubscribe' ? '' : nextValueRaw;
  const action = resolveSpecialLink(currentType, nextValue);

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, {
    actionType: currentType,
    actionValue: nextValue,
    action,
  });
}

function openStockImages() {
  uiStore.setToolboxTab('stock');
}

function insertMergeTag(field: 'html' | 'text', raw: string, control?: MergeTagInputHandle | null) {
  if (control) {
    control.insertTextAtCaret(raw);
    return;
  }

  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || !selectedBlock.value) {
    return;
  }

  const currentValue = typeof selectedBlock.value.values?.[field] === 'string'
    ? selectedBlock.value.values[field]
    : '';
  const nextValue = currentValue
    ? `${currentValue}${/\s$/.test(currentValue) ? '' : ' '}${raw}`
    : raw;

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, {
    [field]: nextValue,
  });
}

function updateListItems(raw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || selectedBlock.value?.type !== 'list') {
    return;
  }

  const items = raw
    .split('\n')
    .map((entry) => entry.trim())
    .filter((entry) => entry.length > 0);

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, { items });
}

function updateTimerLabels(raw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || selectedBlock.value?.type !== 'timer') {
    return;
  }

  const labels = raw
    .split('\n')
    .map((entry) => entry.trim())
    .filter((entry) => entry.length > 0)
    .slice(0, 4);

  if (labels.length === 0) {
    labels.push('Days', 'Hours', 'Mins', 'Secs');
  }

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, { labels });
}

function updateMenuItems(raw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block') return;
  const items = raw
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line.length > 0)
    .map((line) => {
      const [label, href] = line.split('|');
      return { label: (label || '').trim(), href: (href || '#').trim() };
    });
  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, { items });
}

function updateTableData(raw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block') return;
  const rows = raw
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line.length > 0)
    .map((line) => ({ cells: line.split(',').map((c) => c.trim()) }));
  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, { rows });
}

function updateIconItems(raw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block') return;
  const icons = raw
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line.length > 0)
    .map((line) => {
      const [src, href] = line.split('|');
      return { src: (src || '').trim(), href: (href || '#').trim() };
    });
  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, { icons });
}

function updateFormFields(raw: string) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block') return;
  const fields = raw
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => line.length > 0)
    .map((line) => {
      const parts = line.split('|');
      return {
        type: (parts[0] || 'text').trim(),
        label: (parts[1] || '').trim(),
        placeholder: (parts[2] || '').trim(),
        required: (parts[3] || '').trim() === 'required',
      };
    });
  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, { fields });
}

function noop() {
  return;
}
</script>
