<script setup lang="ts">
const links = [
  { label: 'Home', path: '/', icon: 'house' }, { label: 'Shop', path: '/shop', icon: 'shopping-bag' },
  { label: 'Favorit', path: '/favorit', icon: 'heart' },
  { label: 'Keranjang', path: '/keranjang', icon: 'shopping-cart' }, { label: 'Akun', path: '/akun', icon: 'user-round' }
]
</script>

<template>
  <nav
    aria-label="Utama"
    class="icon-nav"
  >
    <NuxtLink
      v-for="link in links"
      :key="link.path"
      :to="link.path"
    >
      <SnowIcon :name="link.icon" />
      <span>{{ link.label }}</span>
    </NuxtLink>
  </nav>
</template>
