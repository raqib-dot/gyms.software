<template>
  <aside class="mc-toolbox">
    <div class="mc-tabs">
      <button class="mc-tab" :class="{ active: uiStore.activeToolboxTab === 'blocks' }" @click="uiStore.setToolboxTab('blocks')">
        Blocks
      </button>
      <button class="mc-tab" :class="{ active: uiStore.activeToolboxTab === 'rows' }" @click="uiStore.setToolboxTab('rows')">
        Rows
      </button>
      <button
        v-if="canUseStockImages"
        class="mc-tab"
        :class="{ active: uiStore.activeToolboxTab === 'stock' }"
        @click="uiStore.setToolboxTab('stock')"
      >
        Stock
      </button>
      <button class="mc-tab" :class="{ active: uiStore.activeToolboxTab === 'settings' }" @click="uiStore.setToolboxTab('settings')">
        Settings
      </button>
    </div>

    <div class="mc-toolbox-body">
      <template v-if="uiStore.activeToolboxTab === 'blocks'">
        <div class="mc-toolbox-grid">
          <button
            v-for="block in workspaceStore.blocks"
            :key="block.type"
            class="mc-tool-tile"
            draggable="true"
            type="button"
            @dragstart="onBlockDragStart($event, block.type)"
            @dragend="uiStore.stopDrag()"
            @click="addBlockFromToolbox(block.type)"
          >
            <span class="mc-tool-tile-icon">{{ icon(block.icon) }}</span>
            <span>{{ block.label }}</span>
          </button>
        </div>
      </template>

      <template v-else-if="uiStore.activeToolboxTab === 'rows'">
        <div class="mc-toolbox-section">
          <button class="mc-btn mc-btn-stone mc-full" type="button" @click="designStore.addRow()">
            Add Row
          </button>
        </div>
        <template v-if="canUseSavedRows">
          <div class="mc-toolbox-section">
            <div class="mc-label">Row Library</div>
            <div class="mc-note">
              Save the selected row as a reusable snippet or as a synced master row.
            </div>
            <div class="mc-saved-row-toolbar">
              <button
                class="mc-btn mc-btn-ghost mc-btn-sm"
                type="button"
                :disabled="!selectedRow || rowLibraryBusy"
                @click="saveSelectedRow(false)"
              >
                Save Snapshot
              </button>
              <button
                v-if="canUseSyncedBlocks"
                class="mc-btn mc-btn-primary mc-btn-sm"
                type="button"
                :disabled="!selectedRow || rowLibraryBusy"
                @click="saveSelectedRow(true)"
              >
                Save Synced
              </button>
            </div>
            <div v-if="rowLibraryFeedback" class="mc-note">{{ rowLibraryFeedback }}</div>
            <div v-if="rowLibraryError" class="mc-error">{{ rowLibraryError }}</div>
          </div>
          <div class="mc-toolbox-section">
            <div class="mc-label">Saved Rows</div>
            <div v-if="workspaceStore.savedRows.length === 0" class="mc-note">No saved rows yet.</div>
            <div v-for="row in workspaceStore.savedRows" :key="row.id" class="mc-saved-row-item">
              <div class="mc-saved-row-head">
                <strong class="mc-saved-row-name">{{ row.name || 'Untitled Row' }}</strong>
                <span v-if="row.is_synced" class="mc-saved-row-badge">
                  Synced v{{ row.sync_version || 1 }}
                </span>
              </div>
              <div v-if="row.is_synced && row.last_published_at" class="mc-saved-row-meta">
                Last published {{ formatDate(row.last_published_at) }}
              </div>
              <div class="mc-saved-row-actions">
                <button
                  class="mc-btn mc-btn-ghost mc-btn-sm"
                  type="button"
                  :disabled="rowLibraryBusy"
                  @click="insertSavedRow(row)"
                >
                  Insert
                </button>
                <button
                  v-if="row.is_synced"
                  class="mc-btn mc-btn-primary mc-btn-sm"
                  type="button"
                  :disabled="rowLibraryBusy || !canUseSyncedBlocks"
                  @click="publishSavedRow(row, false)"
                >
                  Publish
                </button>
                <button
                  v-if="canPublishFromSelected(row)"
                  class="mc-btn mc-btn-stone mc-btn-sm"
                  type="button"
                  :disabled="rowLibraryBusy || !canUseSyncedBlocks"
                  @click="publishSavedRow(row, true)"
                >
                  Publish Selected
                </button>
              </div>
            </div>
          </div>
        </template>
      </template>

      <template v-else-if="uiStore.activeToolboxTab === 'stock'">
        <div class="mc-toolbox-section mc-stock-panel">
          <div class="mc-stock-header">
            <div class="mc-label">Stock Images</div>
            <div class="mc-note">
              Browse free stock providers and insert a result into the selected image block.
            </div>
          </div>

          <label class="mc-prop-row mc-stock-search-row">
            <span class="mc-label">Search</span>
            <input
              ref="stockQueryInput"
              v-model="stockQuery"
              class="mc-input"
              type="search"
              placeholder="office, hero banner, laptop..."
              @keydown.enter.prevent="searchStockImages()"
            />
          </label>

          <div class="mc-stock-actions">
            <button
              class="mc-btn mc-btn-primary"
              type="button"
              :disabled="isStockSearching"
              @click="searchStockImages()"
            >
              {{ isStockSearching ? 'Searching...' : 'Search' }}
            </button>
            <button
              class="mc-btn mc-btn-ghost"
              type="button"
              :disabled="isStockSearching || !stockResults.length"
              @click="resetStockResults()"
            >
              Clear
            </button>
          </div>

          <div
            v-if="stockFeedback"
            class="mc-stock-feedback"
            :class="`mc-stock-feedback--${stockFeedback.kind}`"
            role="status"
            aria-live="polite"
          >
            {{ stockFeedback.text }}
          </div>

          <div v-if="stockError" class="mc-error" role="alert" aria-live="assertive">
            {{ stockError }}
          </div>

          <div v-if="!selectedImageBlock" class="mc-stock-empty">
            Select an image block on the canvas, then use Insert on a result to replace its source.
          </div>

          <div v-if="isStockSearching" class="mc-stock-empty" role="status" aria-live="polite">
            Searching stock images...
          </div>

          <template v-else-if="stockResults.length">
            <div class="mc-stock-results">
              <article v-for="item in stockResults" :key="item.id || item.thumb_url || item.full_url" class="mc-stock-card">
                <div class="mc-stock-card-media">
                  <img
                    class="mc-stock-card-image"
                    :src="item.thumb_url || item.url || item.full_url"
                    :alt="item.alt || item.credit?.name || 'Stock image'"
                  />
                </div>

                <div class="mc-stock-card-body">
                  <div class="mc-stock-card-title">
                    {{ item.alt || item.credit?.name || item.id || 'Untitled image' }}
                  </div>

                  <div v-if="item.credit?.name" class="mc-stock-card-meta">
                    By {{ item.credit.name }}
                  </div>

                  <div v-if="item.source_url" class="mc-stock-card-meta">
                    <a :href="item.source_url" target="_blank" rel="noopener">View source</a>
                  </div>

                  <div class="mc-stock-card-actions">
                    <button
                      class="mc-btn mc-btn-primary mc-btn-sm"
                      type="button"
                      :disabled="!selectedImageBlock"
                      @click="insertStockImage(item)"
                    >
                      Insert
                    </button>
                  </div>
                </div>
              </article>
            </div>

            <div class="mc-stock-pagination">
              <button
                class="mc-btn mc-btn-ghost mc-btn-sm"
                type="button"
                :disabled="isStockSearching || stockMeta.page <= 1"
                @click="goToStockPage(stockMeta.page - 1)"
              >
                Previous
              </button>
              <div class="mc-stock-pagination-label">
                Page {{ stockMeta.page }} of {{ stockMeta.total_pages }}
              </div>
              <button
                class="mc-btn mc-btn-ghost mc-btn-sm"
                type="button"
                :disabled="isStockSearching || stockMeta.page >= stockMeta.total_pages"
                @click="goToStockPage(stockMeta.page + 1)"
              >
                Next
              </button>
            </div>
          </template>

          <div v-else-if="lastSearchQuery" class="mc-stock-empty" role="status" aria-live="polite">
            No stock images found for "{{ lastSearchQuery }}".
          </div>

          <div v-else class="mc-stock-empty">
            Search a term to browse the provider results.
          </div>
        </div>
      </template>

      <template v-else>
        <div class="mc-toolbox-section">
          <div class="mc-label">Editor Settings</div>
          <div class="mc-note">Select body, row, or block to edit its settings in the right panel.</div>
        </div>
      </template>
    </div>
  </aside>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch, watchEffect } from 'vue';
import { useDesignStore } from '../../stores/design';
import { useUiStore } from '../../stores/ui';
import { useWorkspaceStore } from '../../stores/workspace';
import api from '../../utils/api';

type StockImageCredit = {
  name?: string;
  url?: string;
};

type StockImageResult = {
  id: string;
  url?: string;
  thumb_url?: string;
  full_url?: string;
  alt?: string;
  credit?: StockImageCredit;
  source_url?: string;
};

type StockImageMeta = {
  query: string;
  page: number;
  per_page: number;
  total: number;
  total_pages: number;
};

const STOCK_PER_PAGE = 12;

const designStore = useDesignStore();
const uiStore = useUiStore();
const workspaceStore = useWorkspaceStore();

const canUseStockImages = computed(() => workspaceStore.hasCapability('stock_images'));
const canUseSavedRows = computed(() => workspaceStore.hasCapability('saved_rows'));
const canUseSyncedBlocks = computed(() => workspaceStore.hasCapability('synced_blocks'));
const stockQueryInput = ref<HTMLInputElement | null>(null);
const stockQuery = ref('');
const lastSearchQuery = ref('');
const stockProvider = ref('');
const stockResults = ref<StockImageResult[]>([]);
const stockError = ref('');
const stockFeedback = ref<{ kind: 'info' | 'success' | 'error'; text: string } | null>(null);
const isStockSearching = ref(false);
const rowLibraryBusy = ref(false);
const rowLibraryFeedback = ref('');
const rowLibraryError = ref('');
const stockMeta = ref<StockImageMeta>({
  query: '',
  page: 1,
  per_page: STOCK_PER_PAGE,
  total: 0,
  total_pages: 1,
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

const selectedImageBlock = computed(() => {
  return selectedBlock.value?.type === 'image' ? selectedBlock.value : null;
});

const selectedRow = computed(() => {
  const selection = uiStore.selection;

  if (selection?.kind === 'row') {
    return designStore.rows.find((row) => row.id === selection.rowId) || null;
  }

  if (selection?.kind === 'block') {
    return designStore.rows.find((row) => row.id === selection.rowId) || null;
  }

  return null;
});

watchEffect(() => {
  if (!canUseStockImages.value && uiStore.activeToolboxTab === 'stock') {
    uiStore.setToolboxTab('blocks');
  }
});

watch(() => uiStore.activeToolboxTab, async (tab) => {
  if (tab !== 'stock') {
    return;
  }

  await nextTick();
  stockQueryInput.value?.focus();
});

function addBlockFromToolbox(type: string) {
  const target = resolveInsertionTarget();
  if (!target) {
    return;
  }

  const blockId = designStore.addBlock(
    target.rowId,
    target.colId,
    type,
    workspaceStore.getBlockDefaults(type),
    target.insertAfterIndex,
  );

  if (blockId) {
    uiStore.selectBlock(target.rowId, target.colId, blockId);
  }
}

function resolveInsertionTarget(): { rowId: string; colId: string; insertAfterIndex: number } | null {
  const selection = uiStore.selection;

  if (selection?.kind === 'block') {
    const row = designStore.rows.find((r) => r.id === selection.rowId);
    const col = row?.columns.find((c) => c.id === selection.colId);
    if (!row || !col) {
      return null;
    }

    return {
      rowId: row.id,
      colId: col.id,
      insertAfterIndex: col.blocks.findIndex((b) => b.id === selection.blockId),
    };
  }

  if (selection?.kind === 'row') {
    const row = designStore.rows.find((r) => r.id === selection.rowId);
    if (!row || row.columns.length === 0) {
      return null;
    }

    return {
      rowId: row.id,
      colId: row.columns[0].id,
      insertAfterIndex: -1,
    };
  }

  if (designStore.rows.length === 0) {
    const rowId = designStore.addRow();
    const row = designStore.rows.find((r) => r.id === rowId);
    if (!row || row.columns.length === 0) {
      return null;
    }

    return {
      rowId,
      colId: row.columns[0].id,
      insertAfterIndex: -1,
    };
  }

  const lastRow = designStore.rows[designStore.rows.length - 1];
  if (lastRow.columns.length === 0) {
    return null;
  }

  return {
    rowId: lastRow.id,
    colId: lastRow.columns[0].id,
    insertAfterIndex: -1,
  };
}

function onBlockDragStart(event: DragEvent, type: string) {
  event.dataTransfer?.setData('application/x-mailcast-block', type);
  event.dataTransfer?.setData('text/plain', type);
  uiStore.startBlockDrag(type);
}

function icon(name?: string) {
  const map: Record<string, string> = {
    text: 'T',
    heading: 'H',
    image: 'I',
    button: 'B',
    divider: '-',
    spacer: '=',
    social: 'S',
    html: '</>',
    video: 'V',
    menu: 'M',
    list: 'L',
    table: 'Tb',
    timer: 'Tm',
  };

  return map[name || ''] || '[]';
}

function resetStockResults() {
  stockResults.value = [];
  stockError.value = '';
  stockFeedback.value = null;
  stockProvider.value = '';
  stockMeta.value = {
    query: '',
    page: 1,
    per_page: STOCK_PER_PAGE,
    total: 0,
    total_pages: 1,
  };
  lastSearchQuery.value = '';
}

function normalizeStockMeta(meta: any, fallbackQuery: string, page: number): StockImageMeta {
  return {
    query: typeof meta?.query === 'string' && meta.query.trim() ? meta.query : fallbackQuery,
    page: Number.isFinite(Number(meta?.page)) && Number(meta.page) > 0 ? Number(meta.page) : page,
    per_page: Number.isFinite(Number(meta?.per_page)) && Number(meta.per_page) > 0
      ? Number(meta.per_page)
      : STOCK_PER_PAGE,
    total: Number.isFinite(Number(meta?.total)) && Number(meta.total) >= 0 ? Number(meta.total) : 0,
    total_pages: Math.max(1, Number.isFinite(Number(meta?.total_pages)) ? Number(meta.total_pages) : 1),
  };
}

async function searchStockImages(page = 1, query = stockQuery.value.trim()) {
  const normalizedQuery = query.trim();

  if (!normalizedQuery) {
    stockFeedback.value = {
      kind: 'info',
      text: 'Enter a search term to browse stock images.',
    };
    return;
  }

  isStockSearching.value = true;
  stockError.value = '';
  stockFeedback.value = null;
  stockResults.value = [];

  try {
    const { data } = await api.get('/api/editor/stock-images/search', {
      params: {
        query: normalizedQuery,
        page,
        per_page: STOCK_PER_PAGE,
      },
    });

    stockProvider.value = typeof data?.provider === 'string' ? data.provider : '';
    stockResults.value = Array.isArray(data?.items) ? data.items : [];
    stockMeta.value = normalizeStockMeta(data?.meta, normalizedQuery, page);
    lastSearchQuery.value = normalizedQuery;

    if (stockResults.value.length === 0) {
      stockFeedback.value = {
        kind: 'info',
        text: `No stock images found for "${normalizedQuery}".`,
      };
    }
  } catch (error: any) {
    lastSearchQuery.value = '';
    stockMeta.value = {
      query: normalizedQuery,
      page,
      per_page: STOCK_PER_PAGE,
      total: 0,
      total_pages: 1,
    };
    stockError.value =
      error?.response?.data?.message ||
      error?.response?.data?.error ||
      error?.message ||
      'Failed to load stock images.';
  } finally {
    isStockSearching.value = false;
  }
}

function goToStockPage(page: number) {
  if (page < 1 || isStockSearching.value || !lastSearchQuery.value) {
    return;
  }

  searchStockImages(page, lastSearchQuery.value);
}

function insertStockImage(item: StockImageResult) {
  const selection = uiStore.selection;
  if (selection?.kind !== 'block' || !selectedImageBlock.value) {
    stockFeedback.value = {
      kind: 'info',
      text: 'Select an image block on the canvas before inserting a stock image.',
    };
    return;
  }

  const nextSrc = item.full_url || item.url || item.thumb_url || '';
  if (!nextSrc) {
    stockFeedback.value = {
      kind: 'error',
      text: 'This stock result does not include an image URL.',
    };
    return;
  }

  const nextAlt = item.alt || item.credit?.name || lastSearchQuery.value || 'Stock image';
  const stockImage = {
    provider: stockProvider.value || 'stock',
    id: item.id,
    source_url: item.source_url || '',
    credit: {
      name: item.credit?.name || '',
      url: item.credit?.url || '',
    },
    thumb_url: item.thumb_url || '',
    full_url: item.full_url || nextSrc,
  };

  designStore.updateBlockValues(selection.rowId, selection.colId, selection.blockId, {
    src: nextSrc,
    alt: nextAlt,
    stockImage,
  });

  stockFeedback.value = {
    kind: 'success',
    text: 'Inserted into the selected image block.',
  };
}

function clearRowLibraryMessages() {
  rowLibraryFeedback.value = '';
  rowLibraryError.value = '';
}

function cloneRowDesign(row: any): any {
  const clone = JSON.parse(JSON.stringify(row));
  if (clone?.values && typeof clone.values === 'object') {
    delete clone.values.synced_row_id;
    delete clone.values.synced_row_key;
    delete clone.values.synced_row_version;
  }

  return clone;
}

function resolveInsertAfterIndex(): number {
  const selection = uiStore.selection;
  if (!selection) return -1;

  if (selection.kind === 'row') {
    return designStore.rows.findIndex((row) => row.id === selection.rowId);
  }

  if (selection.kind === 'block') {
    return designStore.rows.findIndex((row) => row.id === selection.rowId);
  }

  return -1;
}

function canPublishFromSelected(row: any): boolean {
  if (!row?.is_synced || !selectedRow.value) {
    return false;
  }

  const selectedSyncKey = selectedRow.value.values?.synced_row_key;
  return typeof selectedSyncKey === 'string' && selectedSyncKey === row.sync_key;
}

async function saveSelectedRow(asSynced: boolean) {
  clearRowLibraryMessages();

  if (!selectedRow.value) {
    rowLibraryError.value = 'Select a row on the canvas before saving it.';
    return;
  }

  if (asSynced && !canUseSyncedBlocks.value) {
    rowLibraryError.value = 'Synced rows are not available on this plan.';
    return;
  }

  const defaultName = asSynced ? 'Synced Row' : 'Saved Row';
  const name = window.prompt('Name this row', defaultName)?.trim();
  if (!name) {
    return;
  }

  rowLibraryBusy.value = true;
  try {
    await api.post('/api/editor/saved-rows', {
      name,
      design: cloneRowDesign(selectedRow.value),
      is_shared: true,
      is_synced: asSynced,
    });

    await workspaceStore.refreshSavedRows();
    rowLibraryFeedback.value = asSynced
      ? 'Synced row saved. Use Publish to push updates to subscribed templates.'
      : 'Row snapshot saved to your library.';
  } catch (error: any) {
    rowLibraryError.value =
      error?.response?.data?.message ||
      error?.response?.data?.error ||
      error?.message ||
      'Failed to save row.';
  } finally {
    rowLibraryBusy.value = false;
  }
}

function insertSavedRow(row: any) {
  clearRowLibraryMessages();
  const insertedRowId = designStore.insertRowFromSavedRow(row, resolveInsertAfterIndex());

  if (!insertedRowId) {
    rowLibraryError.value = 'Failed to insert this saved row.';
    return;
  }

  uiStore.selectRow(insertedRowId);
  rowLibraryFeedback.value = row?.is_synced
    ? 'Synced row inserted. Future publishes can update all subscribers.'
    : 'Saved row inserted.';
}

async function publishSavedRow(row: any, fromSelected: boolean) {
  clearRowLibraryMessages();

  if (!row?.is_synced) {
    rowLibraryError.value = 'Only synced rows can be published.';
    return;
  }

  if (!canUseSyncedBlocks.value) {
    rowLibraryError.value = 'Synced rows are not available on this plan.';
    return;
  }

  const payload: Record<string, any> = {};
  if (fromSelected) {
    if (!canPublishFromSelected(row) || !selectedRow.value) {
      rowLibraryError.value = 'Select a subscribed instance of this synced row first.';
      return;
    }

    payload.design = cloneRowDesign(selectedRow.value);
  }

  rowLibraryBusy.value = true;
  try {
    const { data } = await api.post(`/api/editor/saved-rows/${row.id}/publish`, payload);

    await workspaceStore.refreshSavedRows();

    if (fromSelected && selectedRow.value) {
      designStore.updateRowValues(selectedRow.value.id, {
        synced_row_id: data?.row?.id ?? row.id,
        synced_row_key: data?.row?.sync_key ?? row.sync_key,
        synced_row_version: data?.row?.sync_version ?? row.sync_version,
      });
    }

    const updatedTemplates = Number(data?.propagation?.updated_templates ?? 0);
    const updatedRows = Number(data?.propagation?.updated_rows ?? 0);
    rowLibraryFeedback.value = `Published synced row to ${updatedTemplates} template(s), updating ${updatedRows} row instance(s).`;
  } catch (error: any) {
    rowLibraryError.value =
      error?.response?.data?.message ||
      error?.response?.data?.error ||
      error?.message ||
      'Failed to publish synced row.';
  } finally {
    rowLibraryBusy.value = false;
  }
}

function formatDate(value: string): string {
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return value;
  }

  return date.toLocaleString();
}
</script>
