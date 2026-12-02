<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { Supplier } from '~/components/SupplierForm.vue'

type Page = paths['/admin/suppliers']['get']['responses'][200]['content']['application/json']
definePageMeta({ permission: 'procurement.supplier.view' })
const { can } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', active: 'all' }, f => ({
  q: f.q.trim() || undefined, active: f.active === 'all' ? undefined : f.active
}))
const { data, status, refresh } = useFetch<Page>('/api/v1/admin/suppliers', { ...inventoryFetch, query: params })
const editing = ref<Supplier | 'new'>()
const columns = [
  { accessorKey: 'code', header: 'Kode' },
  { accessorKey: 'name', header: 'Vendor' },
  { accessorKey: 'country_code', header: 'Negara' },
  { accessorKey: 'contact_name', header: 'Kontak' },
  { accessorKey: 'active', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <AdminPage
    title="Vendor"
    description="Vendor adalah pemasok tempat staf memesan barang untuk batch pengadaan; satu vendor bisa dipakai di banyak batch."
  >
    <template #actions>
      <UButton
        v-if="can('procurement.supplier.manage')"
        label="Tambah vendor"
        icon="i-lucide-plus"
        @click="editing = 'new'"
      />
    </template>
    <InventoryListTable
      title="Daftar vendor"
      :columns="columns"
      :rows="data?.data ?? []"
      :status="status"
      :meta="data?.meta"
      :resettable="dirty"
      @page="changePage"
      @retry="refresh()"
      @reset="reset"
    >
      <template #filters>
        <UInput
          v-model="filters.q"
          type="search"
          icon="i-lucide-search"
          maxlength="120"
          placeholder="Cari kode atau nama vendor"
          aria-label="Cari vendor"
          class="w-full sm:w-64"
        />
        <StatusSelect
          v-model="filters.active"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: 'true' }, { label: 'Tidak aktif', value: 'false' }]"
        />
      </template>
      <template #country_code-cell="{ row }">
        {{ row.original.country_code ?? '—' }}
      </template>
      <template #contact_name-cell="{ row }">
        {{ row.original.contact_name ?? row.original.email ?? '—' }}
      </template>
      <template #active-cell="{ row }">
        <StatusBadge :value="row.original.active" />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          v-if="can('procurement.supplier.manage')"
          :label="`Edit vendor ${item.name}`"
          icon="i-lucide-pencil"
          @click="editing = item"
        />
      </template>
    </InventoryListTable>
    <SupplierForm
      v-if="editing"
      :supplier="editing === 'new' ? undefined : editing"
      @cancel="editing = undefined"
      @saved="editing = undefined; refresh()"
    />
  </AdminPage>
</template>
