<template>
  <div class="mc-table-block" :style="{ containerPadding: values.containerPadding }">
    <table
      v-if="tableRows.length"
      style="width:100%;border-collapse:collapse;"
      :style="{ borderColor: values.borderColor || '#e5e7eb' }"
    >
      <tbody>
        <tr v-for="(row, rIdx) in tableRows" :key="rIdx">
          <component
            :is="values.hasHeader && rIdx === 0 ? 'th' : 'td'"
            v-for="(cell, cIdx) in row.cells"
            :key="cIdx"
            :style="cellStyle(rIdx)"
          >{{ cell }}</component>
        </tr>
      </tbody>
    </table>
    <div v-else class="mc-table-empty">Table block — add data in properties</div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{ values: Record<string, any> }>();

const tableRows = computed(() => {
  const rows = props.values.rows;
  if (!Array.isArray(rows)) return [];
  return rows.filter((r: any) => Array.isArray(r?.cells));
});

function cellStyle(rowIndex: number) {
  const isHeader = props.values.hasHeader && rowIndex === 0;
  return {
    padding: '8px 12px',
    border: `1px solid ${props.values.borderColor || '#e5e7eb'}`,
    fontSize: '14px',
    background: isHeader ? '#f9fafb' : '#fff',
    fontWeight: isHeader ? '600' : '400',
    color: '#000',
    textAlign: 'left' as const,
  };
}
</script>

<style scoped>
.mc-table-block { overflow-x: auto; }
.mc-table-empty { color: #9898b8; font-size: 13px; padding: 16px; text-align: center; }
</style>
