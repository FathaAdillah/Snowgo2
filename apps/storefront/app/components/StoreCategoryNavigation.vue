<script setup lang="ts">
withDefaults(defineProps<{ categories?: StoreRead<'/categories'>['data'] }>(), { categories: () => [] })
defineEmits<{ open: [] }>()
</script>

<template>
  <nav
    class="category-bar"
    aria-label="Kategori dan layanan"
  >
    <button
      type="button"
      class="drawer-trigger"
      aria-haspopup="dialog"
      @click="$emit('open')"
    >
      <SnowIcon name="menu" /> Semua Kategori
    </button>
    <NuxtLink
      v-for="c in categories.slice(0, 6)"
      :key="c.slug"
      :to="{ path: '/shop', query: { category: c.slug } }"
    >{{ c.name }}</NuxtLink>
    <template v-if="!categories.length">
      <NuxtLink to="/shop?method=RTS">Siap Kirim</NuxtLink>
      <NuxtLink to="/shop?method=PO">Preorder</NuxtLink>
    </template>
    <NuxtLink to="/request-order">Request Order</NuxtLink>
  </nav>
</template>
