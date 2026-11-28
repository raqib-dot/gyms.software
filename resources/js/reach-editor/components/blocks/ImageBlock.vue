<template>
  <div :style="{ textAlign: values.align || 'center' }">
    <a v-if="values.link?.href" :href="values.link.href" :target="values.link?.target || '_blank'">
      <img :src="src" :alt="values.alt || ''" :style="imageStyle" />
    </a>
    <img v-else :src="src" :alt="values.alt || ''" :style="imageStyle" />
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';
import { useWorkspaceStore } from '../../stores/workspace';

const props = defineProps<{
  values: Record<string, any>;
}>();

const workspaceStore = useWorkspaceStore();

// Canvas-only nicety: swap {{merge_tag}} tokens in image URLs for their
// preview values so the canvas doesn't render broken images. The stored
// design keeps the raw token; only the preview src is substituted.
function resolvePreviewTokens(url: string): string {
  return url.replace(/\{\{\s*([A-Za-z0-9_.:-]+)\s*\}\}/g, (raw, key) => {
    const tag = workspaceStore.mergeTags.find((t: any) => t?.name === key);
    const preview = typeof tag?.preview_value === 'string' ? tag.preview_value.trim() : '';
    return preview !== '' ? preview : raw;
  });
}

const src = computed(() => {
  const value = String(props.values.src || '');
  if (!value) return 'https://via.placeholder.com/600x240?text=Image';
  return resolvePreviewTokens(value);
});

const imageStyle = computed(() => ({
  maxWidth: '100%',
  width: props.values.width || '100%',
  borderRadius: props.values.borderRadius || '0px',
  display: 'inline-block',
}));
</script>
