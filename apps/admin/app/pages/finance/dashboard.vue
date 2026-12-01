<script setup lang="ts">
import { defaultRange, formatRupiah } from '~/composables/useDashboard'
import { inventoryTime } from '~/composables/useInventory'
import { statusMeta } from '~/utils/status'
import type { paths } from '@snowego/api-types'

definePageMeta({ permission: 'reporting.finance.view' })
useHead({ title: 'Dashboard Keuangan · Snowego Admin' })
type Report = paths['/admin/finance-dashboard']['get']['responses'][200]['content']['application/json']
const range = ref(defaultRange())
const method = ref('all')
const interval = ref('day')
const methods = [
  { value: 'all', label: 'Semua metode' },
  ...(['ready_stock', 'preorder', 'request_order'] as const).map(value => ({ value, label: statusMeta(value).label }))
]
const { data, status, refresh } = useFetch<Report>('/api/v1/admin/finance-dashboard', {
  ...inventoryFetch, query: computed(() => ({ ...range.value, interval: interval.value, method: method.value === 'all' ? undefined : method.value }))
})
const report = computed(() => data.value?.data)
const amountColumns = [
  { accessorKey: 'paid', header: 'Penerimaan' }, { accessorKey: 'refund', header: 'Refund selesai' }, { accessorKey: 'net', header: 'Bersih' }
]
const amounts = (row: Report['data']['trend'][number] | Report['data']['by_method'][number]) => ({
  paid: formatRupiah(row.paid_amount), refund: formatRupiah(row.refund_amount), net: formatRupiah(row.net_amount)
})
</script>

<template>
  <section class="space-y-6">
    <header>
      <h1 class="text-2xl font-bold">
        Dashboard Keuangan
      </h1>
      <p class="text-sm text-muted">
        Penerimaan mencakup DP terverifikasi. Penerimaan bersih setelah refund bukan laba.
      </p>
    </header>
    <div class="flex flex-wrap items-end gap-3">
      <UFormField label="Periode transaksi (WIB)">
        <DashboardDateRangePicker v-model="range" />
      </UFormField>
      <UFormField
        label="Cara beli"
        class="shrink-0"
      >
        <StatusSelect
          v-model="method"
          :items="methods"
        />
      </UFormField>
      <UFormField label="Tampilkan per">
        <USelect
          v-model="interval"
          :items="[{ value: 'day', label: 'Hari' }, { value: 'month', label: 'Bulan' }]"
        />
      </UFormField>
    </div>
    <p
      v-if="status === 'pending'"
      role="status"
    >
      Memuat laporan keuangan…
    </p>
    <UEmpty
      v-else-if="status === 'error'"
      title="Laporan keuangan gagal dimuat"
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <template v-else-if="report">
      <div class="grid gap-3 sm:grid-cols-3">
        <UCard
          v-for="(value, label) in { 'Penerimaan terverifikasi': report.paid_amount, 'Refund selesai': report.refund_amount, 'Penerimaan bersih': report.net_amount }"
          :key="label"
        >
          <p class="text-sm text-muted">
            {{ label }}
          </p>
          <p class="text-xl font-bold">
            {{ formatRupiah(value) }}
          </p>
        </UCard>
      </div>
      <UCard>
        <h2 class="mb-3 font-semibold">
          Tren transaksi
        </h2>
        <p
          v-if="report.paid_amount === 0 && report.refund_amount === 0"
          class="text-sm text-muted"
        >
          Tidak ada penerimaan atau refund selesai pada periode ini.
        </p>
        <DashboardFinanceTrend
          v-else
          :points="report.trend"
        />
        <details class="mt-3">
          <summary class="cursor-pointer text-sm font-medium">
            Rincian per periode (WIB)
          </summary>
          <UTable
            :columns="[{ accessorKey: 'period', header: 'Periode mulai' }, ...amountColumns]"
            :data="report.trend.map(row => ({ period: row.period, ...amounts(row) }))"
          />
        </details>
      </UCard>
      <UCard>
        <h2 class="font-semibold">
          Rincian per cara beli
        </h2>
        <UTable
          :columns="[{ accessorKey: 'method', header: 'Cara beli' }, ...amountColumns]"
          :data="report.by_method.map(row => ({ ...row, ...amounts(row) }))"
        >
          <template #method-cell="{ row }">
            <StatusBadge :value="row.original.method" />
          </template>
        </UTable>
      </UCard>
      <UCard>
        <h2 class="font-semibold">
          Piutang saat ini
        </h2>
        <p class="text-sm text-muted">
          Per {{ inventoryTime(report.receivables.as_of) }}, sesuai filter cara beli, bukan periode transaksi.
        </p>
        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
          <div>
            <dt>Belum jatuh tempo</dt><dd class="font-semibold">
              {{ formatRupiah(report.receivables.upcoming_amount) }}
            </dd>
          </div>
          <div>
            <dt>Jatuh tempo / terlambat</dt><dd class="font-semibold">
              {{ formatRupiah(report.receivables.overdue_amount) }}
            </dd>
          </div>
        </dl>
      </UCard>
    </template>
  </section>
</template>
