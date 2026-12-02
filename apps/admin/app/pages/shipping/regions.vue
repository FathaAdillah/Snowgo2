<script setup lang="ts">
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { regionKindLabels } from '~/utils/labels'

definePageMeta({ permission: 'geography.region.view' })
type Region = { id: number, code: string, name: string, kind: string, parent_code: string | null, active: boolean, komerce_destination_id?: number | null, komerce_destination_label?: string | null }
const { can, csrf } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', kind: 'all', parent: '', active: 'all' }, f => ({
  q: f.q.trim() || undefined,
  kind: f.kind === 'all' ? undefined : f.kind,
  parent: f.parent || undefined,
  active: f.active === 'all' ? undefined : f.active
}))
const { data, status, refresh } = useFetch<{ data: Region[], meta: { page: number, per_page: number, total: number } }>(`${inventoryApi}/regions`, { ...inventoryFetch, query: params })
const parentChoice = (row: Region): RemoteChoice => ({ value: row.code, label: row.name, description: regionKindLabels[row.kind] ?? row.kind })
const columns = [
  { accessorKey: 'code', header: 'Kode' },
  { accessorKey: 'name', header: 'Wilayah' },
  { id: 'kind', header: 'Tingkat' },
  { accessorKey: 'parent_code', header: 'Induk' },
  { accessorKey: 'komerce_destination_label', header: 'Pemetaan Komerce' },
  { accessorKey: 'active', header: 'Status' },
  ...(can('shipping.region.map') ? [{ id: 'actions', header: 'Aksi' }] : [])
]
const selectedRegion = ref<Region>()

// Impor CSV wilayah: unggah berkas staging, tunggu pemindaian, lalu jalankan impor dengan konfirmasi.
const importFile = ref<{ id: string, status: string }>()
const importBusy = ref(false)
const importNotice = ref('')
const action = ref<InventoryAction>()
async function uploadImport(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  if (!file) return
  importBusy.value = true
  importNotice.value = 'Berkas diunggah dan dipindai…'
  try {
    const form = new FormData()
    form.set('owner_type', 'staging')
    form.set('owner_ref', 'regions')
    form.set('collection', 'region_import')
    form.set('file', file)
    const uploaded = await $fetch<{ data: { id: string } }>('/api/v1/admin/files', { method: 'POST', body: form, headers: { 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': crypto.randomUUID() } })
    for (let attempt = 0; attempt < 20; attempt++) {
      const detail = await $fetch<{ data: { id: string, status: string } }>(`/api/v1/admin/files/${uploaded.data.id}`)
      if (detail.data.status === 'READY') {
        importFile.value = detail.data
        importNotice.value = ''
        action.value = { url: `${inventoryApi}/region-imports`, method: 'POST', body: { file_id: detail.data.id }, label: 'Impor daftar wilayah dari CSV ini? Wilayah baru ditambahkan tanpa menghapus yang ada.' }
        return
      }
      if (detail.data.status === 'FAILED') {
        importNotice.value = 'Berkas gagal pemindaian. Periksa isi CSV lalu coba lagi.'
        return
      }
      await new Promise(resolve => setTimeout(resolve, 1500))
    }
    importNotice.value = 'Pemindaian berkas belum selesai. Coba beberapa saat lagi.'
  } catch (error) {
    importNotice.value = authErrorMessage(error)
  } finally {
    importBusy.value = false
    input.value = ''
  }
}
async function saved() {
  action.value = undefined
  importFile.value = undefined
  await refresh()
}
</script>

<template>
  <AdminPage
    title="Wilayah & Pemetaan"
    description="Daftar wilayah pengiriman (provinsi → kabupaten/kota → kecamatan) dan pemetaannya ke wilayah tujuan Komerce agar ongkir provider bisa dihitung."
  >
    <template
      v-if="can('geography.region.import')"
      #actions
    >
      <UFormField>
        <UButton
          as="label"
          icon="i-lucide-upload"
          label="Impor CSV wilayah"
          :loading="importBusy"
        >
          <input
            type="file"
            accept=".csv,text/csv"
            class="sr-only"
            @change="uploadImport"
          >
        </UButton>
      </UFormField>
    </template>
    <UAlert
      v-if="importNotice"
      color="info"
      variant="subtle"
      :title="importNotice"
    />
    <InventoryListTable
      title="Wilayah"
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
          placeholder="Cari nama atau kode wilayah"
          aria-label="Cari wilayah"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <USelect
          v-model="filters.kind"
          aria-label="Tingkat wilayah"
          :items="[{ label: 'Semua tingkat', value: 'all' }, ...Object.entries(regionKindLabels).map(([value, label]) => ({ value, label }))]"
          class="w-auto min-w-44 shrink-0"
        />
        <RemoteSelect
          :model-value="filters.parent ? { value: filters.parent, label: filters.parent } : undefined"
          resource="regions"
          :query="{ active: '1' }"
          :choice="parentChoice"
          placeholder="Wilayah induk"
          aria-label="Filter wilayah induk"
          class="w-64"
          @update:model-value="filters.parent = String(($event as RemoteChoice | undefined)?.value ?? '')"
        />
        <USelect
          v-model="filters.active"
          aria-label="Status wilayah"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: '1' }, { label: 'Tidak aktif', value: '0' }]"
          class="w-auto min-w-36 shrink-0"
        />
      </template>
      <template #komerce_destination_label-header>
        <span class="inline-flex items-center gap-1">
          Pemetaan Komerce
          <UTooltip text="Padanan wilayah ini di sistem Komerce. Wajib dipetakan agar ongkir dan AWB Komerce bisa dihitung untuk kecamatan ini.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template #kind-cell="{ row }">
        {{ regionKindLabels[row.original.kind] ?? row.original.kind }}
      </template>
      <template #parent_code-cell="{ row }">
        {{ row.original.parent_code ?? '—' }}
      </template>
      <template #komerce_destination_label-cell="{ row }">
        {{ row.original.komerce_destination_label || 'Belum dipetakan' }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          v-if="can('shipping.region.map')"
          :label="`${item.komerce_destination_id ? 'Ubah pemetaan' : 'Petakan'} ${item.name}`"
          icon="i-lucide-map-pinned"
          @click="selectedRegion = item"
        />
      </template>
    </InventoryListTable>
    <KomerceRegionMapDialog
      v-if="selectedRegion"
      :region="selectedRegion"
      @cancel="selectedRegion = undefined"
      @saved="selectedRegion = undefined; refresh()"
    />
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="saved"
    />
  </AdminPage>
</template>
