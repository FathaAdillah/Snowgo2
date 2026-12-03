<script setup lang="ts">
type Banner = StoreRead<'/content'>['data'][number]
const props = defineProps<{ banners: Banner[] }>()
const index = ref(0)
const current = computed(() => props.banners[index.value] ?? props.banners[0])
function move(by: number) {
  index.value = (index.value + by + props.banners.length) % props.banners.length
}
</script>

<template>
  <section
    class="banner-carousel"
    aria-label="Sorotan toko"
  >
    <NuxtLink
      class="hero"
      :to="current ? '/konten/' + current.slug : '/shop'"
    >
      <img
        :src="current?.media_url || '/brand/snow-hero.jpeg'"
        :alt="current?.title || 'Selamat datang di Snowe GO. Jelajahi katalog.'"
        width="1280"
        height="720"
        fetchpriority="high"
      >
    </NuxtLink>
    <div
      v-if="banners.length > 1"
      class="actions"
    >
      <BaseButton
        tone="secondary"
        @click="move(-1)"
      >
        Sebelumnya
      </BaseButton>
      <small aria-live="polite">{{ index + 1 }} / {{ banners.length }}</small>
      <BaseButton
        tone="secondary"
        @click="move(1)"
      >
        Berikutnya
      </BaseButton>
    </div>
  </section>
</template>
