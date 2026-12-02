<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { formatDateTime, formatSigned } from '~/utils/format'
import { statusMeta } from '~/utils/status'
import { defaultRange } from '~/composables/useDashboard'

type Report = paths['/admin/transaction-reports']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'reporting.transaction.view' })
const { filters, params, changePage, reset, dirty } = useListFilters(
  { method: 'all', from: defaultRange().from, to: defaultRange().to },
  f => ({ ...f, method: f.method === 'all' ? undefined : f.method })
)
const { data, status, refresh } = useFetch<Report>('/api/v1/admin/transaction-reports', { ...inventoryFetch, query: params })
const columns = [
  { accessorKey: 'posted', header: 'Waktu WIB' },
  { accessorKey: 'kind', header: 'Transaksi' },
  { accessorKey: 'method_label', header: 'Cara beli' },
  { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'invoice_number', header: 'Invoice' },
  { accessorKey: 'payment_number', header: 'Pembayaran' },
  { accessorKey: 'refund_number', header: 'Refund' },
  { accessorKey: 'amount_label', header: 'Jumlah', meta: { class: { th: 'text-right', td: 'text-right' } } }
]
const rows = computed(() => (data.value?.data ?? []).map(row => ({
  ...row,
  id: [row.kind, row.payment_number, row.invoice_number, row.refund_number].join('-'),
  posted: formatDateTime(row.posted_at),
  amount_label: formatSigned(row.amount),
  method_label: statusMeta(row.method).label
})))
</script>

<template>
  <AdminPage
    title="Laporan Transaksi"
    description="Jejak uang masuk dan refund selesai untuk audit harian."
  >
    <InventoryListTable
      title="Capture dan refund"
      :rows="rows"
      :columns="columns"
      :status="status"
      :meta="data?.meta"
      :resettable="dirty"
      @page="changePage"
      @retry="refresh()"
      @reset="reset"
    >
      <template #filters>
        <UFormField label="Dari tanggal">
          <UInput
            v-model="filters.from"
            type="date"
          />
        </UFormField>
        <UFormField label="Sampai tanggal">
          <UInput
            v-model="filters.to"
            type="date"
          />
        </UFormField>
        <UFormField
          label="Cara beli"
          class="shrink-0"
        >
          <StatusSelect
            v-model="filters.method"
            :items="[{ value: 'all', label: 'Semua metode' }, ...['ready_stock', 'preorder', 'request_order'].map(value => ({ value, label: statusMeta(value).label }))]"
          />
        </UFormField>
      </template>
      <template #order_number-cell="{ item }">
        <UButton
          :to="`/orders/${item.order_number}`"
          :label="item.order_number"
          variant="link"
          size="sm"
        />
      </template>
      <template #invoice_number-cell="{ item }">
        <UButton
          :to="`/invoices/${item.invoice_number}`"
          :label="item.invoice_number"
          variant="link"
          size="sm"
        />
      </template>
      <template #payment_number-cell="{ item }">
        <UButton
          :to="`/finance/payments/${item.payment_number}`"
          :label="item.payment_number"
          variant="link"
          size="sm"
        />
      </template>
      <template #refund_number-cell="{ item }">
        <UButton
          v-if="item.refund_number"
          :to="`/finance/refunds/${item.refund_number}`"
          :label="item.refund_number"
          variant="link"
          size="sm"
        />
        <span v-else>—</span>
      </template>
      <template #amount_label-cell="{ item }">
        <span :class="item.amount < 0 ? 'text-error' : 'text-success'">{{ item.amount_label }}</span>
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
