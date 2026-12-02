<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

export type Supplier = paths['/admin/suppliers/{id}']['get']['responses'][200]['content']['application/json']['data']
const props = defineProps<{ supplier?: Supplier }>()
const emit = defineEmits<{ cancel: [], saved: [] }>()
const { can } = useAdminAuth()
const form = reactive({
  code: props.supplier?.code ?? '',
  name: props.supplier?.name ?? '',
  country_code: props.supplier?.country_code ?? '',
  contact_name: props.supplier?.contact_name ?? '',
  email: props.supplier?.email ?? '',
  phone: props.supplier?.phone ?? '',
  website: props.supplier?.website ?? '',
  notes: props.supplier?.notes ?? '',
  active: props.supplier ? (props.supplier.active ? 'true' : 'false') : 'true'
})
const action = ref<InventoryAction>()
function submit() {
  if (!can('procurement.supplier.manage')) return emit('cancel')
  const body: Record<string, unknown> = {}
  for (const key of Object.keys(form) as (keyof typeof form)[]) {
    const value = form[key].trim()
    if (key === 'active') {
      if (!props.supplier || (form.active === 'true') !== props.supplier.active) body.active = form.active === 'true'
    } else if (!props.supplier || value !== (props.supplier[key] ?? '')) {
      body[key] = value === '' ? null : value
    }
  }
  if (props.supplier && !Object.keys(body).length) return emit('cancel')
  action.value = props.supplier
    ? { url: `/api/v1/admin/suppliers/${props.supplier.id}`, method: 'PATCH', body, label: `Simpan perubahan vendor ${props.supplier.name}?` }
    : { url: '/api/v1/admin/suppliers', method: 'POST', body, label: `Tambah vendor ${form.name}?` }
}
const statusItems = [{ label: 'Aktif', value: 'true' }, { label: 'Tidak aktif', value: 'false' }]
</script>

<template>
  <AdminFormModal
    :open="true"
    :title="supplier ? `Edit vendor ${supplier.code}` : 'Tambah vendor'"
    :description="supplier ? supplier.name : 'Vendor adalah pemasok tempat staf memesan barang untuk batch pengadaan.'"
    :disabled="!form.code.trim() || !form.name.trim()"
    @update:open="!$event && emit('cancel')"
    @submit="submit"
  >
    <UFormField
      label="Kode vendor"
      required
      class="sm:col-span-1"
    >
      <UInput
        v-model="form.code"
        maxlength="32"
        class="w-full"
      />
    </UFormField>
    <UFormField
      label="Nama vendor"
      required
      class="sm:col-span-1"
    >
      <UInput
        v-model="form.name"
        maxlength="160"
        class="w-full"
      />
    </UFormField>
    <UFormField
      label="Kode negara"
      hint="Dua huruf, mis. KR atau CN."
    >
      <UInput
        v-model="form.country_code"
        maxlength="2"
        class="w-full"
      />
    </UFormField>
    <UFormField label="Kontak">
      <UInput
        v-model="form.contact_name"
        maxlength="160"
        class="w-full"
      />
    </UFormField>
    <UFormField label="Email">
      <UInput
        v-model="form.email"
        type="email"
        maxlength="160"
        class="w-full"
      />
    </UFormField>
    <UFormField label="Telepon">
      <UInput
        v-model="form.phone"
        maxlength="60"
        class="w-full"
      />
    </UFormField>
    <UFormField label="Situs web">
      <UInput
        v-model="form.website"
        type="url"
        maxlength="300"
        class="w-full"
      />
    </UFormField>
    <UFormField label="Status">
      <StatusSelect
        v-model="form.active"
        :items="statusItems"
      />
    </UFormField>
    <UFormField
      label="Catatan"
      class="sm:col-span-2"
    >
      <UTextarea
        v-model="form.notes"
        maxlength="1000"
        class="w-full"
      />
    </UFormField>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="emit('saved')"
    />
  </AdminFormModal>
</template>
