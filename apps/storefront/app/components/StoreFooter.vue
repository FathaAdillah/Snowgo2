<script setup lang="ts">
const { data: pages } = await useFetch<StoreRead<'/content'>>('/api/v1/content')
const policies = computed(() => pages.value?.data.filter(p => p.type === 'PAGE' || p.type === 'FAQ') ?? [])
const help = computed(() => policies.value.find(p => p.type === 'FAQ'))
</script>

<template>
  <footer class="store-footer">
    <div>
      <section>
        <NuxtLink
          class="brand"
          to="/"
        >
          <img
            src="/brand/snow-logo.webp"
            alt=""
            width="48"
            height="48"
          >Snowe GO</NuxtLink>
        <p>Layanan belanja produk pilihan melalui stok Indonesia, pre-order atau group order, dan request produk dari luar negeri.</p>
      </section>
      <section>
        <h2>Belanja</h2>
        <NuxtLink to="/shop?method=RTS">Siap Kirim</NuxtLink>
        <NuxtLink to="/shop?method=PO">Preorder</NuxtLink>
        <NuxtLink to="/request-order">Request Order</NuxtLink>
      </section>
      <section v-if="policies.length">
        <h2>Informasi & Kebijakan</h2>
        <NuxtLink
          v-for="p in policies"
          :key="p.slug"
          :to="'/konten/' + p.slug"
        >{{ p.title }}</NuxtLink>
      </section>
      <section>
        <h2>Akun</h2>
        <NuxtLink to="/akun">Ringkasan akun</NuxtLink>
        <NuxtLink to="/pesanan">Pesanan saya</NuxtLink>
        <NuxtLink to="/favorit">Favorit</NuxtLink>
      </section>
    </div>
    <small>© {{ new Date().getFullYear() }} Snowe GO</small>
    <FloatingCustomerSupport
      v-if="help"
      :slug="help.slug"
    />
  </footer>
</template>
