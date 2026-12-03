<script setup lang="ts">
import { statusMeta } from '~/utils/status'

import type { TableColumn } from '@nuxt/ui'
import type { InventoryAction, InventoryList, Warehouse } from '~/composables/useInventory'

const emit = defineEmits<{ edit: [warehouse: Warehouse] }>()
const { can } = useAdminAuth()
const search = ref('')
const active = ref('all')
const { params, changePage } = useInventoryPaging(() => ({ q: search.value.trim() || undefined, active: active.value === 'all' ? undefined : active.value }))
const { data, status, refresh } = useFetch<InventoryList<'/admin/warehouses'>>(`${inventoryApi}/warehouses`, { ...inventoryFetch, query: params })
defineExpose({ refresh })
const action = ref<InventoryAction>()
const canEdit = computed(() => can('inventory.warehouse.update'))
const canMap = computed(() => can('geography.region.view') && can('shipping.region.map'))
const mapping = ref<Warehouse>()
const columns = computed<TableColumn<Warehouse>[]>(() => [
  { accessorKey: 'code', header: 'Kode' }, { accessorKey: 'name', header: 'Nama' },
  { accessorKey: 'district_name', header: 'Kecamatan' }, { accessorKey: 'address', header: 'Alamat' },
  { id: 'sender', header: 'Kontak pengirim' }, { id: 'destination', header: 'Wilayah kirim' }, { id: 'status', header: 'Status' },
  ...(canEdit.value || canMap.value ? [{ id: 'actions', header: 'Aksi' }] : [])
])
function changeStatus(w: Warehouse) {
  if (!canEdit.value || (w.active && !can('inventory.warehouse.archive'))) return
  action.value = { url: `${inventoryApi}/warehouses/${w.id}`, method: 'PATCH', body: { active: !w.active }, label: `${w.active ? 'Arsipkan' : 'Aktifkan'} gudang ${w.code}?` }
}
async function saved() {
  action.value = undefined
  await refresh()
  if (data.value && data.value.meta.page > data.value.meta.last_page) changePage(data.value.meta.last_page)
}
</script>

<template>
  <InventoryListTable
    title="Daftar gudang"
    :columns="columns"
    :rows="data?.data ?? []"
    :status="status"
    :meta="data?.meta"
    @page="changePage"
    @retry="refresh()"
  >
    <template #filters>
      <UInput
        v-model="search"
        type="search"
        icon="i-lucide-search"
        placeholder="Cari kode atau nama gudang"
        aria-label="Cari gudang"
        maxlength="120"
      />
      <StatusSelect
        v-model="active"
        aria-label="Status gudang"
        :items="[{ label: 'Semua status', value: 'all' }, ...['1', '0'].map(value => ({ label: statusMeta(value).label, value }))]"
      />
    </template>
    <template #status="{ item }">
      <StatusBadge :value="item.is_default ? 'DEFAULT' : item.active ? true : 'ARCHIVED'" />
    </template>
    <template #sender-cell="{ item }">
      <p>{{ item.sender_phone || 'Telepon belum diisi' }}</p>
      <p class="text-sm text-muted">
        {{ item.sender_email || 'Email belum diisi' }}
      </p>
    </template>
    <template #destination-cell="{ item }">
      <span :class="item.komerce_destination_label ? '' : 'text-warning'">
        {{ item.komerce_destination_label || 'Belum dipetakan' }}
      </span>
    </template>
    <template #actions="{ item }">
      <div
        v-if="canEdit || canMap"
        class="flex gap-2"
      >
        <AdminRowAction
          v-if="canEdit"
          :label="`Edit gudang ${item.code}`"
          icon="i-lucide-pencil"
          @click="emit('edit', item)"
        />
        <AdminRowAction
          v-if="canEdit && (!item.active || can('inventory.warehouse.archive'))"
          :color="item.active ? 'error' : 'neutral'"
          :label="`${item.active ? 'Arsipkan' : 'Aktifkan'} gudang ${item.code}`"
          :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
          @click="changeStatus(item)"
        />
        <UButton
          v-if="canMap"
          label="Petakan wilayah kirim"
          icon="i-lucide-map-pin"
          variant="outline"
          color="neutral"
          @click="mapping = item"
        />
      </div>
    </template>
  </InventoryListTable>
  <KomerceRegionMapDialog
    v-if="mapping"
    :region="{ id: mapping.district_id, code: mapping.district_code, name: mapping.district_name, komerce_destination_label: mapping.komerce_destination_label }"
    @cancel="mapping = undefined"
    @saved="mapping = undefined; refresh()"
  />
  <ConfirmAdminAction
    v-if="action"
    :action="action"
    @cancel="action = undefined"
    @saved="saved"
  />
</template>
