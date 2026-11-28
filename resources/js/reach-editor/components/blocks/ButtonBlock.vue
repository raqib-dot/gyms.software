<template>
  <div :style="{ textAlign: values.align || 'center' }">
    <a
      :href="values.href || '#'"
      :target="values.target || '_blank'"
      :style="buttonStyle"
    >
      {{ values.text || 'Click Here' }}
    </a>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  values: Record<string, any>;
}>();

const buttonStyle = computed(() => ({
  display: 'inline-block',
  textDecoration: 'none',
  backgroundColor: props.values.backgroundColor || '#3b82f6',
  color: props.values.textColor || '#ffffff',
  borderRadius: props.values.borderRadius || '4px',
  paddingTop: props.values.paddingTop || '12px',
  paddingBottom: props.values.paddingBottom || '12px',
  paddingLeft: props.values.paddingLeft || '24px',
  paddingRight: props.values.paddingRight || '24px',
  fontWeight: '700',
}));
</script>
