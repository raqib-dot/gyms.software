<template>
  <div
    v-if="!editMode"
    class="mc-email-text"
    v-html="renderedHtml"
  />

  <div
    v-else
    ref="editorEl"
    class="mc-email-text mc-inline-text-edit"
    contenteditable="true"
    @blur.stop="commitEdit"
    @keydown.esc.stop.prevent="emit('request-cancel-edit')"
  />
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { renderMergeTagsInHtml } from '../../utils/mergeTagTokenizer';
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
  'commit-values': [values: Record<string, any>];
  'request-cancel-edit': [];
}>();

const workspaceStore = useWorkspaceStore();
const editorEl = ref<HTMLElement | null>(null);

// Image URLs such as src="{{gym_logo_url}}" get their preview value on the
// canvas; left raw, the browser requests "{{gym_logo_url}}" from the editor
// page (404/405) and shows a broken image. The stored HTML keeps the token.
const withPreviewImages = (html: string) =>
  previewImageTokensInHtml(html, previewLookupFromMergeTags(workspaceStore.mergeTags));

const renderedHtml = computed(() => {
  const merged = renderMergeTagsInHtml(withPreviewImages(props.values.html || '<p></p>'));
  return applySemanticHtmlFallback(merged);
});

watch(
  () => props.editMode,
  async (entering) => {
    if (!entering) {
      return;
    }

    await nextTick();
    if (!editorEl.value) {
      return;
    }

    editorEl.value.innerHTML = withPreviewImages(props.values.html || '<p></p>');
    editorEl.value.focus();
  },
);

function commitEdit() {
  if (!editorEl.value) {
    return;
  }

  // Put the merge tags back into image URLs before the HTML is saved.
  emit('commit-values', { html: restoreImageTokensInHtml(editorEl.value.innerHTML) });
}
</script>

<style scoped>
.mc-inline-text-edit {
  min-height: 20px;
  outline: 2px dashed rgba(59, 130, 246, 0.5);
  outline-offset: 2px;
  cursor: text;
}
</style>
