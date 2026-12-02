<script setup lang="ts">
import type { InvoicePage } from '~/composables/useInvoices'
import { invoiceMoney, invoicePurpose, invoiceStatus, invoicesApi } from '~/composables/useInvoices'
import { formatDateTime } from '~/utils/format'

definePageMeta({ permission: 'invoicing.invoice.view' })
useHead({ title: 'Invoice · Snowego Admin' })
const { filters, params, changePage, reset, dirty } = useListFilters({ order: '', status: 'all' }, f => ({
  order: f.order.trim() || undefined, status: f.status === 'all' ? undefined : f.status
}))
const { data, status, refresh } = useFetch<InvoicePage>(invoicesApi, { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? []).map(r => ({ ...r, id: r.number })))
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = [
  { accessorKey: 'number', header: 'Invoice' },
  { accessorKey: 'order_number', header: 'Pesanan' },
  { accessorKey: 'purpose', header: 'Jenis' },
  { accessorKey: 'total_amount', header: 'Total', meta: right },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'due_at', header: 'Jatuh tempo' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <AdminPage
    title="Invoice"
    description="Invoice adalah dokumen tagihan resmi untuk pelanggan; dari sini staf memantau pembayaran, mengunduh PDF, atau menerbitkan pengganti."
  >
    <InventoryListTable
      title="Daftar invoice"
      :columns="columns"
      :rows="rows"
      :status="status"
      :meta="data?.meta"
      :resettable="dirty"
      @page="changePage"
      @retry="refresh()"
      @reset="reset"
    >
      <template #filters>
        <UInput
          v-model="filters.order"
          type="search"
          icon="i-lucide-search"
          maxlength="40"
          placeholder="Nomor pesanan lengkap"
          aria-label="Cari pesanan"
          class="w-full sm:w-64"
        />
        <StatusSelect
          v-model="filters.status"
          :items="[{ label: 'Semua status', value: 'all' }, ...Object.entries(invoiceStatus).map(([value, label]) => ({ value, label }))]"
        />
      </template>
      <template #number-cell="{ row }">
        <ULink
          :to="`/invoices/${row.original.number}`"
          class="font-medium"
        >
          {{ row.original.number }}
        </ULink>
      </template>
      <template #order_number-cell="{ row }">
        <ULink :to="`/orders/${row.original.order_number}`">
          {{ row.original.order_number }}
        </ULink>
      </template>
      <template #purpose-cell="{ row }">
        {{ invoicePurpose[row.original.purpose] }}
      </template>
      <template #total_amount-cell="{ row }">
        {{ invoiceMoney(row.original.total_amount) }}
      </template>
      <template #status-cell="{ row }">
        <StatusBadge :value="row.original.status" />
      </template>
      <template #due_at-cell="{ row }">
        {{ formatDateTime(row.original.due_at) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/invoices/${item.number}`"
          :label="`Lihat invoice ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
