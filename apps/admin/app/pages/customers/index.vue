<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { formatDate } from '~/utils/format'

type Page = paths['/admin/customers']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'customers.customer.view' })
const { filters, params, changePage, reset, dirty } = useListFilters(
  { q: '', active: 'all' },
  f => ({ q: f.q || undefined, active: f.active === 'all' ? undefined : f.active })
)
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/customers', { ...inventoryFetch, query: params })
const columns = [
  { accessorKey: 'display_name', header: 'Pelanggan' },
  { accessorKey: 'email', header: 'Email' },
  { accessorKey: 'order_count', header: 'Pesanan', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'created', header: 'Bergabung' },
  { accessorKey: 'active', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
]
const rows = computed(() => (data.value?.data ?? []).map(row => ({ ...row, created: formatDate(row.created_at) })))
</script>

<template>
  <AdminPage
    title="Daftar Pelanggan"
    description="Cari pelanggan dan buka riwayat transaksinya dari satu tempat."
  >
    <InventoryListTable
      title="Pelanggan"
      :rows="rows"
      :status="status"
      :meta="data?.meta"
      :columns="columns"
      :resettable="dirty"
      @retry="refresh()"
      @page="changePage"
      @reset="reset"
    >
      <template #filters>
        <UFormField label="Cari nama atau email">
          <UInput v-model="filters.q" />
        </UFormField>
        <UFormField label="Status">
          <StatusSelect
            v-model="filters.active"
            :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: 'true' }, { label: 'Tidak aktif', value: 'false' }]"
          />
        </UFormField>
      </template>
      <template #display_name-cell="{ item }">
        <div class="flex items-center gap-2">
          <UAvatar
            :alt="item.display_name"
            size="sm"
          />
          <span class="font-medium">{{ item.display_name }}</span>
        </div>
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :to="`/customers/${item.id}`"
          :label="`Lihat pelanggan ${item.display_name}`"
          icon="i-lucide-eye"
        />
      </template>
    </InventoryListTable>
  </AdminPage>
</template>
