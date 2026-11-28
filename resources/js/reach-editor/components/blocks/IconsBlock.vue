<template>
  <div :style="{ textAlign: values.align || 'center', padding: '4px 0' }">
    <template v-if="iconItems.length">
      <a
        v-for="(item, i) in iconItems"
        :key="i"
        href="#"
        @click.prevent
        :style="{ display: 'inline-block', margin: `0 ${values.spacing || '8px'}` }"
      >
        <img
          v-if="item.src"
          :src="item.src"
          :alt="item.alt || ''"
          :style="{ width: values.size || '48px', height: values.size || '48px', display: 'block', borderRadius: '4px' }"
        />
        <span
          v-else
          :style="{
            display: 'inline-flex', alignItems: 'center', justifyContent: 'center',
            width: values.size || '48px', height: values.size || '48px',
            borderRadius: '8px', background: '#e5e7eb', fontSize: '11px', color: '#777169',
          }"
        >Icon</span>
      </a>
    </template>
    <div v-else style="color:#9898b8;font-size:13px;">Icons block — add icons in properties</div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ values: Record<string, any> }>();

const iconItems = computed(() => {
  const raw = props.values.icons;
  if (!Array.isArray(raw)) return [];
  return raw.filter((item: any) => typeof item === 'object' && item !== null);
});
</script>
