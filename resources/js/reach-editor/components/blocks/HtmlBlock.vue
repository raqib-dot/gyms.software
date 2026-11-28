<template>
  <!-- Display mode: render HTML as-is -->
  <div
    v-if="!editMode"
    v-html="renderedHtml"
  />

  <!-- Edit mode: inline contenteditable so the user can click and type -->
  <div
    v-else
    ref="editorEl"
    class="mc-html-inline-edit"
    contenteditable="true"
    @blur.stop="commitEdit"
    @keydown.esc.stop.prevent="emit('request-cancel-edit')"
  />
</template>

<script setup lang="ts">
import { computed, ref, watch, nextTick } from 'vue';
import { applySemanticHtmlFallback } from '../../utils/semanticHtmlFallback';
import {
  previewImageTokensInHtml,
  previewLookupFromMergeTags,
  restoreImageTokensInHtml,
} from '../../utils/previewImageTokens';
import { useWorkspaceStore } from '../../stores/workspace';

const props = defineProps<{
  values: Record<string, any>;
  editMode?: boolean;
}>();

const emit = defineEmits<{
  'commit-html': [html: string];
  'request-cancel-edit': [];
}>();

const workspaceStore = useWorkspaceStore();
const editorEl = ref<HTMLElement | null>(null);

// Image URLs such as src="{{gym_logo_url}}" get their preview value on the
// canvas; left raw, the browser requests "{{gym_logo_url}}" from the editor
// page (404/405) and shows a broken image. The stored HTML keeps the token.
const withPreviewImages = (html: string) =>
  previewImageTokensInHtml(html, previewLookupFromMergeTags(workspaceStore.mergeTags));

const renderedHtml = computed(() => applySemanticHtmlFallback(withPreviewImages(props.values.html || '')));

// Populate the contenteditable when we enter edit mode and focus it.
watch(
  () => props.editMode,
  async (entering) => {
    if (!entering) return;
    await nextTick();
    if (editorEl.value) {
      editorEl.value.innerHTML = withPreviewImages(props.values.html || '');
      editorEl.value.focus();
    }
  },
);

function commitEdit() {
  if (editorEl.value) {
    // Put the merge tags back into image URLs before the HTML is saved.
    emit('commit-html', restoreImageTokensInHtml(editorEl.value.innerHTML));
  }
}
</script>

<style scoped>
.mc-html-inline-edit {
  min-height: 20px;
  outline: 2px dashed rgba(59, 130, 246, 0.5);
  outline-offset: 2px;
  cursor: text;
}
</style>
