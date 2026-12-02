<script setup lang="ts">
// Business composition: product images are uploaded, ordered and retired inside the product editor.
import type { paths } from '@snowego/api-types'
import type { FileDownload } from '~/composables/useRequestOrders'

type Page = paths['/admin/product-media']['get']['responses'][200]['content']['application/json']
type Media = Page['data'][number]
type Variant = { id: number, sku: string, name: string, active: boolean }
const props = defineProps<{ product: { id: number, name: string, status: string } }>()
const { can } = useAdminAuth()
const toast = useToast()
const url = `${inventoryApi}/product-media`
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: computed(() => ({ product_id: props.product.id, per_page: 100 })) })
const { data: variants } = useFetch<{ data: Variant[] }>(`${inventoryApi}/variants`, {
  ...inventoryFetch, query: computed(() => ({ product_id: props.product.id, per_page: 100, active: 1 })), immediate: can('catalog.variant.view')
})
const active = computed(() => (data.value?.data ?? []).filter(item => item.active).sort((a, b) => a.position - b.position || a.id - b.id))
const archived = computed(() => (data.value?.data ?? []).filter(item => !item.active))
const variantName = (id: number | null) => id == null ? 'Semua varian' : variants.value?.data.find(variant => variant.id === id)?.sku ?? 'Varian tertentu'
const canCreate = computed(() => can('catalog.media.create') && can('foundation.file.create'))
const canUpdate = computed(() => can('catalog.media.update'))
const canArchive = computed(() => canUpdate.value && can('catalog.media.archive'))

// Unpublished images are private; preview them through short-lived signed URLs.
const signed = reactive<Record<string, string>>({})
watch(() => data.value?.data, async (rows) => {
  if (!can('foundation.file.download')) return
  for (const row of rows ?? []) {
    if (row.url || signed[row.file_id] || row.file_status !== 'READY') continue
    try {
      signed[row.file_id] = (await $fetch<FileDownload>(`${inventoryApi}/files/${row.file_id}/download`, { cache: 'no-store' })).data.url
    } catch { /* The card falls back to a placeholder. */ }
  }
}, { immediate: true })
const src = (item: Media) => item.url ?? signed[item.file_id]

const { busy, send, run } = useAdminMutation()
const { upload } = useScannedUpload()
const file = ref<File | null>(null)
const alt = ref('')
const target = ref('product')
const targetItems = computed(() => [
  { value: 'product', label: 'Semua varian (gambar produk)' },
  ...(variants.value?.data ?? []).map(variant => ({ value: String(variant.id), label: `${variant.sku} — ${variant.name}` }))
])
const progress = ref('')
async function add() {
  const picked = file.value
  if (!picked || !alt.value.trim()) return
  const variant = target.value === 'product' ? null : Number(target.value)
  const done = await run(async () => {
    progress.value = 'Mengunggah dan memindai gambar…'
    const id = await upload(picked, { type: variant ? 'variant' : 'product', ref: variant ?? props.product.id, collection: 'catalog_media' })
    progress.value = 'Menyimpan ke produk…'
    await send(url, 'POST', { product_id: props.product.id, variant_id: variant, file_id: id, alt: alt.value.trim(), position: (active.value.at(-1)?.position ?? -1) + 1 })
  }, 'Gambar ditambahkan')
  progress.value = ''
  if (done) {
    file.value = null
    alt.value = ''
    await refresh()
  }
}
/** Persists a new order; position 0 is the primary image on the storefront. */
async function reorder(order: Media[]) {
  const done = await run(async () => {
    for (const [index, item] of order.entries()) {
      if (item.position !== index) await send(`${url}/${item.id}`, 'PATCH', { position: index })
    }
  }, 'Urutan gambar disimpan')
  if (done) await refresh()
}
function move(item: Media, offset: number) {
  const order = [...active.value]
  const from = order.indexOf(item)
  const to = from + offset
  if (to < 0 || to >= order.length) return
  order.splice(to, 0, ...order.splice(from, 1))
  void reorder(order)
}
function makePrimary(item: Media) {
  void reorder([item, ...active.value.filter(other => other.id !== item.id)])
}
const removing = ref<Media>()
async function setActive(item: Media, next: boolean) {
  const done = await run(() => send(`${url}/${item.id}`, 'PATCH', { active: next }), next ? 'Gambar dipulihkan' : 'Gambar dihapus dari produk')
  removing.value = undefined
  if (done) await refresh()
}
const editing = ref<Media>()
const editAlt = ref('')
const editOpen = computed({
  get: () => !!editing.value,
  set: (next) => {
    if (!next) editing.value = undefined
  }
})
async function saveAlt() {
  const item = editing.value
  if (!item || !editAlt.value.trim()) return
  const done = await run(() => send(`${url}/${item.id}`, 'PATCH', { alt: editAlt.value.trim() }), 'Teks alternatif disimpan')
  if (done) {
    editing.value = undefined
    await refresh()
  }
}
function rejected() {
  toast.add({ title: 'Berkas tidak didukung', description: 'Gunakan gambar JPG, PNG atau WebP, maksimal 8 MB.', color: 'error' })
}
</script>

<template>
  <div class="space-y-6">
    <UAlert
      v-if="product.status !== 'PUBLISHED'"
      color="info"
      variant="subtle"
      icon="i-lucide-info"
      title="Gambar baru tampil di storefront setelah produk diterbitkan."
    />
    <UCard v-if="canCreate">
      <template #header>
        <h2 class="font-semibold text-highlighted">
          Tambah gambar
        </h2>
      </template>
      <form
        class="grid gap-4 md:grid-cols-2"
        @submit.prevent="add"
      >
        <UFileUpload
          v-model="file"
          accept="image/jpeg,image/png,image/webp"
          label="Seret gambar ke sini atau klik untuk memilih"
          description="JPG, PNG atau WebP, maksimal 8 MB"
          icon="i-lucide-image-plus"
          class="min-h-40 w-full"
          @file-reject="rejected"
        />
        <div class="grid content-start gap-4">
          <UFormField
            label="Teks alternatif"
            required
            help="Menjelaskan isi gambar untuk pembaca layar dan mesin pencari."
          >
            <UInput
              v-model="alt"
              required
              maxlength="200"
              placeholder="Misal: Jaket parka merah tampak depan"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Berlaku untuk">
            <USelect
              v-model="target"
              :items="targetItems"
              class="w-full"
            />
          </UFormField>
          <div class="flex items-center gap-3">
            <UButton
              type="submit"
              icon="i-lucide-upload"
              label="Unggah gambar"
              :loading="busy"
              :disabled="!file || !alt.trim()"
            />
            <span
              v-if="progress"
              role="status"
              class="text-sm text-muted"
            >{{ progress }}</span>
          </div>
        </div>
      </form>
    </UCard>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Gambar produk tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <div
      v-else-if="status !== 'success'"
      class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4"
      role="status"
      aria-label="Memuat gambar"
    >
      <USkeleton
        v-for="n in 4"
        :key="n"
        class="aspect-square w-full"
      />
    </div>
    <UEmpty
      v-else-if="!active.length"
      icon="i-lucide-image-off"
      title="Belum ada gambar"
      description="Unggah minimal satu gambar agar produk menarik di storefront."
    />
    <ul
      v-else
      class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4"
    >
      <li
        v-for="(item, index) in active"
        :key="item.id"
        class="overflow-hidden rounded-lg border border-default bg-default"
      >
        <div class="relative aspect-square bg-elevated">
          <img
            v-if="src(item)"
            :src="src(item)"
            :alt="item.alt"
            class="size-full object-cover"
          >
          <div
            v-else
            class="flex size-full items-center justify-center"
          >
            <UIcon
              name="i-lucide-image"
              class="size-8 text-dimmed"
            />
          </div>
          <UBadge
            v-if="index === 0"
            label="Gambar utama"
            icon="i-lucide-star"
            class="absolute start-2 top-2"
          />
          <UBadge
            v-if="!item.url"
            :label="item.file_status === 'READY' ? 'Belum tayang' : 'Sedang dipindai'"
            color="neutral"
            variant="solid"
            class="absolute end-2 top-2"
          />
        </div>
        <div class="space-y-2 p-3">
          <p class="line-clamp-2 text-sm text-highlighted">
            {{ item.alt }}
          </p>
          <p class="text-xs text-muted">
            {{ variantName(item.variant_id) }}
          </p>
          <div
            v-if="canUpdate"
            class="flex flex-wrap gap-1"
          >
            <AdminRowAction
              v-if="index > 0"
              :label="`Jadikan gambar utama: ${item.alt}`"
              icon="i-lucide-star"
              :disabled="busy"
              @click="makePrimary(item)"
            />
            <AdminRowAction
              :label="`Geser ke kiri: ${item.alt}`"
              icon="i-lucide-arrow-left"
              :disabled="busy || index === 0"
              @click="move(item, -1)"
            />
            <AdminRowAction
              :label="`Geser ke kanan: ${item.alt}`"
              icon="i-lucide-arrow-right"
              :disabled="busy || index === active.length - 1"
              @click="move(item, 1)"
            />
            <AdminRowAction
              :label="`Ubah teks alternatif: ${item.alt}`"
              icon="i-lucide-pencil"
              @click="editing = item; editAlt = item.alt"
            />
            <AdminRowAction
              v-if="canArchive"
              :label="`Hapus gambar: ${item.alt}`"
              icon="i-lucide-trash-2"
              color="error"
              @click="removing = item"
            />
          </div>
        </div>
      </li>
    </ul>
    <UCollapsible v-if="archived.length">
      <UButton
        :label="`Gambar yang dihapus (${archived.length})`"
        color="neutral"
        variant="ghost"
        trailing-icon="i-lucide-chevron-down"
      />
      <template #content>
        <ul class="mt-2 divide-y divide-default rounded-md border border-default">
          <li
            v-for="item in archived"
            :key="item.id"
            class="flex items-center gap-3 px-3 py-2"
          >
            <span class="min-w-0 flex-1 truncate text-sm">{{ item.alt }}</span>
            <UButton
              v-if="canUpdate"
              label="Pulihkan"
              size="xs"
              color="neutral"
              variant="outline"
              :disabled="busy"
              @click="setActive(item, true)"
            />
          </li>
        </ul>
      </template>
    </UCollapsible>
    <UModal
      :open="!!removing"
      title="Hapus gambar dari produk?"
      :description="removing?.alt"
      :ui="{ footer: 'justify-end' }"
      @update:open="open => { if (!open) removing = undefined }"
    >
      <template #body>
        <p class="text-sm text-muted">
          Gambar berhenti tampil di storefront. Anda dapat memulihkannya dari daftar gambar yang dihapus.
        </p>
      </template>
      <template #footer>
        <UButton
          label="Batal"
          color="neutral"
          variant="outline"
          @click="removing = undefined"
        />
        <UButton
          label="Hapus gambar"
          color="error"
          :loading="busy"
          @click="removing && setActive(removing, false)"
        />
      </template>
    </UModal>
    <AdminFormModal
      v-model:open="editOpen"
      title="Ubah teks alternatif"
      :disabled="!editAlt.trim() || busy"
      @submit="saveAlt"
    >
      <UFormField
        label="Teks alternatif"
        required
        class="sm:col-span-2"
      >
        <UInput
          v-model="editAlt"
          required
          maxlength="200"
          class="w-full"
        />
      </UFormField>
    </AdminFormModal>
  </div>
</template>
