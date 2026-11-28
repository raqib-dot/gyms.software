<template>
  <label class="mc-toggle-row">
    <span class="mc-label">{{ label }}</span>
    <button class="mc-toggle" :class="{ active: modelValue }" type="button" @click="emit('update:modelValue', !modelValue)">
      <span />
    </button>
  </label>
</template>

<script setup lang="ts">
defineProps<{
  label: string;
  modelValue: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void;
}>();
</script>
