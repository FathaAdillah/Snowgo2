<script setup lang="ts">
import type { TableColumn } from '@nuxt/ui'
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

definePageMeta({ permission: 'catalog.attribute.view' })
type Page = paths['/admin/attributes']['get']['responses'][200]['content']['application/json']
type Attribute = Page['data'][number]
const { can } = useAdminAuth()
const url = `${inventoryApi}/attributes`
const search = ref('')
const active = ref('all')
const { params, changePage } = useInventoryPaging(() => ({ q: search.value.trim() || undefined, active: active.value === 'all' ? undefined : active.value }))
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: params })
const canUpdate = computed(() => can('catalog.attribute.update'))
const canArchive = computed(() => canUpdate.value && can('catalog.attribute.archive'))
const canValues = computed(() => can('catalog.attribute_value.view'))
const columns = computed<TableColumn<Attribute>[]>(() => [
  { accessorKey: 'name', header: 'Atribut' },
  { accessorKey: 'code', header: 'Kode' },
  { accessorKey: 'active', header: 'Status' },
  ...(canUpdate.value || canValues.value ? [{ id: 'actions', header: 'Aksi' }] : [])
])
const open = ref(false)
const editing = ref<Attribute>()
const form = reactive({ name: '', code: '' })
const values = ref<Attribute>()
const valuesOpen = computed({
  get: () => !!values.value,
  set: (next) => {
    if (!next) values.value = undefined
  }
})
const action = ref<InventoryAction>()
function edit(row?: Attribute) {
  editing.value = row
  Object.assign(form, { name: row?.name ?? '', code: row?.code ?? '' })
  open.value = true
}
function submit() {
  const row = editing.value
  const next = { name: form.name.trim(), code: form.code.trim() }
  if (!row) {
    action.value = { url, method: 'POST', body: { ...next, active: true }, label: `Tambah atribut “${next.name}”?` }
    return
  }
  const body = Object.fromEntries(Object.entries(next).filter(([key, value]) => row[key as keyof Attribute] !== value))
  if (Object.keys(body).length) action.value = { url: `${url}/${row.id}`, method: 'PATCH', body, label: `Simpan perubahan atribut “${row.name}”?` }
  else open.value = false
}
function toggle(row: Attribute) {
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan kembali'} atribut “${row.name}”?` }
}
async function saved() {
  action.value = undefined
  open.value = false
  await refresh()
}
</script>

<template>
  <AdminPage
    title="Atribut"
    description="Pilihan varian seperti ukuran dan warna. Nilai dikelola di dalam atributnya."
  >
    <template
      v-if="can('catalog.attribute.create')"
      #actions
    >
      <UButton
        icon="i-lucide-plus"
        label="Tambah atribut"
        @click="edit()"
      />
    </template>
    <InventoryListTable
      title="Daftar atribut"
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
          placeholder="Cari nama atribut"
          aria-label="Cari atribut"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <USelect
          v-model="active"
          aria-label="Status atribut"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: '1' }, { label: 'Diarsipkan', value: '0' }]"
          class="w-40"
        />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          v-if="canValues"
          :label="`Kelola nilai ${item.name}`"
          icon="i-lucide-list"
          @click="values = item"
        />
        <AdminRowAction
          v-if="canUpdate"
          :label="`Ubah atribut ${item.name}`"
          icon="i-lucide-pencil"
          @click="edit(item)"
        />
        <AdminRowAction
          v-if="canUpdate && (!item.active || canArchive)"
          :label="`${item.active ? 'Arsipkan' : 'Aktifkan kembali'} atribut ${item.name}`"
          :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
          :color="item.active ? 'error' : 'neutral'"
          @click="toggle(item)"
        />
      </template>
    </InventoryListTable>
    <USlideover
      v-model:open="valuesOpen"
      :title="`Nilai ${values?.name ?? ''}`"
      description="Pilihan yang dapat dipakai varian produk."
    >
      <template #body>
        <CatalogAttributeValues
          v-if="values"
          :attribute="values"
        />
      </template>
    </USlideover>
    <AdminFormModal
      v-model:open="open"
      :title="editing ? 'Ubah atribut' : 'Tambah atribut'"
      :description="editing?.name ?? 'Atribut baru untuk pilihan varian.'"
      :disabled="!form.name.trim() || !form.code.trim()"
      @submit="submit"
    >
      <UFormField
        label="Nama"
        required
      >
        <UInput
          v-model="form.name"
          required
          maxlength="120"
          placeholder="Misal: Ukuran"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Kode"
        required
        help="Pengenal singkat tanpa spasi."
      >
        <UInput
          v-model="form.code"
          required
          maxlength="64"
          placeholder="Misal: SIZE"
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
  </AdminPage>
</template>
