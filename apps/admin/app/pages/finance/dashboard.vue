<script setup lang="ts">
import { defaultRange } from '~/composables/useDashboard'
import { formatDate, formatRupiah } from '~/utils/format'
import { inventoryTime } from '~/composables/useInventory'
import { statusMeta } from '~/utils/status'
import type { paths } from '@snowego/api-types'

definePageMeta({ permission: 'reporting.finance.view' })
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
const kpis = computed(() => report.value
  ? [
      { label: 'Pembayaran diterima', value: report.value.paid_amount, help: 'Uang yang sudah diverifikasi pada periode ini.' },
      { label: 'Refund selesai', value: report.value.refund_amount, help: 'Dana yang sudah benar-benar dikembalikan.' },
      { label: 'Penerimaan bersih', value: report.value.net_amount, help: 'Pembayaran diterima dikurangi refund; ini bukan laba.' },
      { label: 'Piutang jatuh tempo', value: report.value.receivables.upcoming_amount, help: 'Invoice aktif yang belum lewat jatuh tempo.' },
      { label: 'Lewat jatuh tempo', value: report.value.receivables.overdue_amount, help: 'Piutang yang perlu ditindaklanjuti sekarang.' }
    ]
  : [])
const amountColumns = [
  { accessorKey: 'paid', header: 'Penerimaan' }, { accessorKey: 'refund', header: 'Refund selesai' }, { accessorKey: 'net', header: 'Bersih' }
]
const amounts = (row: Report['data']['trend'][number] | Report['data']['by_method'][number]) => ({
  paid: formatRupiah(row.paid_amount), refund: formatRupiah(row.refund_amount), net: formatRupiah(row.net_amount)
})
</script>

<template>
  <AdminPage
    title="Dashboard Keuangan"
    description="Pantau uang masuk, refund, dan piutang yang perlu ditagih. Penerimaan bersih bukan laba karena belum memperhitungkan biaya."
  >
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
      <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <UCard
          v-for="kpi in kpis"
          :key="kpi.label"
        >
          <div class="flex items-center gap-1">
            <p class="text-sm text-muted">
              {{ kpi.label }}
            </p>
            <UTooltip :text="kpi.help">
              <UIcon
                name="i-lucide-info"
                class="size-4 text-muted"
              />
            </UTooltip>
          </div>
          <p class="text-xl font-bold">
            {{ formatRupiah(kpi.value) }}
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
            :data="report.trend.map(row => ({ period: formatDate(row.period), ...amounts(row) }))"
          />
        </details>
      </UCard>
      <UCard>
        <h2 class="font-semibold">
          Berdasarkan cara beli
        </h2>
        <UTable
          :columns="[{ accessorKey: 'method', header: 'Cara beli' }, ...amountColumns]"
          :data="report.by_method.map(row => ({ method: statusMeta(row.method).label, ...amounts(row) }))"
        />
      </UCard>
      <p class="text-xs text-muted">
        Posisi piutang per {{ inventoryTime(report.receivables.as_of) }}. Penerimaan bersih hanya arus kas dan bukan laba.
      </p>
    </template>
  </AdminPage>
</template>
