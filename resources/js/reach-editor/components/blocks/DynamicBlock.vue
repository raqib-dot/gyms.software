<template>
  <div class="mc-dynamic-block">
    <div v-if="values.before" class="mc-dynamic-condition mc-dynamic-condition--before">
      <span class="mc-dynamic-tag">condition</span>
      <code class="mc-dynamic-code">{{ values.before }}</code>
    </div>

    <div class="mc-dynamic-content" v-html="sanitizedHtml"></div>

    <div v-if="values.after" class="mc-dynamic-condition mc-dynamic-condition--after">
      <code class="mc-dynamic-code">{{ values.after }}</code>
    </div>

    <div v-if="!values.before && !values.html" class="mc-dynamic-empty">
      Dynamic block — set condition and content in properties
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ values: Record<string, any> }>();

const sanitizedHtml = computed(() => {
  const html = String(props.values.html || '');
  // Strip script tags for canvas preview safety
  return html.replace(/<script\b[^<]*(?:(?!<\/script>)<[^<]*)*<\/script>/gi, '');
});
</script>

<style scoped>
.mc-dynamic-block { display: flex; flex-direction: column; gap: 4px; }
.mc-dynamic-condition {
  display: flex; align-items: center; gap: 6px;
  padding: 4px 8px; border-radius: 4px; background: #f0f9ff;
  border-left: 3px solid #38bdf8; font-size: 12px;
}
.mc-dynamic-condition--after { background: #fafafa; border-color: #d1d5db; }
.mc-dynamic-tag {
  font-size: 10px; font-weight: 600; text-transform: uppercase;
  letter-spacing: 0.5px; color: #0ea5e9;
}
.mc-dynamic-code { font-size: 12px; color: #374151; font-family: ui-monospace, monospace; }
.mc-dynamic-content { padding: 4px 0; }
.mc-dynamic-empty { color: #9898b8; font-size: 13px; padding: 8px 0; }
</style>
