<script setup lang="ts">
defineProps<{ section: string }>()
const links = [
  { to: '/akun', label: 'Ringkasan' },
  { to: '/invoice', label: 'Tagihan' },
  { to: '/akun/profil', label: 'Profil' },
  { to: '/akun/alamat', label: 'Alamat' },
  { to: '/akun/notifikasi', label: 'Notifikasi' },
  { to: '/favorit', label: 'Favorit' },
  { to: '/pesanan', label: 'Pesanan' },
  { to: '/request-order', label: 'Request Order' },
  { to: '/purnajual', label: 'Refund & Retur' }
]
</script>

<template>
  <nav
    aria-label="Akun pelanggan"
    class="account-nav"
  >
    <span class="eyebrow">Ruang pelanggan</span>
    <NuxtLink
      v-for="{ to, label } in links"
      :key="to"
      :to="to"
      :aria-current="to === section ? ($route.path === to ? 'page' : 'location') : undefined"
    >{{ label }}</NuxtLink>
  </nav>
</template>
