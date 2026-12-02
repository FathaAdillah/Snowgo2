<script setup lang="ts">
import type { paths } from '@snowego/api-types'

definePageMeta({ permission: 'payments.bank.view' })
type Page = paths['/admin/bank-accounts']['get']['responses'][200]['content']['application/json']
type Bank = Page['data'][number]
const url = '/api/v1/admin/bank-accounts'
const { can, user } = useAdminAuth()
const may = (action: string) => can('payments.bank.manage') && can(`payments.bank.${action}`)
const { filters, params, changePage, reset, dirty } = useListFilters(
  { q: '', active: 'all' },
  f => ({ q: f.q || undefined, active: f.active === 'all' ? undefined : f.active })
)
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: params })
const edit = ref<number>()
const form = ref({ code: '', bank_code: '', holder_name: '', account_number: '', active: true })
const action = ref<{ url: string, method: 'POST' | 'PATCH', body: Record<string, unknown>, label: string }>()
const banks = ['BCA', 'BNI', 'BRI', 'MANDIRI', 'CIMB', 'PERMATA', 'DANAMON', 'BSI', 'OVO', 'DANA', 'GOPAY'].map(value => ({ value, label: value }))
function open(b?: Bank) {
  edit.value = b?.id ?? 0
  form.value = { code: b?.code ?? '', bank_code: b?.bank_code ?? '', holder_name: b?.holder_name ?? '', account_number: '', active: b?.active ?? true }
}
function save() {
  const { account_number, ...fields } = form.value
  action.value = { url: edit.value ? `${url}/${edit.value}` : url, method: edit.value ? 'PATCH' : 'POST', body: account_number ? { ...fields, account_number } : fields, label: `Simpan rekening ${fields.code} untuk ${fields.holder_name}` }
}
async function saved() {
  action.value = undefined
  edit.value = undefined
  form.value.account_number = ''
  await refresh()
}
const columns = [
  { accessorKey: 'code', header: 'Kode' },
  { accessorKey: 'bank_code', header: 'Bank' },
  { accessorKey: 'masked_number', header: 'Nomor' },
  { accessorKey: 'holder_name', header: 'Atas nama' },
  { accessorKey: 'active', header: 'Status' },
  { id: 'actions', header: 'Aksi' }
]
</script>

<template>
  <section v-if="user?.modes.payment === 'rajaongkir'">
    <UAlert
      color="info"
      title="Menu ini tidak dipakai pada mode RajaOngkir"
    />
  </section>
  <AdminPage
    v-else
    title="Rekening tujuan"
    description="Kelola rekening yang ditampilkan kepada pelanggan untuk pembayaran transfer manual. Nomor selalu tersamar di daftar."
  >
    <template #actions>
      <UButton
        v-if="may('create')"
        label="Tambah rekening"
        icon="i-lucide-plus"
        @click="open()"
      />
    </template>
    <AdminFormModal
      :open="edit !== undefined"
      :title="edit ? 'Ubah rekening' : 'Tambah rekening'"
      description="Nomor rekening hanya dimasukkan saat membuat atau mengganti nomor."
      submit-label="Simpan"
      @update:open="open => { if (!open) edit = undefined }"
      @submit="save"
    >
      <UFormField label="Kode rekening">
        <UInput
          v-model="form.code"
          required
          :disabled="!!edit"
        />
      </UFormField>
      <UFormField label="Bank">
        <USelectMenu
          v-model="form.bank_code"
          :items="banks"
          value-key="value"
          :search-input="{ placeholder: 'Cari bank…' }"
          required
        />
      </UFormField>
      <UFormField :label="edit ? 'Nomor baru (opsional)' : 'Nomor rekening'">
        <UInput
          v-model="form.account_number"
          :required="!edit"
          inputmode="numeric"
          pattern="[0-9]{6,32}"
        />
      </UFormField>
      <UFormField label="Atas nama">
        <UInput
          v-model="form.holder_name"
          required
        />
      </UFormField>
      <USwitch
        v-model="form.active"
        label="Aktif"
      />
    </AdminFormModal>
    <InventoryListTable
      title="Daftar rekening"
      :rows="data?.data ?? []"
      :status="status"
      :meta="data?.meta"
      :columns="columns"
      :resettable="dirty"
      @retry="refresh()"
      @page="changePage"
      @reset="reset"
    >
      <template #filters>
        <UFormField label="Cari rekening">
          <UInput v-model="filters.q" />
        </UFormField>
        <UFormField label="Status">
          <StatusSelect
            v-model="filters.active"
            :items="[{ label: 'Semua status', value: 'all' }, { label: 'Aktif', value: 'true' }, { label: 'Tidak aktif', value: 'false' }]"
          />
        </UFormField>
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          v-if="may('update')"
          :label="`Ubah rekening ${item.code}`"
          icon="i-lucide-pencil"
          @click="open(item)"
        />
      </template>
    </InventoryListTable>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
