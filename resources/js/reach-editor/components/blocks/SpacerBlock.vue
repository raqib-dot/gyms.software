<template>
  <div :style="style">&nbsp;</div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  values: Record<string, any>;
}>();

const style = computed(() => ({
  height: props.values.height || '20px',
  lineHeight: props.values.height || '20px',
}));
</script>
