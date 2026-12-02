<script setup lang="ts">
// Business composition: values only make sense inside their attribute, so they are managed in the attribute's panel.
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

type Page = paths['/admin/attribute-values']['get']['responses'][200]['content']['application/json']
type Value = Page['data'][number]
const props = defineProps<{ attribute: { id: number, name: string } }>()
const { can } = useAdminAuth()
const url = `${inventoryApi}/attribute-values`
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: computed(() => ({ attribute_id: props.attribute.id, per_page: 100 })) })
const rows = computed(() => [...(data.value?.data ?? [])].sort((a, b) => a.position - b.position || a.id - b.id))
const canCreate = computed(() => can('catalog.attribute_value.create'))
const canUpdate = computed(() => can('catalog.attribute_value.update'))
const canArchive = computed(() => canUpdate.value && can('catalog.attribute_value.archive'))
const editing = ref<Value | null>()
const form = reactive({ label: '', code: '', position: 0 })
const action = ref<InventoryAction>()
function edit(row?: Value) {
  editing.value = row ?? null
  Object.assign(form, { label: row?.label ?? '', code: row?.code ?? '', position: row?.position ?? (rows.value.at(-1)?.position ?? -1) + 1 })
}
function submit() {
  const row = editing.value
  const next = { label: form.label.trim(), code: form.code.trim(), position: Number(form.position) }
  if (!row) {
    action.value = { url, method: 'POST', body: { ...next, attribute_id: props.attribute.id, active: true }, label: `Tambah nilai “${next.label}” ke ${props.attribute.name}?` }
    return
  }
  const body = Object.fromEntries(Object.entries(next).filter(([key, value]) => row[key as keyof Value] !== value))
  if (Object.keys(body).length) action.value = { url: `${url}/${row.id}`, method: 'PATCH', body, label: `Simpan perubahan nilai “${row.label}”?` }
  else editing.value = undefined
}
function toggle(row: Value) {
  action.value = { url: `${url}/${row.id}`, method: 'PATCH', body: { active: !row.active }, label: `${row.active ? 'Arsipkan' : 'Aktifkan kembali'} nilai “${row.label}”?` }
}
async function saved() {
  action.value = editing.value = undefined
  await refresh()
}
</script>

<template>
  <div class="space-y-4">
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Nilai atribut tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <div
      v-else-if="status !== 'success'"
      class="space-y-2"
      role="status"
      aria-label="Memuat nilai atribut"
    >
      <USkeleton
        v-for="n in 3"
        :key="n"
        class="h-10 w-full"
      />
    </div>
    <UEmpty
      v-else-if="!rows.length"
      icon="i-lucide-list"
      title="Belum ada nilai"
      :description="`Tambahkan pilihan untuk ${attribute.name}, misalnya ukuran atau warna.`"
      variant="naked"
    />
    <ul
      v-else
      class="divide-y divide-default rounded-md border border-default"
    >
      <li
        v-for="row in rows"
        :key="row.id"
        class="flex items-center gap-3 px-3 py-2"
      >
        <div class="min-w-0 flex-1">
          <p class="truncate text-sm font-medium text-highlighted">
            {{ row.label }}
          </p>
          <p class="text-xs text-muted">
            Kode {{ row.code }} · Urutan {{ row.position }}
          </p>
        </div>
        <StatusBadge :value="row.active ? true : 'ARCHIVED'" />
        <template v-if="canUpdate">
          <AdminRowAction
            :label="`Ubah nilai ${row.label}`"
            icon="i-lucide-pencil"
            @click="edit(row)"
          />
          <AdminRowAction
            v-if="!row.active || canArchive"
            :label="`${row.active ? 'Arsipkan' : 'Aktifkan kembali'} nilai ${row.label}`"
            :icon="row.active ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
            :color="row.active ? 'error' : 'neutral'"
            @click="toggle(row)"
          />
        </template>
      </li>
    </ul>
    <form
      v-if="editing !== undefined"
      class="grid gap-3 rounded-md border border-default p-3 sm:grid-cols-2"
      @submit.prevent="submit"
    >
      <p class="text-sm font-semibold text-highlighted sm:col-span-2">
        {{ editing ? `Ubah nilai ${editing.label}` : 'Nilai baru' }}
      </p>
      <UFormField
        label="Nama nilai"
        required
      >
        <UInput
          v-model="form.label"
          required
          maxlength="120"
          placeholder="Misal: Merah"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Kode"
        required
      >
        <UInput
          v-model="form.code"
          required
          maxlength="64"
          placeholder="Misal: RED"
          class="w-full"
        />
      </UFormField>
      <UFormField label="Urutan tampil">
        <UInputNumber
          v-model="form.position"
          :min="0"
          class="w-full"
        />
      </UFormField>
      <div class="flex items-end justify-end gap-2">
        <UButton
          label="Batal"
          color="neutral"
          variant="outline"
          @click="editing = undefined"
        />
        <UButton
          type="submit"
          label="Simpan"
          :disabled="!form.label.trim() || !form.code.trim()"
        />
      </div>
    </form>
    <UButton
      v-else-if="canCreate"
      icon="i-lucide-plus"
      label="Tambah nilai"
      variant="outline"
      @click="edit()"
    />
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </div>
</template>
