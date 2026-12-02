<script setup lang="ts">
// Business composition: list + create/edit dialog shared by categories, brands, collections and tags.
import type { TableColumn } from '@nuxt/ui'
import type { InventoryAction } from '~/composables/useInventory'
import { slugify } from '~/utils/labels'

type Row = { id: number, name: string, slug: string, active: boolean, parent_id?: number | null, description?: string | null }
const props = defineProps<{
  /** API list path: categories, brands, collections or tags. */
  resource: 'categories' | 'brands' | 'collections' | 'tags'
  /** Permission prefix such as `catalog.category`. */
  grant: string
  /** Singular noun for buttons and dialogs, lower-case. */
  noun: string
  hierarchical?: boolean
  /** The resource stores a description (categories and collections). */
  describable?: boolean
}>()
const { can } = useAdminAuth()
const url = `${inventoryApi}/${props.resource}`
const search = ref('')
const active = ref('all')
const { params, changePage } = useInventoryPaging(() => ({ q: search.value.trim() || undefined, active: active.value === 'all' ? undefined : active.value }))
const { data, status, refresh } = useFetch<{ data: Row[], meta: { page: number, per_page: number, total: number, last_page: number } }>(url, { ...inventoryFetch, query: params })
// Parent names for the hierarchy column and picker; taxonomy trees stay well below one page of 100.
const { data: parents, refresh: refreshParents } = useFetch<{ data: Row[] }>(url, { ...inventoryFetch, query: { per_page: 100 }, immediate: !!props.hierarchical, key: `${props.resource}-parents` })
const parentName = (id?: number | null) => id == null ? '—' : parents.value?.data.find(row => row.id === id)?.name ?? '—'
const canCreate = computed(() => can(`${props.grant}.create`))
const canUpdate = computed(() => can(`${props.grant}.update`))
const canArchive = computed(() => canUpdate.value && can(`${props.grant}.archive`))
const columns = computed<TableColumn<Row>[]>(() => [
  { accessorKey: 'name', header: 'Nama' },
  { accessorKey: 'slug', header: 'Slug URL' },
  ...(props.hierarchical ? [{ id: 'parent', header: 'Induk' }] : []),
  { accessorKey: 'active', header: 'Status' },
  ...(canUpdate.value ? [{ id: 'actions', header: 'Aksi' }] : [])
])

const open = ref(false)
const editing = ref<Row>()
const form = reactive({ name: '', slug: '', description: '', parent_id: 'none' })
const slugTouched = ref(false)
const action = ref<InventoryAction>()
function edit(row?: Row) {
  editing.value = row
  Object.assign(form, { name: row?.name ?? '', slug: row?.slug ?? '', description: row?.description ?? '', parent_id: row?.parent_id ? String(row.parent_id) : 'none' })
  slugTouched.value = !!row
  open.value = true
}
watch(() => form.name, (name) => {
  if (!slugTouched.value) form.slug = slugify(name)
})
const parentItems = computed(() => [
  { value: 'none', label: 'Tanpa induk (tingkat teratas)' },
  ...(parents.value?.data ?? []).filter(row => row.active && row.id !== editing.value?.id).map(row => ({ value: String(row.id), label: row.name }))
])
function submit() {
  const row = editing.value
  const next: Record<string, unknown> = { name: form.name.trim(), slug: form.slug.trim() }
  if (props.hierarchical) next.parent_id = form.parent_id === 'none' ? null : Number(form.parent_id)
  if (props.describable) next.description = form.description.trim() || null
  if (!row) {
    action.value = { url, method: 'POST', body: { ...next, active: true }, label: `Tambah ${props.noun} “${next.name}”?` }
    return
  }
  const before: Record<string, unknown> = { ...row, parent_id: row.parent_id ?? null, description: row.description ?? null }
  const body = Object.fromEntries(Object.entries(next).filter(([key, value]) => before[key] !== value))
  if (Object.keys(body).length) action.value = { url: `${url}/${row.id}`, method: 'PATCH', body, label: `Simpan perubahan ${props.noun} “${row.name}”?` }
  else open.value = false
}
function toggle(row: Row) {
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan kembali'} ${props.noun} “${row.name}”?` }
}
async function saved() {
  action.value = undefined
  open.value = false
  await Promise.all([refresh(), props.hierarchical ? refreshParents() : undefined])
}
</script>

<template>
  <div>
    <InventoryListTable
      :title="`Daftar ${noun}`"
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
          :placeholder="`Cari nama ${noun}`"
          :aria-label="`Cari ${noun}`"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <USelect
          v-model="active"
          :aria-label="`Status ${noun}`"
          :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: '1' }, { label: 'Diarsipkan', value: '0' }]"
          class="w-40"
        />
        <UButton
          v-if="canCreate"
          icon="i-lucide-plus"
          :label="`Tambah ${noun}`"
          class="ms-auto"
          @click="edit()"
        />
      </template>
      <template #parent-cell="{ row }">
        {{ parentName(row.original.parent_id) }}
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :label="`Ubah ${noun} ${item.name}`"
          icon="i-lucide-pencil"
          @click="edit(item)"
        />
        <AdminRowAction
          v-if="!item.active || canArchive"
          :label="`${item.active ? 'Arsipkan' : 'Aktifkan kembali'} ${noun} ${item.name}`"
          :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
          :color="item.active ? 'error' : 'neutral'"
          @click="toggle(item)"
        />
      </template>
    </InventoryListTable>
    <AdminFormModal
      v-model:open="open"
      :title="editing ? `Ubah ${noun}` : `Tambah ${noun}`"
      :description="editing ? editing.name : `Lengkapi data ${noun} baru.`"
      :disabled="!form.name.trim() || !form.slug.trim()"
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
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Slug URL"
        required
        help="Huruf kecil, angka dan tanda hubung. Dipakai pada alamat storefront."
      >
        <UInput
          v-model="form.slug"
          required
          maxlength="160"
          pattern="[a-z0-9]+(-[a-z0-9]+)*"
          class="w-full"
          @input="slugTouched = true"
        />
      </UFormField>
      <UFormField
        v-if="hierarchical"
        label="Induk"
        class="sm:col-span-2"
      >
        <USelect
          v-model="form.parent_id"
          :items="parentItems"
          class="w-full"
        />
      </UFormField>
      <UFormField
        v-if="describable"
        label="Deskripsi"
        class="sm:col-span-2"
      >
        <UTextarea
          v-model="form.description"
          :rows="3"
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
  </div>
</template>
