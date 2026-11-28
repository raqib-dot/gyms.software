<template>
  <div class="mc-menu-block" :style="{ textAlign: values.align || 'center', padding: '8px 0' }">
    <template v-for="(item, i) in items" :key="i">
      <a
        href="#"
        @click.prevent
        class="mc-menu-link"
        :style="{ color: values.color || '#3b82f6' }"
      >{{ item.label || 'Link' }}</a>
      <span
        v-if="i < items.length - 1"
        class="mc-menu-sep"
      >{{ values.separator || '|' }}</span>
    </template>
    <span v-if="items.length === 0" style="color:#9898b8;font-size:13px;">Menu — add links in properties</span>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';
const props = defineProps<{ values: Record<string, any> }>();
const items = computed(() => props.values.items || []);
</script>

<style scoped>
.mc-menu-block { font-size: 14px; }
.mc-menu-link { text-decoration: none; font-weight: 500; }
.mc-menu-link:hover { text-decoration: underline; }
.mc-menu-sep { margin: 0 8px; color: #888; }
</style>
