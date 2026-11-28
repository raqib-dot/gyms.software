<template>
  <hr :style="style" />
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  values: Record<string, any>;
}>();

const style = computed(() => ({
  border: 'none',
  borderTop: `${props.values.thickness || '1px'} ${props.values.style || 'solid'} ${props.values.color || '#e5e7eb'}`,
  width: props.values.width || '100%',
  margin: '0 auto',
}));
</script>
