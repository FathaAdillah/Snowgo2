<script setup lang="ts">
import type { NuxtError } from '#app'

defineProps<{ error: NuxtError }>()
</script>

<template>
  <main class="store-main">
    <StoreHeading
      section="Snowe GO"
      :title="error.statusCode === 404 ? 'Halaman tidak ditemukan' : 'Halaman belum dapat dibuka'"
      description="Kamu bisa kembali ke katalog dan melanjutkan belanja."
    />
    <BaseButton @click="clearError({ redirect: '/shop' })">
      Kembali ke Shop
    </BaseButton>
  </main>
</template>
