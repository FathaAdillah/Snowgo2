<script setup lang="ts">
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'

export type MasterField = {
  label: string
  kind?: 'text' | 'number' | 'money' | 'remote'
  resource?: string
  query?: Record<string, string | number | undefined>
  choice?: (row: never) => RemoteChoice
  initial?: (row: Record<string, unknown>) => RemoteChoice | undefined
  hint?: string
  /** Cannot be changed after creation (API rejects relation changes on edit). */
  createOnly?: boolean
}
type Column = { key: string, header: string, format?: (row: Record<string, unknown>) => string, align?: 'right' }
type Row = { id: number, active: boolean } & Record<string, string | number | boolean>

const props = defineProps<{
  resource: string
  grant: string
  title: string
  fields: Record<string, MasterField | string>
  columns?: Column[]
  searchPlaceholder?: string
}>()
const spec = (field: MasterField | string): MasterField => typeof field === 'string' ? { label: field } : field
const specs = computed(() => Object.entries(props.fields).map(([key, value]) => ({ key, ...spec(value) })))
const tableColumns = computed(() => [
  ...((props.columns ?? specs.value.map(f => ({ key: f.key, header: f.label }))) as Column[]).map(column => ({
    accessorKey: column.key,
    header: column.header,
    ...(column.align === 'right' ? { meta: { class: { th: 'text-right', td: 'text-right' } } } : {})
  })),
  { accessorKey: 'active', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
])
const displayRows = computed<Row[]>(() => (data.value?.data ?? []).map((row) => {
  const copy: Record<string, unknown> = { ...row }
  for (const column of props.columns ?? []) {
    if (column.format) copy[column.key] = column.format(row)
  }
  return copy as Row
}))

const { can } = useAdminAuth()
const { filters, params, changePage, reset, dirty } = useListFilters({ q: '' }, f => ({ q: f.q.trim() || undefined }))
const url = `${inventoryApi}/${props.resource}`
const { data, status, refresh } = useFetch<{ data: Row[], meta: { page: number, per_page: number, total: number } }>(url, { ...inventoryFetch, query: params })
const allowed = (key: string) => can(`${props.grant}.manage`) && can(`${props.grant}.${key}`)
const editing = ref<Row>()
const open = ref(false)
const draft = ref<Record<string, string | number | RemoteChoice | undefined>>({})
const action = ref<InventoryAction>()
function edit(row?: Row) {
  editing.value = row
  draft.value = Object.fromEntries(specs.value.map((f) => {
    if (f.kind === 'remote') {
      return [f.key, row ? f.initial?.(row) : undefined]
    }
    return [f.key, row?.[f.key] ?? '']
  }))
  open.value = true
}
function submit() {
  const id = editing.value?.id
  const body = Object.fromEntries(specs.value.filter(f => !id || !f.createOnly).map((f) => {
    const value = draft.value[f.key]
    if (f.kind === 'remote') return [f.key, Number((value as RemoteChoice)?.value)]
    if (f.kind === 'text') return [f.key, String(value).trim()]
    return [f.key, Number(value)]
  }))
  action.value = { url: id ? `${url}/${id}` : url, method: id ? 'PATCH' : 'POST', body: id ? body : { ...body, active: true }, label: `${id ? `Ubah` : 'Buat'} ${props.title}` }
}
function toggle(row: Row) {
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan'} ${props.title} ${row.name ?? ''}` }
}
async function saved() {
  action.value = undefined
  open.value = false
  editing.value = undefined
  await refresh()
}
</script>

<template>
  <section class="space-y-5">
    <InventoryListTable
      :title="title"
      :columns="tableColumns"
      :rows="displayRows"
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
          :placeholder="searchPlaceholder ?? 'Cari nama atau kode'"
          :aria-label="`Cari ${title}`"
          maxlength="120"
          class="w-full sm:w-72"
        />
        <UButton
          v-if="allowed('create')"
          icon="i-lucide-plus"
          :label="`Tambah ${title.toLowerCase()}`"
          class="ms-auto"
          @click="edit()"
        />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          v-if="allowed('update')"
          :label="`Edit ${title} ${item.name ?? item.id}`"
          icon="i-lucide-pencil"
          @click="edit(item)"
        /><AdminRowAction
          v-if="allowed('update') && (!item.active || allowed('archive'))"
          :label="`${item.active ? 'Arsipkan' : 'Aktifkan'} ${title} ${item.name ?? item.id}`"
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
        v-for="field in specs"
        :key="field.key"
        :label="field.label"
        :hint="field.hint"
        required
      >
        <RemoteSelect
          v-if="field.kind === 'remote'"
          v-model="draft[field.key] as RemoteChoice | undefined"
          :resource="field.resource!"
          :query="field.query"
          :choice="field.choice!"
          :disabled="!!editing && field.createOnly"
        />
        <UInput
          v-else
          v-model="draft[field.key] as string"
          required
          :type="field.kind === 'text' || !field.kind ? 'text' : 'number'"
          min="0"
          :disabled="!!editing && field.createOnly"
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
