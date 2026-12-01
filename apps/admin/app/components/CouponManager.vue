<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { directories } from '~/composables/useDirectories'

type Page = paths['/admin/coupons']['get']['responses'][200]['content']['application/json']
type Row = Page['data'][number]
const { can } = useAdminAuth()
const allowed = (key: string) => can('promotions.coupon.manage') && can(`promotions.coupon.${key}`)
const page = ref(1)
const url = `${inventoryApi}/coupons`
const { data, status, refresh } = useFetch<Page>(() => url, { ...inventoryFetch, query: { page } })
const columns = computed(() => [...directories.promotions[1]!.columns, ...(allowed('update') ? [{ id: 'actions', header: 'Aksi' }] : [])])
const editing = ref<Row | null>()
const action = ref<InventoryAction>()
const fields = (row?: Row) => ({ code: row?.code ?? '', promotion_id: String(row?.promotion_id ?? ''), quota: row?.quota ?? 1, per_user_limit: row?.per_user_limit ?? 1 })
const form = ref(fields())
function edit(row?: Row) {
  form.value = fields(row)
  editing.value = row ?? null
}
function save() {
  const row = editing.value
  if (row === undefined || !allowed(row ? 'update' : 'create')) return
  const limits = { quota: Number(form.value.quota), per_user_limit: Number(form.value.per_user_limit) }
  const body = row
    ? Object.fromEntries(Object.entries(limits).filter(([key, value]) => row[key as keyof typeof limits] !== value))
    : { ...limits, code: form.value.code.trim(), promotion_id: Number(form.value.promotion_id) }
  if (!Object.keys(body).length) {
    editing.value = undefined
    return
  }
  action.value = { url: row ? `${url}/${row.id}` : url, method: row ? 'PATCH' : 'POST', body, label: `Simpan kupon ${form.value.code}?` }
}
function toggle(row: Row) {
  if (!allowed('update') || !allowed('archive')) return
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan'} kupon ${row.code}?` }
}
async function saved() {
  action.value = editing.value = undefined
  await refresh()
}
</script>

<template>
  <InventoryListTable
    title="Kupon"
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
        label="Tambah kupon"
        icon="i-lucide-plus"
        @click="edit()"
      />
    </template>
    <template #actions="{ item }">
      <AdminRowAction
        v-if="allowed('update')"
        :label="`Edit kupon ${item.code}`"
        icon="i-lucide-pencil"
        @click="edit(item)"
      />
      <AdminRowAction
        v-if="allowed('update') && allowed('archive')"
        :label="`${item.active ? 'Arsipkan' : 'Aktifkan'} kupon ${item.code}`"
        :icon="item.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
        @click="toggle(item)"
      />
    </template>
  </InventoryListTable>
  <UCard v-if="editing !== undefined">
    <template #header>
      <h2 class="font-semibold">
        {{ editing ? `Edit kuota ${editing.code}` : 'Tambah kupon nonaktif' }}
      </h2>
    </template>
    <form
      class="grid gap-4 sm:grid-cols-2"
      @submit.prevent="save"
    >
      <UFormField label="ID promosi">
        <UInput
          v-model="form.promotion_id"
          type="number"
          min="1"
          required
          :disabled="!!editing"
        />
      </UFormField>
      <UFormField label="Kode kupon">
        <UInput
          v-model="form.code"
          pattern="[A-Za-z0-9_\-]+"
          maxlength="80"
          required
          :disabled="!!editing"
        />
      </UFormField>
      <UFormField label="Kuota total">
        <UInput
          v-model="form.quota"
          type="number"
          :min="editing ? editing.held_qty + editing.used_qty : 0"
          max="2147483647"
          required
        />
      </UFormField>
      <UFormField label="Batas per pelanggan">
        <UInput
          v-model="form.per_user_limit"
          type="number"
          min="1"
          max="2147483647"
          required
        />
      </UFormField>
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
