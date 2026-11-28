<template>
  <div class="mc-form-block">
    <div v-for="(field, i) in fields" :key="i" class="mc-form-field">
      <label class="mc-form-label">
        {{ field.label }}<span v-if="field.required" style="color:#ef4444;margin-left:2px;">*</span>
      </label>
      <template v-if="field.type === 'textarea'">
        <textarea class="mc-form-input mc-form-textarea" :placeholder="field.placeholder || ''" disabled></textarea>
      </template>
      <template v-else-if="field.type === 'select'">
        <select class="mc-form-input" disabled>
          <option>{{ field.placeholder || 'Select…' }}</option>
        </select>
      </template>
      <template v-else>
        <input class="mc-form-input" :type="field.type || 'text'" :placeholder="field.placeholder || ''" disabled />
      </template>
    </div>

    <div v-if="fields.length === 0" class="mc-form-empty">Form block — add fields in properties</div>

    <button class="mc-form-submit" type="button">
      {{ values.submitText || 'Submit' }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ values: Record<string, any> }>();

const fields = computed(() => {
  const raw = props.values.fields;
  if (!Array.isArray(raw)) return [];
  return raw.filter((f: any) => typeof f === 'object' && f !== null);
});
</script>

<style scoped>
.mc-form-block { display: flex; flex-direction: column; gap: 12px; }
.mc-form-field { display: flex; flex-direction: column; gap: 4px; }
.mc-form-label { font-size: 13px; font-weight: 500; color: #000; }
.mc-form-input {
  padding: 9px 12px; border-radius: 6px; border: 1px solid #e5e7eb;
  font-size: 14px; color: #4e4e4e; background: #fff; width: 100%;
  outline: none; cursor: default;
}
.mc-form-textarea { min-height: 80px; resize: none; }
.mc-form-submit {
  align-self: flex-start;
  padding: 10px 24px; background: #000; color: #fff;
  border: none; border-radius: 9999px; font-size: 14px; font-weight: 500;
  cursor: default;
}
.mc-form-empty { font-size: 13px; color: #9898b8; padding: 8px 0; }
</style>
