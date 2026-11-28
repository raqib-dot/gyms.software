<template>
  <div class="mc-code-panel">
    <!-- Panel header -->
    <div class="mc-code-header">
      <div class="mc-code-header-left">
        <div class="mc-code-mode-badge">
          <span v-html="modeIcon" class="mc-code-mode-icon" />
          <span>{{ modeLabel }}</span>
        </div>
        <span class="mc-code-description">{{ modeDescription }}</span>
      </div>

      <div class="mc-code-header-actions">
        <transition name="mc-fade">
          <span v-if="statusMessage" class="mc-code-status" :class="statusClass">
            {{ statusMessage }}
          </span>
        </transition>
        <button class="mc-btn mc-btn-ghost mc-btn-sm" :disabled="loading" @click="refresh()">
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="23 4 23 10 17 10"/>
            <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
          </svg>
          Refresh
        </button>
        <button
          v-if="viewMode !== 'audit'"
          class="mc-btn mc-btn-ghost mc-btn-sm"
          :disabled="!content.trim() || copying"
          @click="copyContent()"
        >
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <rect x="9" y="9" width="13" height="13" rx="2"/>
            <path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/>
          </svg>
          {{ copying ? 'Copied!' : 'Copy' }}
        </button>
        <button
          v-if="viewMode !== 'audit' && canSaveEditorContent"
          class="mc-btn mc-btn-primary mc-btn-sm"
          :disabled="loading || applying || !content.trim()"
          @click="applyChanges()"
        >
          <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <polyline points="20 6 9 17 4 12"/>
          </svg>
          {{ applying ? 'Applying…' : 'Apply & Save' }}
        </button>
      </div>
    </div>

    <!-- Loading state -->
    <div v-if="loading" class="mc-code-loading">
      <div class="mc-code-loading-inner">
        <svg class="mc-spin" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
          <path d="M12 2v4M12 18v4M4.93 4.93l2.83 2.83M16.24 16.24l2.83 2.83M2 12h4M18 12h4M4.93 19.07l2.83-2.83M16.24 7.76l2.83-2.83"/>
        </svg>
        <span>{{ loadingMessage }}</span>
      </div>
    </div>

    <!-- Error banner -->
    <div v-if="errorMessage && !loading" class="mc-code-error-banner">
      <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
        <circle cx="12" cy="12" r="10"/>
        <line x1="15" y1="9" x2="9" y2="15"/>
        <line x1="9" y1="9" x2="15" y2="15"/>
      </svg>
      {{ errorMessage }}
    </div>

    <!-- Editor area -->
    <div v-if="viewMode !== 'audit'" class="mc-code-editor-wrap" v-show="!loading">
      <!-- Line numbers gutter -->
      <div class="mc-code-gutter" aria-hidden="true">
        <div
          v-for="n in lineCount"
          :key="n"
          class="mc-code-line-num"
        >{{ n }}</div>
      </div>

      <textarea
        ref="editorRef"
        class="mc-code-editor"
        v-model="content"
        :placeholder="placeholder"
        spellcheck="false"
        autocorrect="off"
        autocapitalize="off"
        @scroll="syncGutterScroll"
        @input="onEditorInput"
        @keydown.tab.prevent="onTab"
      />
    </div>

    <div v-else-if="!loading" class="mc-audit-panel">
      <div class="mc-audit-summary">
        <div class="mc-audit-pill mc-audit-pill--blocking">
          Blocking: {{ auditSummary.blocking }}
        </div>
        <div class="mc-audit-pill mc-audit-pill--warning">
          Warning: {{ auditSummary.warning }}
        </div>
        <div class="mc-audit-pill mc-audit-pill--info">
          Info: {{ auditSummary.info }}
        </div>
        <div class="mc-audit-pill">
          Total: {{ auditSummary.total }}
        </div>
      </div>

      <div v-if="auditIssues.length === 0" class="mc-audit-empty">
        No issues found. This template passed the current audit checks.
      </div>

      <div v-else class="mc-audit-list">
        <div
          v-for="(issue, index) in auditIssues"
          :key="`${issue.code}-${issue.path}-${index}`"
          class="mc-audit-item"
          :class="`mc-audit-item--${issue.severity}`"
        >
          <div class="mc-audit-item-top">
            <span class="mc-audit-severity">{{ issue.severity }}</span>
            <code class="mc-audit-code">{{ issue.code }}</code>
          </div>
          <div class="mc-audit-message">{{ issue.message }}</div>
          <div class="mc-audit-path">{{ issue.path }}</div>
        </div>
      </div>
    </div>

    <!-- Footer bar -->
    <div class="mc-code-footer" v-if="viewMode !== 'audit'">
      <span class="mc-code-footer-stat">{{ lineCount }} lines</span>
      <span class="mc-code-footer-stat">{{ charCount }} characters</span>
      <span v-if="viewMode === 'json'" class="mc-code-footer-stat">
        {{ jsonValid ? 'Valid JSON' : 'Invalid JSON' }}
      </span>
      <span v-if="viewMode === 'text'" class="mc-code-footer-hint">
        Paragraphs are separated by blank lines. Each maps to a text/heading block in order.
      </span>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, computed, watch, onMounted, nextTick } from 'vue';
import { useDesignStore } from '../../stores/design';
import { useUiStore } from '../../stores/ui';
import { useWorkspaceStore } from '../../stores/workspace';
import api from '../../utils/api';

const designStore = useDesignStore();
const uiStore = useUiStore();
const workspaceStore = useWorkspaceStore();
const canSaveEditorContent = computed(() => workspaceStore.canSaveEditorContent);

const viewMode = computed(() => uiStore.viewMode);

const content = ref('');
const loading = ref(false);
const applying = ref(false);
const copying = ref(false);
const errorMessage = ref('');
const statusMessage = ref('');
const statusClass = ref('');
const editorRef = ref<HTMLTextAreaElement | null>(null);
const gutterRef = ref<HTMLElement | null>(null);
const auditIssues = ref<Array<{ code: string; severity: 'blocking' | 'warning' | 'info'; message: string; path: string }>>([]);
const auditSummary = ref({ total: 0, blocking: 0, warning: 0, info: 0 });

// ─── Mode metadata ────────────────────────────────────────────────────────────

const MODE_META = {
  json: {
    label: 'JSON',
    description: 'Edit the raw design JSON. Changes are validated before applying.',
    placeholder: '{\n  "schemaVersion": "1.0",\n  ...\n}',
    icon: `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>`,
    loadingMessage: 'Loading design JSON…',
  },
  html: {
    label: 'HTML',
    description: 'View and edit the rendered email HTML. Applying replaces the canvas with imported HTML.',
    placeholder: '<!DOCTYPE html>\n<html>…</html>',
    icon: `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>`,
    loadingMessage: 'Rendering email HTML…',
  },
  text: {
    label: 'Plain Text',
    description: 'Edit the text content of your email. Each paragraph maps to a text/heading block in order.',
    placeholder: 'Your email text will appear here…',
    icon: `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="17" y1="10" x2="3" y2="10"/><line x1="21" y1="6" x2="3" y2="6"/><line x1="21" y1="14" x2="3" y2="14"/><line x1="17" y1="18" x2="3" y2="18"/></svg>`,
    loadingMessage: 'Extracting text…',
  },
  audit: {
    label: 'Audit',
    description: 'Run validation checks for subject/preheader, image alt text, and link integrity.',
    placeholder: '',
    icon: `<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>`,
    loadingMessage: 'Running audit checks…',
  },
} as const;

const modeLabel      = computed(() => MODE_META[viewMode.value as keyof typeof MODE_META]?.label ?? '');
const modeDescription = computed(() => MODE_META[viewMode.value as keyof typeof MODE_META]?.description ?? '');
const modeIcon       = computed(() => MODE_META[viewMode.value as keyof typeof MODE_META]?.icon ?? '');
const placeholder    = computed(() => MODE_META[viewMode.value as keyof typeof MODE_META]?.placeholder ?? '');
const loadingMessage = computed(() => MODE_META[viewMode.value as keyof typeof MODE_META]?.loadingMessage ?? 'Loading…');

// ─── Content stats ────────────────────────────────────────────────────────────

const lines = computed(() => content.value.split('\n'));
const lineCount = computed(() => Math.max(lines.value.length, 1));
const charCount = computed(() => content.value.length);

const jsonValid = computed(() => {
  if (viewMode.value !== 'json') return true;
  try { JSON.parse(content.value); return true; } catch { return false; }
});

// ─── Load content when mode activates ────────────────────────────────────────

onMounted(() => loadForMode());
watch(viewMode, () => loadForMode());

async function loadForMode() {
  errorMessage.value = '';
  statusMessage.value = '';
  auditIssues.value = [];
  auditSummary.value = { total: 0, blocking: 0, warning: 0, info: 0 };

  if (viewMode.value === 'json') {
    content.value = JSON.stringify(designStore.getDesignJson(), null, 2);
    return;
  }

  if (viewMode.value === 'text') {
    content.value = designStore.extractPlainText();
    return;
  }

  if (viewMode.value === 'html') {
    loading.value = true;
    try {
      content.value = await designStore.exportHtml();
    } catch (err: any) {
      errorMessage.value = err?.response?.data?.error || err?.message || 'Failed to render HTML.';
      content.value = '';
    } finally {
      loading.value = false;
    }
    return;
  }

  if (viewMode.value === 'audit') {
    await runAudit();
  }
}

// ─── Refresh ─────────────────────────────────────────────────────────────────

async function refresh() {
  errorMessage.value = '';
  clearStatus();

  if (viewMode.value === 'json') {
    content.value = JSON.stringify(designStore.getDesignJson(), null, 2);
    showStatus('Refreshed from current design.', 'ok');
    return;
  }

  if (viewMode.value === 'text') {
    content.value = designStore.extractPlainText();
    showStatus('Refreshed from current design.', 'ok');
    return;
  }

  if (viewMode.value === 'html') {
    loading.value = true;
    try {
      content.value = await designStore.exportHtml();
      showStatus('HTML re-rendered.', 'ok');
    } catch (err: any) {
      errorMessage.value = err?.response?.data?.error || err?.message || 'Failed to render HTML.';
    } finally {
      loading.value = false;
    }
    return;
  }

  if (viewMode.value === 'audit') {
    await runAudit();
    showStatus('Audit refreshed.', 'ok');
  }
}

// ─── Apply & Save ─────────────────────────────────────────────────────────────

async function applyChanges() {
  if (viewMode.value === 'audit') {
    return;
  }

  if (!canSaveEditorContent.value) {
    errorMessage.value = 'Save mode is disabled for this workspace.';
    return;
  }

  errorMessage.value = '';
  clearStatus();
  applying.value = true;

  try {
    if (viewMode.value === 'json') {
      let parsed: any;
      try {
        parsed = JSON.parse(content.value);
      } catch {
        errorMessage.value = 'Invalid JSON — fix syntax errors before applying.';
        return;
      }
      if (!parsed?.body?.rows) {
        errorMessage.value = 'JSON must contain a valid design object with body.rows.';
        return;
      }
      designStore.loadDesign(parsed);
      await designStore.save();
      showStatus('Design updated from JSON and saved.', 'ok');
    }

    else if (viewMode.value === 'html') {
      const html = content.value.trim();
      if (!html) {
        errorMessage.value = 'HTML content is empty.';
        return;
      }
      const sourceUrl = document.referrer || undefined;
      await designStore.importHtml(html, undefined, sourceUrl);
      await designStore.save();
      showStatus('HTML imported and design saved.', 'ok');
      // Reload HTML view with the newly rendered output
      await loadForMode();
    }

    else if (viewMode.value === 'text') {
      designStore.applyPlainText(content.value);
      await designStore.save();
      showStatus('Text applied to blocks and saved.', 'ok');
    }
  } catch (err: any) {
    errorMessage.value =
      err?.response?.data?.message ||
      err?.response?.data?.error ||
      err?.message ||
      'Failed to apply changes.';
  } finally {
    applying.value = false;
  }
}

async function runAudit() {
  if (!workspaceStore.hasCapability('audit_tab')) {
    errorMessage.value = 'Audit is not available on the current plan.';
    return;
  }

  loading.value = true;
  try {
    const { data } = await api.post('/api/editor/audit', {
      design: designStore.getDesignJson(),
      subject: designStore.templateName?.trim() || '',
    });

    auditIssues.value = Array.isArray(data?.issues) ? data.issues : [];

    const summary = data?.summary ?? {};
    auditSummary.value = {
      total: Number(summary.total ?? auditIssues.value.length),
      blocking: Number(summary.blocking ?? 0),
      warning: Number(summary.warning ?? 0),
      info: Number(summary.info ?? 0),
    };
  } catch (err: any) {
    errorMessage.value =
      err?.response?.data?.message ||
      err?.response?.data?.error ||
      err?.message ||
      'Failed to run audit checks.';
  } finally {
    loading.value = false;
  }
}

// ─── Copy ─────────────────────────────────────────────────────────────────────

async function copyContent() {
  if (!content.value.trim()) return;
  await navigator.clipboard.writeText(content.value);
  copying.value = true;
  setTimeout(() => { copying.value = false; }, 2000);
}

// ─── Editor helpers ───────────────────────────────────────────────────────────

function onEditorInput() {
  // Clear stale status when user edits
  if (statusMessage.value) clearStatus();
}

function onTab(e: KeyboardEvent) {
  const el = e.target as HTMLTextAreaElement;
  const start = el.selectionStart;
  const end = el.selectionEnd;
  content.value = content.value.substring(0, start) + '  ' + content.value.substring(end);
  nextTick(() => {
    el.selectionStart = el.selectionEnd = start + 2;
  });
}

function syncGutterScroll(e: Event) {
  const textarea = e.target as HTMLTextAreaElement;
  const gutter = textarea.previousElementSibling as HTMLElement | null;
  if (gutter) gutter.scrollTop = textarea.scrollTop;
}

// ─── Status helpers ───────────────────────────────────────────────────────────

let statusTimer: ReturnType<typeof setTimeout> | null = null;

function showStatus(msg: string, type: 'ok' | 'error') {
  statusMessage.value = msg;
  statusClass.value = type === 'ok' ? 'mc-code-status--ok' : 'mc-code-status--error';
  if (statusTimer) clearTimeout(statusTimer);
  statusTimer = setTimeout(clearStatus, 4000);
}

function clearStatus() {
  statusMessage.value = '';
  statusClass.value = '';
}
</script>

<style scoped>
/* ─── Panel layout ──────────────────────────────────────── */
.mc-code-panel {
  flex: 1;
  display: flex;
  flex-direction: column;
  overflow: hidden;
  background: #0f1117;
  color: #e2e8f0;
  font-family: var(--mc-font-mono);
  font-size: 13px;
  line-height: 1.6;
  border-radius: var(--mc-radius-xl);
  border: 1px solid rgba(255,255,255,0.06);
  box-shadow: var(--mc-shadow-soft);
  margin: 12px;
  margin-left: 0;
}

/* ─── Header ────────────────────────────────────────────── */
.mc-code-header {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 16px;
  background: rgba(255,255,255,0.04);
  border-bottom: 1px solid rgba(255,255,255,0.07);
  flex-shrink: 0;
}

.mc-code-header-left {
  display: flex;
  align-items: center;
  gap: 12px;
  flex: 1;
  min-width: 0;
}

.mc-code-mode-badge {
  display: flex;
  align-items: center;
  gap: 6px;
  background: rgba(255,255,255,0.08);
  border: 1px solid rgba(255,255,255,0.1);
  padding: 4px 10px;
  border-radius: var(--mc-radius-pill);
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #94a3b8;
  flex-shrink: 0;
}

.mc-code-mode-icon {
  display: flex;
  align-items: center;
  opacity: 0.7;
}

.mc-code-description {
  font-family: var(--mc-font-body);
  font-size: 12px;
  color: rgba(148, 163, 184, 0.7);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.mc-code-header-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.mc-code-status {
  font-family: var(--mc-font-body);
  font-size: 12px;
  font-weight: 500;
  padding: 3px 10px;
  border-radius: var(--mc-radius-pill);
}
.mc-code-status--ok    { background: rgba(34,197,94,0.15); color: #4ade80; }
.mc-code-status--error { background: rgba(239,68,68,0.15);  color: #f87171; }

/* ─── Error banner ──────────────────────────────────────── */
.mc-code-error-banner {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 10px 16px;
  background: rgba(239,68,68,0.12);
  border-bottom: 1px solid rgba(239,68,68,0.2);
  color: #f87171;
  font-family: var(--mc-font-body);
  font-size: 13px;
  flex-shrink: 0;
}

/* ─── Loading ───────────────────────────────────────────── */
.mc-code-loading {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
}
.mc-code-loading-inner {
  display: flex;
  align-items: center;
  gap: 10px;
  color: #64748b;
  font-family: var(--mc-font-body);
}
@keyframes mc-spin {
  to { transform: rotate(360deg); }
}
.mc-spin {
  animation: mc-spin 0.8s linear infinite;
}

/* ─── Editor area ───────────────────────────────────────── */
.mc-code-editor-wrap {
  flex: 1;
  display: flex;
  overflow: hidden;
  position: relative;
}

.mc-code-gutter {
  flex-shrink: 0;
  width: 48px;
  padding: 16px 0;
  background: rgba(0,0,0,0.2);
  border-right: 1px solid rgba(255,255,255,0.05);
  overflow: hidden;
  user-select: none;
  pointer-events: none;
}
.mc-code-line-num {
  display: block;
  text-align: right;
  padding-right: 12px;
  color: rgba(100, 116, 139, 0.5);
  font-size: 12px;
  line-height: 1.6;
  height: calc(13px * 1.6); /* matches font-size × line-height */
}

.mc-code-editor {
  flex: 1;
  background: transparent;
  color: #e2e8f0;
  border: none;
  outline: none;
  resize: none;
  padding: 16px;
  font-family: var(--mc-font-mono);
  font-size: 13px;
  line-height: 1.6;
  tab-size: 2;
  white-space: pre;
  overflow-wrap: normal;
  overflow-x: auto;
  overflow-y: auto;
  caret-color: #60a5fa;
}
.mc-code-editor::placeholder {
  color: rgba(100, 116, 139, 0.4);
}
.mc-code-editor::-webkit-scrollbar {
  width: 6px;
  height: 6px;
}
.mc-code-editor::-webkit-scrollbar-track {
  background: transparent;
}
.mc-code-editor::-webkit-scrollbar-thumb {
  background: rgba(255,255,255,0.1);
  border-radius: 3px;
}

/* Audit view */
.mc-audit-panel {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 16px;
  overflow: auto;
}

.mc-audit-summary {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.mc-audit-pill {
  border: 1px solid rgba(255, 255, 255, 0.12);
  border-radius: var(--mc-radius-pill);
  background: rgba(255, 255, 255, 0.04);
  color: #cbd5e1;
  font-family: var(--mc-font-body);
  font-size: 12px;
  font-weight: 600;
  padding: 5px 10px;
}

.mc-audit-pill--blocking {
  color: #fca5a5;
  border-color: rgba(239, 68, 68, 0.4);
  background: rgba(127, 29, 29, 0.24);
}

.mc-audit-pill--warning {
  color: #fcd34d;
  border-color: rgba(245, 158, 11, 0.45);
  background: rgba(120, 53, 15, 0.25);
}

.mc-audit-pill--info {
  color: #93c5fd;
  border-color: rgba(59, 130, 246, 0.45);
  background: rgba(30, 58, 138, 0.28);
}

.mc-audit-empty {
  border: 1px dashed rgba(74, 222, 128, 0.35);
  background: rgba(20, 83, 45, 0.18);
  border-radius: var(--mc-radius-lg);
  color: #86efac;
  font-family: var(--mc-font-body);
  font-size: 13px;
  padding: 14px;
}

.mc-audit-list {
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.mc-audit-item {
  border: 1px solid rgba(255, 255, 255, 0.1);
  border-left-width: 4px;
  border-radius: var(--mc-radius-lg);
  background: rgba(255, 255, 255, 0.03);
  padding: 10px 12px;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.mc-audit-item--blocking {
  border-left-color: #ef4444;
}

.mc-audit-item--warning {
  border-left-color: #f59e0b;
}

.mc-audit-item--info {
  border-left-color: #3b82f6;
}

.mc-audit-item-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
}

.mc-audit-severity {
  font-family: var(--mc-font-body);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.04em;
  text-transform: uppercase;
  color: #cbd5e1;
}

.mc-audit-code {
  background: rgba(15, 23, 42, 0.9);
  border: 1px solid rgba(148, 163, 184, 0.25);
  color: #cbd5e1;
  border-radius: 999px;
  padding: 2px 8px;
  font-size: 11px;
}

.mc-audit-message {
  font-family: var(--mc-font-body);
  color: #e2e8f0;
  font-size: 13px;
}

.mc-audit-path {
  font-size: 11px;
  color: #94a3b8;
  font-family: var(--mc-font-mono);
  overflow-wrap: anywhere;
}
/* ─── Footer ────────────────────────────────────────────── */
.mc-code-footer {
  display: flex;
  align-items: center;
  gap: 16px;
  padding: 6px 16px;
  background: rgba(0,0,0,0.25);
  border-top: 1px solid rgba(255,255,255,0.05);
  flex-shrink: 0;
}
.mc-code-footer-stat {
  font-size: 11px;
  color: rgba(100, 116, 139, 0.6);
}
.mc-code-footer-hint {
  font-family: var(--mc-font-body);
  font-size: 11px;
  color: rgba(100, 116, 139, 0.5);
  margin-left: auto;
  text-align: right;
}

/* ─── Fade transition ───────────────────────────────────── */
.mc-fade-enter-active,
.mc-fade-leave-active { transition: opacity 0.2s; }
.mc-fade-enter-from,
.mc-fade-leave-to    { opacity: 0; }

/* ─── Button overrides for dark bg ─────────────────────── */
.mc-code-panel .mc-btn-ghost {
  color: #94a3b8;
  border-color: rgba(255,255,255,0.12);
  background: rgba(255,255,255,0.04);
}
.mc-code-panel .mc-btn-ghost:hover:not(:disabled) {
  background: rgba(255,255,255,0.09);
  color: #e2e8f0;
}
.mc-code-panel .mc-btn-ghost:disabled {
  opacity: 0.35;
}
</style>
