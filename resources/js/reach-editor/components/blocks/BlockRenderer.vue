<template>
  <!-- Inline-editable blocks -->
  <HtmlBlock
    v-if="type === 'html'"
    :values="values"
    :edit-mode="editMode"
    @commit-html="emit('commit-values', { html: $event })"
    @request-cancel-edit="emit('request-cancel-edit')"
  />

  <TextBlock
    v-else-if="type === 'text'"
    :values="values"
    :edit-mode="editMode"
    @commit-values="emit('commit-values', $event)"
    @request-cancel-edit="emit('request-cancel-edit')"
  />

  <HeadingBlock
    v-else-if="type === 'heading'"
    :values="values"
    :edit-mode="editMode"
    @commit-values="emit('commit-values', $event)"
    @request-cancel-edit="emit('request-cancel-edit')"
  />

  <component v-else :is="componentName" :values="values" />
</template>

<script setup lang="ts">
import { computed } from 'vue';
import ButtonBlock from './ButtonBlock.vue';
import DividerBlock from './DividerBlock.vue';
import HeadingBlock from './HeadingBlock.vue';
import HtmlBlock from './HtmlBlock.vue';
import ImageBlock from './ImageBlock.vue';
import ListBlock from './ListBlock.vue';
import SocialBlock from './SocialBlock.vue';
import SpacerBlock from './SpacerBlock.vue';
import TextBlock from './TextBlock.vue';
import TimerBlock from './TimerBlock.vue';
import VideoBlock from './VideoBlock.vue';
import MenuBlock from './MenuBlock.vue';
import TableBlock from './TableBlock.vue';
import IconsBlock from './IconsBlock.vue';
import FormBlock from './FormBlock.vue';
import DynamicBlock from './DynamicBlock.vue';

const props = defineProps<{
  type: string;
  values: Record<string, any>;
  editMode?: boolean;
}>();

const emit = defineEmits<{
  'commit-values': [values: Record<string, any>];
  'request-cancel-edit': [];
}>();

const componentMap: Record<string, any> = {
  text: TextBlock,
  heading: HeadingBlock,
  image: ImageBlock,
  button: ButtonBlock,
  divider: DividerBlock,
  spacer: SpacerBlock,
  social: SocialBlock,
  video: VideoBlock,
  menu: MenuBlock,
  list: ListBlock,
  timer: TimerBlock,
  table: TableBlock,
  icons: IconsBlock,
  form: FormBlock,
  dynamic: DynamicBlock,
};

const componentName = computed(() => componentMap[props.type] || TextBlock);
</script>
