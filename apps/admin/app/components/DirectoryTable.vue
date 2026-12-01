<script setup lang="ts">
import type { DirectoryPage, DirectorySource } from '~/composables/useDirectories'

type RegionRow = { id: number, code: string, name: string, komerce_destination_id?: number | null, komerce_destination_label?: string | null }
const { source } = defineProps<{ source: DirectorySource }>()
const page = ref(1)
const { data, status, refresh } = useFetch<DirectoryPage>(() => `${inventoryApi}/${source.endpoint}`, { ...inventoryFetch, query: { page } })
const rows = computed(() => (data.value?.data ?? []).map(row => ({ ...row, id: 'id' in row ? row.id : row.number })))
const { can } = useAdminAuth()
const { data: publicModes } = useFetch<{ data: { payment: string, shipping: string } }>('/api/v1/provider-modes', {
  ...inventoryFetch,
  immediate: source.endpoint === 'regions'
})
const mappingEnabled = computed(() => source.endpoint === 'regions'
  && publicModes.value?.data.shipping === 'rajaongkir'
  && can('shipping.region.map'))
const columns = computed(() => mappingEnabled.value
  ? [...source.columns, { accessorKey: 'komerce_destination_label', header: 'Pemetaan Komerce' }, { id: 'actions', header: 'Aksi' }]
  : source.columns)
const selectedRegion = ref<RegionRow>()
const regionRow = (row: unknown) => row as RegionRow
</script>

<template>
  <InventoryListTable
    :title="source.title"
    :columns="columns"
    :rows="rows"
    :status="status"
    :meta="data?.meta"
    @page="page = $event"
    @retry="refresh()"
  >
    <template #komerce_destination_label-cell="{ item }">
      <span>{{ regionRow(item).komerce_destination_label || 'Belum dipetakan' }}</span>
    </template>
    <template #actions="{ item }">
      <UButton
        v-if="mappingEnabled"
        size="sm"
        variant="outline"
        :label="regionRow(item).komerce_destination_id ? 'Ubah pemetaan' : 'Petakan'"
        @click="selectedRegion = regionRow(item)"
      />
    </template>
  </InventoryListTable>
  <KomerceRegionMapDialog
    v-if="selectedRegion"
    :region="selectedRegion"
    @cancel="selectedRegion = undefined"
    @saved="selectedRegion = undefined; refresh()"
  />
</template>
