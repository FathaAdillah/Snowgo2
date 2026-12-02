<script setup lang="ts">
definePageMeta({ middleware: 'customer' })
useHead({ title: 'Ringkasan akun · Snowe GO' })
const { data: profile, status, refresh } = await useFetch<StoreRead<'/profile'>>('/api/v1/profile', { server: false })
const shortcuts = [
  { to: '/pesanan', icon: 'package', title: 'Lacak pesanan', text: 'Ikuti barangmu dari pengadaan sampai ke rumah.' },
  { to: '/invoice', icon: 'bookmark', title: 'Cek tagihan', text: 'Lihat uang muka, pelunasan, dan batas pembayaran.' },
  { to: '/request-order', icon: 'sparkles', title: 'Titip cari barang', text: 'Kirim permintaan untuk barang yang belum ada di katalog.' }
]
</script>

<template>
  <div class="account-shell">
    <CustomerLinks />
    <section class="stack">
      <header class="welcome-card">
        <div>
          <span class="eyebrow">Snowe GO / Ruang kolektor</span>
          <h1>Halo, {{ profile?.data.display_name || 'Kolektor' }}!</h1>
          <p>Temukan koleksi baru, cek tagihan, dan ikuti perjalanan pesananmu di sini.</p>
          <NuxtLink
            to="/shop"
            class="button"
          >Jelajahi koleksi <SnowIcon name="arrow-right" /></NuxtLink>
        </div>
        <img
          src="/brand/drop-cat.webp"
          alt=""
          width="220"
          height="220"
        >
      </header>
      <p
        v-if="status === 'error'"
        role="alert"
      >
        Profil belum termuat. <button @click="refresh()">
          Coba lagi
        </button>
      </p>
      <h2>Mau melakukan apa?</h2>
      <div class="task-cards">
        <NuxtLink
          v-for="s in shortcuts"
          :key="s.to"
          :to="s.to"
          class="task-card"
        >
          <SnowIcon :name="s.icon" /><h3>{{ s.title }}</h3><p>{{ s.text }}</p>
        </NuxtLink>
      </div>
    </section>
  </div>
</template>
