<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

definePageMeta({ permission: 'catalog.product.view' })
type Detail = paths['/admin/products/{id}']['get']['responses'][200]['content']['application/json']
const { can } = useAdminAuth()
const id = Number(useRoute().params.id)
const url = `${inventoryApi}/products/${id}`
const { data, status, refresh } = useFetch<Detail>(url, inventoryFetch)
const product = computed(() => data.value?.data)
const tabs = computed(() => [
  ...(can('catalog.product.publish') ? [{ label: 'Ulasan', value: 'reviews', icon: 'i-lucide-message-square', slot: 'reviews' as const }] : []),
  { label: 'Informasi', value: 'info', icon: 'i-lucide-file-text', slot: 'info' as const },
  ...(can('catalog.variant.view') ? [{ label: 'Varian & SKU', value: 'variants', icon: 'i-lucide-layers', slot: 'variants' as const }] : []),
  ...(can('catalog.media.view') ? [{ label: 'Gambar', value: 'media', icon: 'i-lucide-image', slot: 'media' as const }] : [])
])
const tab = useRouteTab(() => tabs.value.map(item => item.value))
const action = ref<InventoryAction>()
const mayUpdate = computed(() => can('catalog.product.update'))
function setStatus(next: 'DRAFT' | 'PUBLISHED' | 'ARCHIVED') {
  const name = product.value?.name
  const label = { DRAFT: `Kembalikan “${name}” menjadi draf? Produk berhenti tampil di storefront.`, PUBLISHED: `Terbitkan “${name}” ke storefront?`, ARCHIVED: `Arsipkan “${name}”? Produk berhenti tampil di storefront.` }[next]
  action.value = { url, method: 'PATCH', body: { status: next }, label }
}
async function saved() {
  action.value = undefined
  await refresh()
}
</script>

<template>
  <AdminPage
    :title="product?.name ?? 'Produk'"
    :description="product ? `/${product.slug}` : undefined"
    :back="{ to: '/catalog/products', label: 'Daftar produk' }"
  >
    <template
      v-if="product"
      #badges
    >
      <StatusBadge
        :value="product.status"
        size="md"
      />
    </template>
    <template
      v-if="product && mayUpdate"
      #actions
    >
      <UButton
        v-if="product.status !== 'PUBLISHED' && can('catalog.product.publish')"
        icon="i-lucide-globe"
        label="Terbitkan"
        @click="setStatus('PUBLISHED')"
      />
      <UButton
        v-if="product.status === 'PUBLISHED' && can('catalog.product.publish')"
        icon="i-lucide-eye-off"
        label="Jadikan draf"
        color="neutral"
        variant="outline"
        @click="setStatus('DRAFT')"
      />
      <UButton
        v-if="product.status !== 'ARCHIVED' && can('catalog.product.archive')"
        icon="i-lucide-archive"
        label="Arsipkan"
        color="error"
        variant="outline"
        @click="setStatus('ARCHIVED')"
      />
      <UButton
        v-if="product.status === 'ARCHIVED'"
        icon="i-lucide-archive-restore"
        label="Pulihkan sebagai draf"
        color="neutral"
        variant="outline"
        @click="setStatus('DRAFT')"
      />
    </template>
    <UAlert
      v-if="status === 'error'"
      color="error"
      title="Produk tidak dapat dimuat."
      :actions="[{ label: 'Coba lagi', onClick: () => refresh() }]"
    />
    <div
      v-else-if="!product"
      class="space-y-4"
      role="status"
      aria-label="Memuat produk"
    >
      <USkeleton class="h-10 w-80" />
      <USkeleton class="h-72 w-full" />
    </div>
    <UTabs
      v-else
      v-model="tab"
      :items="tabs"
      :unmount-on-hide="true"
      class="w-full"
    >
      <template #info>
        <ProductInfoForm
          :key="JSON.stringify(product)"
          :product="product"
          @saved="refresh()"
        />
      </template>
      <template #reviews>
        <ProductReviewQueue :product="id" />
      </template>
      <template #variants>
        <ProductVariants
          :product="product"
          @changed="refresh()"
        />
      </template>
      <template #media>
        <ProductMedia :product="product" />
      </template>
    </UTabs>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </AdminPage>
</template>
