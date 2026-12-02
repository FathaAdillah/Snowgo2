<script setup lang="ts">
// Business composition: product information form shared by "Tambah produk" and the product editor.
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { authenticityLabels, selectItems, slugify } from '~/utils/labels'

type Product = paths['/admin/products/{id}']['get']['responses'][200]['content']['application/json']['data']
type Named = { id: number, name: string }
const props = defineProps<{ product?: Product }>()
const emit = defineEmits<{ saved: [id: number | undefined] }>()
const { can } = useAdminAuth()
const editable = computed(() => props.product ? can('catalog.product.update') : can('catalog.product.create'))
const form = reactive({
  name: props.product?.name ?? '',
  slug: props.product?.slug ?? '',
  description: props.product?.description ?? '',
  authenticity: props.product?.authenticity ?? 'UNKNOWN',
  seo_title: props.product?.seo_title ?? '',
  seo_description: props.product?.seo_description ?? '',
  tax_class_id: props.product?.tax_class_id ? String(props.product.tax_class_id) : 'none'
})
const brand = ref<RemoteChoice | undefined>(props.product?.brand_id ? { value: props.product.brand_id, label: props.product.brand_name ?? 'Brand tersimpan' } : undefined)
const slugTouched = ref(!!props.product)
watch(() => form.name, (name) => {
  if (!slugTouched.value) form.slug = slugify(name)
})

// Taxonomy lists are short reference data; one page of active records feeds the pickers.
function options(resource: string, permission: string) {
  const { data } = useFetch<{ data: Named[] }>(`${inventoryApi}/${resource}`, { ...inventoryFetch, query: { per_page: 100, active: 1 }, immediate: can(permission), key: `options-${resource}` })
  return computed(() => (data.value?.data ?? []).map(row => ({ value: row.id, label: row.name })))
}
const categories = options('categories', 'catalog.category.view')
const collections = options('collections', 'catalog.collection.view')
const tags = options('tags', 'catalog.tag.view')
const taxes = options('tax-classes', 'geography.tax.view')
const taxItems = computed(() => [{ value: 'none', label: 'Tanpa pajak khusus' }, ...taxes.value.map(item => ({ value: String(item.value), label: item.label }))])
const picked = reactive({
  category_ids: [...(props.product?.category_ids ?? [])],
  collection_ids: [...(props.product?.collection_ids ?? [])],
  tag_ids: [...(props.product?.tag_ids ?? [])]
})

const action = ref<InventoryAction>()
const same = (a: number[], b: number[]) => a.length === b.length && [...a].sort().join() === [...b].sort().join()
function submit() {
  const next: Record<string, unknown> = {
    name: form.name.trim(), slug: form.slug.trim(), description: form.description.trim(), authenticity: form.authenticity,
    seo_title: form.seo_title.trim() || null, seo_description: form.seo_description.trim() || null,
    brand_id: brand.value ? Number(brand.value.value) : null,
    tax_class_id: form.tax_class_id === 'none' ? null : Number(form.tax_class_id),
    ...picked
  }
  const before = props.product
  if (!before) {
    action.value = { url: `${inventoryApi}/products`, method: 'POST', body: { ...next, status: 'DRAFT' }, label: `Simpan “${next.name}” sebagai draf?` }
    return
  }
  const body = Object.fromEntries(Object.entries(next).filter(([key, value]) => {
    const old = before[key as keyof Product]
    return Array.isArray(value) ? !same(value as number[], old as number[]) : (old ?? null) !== value
  }))
  if (Object.keys(body).length) action.value = { url: `${inventoryApi}/products/${before.id}`, method: 'PATCH', body, label: `Simpan perubahan produk “${before.name}”?` }
}
function saved(response: unknown) {
  action.value = undefined
  emit('saved', (response as { data?: { id?: number } } | undefined)?.data?.id)
}
</script>

<template>
  <form
    class="grid gap-6 lg:grid-cols-3"
    @submit.prevent="submit"
  >
    <div class="space-y-6 lg:col-span-2">
      <UCard>
        <template #header>
          <h2 class="font-semibold text-highlighted">
            Informasi produk
          </h2>
        </template>
        <div class="grid gap-4 sm:grid-cols-2">
          <UFormField
            label="Nama produk"
            required
          >
            <UInput
              v-model="form.name"
              required
              maxlength="200"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
          <UFormField
            label="Slug URL"
            required
            help="Alamat halaman produk di storefront."
          >
            <UInput
              v-model="form.slug"
              required
              maxlength="200"
              pattern="[a-z0-9]+(-[a-z0-9]+)*"
              :disabled="!editable"
              class="w-full"
              @input="slugTouched = true"
            />
          </UFormField>
          <UFormField
            label="Deskripsi"
            required
            class="sm:col-span-2"
          >
            <UTextarea
              v-model="form.description"
              required
              :rows="6"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
        </div>
      </UCard>
      <UCard>
        <template #header>
          <h2 class="font-semibold text-highlighted">
            SEO
          </h2>
        </template>
        <div class="grid gap-4">
          <UFormField
            label="Judul halaman"
            help="Kosongkan untuk memakai nama produk."
          >
            <UInput
              v-model="form.seo_title"
              maxlength="160"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Deskripsi pencarian">
            <UTextarea
              v-model="form.seo_description"
              maxlength="320"
              :rows="2"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
        </div>
      </UCard>
    </div>
    <div class="space-y-6">
      <UCard>
        <template #header>
          <h2 class="font-semibold text-highlighted">
            Pengelompokan
          </h2>
        </template>
        <div class="grid gap-4">
          <UFormField label="Brand">
            <RemoteSelect
              v-if="can('catalog.brand.view')"
              v-model="brand"
              resource="brands"
              :query="{ active: 1 }"
              :choice="(row: Named) => ({ value: row.id, label: row.name })"
              :initial="brand ? [brand as RemoteChoice] : []"
              placeholder="Pilih brand"
              :disabled="!editable"
            />
            <p
              v-else
              class="text-sm text-muted"
            >
              {{ brand?.label ?? 'Tanpa brand' }}
            </p>
            <UButton
              v-if="brand && editable"
              label="Hapus brand"
              variant="link"
              color="neutral"
              size="xs"
              @click="brand = undefined"
            />
          </UFormField>
          <UFormField
            label="Kategori"
            help="Wajib ada kategori aktif sebelum produk diterbitkan."
          >
            <USelectMenu
              v-model="picked.category_ids"
              :items="categories"
              value-key="value"
              multiple
              placeholder="Pilih kategori"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Koleksi">
            <USelectMenu
              v-model="picked.collection_ids"
              :items="collections"
              value-key="value"
              multiple
              placeholder="Pilih koleksi"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Tag">
            <USelectMenu
              v-model="picked.tag_ids"
              :items="tags"
              value-key="value"
              multiple
              placeholder="Pilih tag"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
        </div>
      </UCard>
      <UCard>
        <template #header>
          <h2 class="font-semibold text-highlighted">
            Konfigurasi penjualan
          </h2>
        </template>
        <div class="grid gap-4">
          <UFormField label="Keaslian produk">
            <USelect
              v-model="form.authenticity"
              :items="selectItems(authenticityLabels)"
              :disabled="!editable"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Kelas pajak">
            <USelect
              v-model="form.tax_class_id"
              :items="taxItems"
              :disabled="!editable || !can('geography.tax.view')"
              class="w-full"
            />
          </UFormField>
        </div>
      </UCard>
      <UButton
        v-if="editable"
        type="submit"
        block
        size="lg"
        :label="product ? 'Simpan perubahan' : 'Simpan sebagai draf'"
        :disabled="!form.name.trim() || !form.slug.trim() || !form.description.trim()"
      />
    </div>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </form>
</template>
