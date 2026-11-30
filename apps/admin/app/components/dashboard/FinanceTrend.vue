<script setup lang="ts">
import type { paths } from '@snowego/api-types'

type Report = paths['/admin/finance-dashboard']['get']['responses'][200]['content']['application/json']['data']
const props = defineProps<{ points: Report['trend'] }>()
const series = [
  { key: 'paid_amount', label: 'Penerimaan', color: 'var(--ui-primary)', dash: 'none' },
  { key: 'refund_amount', label: 'Refund', color: 'var(--ui-error)', dash: '3 4' },
  { key: 'net_amount', label: 'Bersih', color: 'var(--ui-text)', dash: '9 4' }
] as const
const values = computed(() => props.points.flatMap(p => series.map(s => p[s.key])))
const min = computed(() => Math.min(0, ...values.value))
const max = computed(() => Math.max(min.value === 0 ? 1 : 0, ...values.value))
const y = (amount: number) => 140 - (amount - min.value) / (max.value - min.value) * 120
const x = (i: number) => props.points.length < 2 ? 350 : 8 + 684 * i / (props.points.length - 1)
</script>

<template>
  <div class="space-y-2">
    <div class="flex flex-wrap gap-4 text-sm">
      <span
        v-for="s in series"
        :key="s.key"
        class="inline-flex items-center gap-1"
      >
        <svg
          width="24"
          height="8"
          aria-hidden="true"
        >
          <line
            x1="0"
            x2="24"
            y1="4"
            y2="4"
            :stroke="s.color"
            :stroke-dasharray="s.dash"
            stroke-width="3"
          />
        </svg>
        {{ s.label }}
      </span>
    </div>
    <p class="text-xs text-muted">
      {{ formatRupiah(max) }}
    </p>
    <svg
      viewBox="0 0 700 160"
      class="w-full"
      role="img"
      aria-label="Tren penerimaan, refund dan penerimaan bersih; angka per periode tersedia pada tabel rincian."
    >
      <line
        x1="0"
        x2="700"
        :y1="y(0)"
        :y2="y(0)"
        stroke="var(--ui-border)"
      />
      <g
        v-for="s in series"
        :key="s.key"
      >
        <polyline
          :points="points.map((p, i) => `${x(i)},${y(p[s.key])}`).join(' ')"
          fill="none"
          :stroke="s.color"
          :stroke-dasharray="s.dash"
          stroke-width="2"
        />
        <circle
          v-if="points.length === 1"
          :cx="x(0)"
          :cy="y(points[0]![s.key])"
          r="3"
          :fill="s.color"
        />
      </g>
    </svg>
    <p class="text-xs text-muted">
      {{ formatRupiah(min) }}
    </p>
    <div class="flex justify-between text-xs text-muted">
      <span>{{ points[0]?.period }}</span><span>{{ points.at(-1)?.period }}</span>
    </div>
  </div>
</template>
