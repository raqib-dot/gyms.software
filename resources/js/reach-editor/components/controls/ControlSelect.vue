<template>
  <label class="mc-prop-row">
    <span class="mc-label">{{ label }}</span>
    <select class="mc-select" :value="modelValue ?? ''" @change="onChange">
      <option v-for="option in options" :key="option.value" :value="option.value">
        {{ option.label }}
      </option>
    </select>
  </label>
</template>

<script setup lang="ts">
defineProps<{
  label: string;
  modelValue: string | number | null | undefined;
  options: Array<{ label: string; value: string | number }>;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: string): void;
}>();

function onChange(event: Event) {
  emit('update:modelValue', (event.target as HTMLSelectElement).value);
}
</script>
