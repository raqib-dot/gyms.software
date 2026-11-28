<template>
  <label class="mc-prop-row">
    <span class="mc-label">{{ label }}</span>
    <textarea
      ref="textareaEl"
      class="mc-input"
      rows="4"
      :placeholder="placeholder"
      :value="modelValue ?? ''"
      @input="onInput"
    />
  </label>
</template>

<script setup lang="ts">
import { ref } from 'vue';

const props = defineProps<{
  label: string;
  modelValue: string | null | undefined;
  placeholder?: string;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void;
}>();

const textareaEl = ref<HTMLTextAreaElement | null>(null);

function onInput(event: Event) {
  emit('update:modelValue', (event.target as HTMLTextAreaElement).value);
}

function focus() {
  textareaEl.value?.focus();
}

function insertTextAtCaret(text: string) {
  const textarea = textareaEl.value;
  const currentValue = textarea?.value ?? String(props.modelValue ?? '');
  const selectionStart = textarea?.selectionStart ?? currentValue.length;
  const selectionEnd = textarea?.selectionEnd ?? selectionStart;
  const nextValue = `${currentValue.slice(0, selectionStart)}${text}${currentValue.slice(selectionEnd)}`;

  emit('update:modelValue', nextValue);

  if (!textarea) {
    return;
  }

  textarea.value = nextValue;
  const nextCaret = selectionStart + text.length;
  const schedule = typeof requestAnimationFrame === 'function' ? requestAnimationFrame : (callback: FrameRequestCallback) => setTimeout(callback, 0);

  schedule(() => {
    textarea.focus();
    textarea.setSelectionRange(nextCaret, nextCaret);
  });
}

defineExpose({
  focus,
  insertTextAtCaret,
});
</script>
