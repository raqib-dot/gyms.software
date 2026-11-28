<template>
  <label class="mc-prop-row">
    <span class="mc-label">{{ label }}</span>
    <input
      ref="inputEl"
      class="mc-input"
      :type="type"
      :placeholder="placeholder"
      :value="modelValue ?? ''"
      @input="onInput"
    />
  </label>
</template>

<script setup lang="ts">
import { ref } from 'vue';

const props = withDefaults(defineProps<{
  label: string;
  modelValue: string | number | null | undefined;
  type?: string;
  placeholder?: string;
}>(), {
  type: 'text',
  placeholder: '',
});

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void;
}>();

const inputEl = ref<HTMLInputElement | null>(null);

function onInput(event: Event) {
  emit('update:modelValue', (event.target as HTMLInputElement).value);
}

function focus() {
  inputEl.value?.focus();
}

function insertTextAtCaret(text: string) {
  const input = inputEl.value;
  const currentValue = input?.value ?? String(props.modelValue ?? '');
  const selectionStart = input?.selectionStart ?? currentValue.length;
  const selectionEnd = input?.selectionEnd ?? selectionStart;
  const nextValue = `${currentValue.slice(0, selectionStart)}${text}${currentValue.slice(selectionEnd)}`;

  emit('update:modelValue', nextValue);

  if (!input) {
    return;
  }

  input.value = nextValue;
  const nextCaret = selectionStart + text.length;
  const schedule = typeof requestAnimationFrame === 'function' ? requestAnimationFrame : (callback: FrameRequestCallback) => setTimeout(callback, 0);

  schedule(() => {
    input.focus();
    input.setSelectionRange(nextCaret, nextCaret);
  });
}

defineExpose({
  focus,
  insertTextAtCaret,
});
</script>
