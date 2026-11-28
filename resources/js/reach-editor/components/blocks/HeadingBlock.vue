<template>
  <component v-if="!editMode" :is="tag" :style="style">
    <template v-for="(token, index) in tokens" :key="`${token.type}-${index}`">
      <span v-if="token.type === 'tag'" class="mc-merge-tag-chip" :data-merge-tag="token.key">
        {{ token.value }}
      </span>
      <template v-else>
        {{ token.value }}
      </template>
    </template>
  </component>

  <component
    v-else
    :is="tag"
    ref="editorEl"
    :style="style"
    class="mc-inline-heading-edit"
    contenteditable="true"
    @blur.stop="commitEdit"
    @keydown.esc.stop.prevent="emit('request-cancel-edit')"
  />
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { tokenizeMergeTags } from '../../utils/mergeTagTokenizer';

const props = defineProps<{
  values: Record<string, any>;
  editMode?: boolean;
}>();

const emit = defineEmits<{
  'commit-values': [values: Record<string, any>];
  'request-cancel-edit': [];
}>();

const editorEl = ref<HTMLElement | null>(null);

const tag = computed(() => {
  const level = props.values.level;
  return ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'].includes(level) ? level : 'h2';
});

const style = computed(() => ({
  margin: '0',
  fontSize: props.values.fontSize || '28px',
  color: props.values.color || '#000000',
  textAlign: props.values.align || 'left',
}));

const tokens = computed(() => tokenizeMergeTags(props.values.text || 'Heading'));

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

    editorEl.value.textContent = props.values.text || '';
    editorEl.value.focus();
  },
);

function commitEdit() {
  if (!editorEl.value) {
    return;
  }

  emit('commit-values', { text: editorEl.value.textContent || '' });
}
</script>

<style scoped>
.mc-inline-heading-edit {
  outline: 2px dashed rgba(59, 130, 246, 0.5);
  outline-offset: 2px;
  cursor: text;
}
</style>
