<script setup lang="ts">
import type { InventoryAction } from '~/composables/useInventory'
import { formatBps } from '~/utils/format'

type Row = { id: number, code: string, name: string, active: boolean, rate_bps?: number }
const props = withDefaults(defineProps<{
  resource: 'units' | 'tax-classes'
  grant: 'geography.unit' | 'geography.tax'
  title: string
  description: string
  /** Tax classes carry a percentage rate stored as basis points. */
  rate?: boolean
}>(), { rate: false })
const { can } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '', active: 'all' }, f => ({
  q: f.q.trim() || undefined, active: f.active === 'all' ? undefined : f.active
}))
const url = `${inventoryApi}/${props.resource}`
const { data, status, refresh } = useFetch<{ data: Row[], meta: { page: number, per_page: number, total: number } }>(url, { ...inventoryFetch, query: params })
const right = { class: { th: 'text-right', td: 'text-right' } }
const columns = computed(() => [
  { accessorKey: 'code', header: 'Kode' },
  { accessorKey: 'name', header: 'Nama' },
  ...(props.rate ? [{ accessorKey: 'rate_bps', header: 'Tarif', meta: right }] : []),
  { accessorKey: 'active', header: 'Status' },
  ...(can(`${props.grant}.update`) ? [{ id: 'actions', header: 'Aksi' }] : [])
])
const open = ref(false)
const editing = ref<Row>()
const draft = ref({ code: '', name: '', percent: '' })
const action = ref<InventoryAction>()
const allowed = (key: string) => can(`${props.grant}.${key}`)
function edit(row?: Row) {
  editing.value = row
  draft.value = { code: row?.code ?? '', name: row?.name ?? '', percent: row?.rate_bps != null ? String(row.rate_bps / 100) : '' }
  open.value = true
}
function submit() {
  const id = editing.value?.id
  const body: Record<string, unknown> = { code: draft.value.code.trim(), name: draft.value.name.trim() }
  if (props.rate) body.rate_bps = Math.round(Number(draft.value.percent) * 100)
  action.value = { url: id ? `${url}/${id}` : url, method: id ? 'PATCH' : 'POST', body: id ? body : { ...body, active: true }, label: `${id ? 'Ubah' : 'Buat'} ${props.title} ${draft.value.code}` }
}
function toggle(row: Row) {
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Nonaktifkan' : 'Aktifkan'} ${props.title} ${row.code}` }
}
async function saved() {
  action.value = undefined
  open.value = false
  editing.value = undefined
  await refresh()
}
</script>

<template>
  <section class="space-y-4">
    <p class="text-sm text-muted">
      {{ description }}
    </p>
    <InventoryListTable
      :title="title"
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
          :placeholder="`Cari ${title.toLowerCase()}`"
          :aria-label="`Cari ${title}`"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <USelect
          v-model="filters.active"
          aria-label="Status"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: '1' }, { label: 'Tidak aktif', value: '0' }]"
          class="w-auto min-w-36 shrink-0"
        />
        <UButton
          v-if="allowed('create')"
          icon="i-lucide-plus"
          :label="`Tambah ${title.toLowerCase()}`"
          class="ms-auto"
          @click="edit()"
        />
      </template>
      <template
        v-if="rate"
        #rate_bps-header
      >
        <span class="inline-flex items-center gap-1">
          Tarif
          <UTooltip text="Besaran pajak dalam persen dari harga jual. Disimpan presisi ke basis poin (bps): 1% = 100 bps.">
            <UIcon
              name="i-lucide-info"
              class="size-4 text-muted"
            />
          </UTooltip>
        </span>
      </template>
      <template
        v-if="rate"
        #rate_bps-cell="{ row }"
      >
        {{ formatBps(row.original.rate_bps) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :label="`Edit ${title} ${item.code}`"
          icon="i-lucide-pencil"
          @click="edit(item)"
        /><AdminRowAction
          :label="`${item.active ? 'Nonaktifkan' : 'Aktifkan'} ${title} ${item.code}`"
          :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
          :color="item.active ? 'error' : 'neutral'"
          @click="toggle(item)"
        />
      </template>
    </InventoryListTable>
    <AdminFormModal
      v-if="open"
      v-model:open="open"
      :title="`${editing ? 'Ubah' : 'Tambah'} ${title.toLowerCase()}`"
      submit-label="Tinjau"
      @submit="submit"
    >
      <UFormField
        label="Kode"
        required
      >
        <UInput
          v-model="draft.code"
          required
          maxlength="24"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Nama"
        required
      >
        <UInput
          v-model="draft.name"
          required
          maxlength="80"
          class="w-full"
        />
      </UFormField>
      <UFormField
        v-if="rate"
        label="Tarif (%)"
        required
        hint="Isi dalam persen, misalnya 11 untuk PPN 11%."
      >
        <UInput
          v-model="draft.percent"
          type="number"
          min="0"
          max="100"
          step="0.01"
          required
          class="w-full"
        />
      </UFormField>
    </AdminFormModal>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </section>
</template>
