<script setup lang="ts">
import type { paths } from '@snowego/api-types'

type Images = paths['/admin/content/images']['get']['responses'][200]['content']['application/json']
const media = defineModel<string | null>({ required: true })
const page = ref(1)
const { data, status, refresh } = useFetch<Images>('/api/v1/admin/content/images', {
  ...inventoryFetch, query: computed(() => ({ page: page.value }))
})
</script>

<template>
  <fieldset class="space-y-3">
    <legend class="font-medium">
      Gambar katalog
    </legend>
    <p class="text-sm text-muted">
      Pilih gambar yang sudah terbit di katalog. Untuk banner, gunakan gambar lanskap yang tetap terbaca di ponsel.
    </p>
    <p
      v-if="status === 'pending'"
      role="status"
    >
      Memuat gambar...
    </p>
    <div
      v-else-if="status === 'error'"
      role="alert"
    >
      Gambar gagal dimuat.
      <UButton
        label="Coba lagi"
        variant="outline"
        @click="refresh()"
      />
    </div>
    <div
      v-else-if="data?.data.length"
      class="grid grid-cols-2 gap-3 md:grid-cols-4"
    >
      <label
        v-for="image in data.data"
        :key="image.id"
        class="cursor-pointer rounded-lg border border-default p-2 has-checked:border-primary focus-within:ring-2 focus-within:ring-primary"
      >
        <img
          :src="image.url"
          alt=""
          class="mb-2 aspect-video w-full rounded object-contain"
        >
        <input
          v-model="media"
          type="radio"
          name="content-image"
          :value="image.id"
        >
        <span class="text-sm">{{ image.label }}</span>
      </label>
    </div>
    <p v-else>
      Belum ada gambar katalog terbit yang dapat dipilih.
    </p>
    <div
      v-if="data && data.meta.last_page > 1"
      class="flex items-center gap-2"
    >
      <UButton
        label="Sebelumnya"
        :disabled="page <= 1"
        variant="outline"
        @click="page--"
      />
      <span>{{ page }} / {{ data.meta.last_page }}</span>
      <UButton
        label="Berikutnya"
        :disabled="page >= data.meta.last_page"
        variant="outline"
        @click="page++"
      />
    </div>
    <UButton
      v-if="media"
      label="Lepas gambar"
      variant="ghost"
      @click="media = null"
    />
  </fieldset>
</template>
