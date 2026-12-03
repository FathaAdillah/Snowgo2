<script setup lang="ts">
type Media = StoreRead<'/products/{slug}'>['data']['media'][number]
const props = defineProps<{ name: string, media: Media[], sku?: string }>()
const imageIndex = ref(0)
watch(() => [props.media, props.sku] as const, ([media, sku]) => {
  const match = sku ? media.findIndex(m => m.sku === sku) : -1
  const primary = media.findIndex(m => !m.sku)
  imageIndex.value = match >= 0 ? match : Math.max(primary, 0)
}, { immediate: true })
const image = computed(() => props.media[imageIndex.value])
</script>

<template>
  <div class="showcase panel">
    <div class="gallery">
      <div class="stage">
        <img
          v-if="image"
          :src="image.url"
          :alt="image.alt || name"
          fetchpriority="high"
        >
        <span v-else>Foto produk belum tersedia</span>
        <small v-if="image">{{ imageIndex + 1 }} / {{ media.length }}</small>
      </div>
      <div
        v-if="media.length > 1"
        class="thumbs"
        aria-label="Foto produk"
      >
        <button
          v-for="(m, i) in media"
          :key="m.url"
          type="button"
          :aria-label="`Lihat foto ${i + 1}: ${m.alt || name}`"
          :aria-pressed="imageIndex === i"
          @click="imageIndex = i"
        >
          <img
            :src="m.url"
            alt=""
            loading="lazy"
          >
        </button>
      </div>
    </div>
    <div class="stack showcase-copy">
      <slot />
    </div>
  </div>
</template>

<style scoped>
.showcase { display: grid; grid-template-columns: minmax(0,1.06fr) minmax(0,1fr); gap: clamp(18px,4vw,52px); align-items: start; }
.gallery,.showcase-copy { min-width: 0; }
.stage { position: relative; display: grid; place-items: center; aspect-ratio: 1; border-radius: 16px; overflow: hidden; background: linear-gradient(130deg,var(--ice),var(--ice)); color: var(--muted); }
.stage img { width: 100%; height: 100%; object-fit: contain; }
.stage small { position: absolute; bottom: 12px; right: 12px; color: var(--sheet); background: var(--ink); padding: .18rem .65rem; border-radius: 1rem; }
.thumbs { display: flex; gap: 8px; overflow-x: auto; padding: 6px 3px; }
.thumbs button { padding: 2px; background: var(--sheet); border: 2px solid var(--line); flex: none; }
.thumbs [aria-pressed=true] { border-color: var(--sky); }
.thumbs img { width: 54px; height: 54px; object-fit: contain; }
@media(max-width:700px) { .showcase { grid-template-columns: minmax(0,1fr); } }
</style>
