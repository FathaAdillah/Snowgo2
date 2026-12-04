<script setup lang="ts">
import type { paths } from '@snowego/api-types'

type Images = paths['/admin/content/images']['get']['responses'][200]['content']['application/json']
const props = defineProps<{ media: string, title: string }>()
const { data, status, refresh } = useFetch<Images>('/api/v1/admin/content/images', {
  ...inventoryFetch, query: computed(() => ({ id: props.media }))
})
</script>

<template>
  <img
    v-if="data?.data[0]"
    :src="data.data[0].url"
    :alt="title"
    class="mb-4 aspect-video w-full rounded-lg object-cover"
  >
  <p
    v-else-if="status === 'pending'"
    role="status"
  >
    Memuat pratinjau...
  </p>
  <p
    v-else-if="status === 'error'"
    role="alert"
  >
    Gagal memuat pratinjau. <UButton
      label="Coba lagi"
      variant="outline"
      @click="refresh()"
    />
  </p>
  <p v-else>
    Gambar ini sudah tidak tersedia di katalog.
  </p>
</template>
