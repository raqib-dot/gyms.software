<template>
  <div
    class="mc-editor"
    :class="{
      'mc-mobile-preview': uiStore.previewDevice === 'mobile',
      'mc-tablet-preview': uiStore.previewDevice === 'tablet',
      'mc-preview-dark': uiStore.viewMode === 'design' && uiStore.previewMode === 'dark' && workspaceStore.hasCapability('dark_mode_preview'),
    }"
  >
    <div v-if="bootError" class="mc-loading">
      <div class="mc-error">{{ bootError }}</div>
    </div>
    <EditorShell v-else-if="workspaceStore.ready" />
    <div v-else class="mc-loading">
      <div class="mc-spinner"></div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import EditorShell from './components/layout/EditorShell.vue';
import { useWorkspaceStore } from './stores/workspace';
import { useUiStore } from './stores/ui';
import { useDesignStore } from './stores/design';
import { readBootProps } from './utils/api';

const workspaceStore = useWorkspaceStore();
const uiStore = useUiStore();
const designStore = useDesignStore();
const bootError = ref('');

onMounted(async () => {
  const props = readBootProps();

  try {
    await workspaceStore.initialize();

    if (props.mode !== 'embedded' && props.template.uuid) {
      await designStore.loadTemplate(props.template.uuid);
    } else {
      // Create flow / embedded host form: start from the server-provided
      // design (stored design or starter import) if any.
      if (props.initialDesign) {
        designStore.loadDesign(props.initialDesign as any);
      } else {
        designStore.newDesign();
      }
      if (props.template.name) {
        designStore.templateName = props.template.name;
      }
      if (props.template.subject) {
        designStore.templateSubject = props.template.subject;
      }
    }

    if (props.mode === 'embedded') {
      // Host form pulls the current design on submit.
      (window as any).reachEditorBridge = {
        getDesign: () => designStore.getDesignJson(),
        isDirty: () => designStore.isDirty,
      };
    }
  } catch (error: any) {
    bootError.value =
      error?.response?.data?.message ||
      error?.message ||
      'Failed to load the email editor.';
  }
});
</script>
