import { defineStore } from 'pinia';
import { computed, ref } from 'vue';

export type SelectionTarget =
  | { kind: 'body' }
  | { kind: 'row'; rowId: string }
  | { kind: 'block'; rowId: string; colId: string; blockId: string };

export type DragSource =
  | { kind: 'toolbox'; blockType: string }
  | { kind: 'block'; rowId: string; colId: string; blockId: string }
  | { kind: 'row'; rowId: string };

export type ViewMode = 'design' | 'json' | 'html' | 'text' | 'audit';
export type PreviewMode = 'light' | 'dark';
export type EditingDevice = 'desktop' | 'mobile';
export type PreviewDevice = 'desktop' | 'tablet' | 'mobile';

export const useUiStore = defineStore('ui', () => {
  const selection = ref<SelectionTarget | null>(null);
  const previewDevice = ref<PreviewDevice>('desktop');
  const mobilePreview = computed(() => previewDevice.value === 'mobile');
  const tabletPreview = computed(() => previewDevice.value === 'tablet');
  const editingDevice = ref<EditingDevice>('desktop');
  const showPreviewModal = ref(false);
  const activeToolboxTab = ref<'blocks' | 'rows' | 'settings' | 'stock'>('blocks');
  const isDragging = ref(false);
  const dragBlockType = ref<string | null>(null);
  const dragSource = ref<DragSource | null>(null);
  const viewMode = ref<ViewMode>('design');
  const previewMode = ref<PreviewMode>('light');

  function selectBody() { selection.value = { kind: 'body' }; }
  function selectRow(rowId: string) { selection.value = { kind: 'row', rowId }; }
  function selectBlock(rowId: string, colId: string, blockId: string) {
    selection.value = { kind: 'block', rowId, colId, blockId };
  }
  function clearSelection() { selection.value = null; }

  function setPreviewDevice(device: PreviewDevice) {
    previewDevice.value = device;
  }

  function cyclePreviewDevice(canUseTabletPreview = true) {
    if (!canUseTabletPreview) {
      previewDevice.value = previewDevice.value === 'mobile' ? 'desktop' : 'mobile';
      return;
    }

    previewDevice.value = previewDevice.value === 'desktop'
      ? 'tablet'
      : previewDevice.value === 'tablet'
        ? 'mobile'
        : 'desktop';
  }

  // Backward-compatible helper retained for existing callers.
  function toggleMobilePreview() {
    previewDevice.value = previewDevice.value === 'mobile' ? 'desktop' : 'mobile';
  }
  function setEditingDevice(device: EditingDevice) { editingDevice.value = device; }
  function toggleEditingDevice() {
    editingDevice.value = editingDevice.value === 'desktop' ? 'mobile' : 'desktop';
  }
  function togglePreviewModal() { showPreviewModal.value = !showPreviewModal.value; }
  function setToolboxTab(tab: 'blocks' | 'rows' | 'settings' | 'stock') { activeToolboxTab.value = tab; }
  function setViewMode(mode: ViewMode) { viewMode.value = mode; }
  function setPreviewMode(mode: PreviewMode) { previewMode.value = mode; }
  function togglePreviewMode() {
    previewMode.value = previewMode.value === 'light' ? 'dark' : 'light';
  }

  function startBlockDrag(type: string) {
    isDragging.value = true;
    dragBlockType.value = type;
    dragSource.value = { kind: 'toolbox', blockType: type };
  }

  function startBlockMove(rowId: string, colId: string, blockId: string) {
    isDragging.value = true;
    dragBlockType.value = null;
    dragSource.value = { kind: 'block', rowId, colId, blockId };
  }

  function startRowDrag(rowId: string) {
    isDragging.value = true;
    dragBlockType.value = null;
    dragSource.value = { kind: 'row', rowId };
  }

  function stopDrag() {
    isDragging.value = false;
    dragBlockType.value = null;
    dragSource.value = null;
  }

  return {
    selection, previewDevice, mobilePreview, tabletPreview, editingDevice, showPreviewModal, activeToolboxTab,
    isDragging, dragBlockType, dragSource, viewMode, previewMode,
    selectBody, selectRow, selectBlock, clearSelection,
    setPreviewDevice, cyclePreviewDevice, toggleMobilePreview,
    setEditingDevice, toggleEditingDevice, togglePreviewModal, setToolboxTab, setViewMode,
    setPreviewMode, togglePreviewMode,
    startBlockDrag, startBlockMove, startRowDrag, stopDrag,
  };
});
