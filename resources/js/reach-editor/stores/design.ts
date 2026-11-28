import { defineStore } from 'pinia';
import { ref, computed } from 'vue';
import { nanoid } from 'nanoid';
import api from '../utils/api';
import { useWorkspaceStore } from './workspace';

export interface BlockValues {
  [key: string]: any;
}

export interface Block {
  id: string;
  type: string;
  values: BlockValues;
}

export interface Column {
  id: string;
  values: BlockValues;
  blocks: Block[];
}

export interface Row {
  id: string;
  cells: number[];
  columns: Column[];
  values: BlockValues;
}

export interface BodyValues {
  backgroundColor: string;
  contentWidth: string;
  fontFamily: string;
  linkColor: string;
  preheaderText: string;
  direction: string;
}

export interface Design {
  schemaVersion: string;
  body: {
    id: string;
    values: BodyValues;
    rows: Row[];
  };
}

const HISTORY_LIMIT = 50;

function deepClone<T>(value: T): T {
  return JSON.parse(JSON.stringify(value));
}

function distributedCells(count: number): number[] {
  if (count <= 1) return [12];

  const base = Math.floor(12 / count);
  const cells = Array.from({ length: count }, () => Math.max(base, 1));
  const total = cells.reduce((sum, value) => sum + value, 0);
  cells[cells.length - 1] += Math.max(0, 12 - total);

  return cells;
}

function normalizeResponsiveValues(values: BlockValues | undefined): BlockValues {
  const normalized: BlockValues = deepClone(values ?? {});

  if (normalized.mobile && typeof normalized.mobile === 'object' && !Array.isArray(normalized.mobile)) {
    normalized.mobile = deepClone(normalized.mobile);
  } else {
    normalized.mobile = {};
  }

  return normalized;
}

function normalizeColumns(columns: Column[]): Column[] {
  return columns.map((column) => ({
    ...column,
    values: normalizeResponsiveValues(column.values),
    blocks: column.blocks.map((block) => ({
      ...block,
      values: normalizeResponsiveValues(block.values),
    })),
  }));
}

function normalizeRows(rows: Row[]): Row[] {
  return rows.map((row) => ({
    ...row,
    values: normalizeResponsiveValues(row.values),
    columns: normalizeColumns(row.columns ?? []),
  }));
}

function normalizeDesignPayload(design: Design): Design {
  return {
    ...deepClone(design),
    body: {
      ...deepClone(design.body),
      values: deepClone(design.body?.values ?? {}),
      rows: normalizeRows(design.body?.rows ?? []),
    },
  };
}

function mergeResponsivePatch(target: BlockValues, patch: Partial<BlockValues>) {
  const next = deepClone(patch ?? {});

  if (Object.prototype.hasOwnProperty.call(next, 'mobile')) {
    if (next.mobile === null) {
      delete target.mobile;
      delete next.mobile;
    } else if (next.mobile && typeof next.mobile === 'object' && !Array.isArray(next.mobile)) {
      const currentMobile =
        target.mobile && typeof target.mobile === 'object' && !Array.isArray(target.mobile)
          ? target.mobile
          : {};

      next.mobile = {
        ...deepClone(currentMobile),
        ...deepClone(next.mobile),
      };

      if (Object.keys(next.mobile).length === 0) {
        delete target.mobile;
        delete next.mobile;
      }
    }
  }

  Object.assign(target, next);
}

export const useDesignStore = defineStore('design', () => {
  const design = ref<Design>({
    schemaVersion: '1.0',
    body: {
      id: 'body',
      values: {
        backgroundColor: '#f4f4f4',
        contentWidth: '600px',
        fontFamily: 'Arial, sans-serif',
        linkColor: '#3b82f6',
        preheaderText: '',
        direction: 'ltr',
      },
      rows: [],
    },
  });

  const templateId = ref<string | null>(null);
  const templateName = ref('Untitled Template');
  const templateSubject = ref('');
  const isDirty = ref(false);
  const isSaving = ref(false);
  const history = ref<Design[]>([]);
  const historyIndex = ref(-1);

  const canUndo = computed(() => historyIndex.value > 0);
  const canRedo = computed(() => historyIndex.value < history.value.length - 1);
  const rows = computed(() => design.value.body.rows);
  const bodyValues = computed(() => design.value.body.values);

  function snapshot() {
    // Trim future history if we're not at the end
    if (historyIndex.value < history.value.length - 1) {
      history.value.splice(historyIndex.value + 1);
    }
    history.value.push(deepClone(design.value));
    if (history.value.length > HISTORY_LIMIT) {
      history.value.shift();
    }
    historyIndex.value = history.value.length - 1;
    isDirty.value = true;
  }

  function undo() {
    if (!canUndo.value) return;
    historyIndex.value--;
    design.value = deepClone(history.value[historyIndex.value]);
  }

  function redo() {
    if (!canRedo.value) return;
    historyIndex.value++;
    design.value = deepClone(history.value[historyIndex.value]);
  }

  function loadDesign(d: Design) {
    design.value = normalizeDesignPayload(d);
    history.value = [deepClone(design.value)];
    historyIndex.value = 0;
    isDirty.value = false;
  }

  function newDesign() {
    loadDesign({
      schemaVersion: '1.0',
      body: {
        id: 'body',
        values: {
          backgroundColor: '#f4f4f4',
          contentWidth: '600px',
          fontFamily: 'Arial, sans-serif',
          linkColor: '#3b82f6',
          preheaderText: '',
          direction: 'ltr',
        },
        rows: [],
      },
    });
  }

  async function loadTemplate(id: string) {
    const { data } = await api.get(`/api/editor/templates/${id}`);
    templateId.value = id;
    templateName.value = data.name;
    if (typeof data.subject === 'string') templateSubject.value = data.subject;
    if (data.design) loadDesign(data.design);
    else newDesign();
  }

  async function save() {
    const workspaceStore = useWorkspaceStore();
    if (!workspaceStore.canSaveEditorContent) {
      throw new Error('Save mode is disabled for this workspace.');
    }

    isSaving.value = true;
    try {
      const payload = { design: design.value, name: templateName.value, subject: templateSubject.value };
      if (templateId.value) {
        await api.put(`/api/editor/templates/${templateId.value}`, payload);
      } else {
        const { data } = await api.post('/api/editor/templates', payload);
        templateId.value = data.id;
        isDirty.value = false;
        // First save from the create page: move to the canonical edit URL.
        if (typeof data.edit_url === 'string' && data.edit_url) {
          window.location.assign(data.edit_url);
        }
      }
      isDirty.value = false;
    } finally {
      isSaving.value = false;
    }
  }

  async function importHtml(html: string, name?: string, sourceUrl?: string): Promise<void> {
    const { data } = await api.post('/api/editor/templates/import-html', {
      html,
      name,
      source_url: sourceUrl,
    });

    if (data?.design) {
      loadDesign(data.design);
      isDirty.value = true;
    }

    if (typeof data?.name === 'string' && data.name.trim() !== '') {
      templateName.value = data.name;
    }
  }

  async function exportHtml(): Promise<string> {
    const workspaceStore = useWorkspaceStore();

    // Without a persisted template (embedded/campaign mode), render the
    // current design statelessly instead.
    if (!templateId.value) {
      const { data } = await api.post('/api/editor/render', { design: design.value });
      return data.html as string;
    }

    // Export is generated server-side from the persisted template design,
    // so we must save pending editor changes first.
    if (workspaceStore.canSaveEditorContent && isDirty.value) {
      await save();
    }

    const { data } = await api.post(`/api/editor/templates/${templateId.value}/export-html`);
    return data.html as string;
  }

  // Row operations
  function addRow(insertAfterIndex = -1) {
    const row: Row = {
      id: nanoid(8),
      cells: [12],
      columns: [{
        id: nanoid(8),
        values: { backgroundColor: '', padding: '0px', verticalAlign: 'top', mobile: {} },
        blocks: [],
      }],
      values: {
        backgroundColor: '',
        backgroundImage: null,
        padding: '10px',
        mobile: {},
        fullWidth: false,
        noStackOnMobile: false,
        reverseStack: false,
        displayCondition: null,
        deletable: true,
        draggable: true,
        duplicatable: true,
        locked: false,
      },
    };
    snapshot();
    if (insertAfterIndex >= 0) {
      design.value.body.rows.splice(insertAfterIndex + 1, 0, row);
    } else {
      design.value.body.rows.push(row);
    }
    return row.id;
  }

  function insertRowFromSavedRow(savedRow: any, insertAfterIndex = -1): string | null {
    if (!savedRow || typeof savedRow !== 'object' || !savedRow.design) {
      return null;
    }

    const incomingRow = deepClone(savedRow.design) as Partial<Row>;
    if (!Array.isArray(incomingRow.columns) || incomingRow.columns.length === 0) {
      return null;
    }

    const row: Row = {
      id: nanoid(8),
      cells: Array.isArray(incomingRow.cells) && incomingRow.cells.length === incomingRow.columns.length
        ? incomingRow.cells.map((value) => Number(value) || 12)
        : distributedCells(incomingRow.columns.length),
      values: normalizeResponsiveValues(incomingRow.values),
      columns: incomingRow.columns.map((column) => ({
        id: nanoid(8),
        values: normalizeResponsiveValues(column.values),
        blocks: Array.isArray(column.blocks)
          ? column.blocks.map((block) => ({
            id: nanoid(8),
            type: block.type || 'text',
            values: normalizeResponsiveValues(block.values),
          }))
          : [],
      })),
    };

    if (savedRow.is_synced && typeof savedRow.sync_key === 'string' && savedRow.sync_key.trim() !== '') {
      row.values.synced_row_id = savedRow.id;
      row.values.synced_row_key = savedRow.sync_key;
      row.values.synced_row_version = Number(savedRow.sync_version) || 1;
    } else {
      delete row.values.synced_row_id;
      delete row.values.synced_row_key;
      delete row.values.synced_row_version;
    }

    snapshot();
    if (insertAfterIndex >= 0) {
      design.value.body.rows.splice(insertAfterIndex + 1, 0, row);
    } else {
      design.value.body.rows.push(row);
    }

    return row.id;
  }

  function deleteRow(rowId: string) {
    snapshot();
    design.value.body.rows = design.value.body.rows.filter(r => r.id !== rowId);
  }

  function duplicateRow(rowId: string) {
    const idx = design.value.body.rows.findIndex(r => r.id === rowId);
    if (idx === -1) return;
    snapshot();
    const clone = deepClone(design.value.body.rows[idx]);
    clone.id = nanoid(8);
    clone.columns.forEach((c: Column) => {
      c.id = nanoid(8);
      c.blocks.forEach((b: Block) => { b.id = nanoid(8); });
    });
    design.value.body.rows.splice(idx + 1, 0, clone);
  }

  function updateRowValues(rowId: string, values: Partial<BlockValues>) {
    snapshot();
    const row = design.value.body.rows.find(r => r.id === rowId);
    if (row) mergeResponsivePatch(row.values, values);
  }

  // Block operations
  function normalizeBlockDefaults(blockType: string, defaults: BlockValues): BlockValues {
    const normalized: BlockValues = deepClone(defaults ?? {});

    if (blockType === 'timer') {
      if (!normalized.deadline) {
        normalized.deadline = new Date(Date.now() + 7 * 24 * 60 * 60 * 1000).toISOString();
      }

      if (!normalized.timezone) {
        normalized.timezone = 'UTC';
      }

      if (!Array.isArray(normalized.labels) || normalized.labels.length < 4) {
        normalized.labels = ['Days', 'Hours', 'Mins', 'Secs'];
      }

      if (!normalized.align) {
        normalized.align = 'center';
      }
    }

    return normalized;
  }

  function addBlock(rowId: string, colId: string, blockType: string, defaults: BlockValues, insertAfterIndex = -1) {
    const row = design.value.body.rows.find(r => r.id === rowId);
    const col = row?.columns.find(c => c.id === colId);
    if (!col) return;
    const block: Block = {
      id: nanoid(8),
      type: blockType,
      values: {
        ...normalizeBlockDefaults(blockType, defaults),
        mobile: normalizeResponsiveValues(defaults).mobile,
      },
    };
    snapshot();
    if (insertAfterIndex >= 0) {
      col.blocks.splice(insertAfterIndex + 1, 0, block);
    } else {
      col.blocks.push(block);
    }
    return block.id;
  }

  function deleteBlock(rowId: string, colId: string, blockId: string) {
    const row = design.value.body.rows.find(r => r.id === rowId);
    const col = row?.columns.find(c => c.id === colId);
    if (!col) return;
    snapshot();
    col.blocks = col.blocks.filter(b => b.id !== blockId);
  }

  /** Move an existing block — reorder within column or across columns/rows. */
  function moveBlock(
    sourceRowId: string, sourceColId: string, sourceBlockId: string,
    targetRowId: string, targetColId: string, targetIndex: number,
  ) {
    const sourceRow = design.value.body.rows.find(r => r.id === sourceRowId);
    const sourceCol = sourceRow?.columns.find(c => c.id === sourceColId);
    const blockIdx = sourceCol?.blocks.findIndex(b => b.id === sourceBlockId) ?? -1;
    if (!sourceCol || blockIdx === -1) return;

    const targetRow = design.value.body.rows.find(r => r.id === targetRowId);
    const targetCol = targetRow?.columns.find(c => c.id === targetColId);
    if (!targetCol) return;

    const isSameCol = sourceColId === targetColId;
    if (isSameCol && (targetIndex === blockIdx || targetIndex === blockIdx + 1)) return;

    snapshot();
    const block = deepClone(sourceCol.blocks[blockIdx]);
    sourceCol.blocks.splice(blockIdx, 1);

    let insertAt = targetIndex < 0 ? targetCol.blocks.length : targetIndex;
    if (isSameCol && blockIdx < insertAt) insertAt--;
    targetCol.blocks.splice(insertAt, 0, block);
  }

  /** Move a row to a new position. insertAfterIndex = -1 to move to top. */
  function moveRow(rowId: string, insertAfterIndex: number) {
    const currentIdx = design.value.body.rows.findIndex(r => r.id === rowId);
    if (currentIdx === -1) return;
    if (insertAfterIndex === currentIdx || insertAfterIndex === currentIdx - 1) return;

    snapshot();
    const [row] = design.value.body.rows.splice(currentIdx, 1);
    let target = insertAfterIndex;
    if (currentIdx < target) target--;
    design.value.body.rows.splice(target + 1, 0, row);
  }

  function updateBlockValues(rowId: string, colId: string, blockId: string, values: Partial<BlockValues>) {
    const row = design.value.body.rows.find(r => r.id === rowId);
    const col = row?.columns.find(c => c.id === colId);
    const block = col?.blocks.find(b => b.id === blockId);
    if (block) {
      snapshot();
      mergeResponsivePatch(block.values, values);
    }
  }

  function updateBodyValues(values: Partial<BodyValues>) {
    snapshot();
    Object.assign(design.value.body.values, values);
  }

  // Column resizing
  function resizeColumns(rowId: string, cells: number[]) {
    const row = design.value.body.rows.find(r => r.id === rowId);
    if (!row) return;
    snapshot();
    row.cells = cells;
  }

  // Serialise
  function getDesignJson(): Design {
    return deepClone(design.value);
  }

  // ─── Plain-text extraction ────────────────────────────────────────────────

  function stripTags(html: string): string {
    return html
      .replace(/<br\s*\/?>/gi, '\n')
      .replace(/<\/p>/gi, '\n')
      .replace(/<[^>]+>/g, '')
      .replace(/&nbsp;/g, ' ')
      .replace(/&amp;/g, '&')
      .replace(/&lt;/g, '<')
      .replace(/&gt;/g, '>')
      .replace(/&quot;/g, '"')
      .replace(/&#39;/g, "'")
      .trim();
  }

  /** Walk every block and collect readable text. */
  function extractPlainText(): string {
    const parts: string[] = [];

    for (const row of design.value.body.rows) {
      const rowParts: string[] = [];
      for (const col of row.columns) {
        for (const block of col.blocks) {
          let text = '';
          switch (block.type) {
            case 'text':
              text = stripTags(block.values.text || block.values.html || '');
              break;
            case 'heading':
              text = stripTags(block.values.text || '');
              break;
            case 'button':
              text = stripTags(block.values.label || block.values.text || '');
              if (text) text = `[Button: ${text}]`;
              break;
            case 'menu': {
              const links: any[] = block.values.links || [];
              text = links.map((l: any) => l.label || '').filter(Boolean).join(' | ');
              break;
            }
            case 'list': {
              const items: string[] = block.values.items || [];
              const isOrdered = block.values.listType === 'ordered';
              text = items
                .map((item: string, i: number) =>
                  `${isOrdered ? `${i + 1}.` : '•'} ${stripTags(item)}`,
                )
                .join('\n');
              break;
            }
            case 'html':
              text = stripTags(block.values.html || '');
              break;
          }
          if (text) rowParts.push(text);
        }
      }
      if (rowParts.length) parts.push(rowParts.join('\n'));
    }

    return parts.join('\n\n');
  }

  /**
   * Map edited plain-text paragraphs back onto text/heading blocks in order.
   * Paragraphs are separated by blank lines. Extra text creates a new text
   * block at the end of the last column of the last row.
   */
  function applyPlainText(text: string): void {
    const paragraphs = text
      .split(/\n{2,}/)
      .map(p => p.trim())
      .filter(Boolean);

    if (!paragraphs.length) return;

    const textTypes = new Set(['text', 'heading']);
    let pIdx = 0;

    snapshot();

    // First pass: update existing text/heading blocks in order
    outer:
    for (const row of design.value.body.rows) {
      for (const col of row.columns) {
        for (const block of col.blocks) {
          if (!textTypes.has(block.type)) continue;
          if (pIdx >= paragraphs.length) break outer;
          const para = paragraphs[pIdx++];
          // Convert plain-text line breaks to <br> inside a <p>
          const html = para
            .split('\n')
            .map(line => `<p>${line || '&nbsp;'}</p>`)
            .join('');
          block.values.text = html;
        }
      }
    }

    // Second pass: append remaining paragraphs as new text blocks in the last column
    if (pIdx < paragraphs.length) {
      const lastRow = design.value.body.rows[design.value.body.rows.length - 1];
      const lastCol = lastRow?.columns[lastRow.columns.length - 1];
      if (lastCol) {
        while (pIdx < paragraphs.length) {
          const para = paragraphs[pIdx++];
          const html = para.split('\n').map(l => `<p>${l || '&nbsp;'}</p>`).join('');
          lastCol.blocks.push({
            id: nanoid(8),
            type: 'text',
            values: { text: html, containerPadding: '10px', mobile: {} },
          });
        }
      }
    }

    isDirty.value = true;
  }

  return {
    design, templateId, templateName, templateSubject, isDirty, isSaving,
    canUndo, canRedo, rows, bodyValues,
    snapshot, undo, redo,
    loadDesign, loadTemplate, newDesign, save, importHtml, exportHtml,
    addRow, insertRowFromSavedRow, deleteRow, duplicateRow, updateRowValues,
    addBlock, deleteBlock, moveBlock, updateBlockValues,
    moveRow, updateBodyValues, resizeColumns, getDesignJson,
    extractPlainText, applyPlainText,
  };
});
