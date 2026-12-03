<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'

type Queue = paths['/admin/products/{product}/reviews']['get']['responses'][200]['content']['application/json']
const props = defineProps<{ product: number }>()
const url = `${inventoryApi}/products/${props.product}/reviews`
const { data, status, refresh } = useFetch<Queue>(url, inventoryFetch)
const action = ref<InventoryAction>()
function decide(id: number, approve: boolean) {
  action.value = { method: 'PATCH', url: `${url}/${id}`, body: { status: approve ? 'APPROVED' : 'REJECTED' }, label: approve ? 'Terbitkan ulasan ini di halaman produk?' : 'Tolak ulasan ini? Ulasan tidak akan diterbitkan.' }
}
async function saved() {
  action.value = undefined
  await refresh()
}
</script>

<template>
  <div class="space-y-4">
    <h3>Ulasan menunggu persetujuan</h3>
    <p>Hanya ulasan yang diterbitkan yang dapat dibaca pelanggan. Tinjau komentar agar tidak berisi data pribadi.</p>
    <UButton
      v-if="status === 'error'"
      label="Gagal memuat. Coba lagi"
      @click="refresh()"
    />
    <USkeleton
      v-else-if="!data"
      class="h-12"
    />
    <p v-else-if="!data.data.length">
      Tidak ada ulasan yang perlu ditinjau.
    </p>
    <p v-else>
      {{ data.meta.total }} ulasan dalam antrean. Ulasan berikutnya muncul setelah keputusan disimpan.
    </p>
    <UCard
      v-for="row in data?.data"
      :key="row.id"
    >
      <strong>{{ row.rating }} / 5</strong><p class="whitespace-pre-wrap break-words">
        {{ row.comment }}
      </p>
      <div class="flex gap-2">
        <UButton
          label="Terbitkan"
          @click="decide(row.id, true)"
        /><UButton
          color="neutral"
          variant="outline"
          label="Tolak"
          @click="decide(row.id, false)"
        />
      </div>
    </UCard>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </div>
</template>
