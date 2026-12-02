<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { formatDateTime, formatRupiah } from '~/utils/format'
import { statusMeta } from '~/utils/status'

type Page = paths['/admin/refunds']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'refunds.refund.view' })
const { can } = useAdminAuth()
const creating = ref(false)
const statuses = [{ label: 'Semua status', value: 'all' }, ...['REQUESTED', 'UNDER_REVIEW', 'APPROVED', 'PROCESSING', 'FAILED', 'COMPLETED', 'CANCELLED', 'REJECTED'].map(value => ({ label: statusMeta(value).label, value }))]
const { filters, params, changePage, reset, dirty } = useListFilters(
  { status: 'all', order: '' },
  f => ({ status: f.status === 'all' ? undefined : f.status, order: f.order || undefined })
)
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/refunds', { ...inventoryFetch, query: params })
const columns = [
  { accessorKey: 'number', header: 'Nomor' },
  { accessorKey: 'customer_name', header: 'Pelanggan' },
  { accessorKey: 'order_number', header: 'Pesanan' },
  { id: 'payment', header: 'Pembayaran' },
  { accessorKey: 'requested', header: 'Diminta', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'status', header: 'Status' },
  { accessorKey: 'created', header: 'Dibuat' },
  { id: 'actions', header: 'Aksi' }
]
const rows = computed(() => (data.value?.data ?? []).map(row => ({ ...row, id: row.number, requested: formatRupiah(row.requested_amount), created: formatDateTime(row.created_at) })))
</script>

<template>
  <AdminPage
    title="Refund"
    description="Tinjau permintaan pengembalian dana sampai transfer benar-benar terjadi."
  >
    <template #actions>
      <UButton
        v-if="can('refunds.refund.create')"
        label="Ajukan Refund"
        icon="i-lucide-plus"
        @click="creating = true"
      />
    </template>
    <USlideover
      v-if="creating && can('refunds.refund.create')"
      v-model:open="creating"
      title="Ajukan pengembalian dana"
      description="Pilih pesanan, tentukan jumlah dana, lalu tinjau pengajuan sebelum disimpan."
      :ui="{ content: 'sm:max-w-2xl' }"
    >
      <template #body>
        <CaseCreate
          mode="refund"
          @close="creating = false"
          @saved="creating = false; changePage(1); refresh()"
        />
      </template>
    </USlideover>
    <InventoryListTable
      title="Antrean Refund"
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
        <UFormField label="Nomor pesanan">
          <UInput v-model="filters.order" />
        </UFormField>
        <UFormField
          label="Status"
          class="shrink-0"
        >
          <StatusSelect
            v-model="filters.status"
            :items="statuses"
          />
        </UFormField>
      </template>
      <template #payment-cell="{ item }">
        <div class="flex flex-wrap gap-1">
          <UButton
            v-for="payment in item.payment_numbers"
            :key="payment"
            :to="`/finance/payments/${payment}`"
            :label="payment"
            size="xs"
            variant="link"
          />
          <span v-if="!item.payment_numbers.length">—</span>
        </div>
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="{ path: `/finance/refunds/${item.number}`, query: $route.query }"
          :label="`Lihat refund ${item.number}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
    <UCollapsible v-if="can('refunds.shortage.review')">
      <UButton
        variant="outline"
        label="Periksa kekurangan barang dari pemasok"
        trailing-icon="i-lucide-chevron-down"
      />
      <template #content>
        <RefundShortages @decided="refresh()" />
      </template>
    </UCollapsible>
  </AdminPage>
</template>
