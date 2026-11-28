<template>
  <div class="mc-editor-shell">
    <TopBar />
    <div class="mc-shell">
      <template v-if="uiStore.viewMode === 'design'">
        <ToolboxPanel />
        <CanvasPanel />
        <PropertiesPanel />
      </template>
      <CodeViewPanel v-else />
    </div>
  </div>
</template>

<script setup lang="ts">
import CanvasPanel from './CanvasPanel.vue';
import PropertiesPanel from './PropertiesPanel.vue';
import ToolboxPanel from './ToolboxPanel.vue';
import TopBar from './TopBar.vue';
import CodeViewPanel from './CodeViewPanel.vue';
import { useUiStore } from '../../stores/ui';

const uiStore = useUiStore();
</script>
