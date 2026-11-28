<template>
  <div :style="{ textAlign: values.align || 'center' }">
    <a
      v-for="(item, index) in icons"
      :key="index"
      :href="item.href || '#'"
      target="_blank"
      :style="iconWrapStyle"
    >
      <span :style="iconStyle(item.network)">
        {{ iconLetter(item.network) }}
      </span>
    </a>
  </div>
</template>

<script setup lang="ts">
const props = defineProps<{
  values: Record<string, any>;
}>();

const colors: Record<string, string> = {
  facebook: '#1877F2',
  twitter: '#1DA1F2',
  x: '#000000',
  instagram: '#E1306C',
  linkedin: '#0A66C2',
  youtube: '#FF0000',
  pinterest: '#E60023',
  tiktok: '#000000',
};

const icons = props.values.icons || [];
const size = props.values.size || '32px';
const spacing = props.values.spacing || '8px';

const iconWrapStyle = {
  display: 'inline-block',
  textDecoration: 'none',
  margin: `0 ${spacing}`,
};

function iconStyle(network?: string) {
  return {
    width: size,
    height: size,
    borderRadius: '999px',
    backgroundColor: colors[network || ''] || '#6b7280',
    color: '#fff',
    display: 'inline-flex',
    alignItems: 'center',
    justifyContent: 'center',
    fontSize: '12px',
    fontWeight: '700',
    textTransform: 'uppercase',
  };
}

function iconLetter(network?: string) {
  const n = network || '?';
  return n.charAt(0);
}
</script>
