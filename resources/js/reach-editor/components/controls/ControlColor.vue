<template>
  <label class="mc-prop-row">
    <span class="mc-label">{{ label }}</span>
    <div class="mc-control-color">
      <input class="mc-color" type="color" :value="normalizedColor" @input="onColorInput" />
      <input class="mc-input" type="text" :value="modelValue ?? ''" @input="onTextInput" />
    </div>
  </label>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  label: string;
  modelValue: string | null | undefined;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void;
}>();

const normalizedColor = computed(() => {
  const color = props.modelValue ?? '#000000';
  if (/^#[0-9a-fA-F]{6}$/.test(color)) {
    return color;
  }
  return '#000000';
});

function onColorInput(event: Event) {
  emit('update:modelValue', (event.target as HTMLInputElement).value);
}

function onTextInput(event: Event) {
  emit('update:modelValue', (event.target as HTMLInputElement).value);
}
</script>
