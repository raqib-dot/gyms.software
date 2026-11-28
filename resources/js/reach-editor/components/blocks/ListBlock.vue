<template>
  <div :style="{ textAlign: values.align || 'left' }">
    <component :is="listTag" class="mc-list" :style="listStyle">
      <li v-for="(item, index) in items" :key="index" class="mc-list-item">
        {{ item }}
      </li>
    </component>
    <div v-if="items.length === 0" class="mc-list-empty">
      List block - add items in properties
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
  values: Record<string, any>;
}>();

const listTag = computed(() => (props.values.listType === 'ol' ? 'ol' : 'ul'));

const items = computed(() => {
  const raw = props.values.items;
  if (!Array.isArray(raw)) {
    return [];
  }

  return raw
    .map((entry) => (typeof entry === 'string' ? entry : String(entry ?? '')))
    .map((entry) => entry.trim())
    .filter((entry) => entry.length > 0);
});

const listStyle = computed(() => ({
  margin: '0',
  paddingLeft: '20px',
  color: props.values.color || '#000000',
}));
</script>

<style scoped>
.mc-list-item {
  margin-bottom: 4px;
  line-height: 1.4;
}

.mc-list-empty {
  color: #9898b8;
  font-size: 13px;
}
</style>
