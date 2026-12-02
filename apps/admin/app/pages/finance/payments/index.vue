<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { invoiceMoney } from '~/composables/useInvoices'
import { formatDateTime } from '~/utils/format'
import { statusMeta } from '~/utils/status'

type Page = paths['/admin/payments']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'payments.payment.view' })
const { filters, params, changePage, reset, dirty } = useListFilters(
  { order: '', status: 'all', from: '', to: '' },
  f => ({ order: f.order || undefined, status: f.status === 'all' ? undefined : f.status, from: f.from || undefined, to: f.to || undefined })
)
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/payments', { ...inventoryFetch, query: params })
const rows = computed(() => (data.value?.data ?? []).map(p => ({
  ...p,
  id: p.number,
  nominal: invoiceMoney(p.amount),
  method_label: p.provider === 'MANUAL' ? 'Transfer manual' : `${p.provider} ${p.channel ?? ''}`.trim(),
  references: [...(p.order_numbers ?? []), ...p.invoice_numbers]
})))
const states = ['UNPAID', 'WAITING_CONFIRMATION', 'UNDER_REVIEW', 'REJECTED', 'CANCELLED', 'EXPIRED', 'PAID', 'PARTIALLY_REFUNDED', 'REFUNDED']
const columns = [
  { accessorKey: 'number', header: 'Pembayaran' },
  { accessorKey: 'customer_name', header: 'Pelanggan' },
  { id: 'references', header: 'Referensi' },
  { accessorKey: 'method_label', header: 'Metode' },
  { accessorKey: 'nominal', header: 'Jumlah', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'created_at', header: 'Dibuat' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <AdminPage
    title="Pembayaran"
    description="Periksa uang masuk dan cocokkan bukti transfer sebelum invoice dilunasi."
  >
    <InventoryListTable
      title="Antrean pembayaran"
      :status="status"
      :rows="rows"
      :meta="data?.meta"
      :columns="columns"
      :resettable="dirty"
      @retry="refresh()"
      @page="changePage"
      @reset="reset"
    >
      <template #filters>
        <UFormField label="Nomor pesanan">
          <UInput v-model="filters.order" />
        </UFormField>
        <UFormField
          label="Status"
          class="shrink-0"
        >
          <StatusSelect
            v-model="filters.status"
            :items="[{ label: 'Semua status', value: 'all' }, ...states.map(value => ({ label: statusMeta(value).label, value }))]"
          />
        </UFormField>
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
      </template>
      <template #references-cell="{ item }">
        <div class="flex flex-wrap gap-2">
          <UButton
            v-for="order in item.order_numbers"
            :key="`o-${order}`"
            :to="`/orders/${order}`"
            :label="order"
            size="xs"
            variant="link"
          />
          <UButton
            v-for="invoice in item.invoice_numbers"
            :key="`i-${invoice}`"
            :to="`/invoices/${invoice}`"
            :label="invoice"
            size="xs"
            variant="link"
          />
          <span v-if="!item.references.length">—</span>
        </div>
      </template>
      <template #created_at-cell="{ item }">
        {{ formatDateTime(item.created_at) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="{ path: `/finance/payments/${item.number}`, query: $route.query }"
          :label="`Lihat pembayaran ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
