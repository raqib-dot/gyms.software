<template>
  <div :style="{ textAlign: values.align || 'center' }">
    <div class="mc-timer-grid" v-if="isValid">
      <div class="mc-timer-segment" v-for="segment in segments" :key="segment.key">
        <div class="mc-timer-value">{{ segment.value }}</div>
        <div class="mc-timer-label">{{ segment.label }}</div>
      </div>
    </div>
    <div v-if="isValid" class="mc-timer-meta">Ends {{ deadlineDisplay }}</div>
    <div v-else class="mc-timer-invalid">Set a valid deadline to start countdown.</div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue';

const props = defineProps<{
  values: Record<string, any>;
}>();

const nowMs = ref(Date.now());
let timerId: number | null = null;

const labels = computed(() => {
  const source = Array.isArray(props.values.labels) ? props.values.labels : [];
  const fallback = ['Days', 'Hours', 'Mins', 'Secs'];
  return fallback.map((label, idx) => (typeof source[idx] === 'string' && source[idx].trim() ? source[idx] : label));
});

const deadlineDate = computed<Date | null>(() => {
  const raw = String(props.values.deadline || '').trim();
  if (!raw) {
    return null;
  }

  // If timezone is omitted, treat UTC as canonical for deterministic countdown values.
  const normalized = /z$|[+-]\d{2}:\d{2}$/i.test(raw)
    ? raw
    : `${raw}${(props.values.timezone || 'UTC') === 'UTC' ? 'Z' : ''}`;

  const parsed = new Date(normalized);
  return Number.isNaN(parsed.getTime()) ? null : parsed;
});

const isValid = computed(() => deadlineDate.value !== null);

const remaining = computed(() => {
  if (!deadlineDate.value) {
    return { days: 0, hours: 0, mins: 0, secs: 0 };
  }

  let seconds = Math.max(0, Math.floor((deadlineDate.value.getTime() - nowMs.value) / 1000));
  const days = Math.floor(seconds / 86400);
  seconds -= days * 86400;
  const hours = Math.floor(seconds / 3600);
  seconds -= hours * 3600;
  const mins = Math.floor(seconds / 60);
  const secs = seconds - mins * 60;

  return { days, hours, mins, secs };
});

const segments = computed(() => [
  { key: 'days', value: remaining.value.days, label: labels.value[0] },
  { key: 'hours', value: String(remaining.value.hours).padStart(2, '0'), label: labels.value[1] },
  { key: 'mins', value: String(remaining.value.mins).padStart(2, '0'), label: labels.value[2] },
  { key: 'secs', value: String(remaining.value.secs).padStart(2, '0'), label: labels.value[3] },
]);

const deadlineDisplay = computed(() => {
  if (!deadlineDate.value) {
    return '';
  }

  const timezone = String(props.values.timezone || 'UTC');
  return `${deadlineDate.value.toISOString().replace('T', ' ').slice(0, 19)} (${timezone})`;
});

onMounted(() => {
  timerId = window.setInterval(() => {
    nowMs.value = Date.now();
  }, 1000);
});

onUnmounted(() => {
  if (timerId !== null) {
    window.clearInterval(timerId);
  }
});
</script>

<style scoped>
.mc-timer-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 8px;
}

.mc-timer-segment {
  border: 1px solid #e5e7eb;
  border-radius: 10px;
  background: #f8fafc;
  padding: 8px 6px;
}

.mc-timer-value {
  font-size: 22px;
  font-weight: 700;
  color: #111827;
  line-height: 1.1;
}

.mc-timer-label {
  margin-top: 3px;
  color: #6b7280;
  font-size: 11px;
  text-transform: uppercase;
  letter-spacing: 0.3px;
}

.mc-timer-meta,
.mc-timer-invalid {
  margin-top: 8px;
  color: #777169;
  font-size: 12px;
}
</style>
