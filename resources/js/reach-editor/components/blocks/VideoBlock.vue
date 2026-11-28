<template>
  <div class="mc-video-block">
    <div v-if="values.thumbnailSrc" style="position:relative;display:inline-block;width:100%;">
      <img :src="values.thumbnailSrc" :alt="values.alt || 'Watch video'" style="width:100%;display:block;border-radius:4px;" />
      <div class="mc-play-overlay">▶</div>
    </div>
    <div v-else class="mc-video-placeholder">
      <div class="mc-play-overlay mc-play-overlay--static">▶</div>
      <span style="margin-top:8px;font-size:13px;color:#9898b8;">{{ values.url ? 'Video (add thumbnail)' : 'Video Block — enter URL in properties' }}</span>
    </div>
  </div>
</template>

<script setup lang="ts">
defineProps<{ values: Record<string, any> }>();
</script>

<style scoped>
.mc-video-block { text-align: center; }
.mc-video-placeholder {
  display: flex; flex-direction: column; align-items: center; justify-content: center;
  background: #1a1a2e; padding: 32px; border-radius: 4px; min-height: 100px;
}
.mc-play-overlay {
  position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);
  width: 52px; height: 52px; border-radius: 50%;
  background: rgba(255,255,255,0.9); display: flex; align-items: center;
  justify-content: center; font-size: 20px; pointer-events: none;
}
.mc-play-overlay--static { position: static; transform: none; background: rgba(255,255,255,0.15); color: #fff; }
</style>
