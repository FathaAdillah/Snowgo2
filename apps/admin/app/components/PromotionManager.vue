<script setup lang="ts">
import { statusMeta } from '~/utils/status'

import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { directories } from '~/composables/useDirectories'

type Page = paths['/admin/promotions']['get']['responses'][200]['content']['application/json']
type Row = Page['data'][number]
const { can } = useAdminAuth()
const allowed = (key: string) => can('promotions.promotion.manage') && can(`promotions.promotion.${key}`)
const page = ref(1)
const url = `${inventoryApi}/promotions`
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: { page } })
const columns = computed(() => [...directories.promotions[0]!.columns, ...(allowed('update') ? [{ id: 'actions', header: 'Aksi' }] : [])])
const editing = ref<Row | null>()
const targeting = ref<Row>()
const canTarget = () => allowed('update') && allowed('target') && can('customers.customer.view') && can('catalog.product.view') && can('catalog.category.view')
const action = ref<InventoryAction>()
function wib(iso?: string) {
  return iso ? new Date(Date.parse(iso) + 7 * 3600000).toISOString().slice(0, 19) : ''
}
function timestamp(input: string) {
  return `${input}${input.length === 16 ? ':00' : ''}+07:00`
}
function fields(row?: Row | null) {
  return {
    name: row?.name ?? '', kind: row?.kind ?? 'FIXED', amount: row?.fixed_amount ?? row?.percent_bps ?? 1,
    minimum: row?.min_spend_amount ?? 0, cap: String(row?.max_discount_amount ?? ''), priority: row?.priority ?? 0,
    automatic: row?.automatic ?? false, start: wib(row?.starts_at), end: wib(row?.ends_at)
  }
}
const form = ref(fields())
function edit(row?: Row) {
  targeting.value = undefined
  editing.value = row ?? null
  form.value = fields(row)
}
function payload(f: ReturnType<typeof fields>) {
  return {
    name: f.name.trim(), kind: f.kind, fixed_amount: f.kind === 'FIXED' ? Number(f.amount) : null,
    percent_bps: f.kind === 'PERCENT' ? Number(f.amount) : null, min_spend_amount: Number(f.minimum),
    max_discount_amount: f.cap === '' ? null : Number(f.cap), priority: Number(f.priority), automatic: f.automatic,
    starts_at: timestamp(f.start), ends_at: timestamp(f.end)
  }
}
function save() {
  const row = editing.value
  if (row === undefined || !allowed(row ? 'update' : 'create')) return
  const next = payload(form.value)
  const previous = payload(fields(row))
  const body = row ? Object.fromEntries(Object.entries(next).filter(([k, v]) => v !== previous[k as keyof typeof next])) : next
  if (!Object.keys(body).length) {
    editing.value = undefined
    return
  }
  action.value = { url: row ? `${url}/${row.id}` : url, method: row ? 'PATCH' : 'POST', body, label: `Simpan promosi ${next.name}?` }
}
function toggle(row: Row) {
  if (!allowed('update') || !allowed('archive')) return
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan'} promosi ${row.name}?` }
}
async function saved() {
  action.value = editing.value = undefined
  await refresh()
}
</script>

<template>
  <InventoryListTable
    title="Promosi"
    :columns="columns"
    :rows="data?.data ?? []"
    :status="status"
    :meta="data?.meta"
    @page="page = $event"
    @retry="refresh()"
  >
    <template
      v-if="allowed('create')"
      #filters
    >
      <UButton
        label="Tambah promosi"
        icon="i-lucide-plus"
        @click="edit()"
      />
    </template>
    <template #actions="{ item }">
      <AdminRowAction
        v-if="canTarget() && !item.active"
        :label="`Atur target promosi ${item.name}`"
        icon="i-lucide-list-filter"
        @click="editing = undefined; targeting = item"
      />
      <AdminRowAction
        v-if="allowed('update')"
        :label="`Edit promosi ${item.name}`"
        icon="i-lucide-pencil"
        @click="edit(item)"
      />
      <AdminRowAction
        v-if="allowed('update') && allowed('archive')"
        :label="`${item.active ? 'Arsipkan' : 'Aktifkan'} promosi ${item.name}`"
        :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
        @click="toggle(item)"
      />
    </template>
  </InventoryListTable>
  <PromotionTargets
    v-if="targeting"
    :id="targeting.id"
    :key="targeting.id"
    :name="targeting.name"
    @close="targeting = undefined"
  />
  <UCard v-if="editing !== undefined">
    <template #header>
      <h2 class="font-semibold">
        {{ editing ? `Edit ${editing.name}` : 'Tambah promosi nonaktif' }}
      </h2>
    </template>
    <form
      class="grid gap-4 sm:grid-cols-2"
      @submit.prevent="save"
    >
      <UFormField label="Nama promosi">
        <UInput
          v-model="form.name"
          required
          maxlength="160"
        />
      </UFormField>
      <UFormField label="Jenis diskon">
        <StatusSelect
          v-model="form.kind"
          :items="['FIXED', 'PERCENT'].map(value => ({ value, label: statusMeta(value).label }))"
        />
      </UFormField>
      <UFormField :label="form.kind === 'FIXED' ? 'Diskon (Rp)' : 'Diskon (bps, 100 = 1%)'">
        <UInput
          v-model="form.amount"
          type="number"
          required
          min="1"
          :max="form.kind === 'FIXED' ? 1000000000000 : 10000"
        />
      </UFormField>
      <UFormField label="Minimal belanja (Rp)">
        <UInput
          v-model="form.minimum"
          type="number"
          required
          min="0"
          max="1000000000000"
        />
      </UFormField>
      <UFormField label="Batas diskon (Rp, opsional)">
        <UInput
          v-model="form.cap"
          type="number"
          min="0"
          max="1000000000000"
        />
      </UFormField>
      <UFormField label="Prioritas">
        <UInput
          v-model="form.priority"
          type="number"
          required
          min="-2147483648"
          max="2147483647"
        />
      </UFormField>
      <UFormField label="Mulai (WIB)">
        <UInput
          v-model="form.start"
          type="datetime-local"
          required
          step="1"
        />
      </UFormField>
      <UFormField label="Berakhir (WIB)">
        <UInput
          v-model="form.end"
          type="datetime-local"
          required
          step="1"
        />
      </UFormField>
      <UCheckbox
        v-model="form.automatic"
        label="Promosi otomatis"
      />
      <div class="flex justify-end gap-2">
        <UButton
          label="Batal"
          variant="outline"
          @click="editing = undefined"
        />
        <UButton
          label="Simpan"
          type="submit"
        />
      </div>
    </form>
  </UCard>
  <ConfirmAdminAction
    v-if="action"
    :action="action"
    @cancel="action = undefined"
    @saved="saved"
  />
</template>
