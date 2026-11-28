<template>
  <header class="mc-topbar">
    <div class="mc-topbar-brand">
      <img class="mc-topbar-logo" :src="logoSrc" alt="Email editor" />
    </div>

    <input
      v-if="!isEmbedded"
      class="mc-input mc-topbar-title"
      :value="designStore.templateName"
      placeholder="Template name"
      @input="onNameInput"
    />

    <input
      v-if="!isEmbedded"
      class="mc-input mc-topbar-title mc-topbar-subject"
      :value="designStore.templateSubject"
      placeholder="Email subject"
      @input="onSubjectInput"
    />

    <div class="mc-view-tabs">
      <button
        v-for="tab in viewTabs"
        :key="tab.mode"
        class="mc-view-tab"
        :class="{ 'mc-view-tab--active': uiStore.viewMode === tab.mode }"
        type="button"
        @click="uiStore.setViewMode(tab.mode)"
      >
        <span class="mc-view-tab-icon" v-html="tab.icon" />
        {{ tab.label }}
      </button>
    </div>

    <div class="mc-topbar-spacer" />

    <button class="mc-btn mc-btn-ghost" :disabled="!designStore.canUndo" @click="designStore.undo()">Undo</button>
    <button class="mc-btn mc-btn-ghost" :disabled="!designStore.canRedo" @click="designStore.redo()">Redo</button>
    <button
      v-if="uiStore.viewMode === 'design'"
      class="mc-btn mc-btn-ghost"
      @click="cyclePreviewDevice()"
    >
      Device: {{ previewDeviceLabel }}
    </button>
    <button
      v-if="uiStore.viewMode === 'design' && canUseDarkPreview"
      class="mc-btn mc-btn-ghost"
      @click="uiStore.togglePreviewMode()"
    >
      Preview: {{ uiStore.previewMode === 'dark' ? 'Dark' : 'Light' }}
    </button>
    <button class="mc-btn mc-btn-ghost" :disabled="isFileImporting" @click="triggerHtmlImport()">
      {{ isFileImporting ? 'Importing...' : 'Import File' }}
    </button>
    <button
      v-if="canUseSendTestEmail && !isEmbedded"
      class="mc-btn mc-btn-ghost"
      @click="openSendTestModal()"
    >
      Send Test
    </button>

    <div class="mc-topbar-user-dots" v-if="sessionStore.users.length">
      <div
        v-for="user in sessionStore.users"
        :key="user.id"
        class="mc-user-dot"
        :style="{ backgroundColor: user.user_color || '#6b7280' }"
        :title="user.display_name || 'Guest'"
      >
        {{ (user.display_name || 'G').slice(0, 1).toUpperCase() }}
      </div>
    </div>

    <button
      v-if="canSaveEditorContent && !isEmbedded"
      class="mc-btn mc-btn-primary"
      :disabled="designStore.isSaving"
      @click="designStore.save()"
    >
      {{ designStore.isSaving ? 'Saving...' : 'Save' }}
    </button>
  </header>

  <input
    ref="htmlFileInput"
    type="file"
    accept=".html,.htm,text/html"
    style="display:none;"
    @change="onHtmlFileSelected"
  />

  <div v-if="showSendTestModal" class="mc-modal-backdrop" @click.self="onBackdropClick()">
    <div class="mc-modal mc-send-test-modal" role="dialog" aria-modal="true" aria-labelledby="send-test-title">
      <div class="mc-modal-header">
        <strong id="send-test-title">Send Test Email</strong>
        <div class="mc-modal-actions">
          <button class="mc-btn mc-btn-ghost" type="button" :disabled="isSendingTest" @click="closeSendTestModal()">Close</button>
        </div>
      </div>

      <div class="mc-modal-body mc-send-test-body">
        <p class="mc-note">
          Send a test of the current template to verify content, links, and rendering before publishing.
        </p>

        <label class="mc-field">
          <span>Recipient</span>
          <input
            ref="sendTestRecipientInput"
            v-model="sendTestTo"
            class="mc-input"
            type="email"
            placeholder="recipient@example.com"
            @input="clearSendTestFeedback()"
          >
        </label>

        <label class="mc-field">
          <span>Subject</span>
          <input
            v-model="sendTestSubject"
            class="mc-input"
            type="text"
            placeholder="Test email subject"
            @input="clearSendTestFeedback()"
          >
        </label>

        <div v-if="sendTestError" class="mc-error">{{ sendTestError }}</div>
        <div v-else-if="sendTestSuccess" class="mc-note mc-send-test-success">{{ sendTestSuccess }}</div>

        <div class="mc-import-actions">
          <button class="mc-btn mc-btn-ghost" type="button" :disabled="isSendingTest" @click="closeSendTestModal()">Cancel</button>
          <button
            class="mc-btn mc-btn-primary"
            type="button"
            :disabled="isSendingTest || !canSendTest"
            @click="sendTestEmail()"
          >
            {{ isSendingTest ? 'Sending...' : 'Send Test' }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { useDesignStore } from '../../stores/design';
import { useUiStore, type PreviewDevice, type ViewMode } from '../../stores/ui';
import { useSessionStore } from '../../stores/session';
import { useWorkspaceStore } from '../../stores/workspace';
import api, { readBootProps } from '../../utils/api';

const isEmbedded = readBootProps().mode === 'embedded';
const designStore = useDesignStore();
const uiStore = useUiStore();
const sessionStore = useSessionStore();
const workspaceStore = useWorkspaceStore();
const logoSrc = computed(() => workspaceStore.editorLogoUrl);
const isFileImporting = ref(false);
const htmlFileInput = ref<HTMLInputElement | null>(null);
const showSendTestModal = ref(false);
const sendTestTo = ref('');
const sendTestSubject = ref('');
const sendTestSuccess = ref('');
const sendTestError = ref('');
const isSendingTest = ref(false);
const sendTestRecipientInput = ref<HTMLInputElement | null>(null);

const BASE_VIEW_TABS: { mode: ViewMode; label: string; icon: string }[] = [
  {
    mode: 'design',
    label: 'Design',
    icon: `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M9 21V9"/></svg>`,
  },
  {
    mode: 'json',
    label: 'JSON',
    icon: `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>`,
  },
  {
    mode: 'html',
    label: 'HTML',
    icon: `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="10" y1="13" x2="14" y2="13"/></svg>`,
  },
  {
    mode: 'text',
    label: 'Plain Text',
    icon: `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="17" y1="10" x2="3" y2="10"/><line x1="21" y1="6" x2="3" y2="6"/><line x1="21" y1="14" x2="3" y2="14"/><line x1="17" y1="18" x2="3" y2="18"/></svg>`,
  },
  {
    mode: 'audit',
    label: 'Audit',
    icon: `<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>`,
  },
];

const canSendTest = computed(() => {
  return Boolean(designStore.templateId && sendTestTo.value.trim() && sendTestSubject.value.trim());
});

const canUseDarkPreview = computed(() => workspaceStore.hasCapability('dark_mode_preview'));
const canUseSendTestEmail = computed(() => workspaceStore.hasCapability('send_test_email'));
const canUseTabletPreview = computed(() => workspaceStore.hasCapability('tablet_preview'));
const canUseAuditTab = computed(() => workspaceStore.hasCapability('audit_tab'));
const canSaveEditorContent = computed(() => workspaceStore.canSaveEditorContent);
const viewTabs = computed(() => BASE_VIEW_TABS.filter((tab) => tab.mode !== 'audit' || canUseAuditTab.value));
const previewDeviceLabel = computed(() => {
  const labels: Record<PreviewDevice, string> = {
    desktop: 'Desktop',
    tablet: 'Tablet',
    mobile: 'Mobile',
  };

  return labels[uiStore.previewDevice] ?? 'Desktop';
});

watch(canUseAuditTab, (enabled) => {
  if (!enabled && uiStore.viewMode === 'audit') {
    uiStore.setViewMode('design');
  }
}, { immediate: true });

function onNameInput(event: Event) {
  designStore.templateName = (event.target as HTMLInputElement).value;
}

function onSubjectInput(event: Event) {
  designStore.templateSubject = (event.target as HTMLInputElement).value;
}

function triggerHtmlImport() {
  htmlFileInput.value?.click();
}

function cyclePreviewDevice() {
  uiStore.cyclePreviewDevice(canUseTabletPreview.value);
}

function formatImportError(error: any): string {
  return (
    error?.response?.data?.message ||
    error?.response?.data?.error ||
    error?.message ||
    'Failed to import HTML.'
  );
}

function clearSendTestFeedback() {
  sendTestSuccess.value = '';
  sendTestError.value = '';
}

function onBackdropClick() {
  if (isSendingTest.value) return;
  closeSendTestModal();
}

function openSendTestModal() {
  if (!canUseSendTestEmail.value) {
    return;
  }

  showSendTestModal.value = true;
  sendTestTo.value = '';
  sendTestSubject.value = designStore.templateSubject
    || (designStore.templateName ? `Test: ${designStore.templateName}` : 'Test email');
  clearSendTestFeedback();
  if (!designStore.templateId) {
    sendTestError.value = 'Save the template before sending a test email.';
  }
}

function closeSendTestModal() {
  if (isSendingTest.value) return;
  showSendTestModal.value = false;
  clearSendTestFeedback();
}

function onSendTestKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && showSendTestModal.value && !isSendingTest.value) {
    event.preventDefault();
    closeSendTestModal();
  }
}

watch(showSendTestModal, async (isOpen) => {
  if (!isOpen) return;
  await nextTick();
  sendTestRecipientInput.value?.focus();
});

window.addEventListener('keydown', onSendTestKeydown);

onBeforeUnmount(() => {
  window.removeEventListener('keydown', onSendTestKeydown);
});

async function sendTestEmail() {
  if (!designStore.templateId) {
    sendTestError.value = 'Save the template before sending a test email.';
    return;
  }

  clearSendTestFeedback();
  isSendingTest.value = true;

  try {
    const { data } = await api.post(`/api/editor/templates/${designStore.templateId}/send-test`, {
      to: sendTestTo.value.trim(),
      subject: sendTestSubject.value.trim(),
    });

    sendTestSuccess.value = data?.message || 'Send test scaffolded successfully.';
  } catch (error: any) {
    sendTestError.value =
      error?.response?.data?.message ||
      error?.response?.data?.error ||
      (error?.response?.status === 422
        ? 'Please provide a valid recipient and subject.'
        : 'Failed to scaffold send-test request.');
  } finally {
    isSendingTest.value = false;
  }
}

async function onHtmlFileSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;

  isFileImporting.value = true;
  try {
    const html = await file.text();
    const inferredName = file.name.replace(/\.[^.]+$/, '');
    const sourceUrl = document.referrer || undefined;
    await designStore.importHtml(html, inferredName, sourceUrl);
    uiStore.setViewMode('design');
  } catch (error: any) {
    alert(formatImportError(error));
  } finally {
    isFileImporting.value = false;
    input.value = '';
  }
}
</script>
