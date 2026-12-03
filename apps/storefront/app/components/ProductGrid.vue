<script setup lang="ts">
defineProps<{ products: ProductCard[] }>()
</script>

<template>
  <ul class="product-grid">
    <li
      v-for="p in products"
      :key="p.slug"
    >
      <StoreProductCard :p="p" />
    </li>
  </ul>
</template>
