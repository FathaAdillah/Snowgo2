<script setup lang="ts">
defineProps<{ slug: string }>()
</script>

<template>
  <NuxtLink
    class="support-link"
    :to="'/konten/' + slug"
    aria-label="Buka pusat bantuan dan pertanyaan umum"
    title="Pusat bantuan"
  >
    <SnowIcon name="headphones" /><span>Bantuan</span>
  </NuxtLink>
</template>
