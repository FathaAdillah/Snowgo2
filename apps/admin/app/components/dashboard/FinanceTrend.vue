<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { formatCompactRupiah, formatDate, formatRupiah } from '~/utils/format'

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
const y = (amount: number) => 230 - (amount - min.value) / (max.value - min.value) * 200
const x = (i: number) => props.points.length < 2 ? 390 : 60 + 680 * i / (props.points.length - 1)
const mid = computed(() => min.value + (max.value - min.value) / 2)
const ticks = computed(() => [max.value, mid.value, min.value])
function tip(point: Report['trend'][number], label: string, amount: number) {
  return `${formatDate(point.period)} · ${label}: ${formatRupiah(amount)}`
}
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
    <svg
      viewBox="0 0 780 260"
      class="h-64 w-full"
      role="img"
      aria-label="Tren penerimaan, refund dan penerimaan bersih; angka per periode tersedia pada tabel rincian."
    >
      <g
        v-for="tick in ticks"
        :key="tick"
      >
        <line
          x1="52"
          x2="760"
          :y1="y(tick)"
          :y2="y(tick)"
          stroke="var(--ui-border)"
        />
        <text
          x="0"
          :y="y(tick) + 4"
          fill="var(--ui-text-muted)"
          class="text-[11px]"
        >{{ formatCompactRupiah(tick) }}</text>
      </g>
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
          v-for="(p, i) in points"
          :key="i"
          :cx="x(i)"
          :cy="y(p[s.key])"
          r="3"
          :fill="s.color"
        >
          <title>{{ tip(p, s.label, p[s.key]) }}</title>
        </circle>
      </g>
      <text
        x="60"
        y="255"
        fill="var(--ui-text-muted)"
        class="text-[11px]"
      >{{ formatDate(points[0]?.period) }}</text>
      <text
        x="760"
        y="255"
        text-anchor="end"
        fill="var(--ui-text-muted)"
        class="text-[11px]"
      >{{ formatDate(points.at(-1)?.period) }}</text>
    </svg>
  </div>
</template>
