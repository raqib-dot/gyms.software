<template>
  <main class="mc-canvas-area" @click.self="uiStore.selectBody()">
    <div
      class="mc-canvas"
      :class="{
        'mc-canvas--preview': showDarkPreview,
        'mc-canvas--tablet': uiStore.previewDevice === 'tablet',
        'mc-canvas--mobile': uiStore.previewDevice === 'mobile',
      }"
      @dragover.prevent="onCanvasDragOver"
      @dragleave="onCanvasDragLeave"
      @drop.prevent="onCanvasDrop"
    >
      <template v-if="showDarkPreview">
        <div class="mc-dark-preview-stage">
          <iframe
            v-if="darkPreviewHtml"
            class="mc-dark-preview-frame"
            :srcdoc="darkPreviewHtml"
            title="Dark email preview"
            sandbox="allow-popups allow-popups-to-escape-sandbox allow-forms allow-same-origin"
          />
          <div v-if="darkPreviewError" class="mc-dark-preview-state mc-dark-preview-state--error">
            {{ darkPreviewError }}
          </div>
          <div v-else-if="isDarkPreviewLoading" class="mc-dark-preview-state">
            {{ darkPreviewHtml ? 'Refreshing dark preview...' : 'Rendering dark preview...' }}
          </div>
          <div v-else-if="!darkPreviewHtml" class="mc-dark-preview-state">
            Rendering dark preview...
          </div>
        </div>
      </template>

      <template v-else>
        <div class="mc-row-drop-indicator" :class="{ 'mc-row-drop-indicator--active': rowDropIndex === -1 }" />

        <div
          v-for="(row, rowIndex) in designStore.rows"
          :key="row.id"
          class="mc-row-wrapper"
          :class="{ 'mc-row-dragging': isDraggingThisRow(row.id) }"
          @click.stop="uiStore.selectRow(row.id)"
        >
          <div class="mc-row-controls">
            <div
              class="mc-row-drag-handle"
              draggable="true"
              title="Drag to reorder"
              @dragstart.stop="onRowDragStart($event, row.id)"
              @dragend.stop="uiStore.stopDrag(); rowDropIndex = null"
            >
              <svg width="12" height="16" viewBox="0 0 12 16" fill="none">
                <circle cx="3" cy="3" r="1.5" fill="currentColor" />
                <circle cx="9" cy="3" r="1.5" fill="currentColor" />
                <circle cx="3" cy="8" r="1.5" fill="currentColor" />
                <circle cx="9" cy="8" r="1.5" fill="currentColor" />
                <circle cx="3" cy="13" r="1.5" fill="currentColor" />
                <circle cx="9" cy="13" r="1.5" fill="currentColor" />
              </svg>
            </div>
            <button class="mc-btn-icon" type="button" title="Duplicate row" @click.stop="designStore.duplicateRow(row.id)">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <rect x="9" y="9" width="13" height="13" rx="2" />
                <path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1" />
              </svg>
            </button>
            <button class="mc-btn-icon mc-btn-icon--danger" type="button" title="Delete row" @click.stop="designStore.deleteRow(row.id)">
              <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <polyline points="3 6 5 6 21 6" />
                <path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6" />
                <path d="M10 11v6M14 11v6" />
                <path d="M9 6V4a1 1 0 011-1h4a1 1 0 011 1v2" />
              </svg>
            </button>
          </div>

          <div class="mc-row-surface" :style="rowStyle(row)">
            <div
              v-for="(column, colIndex) in row.columns"
              :key="column.id"
              class="mc-col-wrapper"
              :style="columnStyle(row, colIndex, column)"
            >
              <div
                class="mc-block-drop-zone"
                :class="{ 'mc-block-drop-zone--active': isBlockDropTarget(column.id, 0) }"
                @dragover.prevent.stop="onBlockDropZoneDragOver($event, row.id, column.id, 0)"
                @dragleave.stop="clearBlockDrop"
                @drop.prevent.stop="onBlockDrop($event, row.id, column.id, 0)"
              />

              <template v-for="(block, blockIndex) in column.blocks" :key="block.id">
                <div
                  class="mc-block-wrapper"
                  :class="{
                    'mc-selected': isSelectedBlock(row.id, column.id, block.id),
                    'mc-block-dragging': isDraggingThisBlock(row.id, column.id, block.id),
                    'mc-block-editing': editingBlockId === block.id,
                  }"
                  :draggable="editingBlockId !== block.id"
                  @click.stop="onBlockClick(row.id, column.id, block)"
                  @dblclick.stop="onBlockDblClick(row.id, column.id, block)"
                  @dragstart.stop="onBlockDragStart($event, row.id, column.id, block.id)"
                  @dragend.stop="uiStore.stopDrag(); clearBlockDrop()"
                >
                  <div class="mc-block-drag-handle" title="Drag to reorder">
                    <svg width="10" height="14" viewBox="0 0 10 14" fill="none">
                      <circle cx="2.5" cy="2" r="1.5" fill="currentColor" />
                      <circle cx="7.5" cy="2" r="1.5" fill="currentColor" />
                      <circle cx="2.5" cy="7" r="1.5" fill="currentColor" />
                      <circle cx="7.5" cy="7" r="1.5" fill="currentColor" />
                      <circle cx="2.5" cy="12" r="1.5" fill="currentColor" />
                      <circle cx="7.5" cy="12" r="1.5" fill="currentColor" />
                    </svg>
                  </div>

                  <button class="mc-block-remove" type="button" title="Delete block" @click.stop="designStore.deleteBlock(row.id, column.id, block.id)">
                    <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
                      <line x1="18" y1="6" x2="6" y2="18" />
                      <line x1="6" y1="6" x2="18" y2="18" />
                    </svg>
                  </button>

                  <div
                    class="mc-block-inner"
                    :style="{
                      padding: getResponsiveValue(block.values, 'containerPadding', '10px'),
                      display: block.values?.hideOnMobile && uiStore.mobilePreview
                        ? 'none'
                        : block.values?.hideOnDesktop
                          ? 'none'
                          : 'block',
                    }"
                  >
                    <BlockRenderer
                      :type="block.type"
                      :values="block.values"
                      :edit-mode="editingBlockId === block.id"
                      @commit-values="commitInlineEdit(row.id, column.id, block.id, $event)"
                      @request-cancel-edit="editingBlockId = null"
                    />
                  </div>
                </div>

                <div
                  class="mc-block-drop-zone"
                  :class="{ 'mc-block-drop-zone--active': isBlockDropTarget(column.id, blockIndex + 1) }"
                  @dragover.prevent.stop="onBlockDropZoneDragOver($event, row.id, column.id, blockIndex + 1)"
                  @dragleave.stop="clearBlockDrop"
                  @drop.prevent.stop="onBlockDrop($event, row.id, column.id, blockIndex + 1)"
                />
              </template>

              <div
                v-if="column.blocks.length === 0"
                class="mc-empty-column"
                :class="{ 'mc-empty-column--active': blockDrop?.colId === column.id }"
                @dragover.prevent.stop="onBlockDropZoneDragOver($event, row.id, column.id, 0)"
                @dragleave.stop="clearBlockDrop"
                @drop.prevent.stop="onBlockDrop($event, row.id, column.id, 0)"
              >
                Drop a block here
              </div>
            </div>
          </div>

          <div class="mc-row-drop-indicator" :class="{ 'mc-row-drop-indicator--active': rowDropIndex === rowIndex }" />
        </div>

        <button class="mc-add-row" type="button" @click="designStore.addRow()">+ Add Row</button>

        <div v-if="workspaceStore.showAttribution" class="mc-attribution">
          <a href="https://mailcast.co" target="_blank" rel="noopener">
            Built with MailCast
          </a>
        </div>
      </template>
    </div>
  </main>
</template>

<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import BlockRenderer from '../blocks/BlockRenderer.vue';
import { type Column, type Row, useDesignStore } from '../../stores/design';
import { useUiStore } from '../../stores/ui';
import { useWorkspaceStore } from '../../stores/workspace';
import api from '../../utils/api';

const designStore = useDesignStore();
const uiStore = useUiStore();
const workspaceStore = useWorkspaceStore();

const editingBlockId = ref<string | null>(null);
const blockDrop = ref<{ rowId: string; colId: string; index: number } | null>(null);
const rowDropIndex = ref<number | null>(null);
const darkPreviewHtml = ref('');
const darkPreviewError = ref('');
const isDarkPreviewLoading = ref(false);
const darkPreviewRequestId = ref(0);
const darkPreviewTimer = ref<number | null>(null);

const showDarkPreview = computed(() => {
  return uiStore.viewMode === 'design'
    && uiStore.previewMode === 'dark'
    && workspaceStore.hasCapability('dark_mode_preview');
});

function clearBlockDrop() {
  blockDrop.value = null;
}

function isInlineEditableBlock(type: string): boolean {
  return type === 'html' || type === 'text' || type === 'heading';
}

function onBlockClick(rowId: string, colId: string, block: { id: string; type: string }) {
  const alreadySelected = isSelectedBlock(rowId, colId, block.id);
  uiStore.selectBlock(rowId, colId, block.id);

  if (alreadySelected && isInlineEditableBlock(block.type)) {
    editingBlockId.value = block.id;
  }
}

function onBlockDblClick(rowId: string, colId: string, block: { id: string; type: string }) {
  if (!isInlineEditableBlock(block.type)) return;
  uiStore.selectBlock(rowId, colId, block.id);
  editingBlockId.value = block.id;
}

function commitInlineEdit(rowId: string, colId: string, blockId: string, values: Record<string, any>) {
  editingBlockId.value = null;
  designStore.updateBlockValues(rowId, colId, blockId, values);
}

function clearDarkPreviewTimer() {
  if (darkPreviewTimer.value !== null) {
    window.clearTimeout(darkPreviewTimer.value);
    darkPreviewTimer.value = null;
  }
}

function clearDarkPreviewState() {
  darkPreviewError.value = '';
  isDarkPreviewLoading.value = false;
}

function isBlockDropTarget(colId: string, index: number) {
  return blockDrop.value?.colId === colId && blockDrop.value?.index === index;
}

function getResponsiveValue(values: Record<string, any> | undefined, key: string, fallback: string) {
  if (!uiStore.mobilePreview || !values) {
    return values?.[key] ?? fallback;
  }

  const mobile = values.mobile;
  if (mobile && typeof mobile === 'object' && !Array.isArray(mobile) && Object.prototype.hasOwnProperty.call(mobile, key)) {
    return mobile[key];
  }

  return values[key] ?? fallback;
}

function rowStyle(row: Row) {
  return {
    backgroundColor: getResponsiveValue(row.values, 'backgroundColor', 'transparent'),
    padding: getResponsiveValue(row.values, 'padding', '10px'),
  };
}

function columnStyle(row: Row, colIndex: number, column: Column) {
  const totalCells = row.cells.reduce((sum, value) => sum + value, 0) || 12;
  const pct = ((row.cells[colIndex] ?? 12) / totalCells) * 100;
  return {
    width: `${pct}%`,
    backgroundColor: column.values.backgroundColor || 'transparent',
    padding: column.values.padding || '0px',
    verticalAlign: column.values.verticalAlign || 'top',
  };
}

function isSelectedBlock(rowId: string, colId: string, blockId: string) {
  const sel = uiStore.selection;
  return sel?.kind === 'block' && sel.rowId === rowId && sel.colId === colId && sel.blockId === blockId;
}

function isDraggingThisBlock(rowId: string, colId: string, blockId: string) {
  const src = uiStore.dragSource;
  return src?.kind === 'block' && src.rowId === rowId && src.colId === colId && src.blockId === blockId;
}

function isDraggingThisRow(rowId: string) {
  const src = uiStore.dragSource;
  return src?.kind === 'row' && src.rowId === rowId;
}

function onBlockDragStart(event: DragEvent, rowId: string, colId: string, blockId: string) {
  const target = event.target as HTMLElement | null;
  if (target?.closest('.mc-block-remove')) {
    event.preventDefault();
    return;
  }

  if (!event.dataTransfer) return;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('application/x-mailcast-block-move', JSON.stringify({ rowId, colId, blockId }));
  uiStore.startBlockMove(rowId, colId, blockId);
}

function onBlockDropZoneDragOver(_event: DragEvent, rowId: string, colId: string, index: number) {
  blockDrop.value = { rowId, colId, index };
}

function onBlockDrop(event: DragEvent, rowId: string, colId: string, index: number) {
  clearBlockDrop();

  const moveData = event.dataTransfer?.getData('application/x-mailcast-block-move');
  if (moveData) {
    try {
      const { rowId: sourceRowId, colId: sourceColId, blockId } = JSON.parse(moveData);
      designStore.moveBlock(sourceRowId, sourceColId, blockId, rowId, colId, index);
      uiStore.selectBlock(rowId, colId, blockId);
    } catch {
      // ignore malformed drag payloads
    }
    uiStore.stopDrag();
    return;
  }

  const blockType =
    event.dataTransfer?.getData('application/x-mailcast-block') ||
    event.dataTransfer?.getData('text/plain') ||
    uiStore.dragBlockType;

  if (blockType) {
    const defaults = workspaceStore.getBlockDefaults(blockType);
    const blockId = designStore.addBlock(rowId, colId, blockType, defaults, index - 1);
    if (blockId) uiStore.selectBlock(rowId, colId, blockId);
  }

  uiStore.stopDrag();
}

function onRowDragStart(event: DragEvent, rowId: string) {
  if (!event.dataTransfer) return;
  event.dataTransfer.effectAllowed = 'move';
  event.dataTransfer.setData('application/x-mailcast-row', rowId);
  uiStore.startRowDrag(rowId);
}

function onCanvasDragOver(event: DragEvent) {
  const src = uiStore.dragSource;
  if (src?.kind !== 'row') return;

  event.preventDefault();
  if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';

  const canvas = event.currentTarget as HTMLElement;
  const rowEls = Array.from(canvas.querySelectorAll<HTMLElement>(':scope > .mc-row-wrapper'));
  const cursorY = event.clientY;

  let best = -1;
  for (let i = 0; i < rowEls.length; i++) {
    const rect = rowEls[i].getBoundingClientRect();
    if (cursorY > rect.top + rect.height / 2) best = i;
  }

  rowDropIndex.value = best;
}

function onCanvasDragLeave(event: DragEvent) {
  const canvas = event.currentTarget as HTMLElement;
  const related = event.relatedTarget as Node | null;
  if (!related || !canvas.contains(related)) {
    rowDropIndex.value = null;
  }
}

function onCanvasDrop(event: DragEvent) {
  const rowId = event.dataTransfer?.getData('application/x-mailcast-row');
  if (!rowId) return;

  const insertAfter = rowDropIndex.value ?? -1;
  rowDropIndex.value = null;
  uiStore.stopDrag();
  designStore.moveRow(rowId, insertAfter);
}

function scheduleDarkPreviewRefresh() {
  clearDarkPreviewTimer();

  if (!showDarkPreview.value) {
    clearDarkPreviewState();
    return;
  }

  darkPreviewTimer.value = window.setTimeout(() => {
    void loadDarkPreview();
  }, 120);
}

async function loadDarkPreview() {
  if (!showDarkPreview.value) {
    return;
  }

  const requestId = ++darkPreviewRequestId.value;
  isDarkPreviewLoading.value = true;
  darkPreviewError.value = '';

  try {
    const { data } = await api.post('/api/editor/previews/dark', {
      design: designStore.getDesignJson(),
    });

    if (requestId !== darkPreviewRequestId.value) return;
    darkPreviewHtml.value = data?.html || '';
  } catch (error: any) {
    if (requestId !== darkPreviewRequestId.value) return;
    darkPreviewError.value =
      error?.response?.data?.message ||
      error?.response?.data?.error ||
      'Failed to render dark preview.';
  } finally {
    if (requestId !== darkPreviewRequestId.value) return;
    isDarkPreviewLoading.value = false;
  }
}

watch(showDarkPreview, (enabled) => {
  if (enabled) {
    scheduleDarkPreviewRefresh();
    return;
  }

  clearDarkPreviewTimer();
  clearDarkPreviewState();
}, { immediate: true });

watch(() => designStore.design, () => {
  if (!showDarkPreview.value) return;
  scheduleDarkPreviewRefresh();
}, { deep: true });

onBeforeUnmount(() => {
  clearDarkPreviewTimer();
});
</script>

<style scoped>
.mc-block-drop-zone {
  height: 4px;
  border-radius: 2px;
  transition: height 0.1s, background 0.15s, box-shadow 0.15s;
  position: relative;
  z-index: 10;
  flex-shrink: 0;
}

.mc-block-drop-zone--active {
  height: 3px;
  background: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.18);
}

.mc-row-drop-indicator {
  height: 3px;
  margin: 1px 8px;
  border-radius: 2px;
  background: transparent;
  transition: background 0.15s, box-shadow 0.15s;
  pointer-events: none;
}

.mc-row-drop-indicator--active {
  background: #3b82f6;
  box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.18);
}

.mc-block-dragging {
  opacity: 0.3;
  pointer-events: none;
}

.mc-row-dragging {
  opacity: 0.35;
}

.mc-row-dragging .mc-row-controls {
  opacity: 0;
}

.mc-block-drag-handle {
  position: absolute;
  top: 50%;
  left: -24px;
  transform: translateY(-50%);
  width: 20px;
  height: 28px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #c0c0c0;
  cursor: grab;
  opacity: 0;
  transition: opacity 0.12s, color 0.12s, background 0.12s;
  border-radius: 4px;
  user-select: none;
}

.mc-block-wrapper:hover .mc-block-drag-handle {
  opacity: 1;
}

.mc-block-drag-handle:hover {
  color: #555;
  background: rgba(0, 0, 0, 0.05);
}

.mc-block-drag-handle:active {
  cursor: grabbing;
}

.mc-row-drag-handle {
  cursor: grab;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  border-radius: 4px;
  color: #c0c0c0;
  transition: color 0.12s, background 0.12s;
  user-select: none;
}

.mc-row-drag-handle:hover {
  color: #555;
  background: rgba(0, 0, 0, 0.06);
}

.mc-row-drag-handle:active {
  cursor: grabbing;
}

.mc-empty-column--active {
  background: rgba(59, 130, 246, 0.06) !important;
  border-color: #3b82f6 !important;
  color: #3b82f6;
}

.mc-canvas--preview {
  overflow: hidden;
}

.mc-dark-preview-stage {
  position: relative;
  width: 100%;
  min-height: 440px;
  height: 100%;
}

.mc-dark-preview-frame {
  display: block;
  width: 100%;
  min-height: 440px;
  height: 100%;
  border: 0;
  background: #0b1120;
}

.mc-dark-preview-state {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
  text-align: center;
  font-size: 14px;
  color: var(--mc-text-soft);
  background: rgba(11, 17, 32, 0.9);
  backdrop-filter: blur(6px);
}

.mc-dark-preview-state--error {
  color: #fecaca;
}
</style>
