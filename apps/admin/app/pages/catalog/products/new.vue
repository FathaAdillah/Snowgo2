<script setup lang="ts">
definePageMeta({ permission: 'catalog.product.create' })
// Continue in the editor so staff can add variants and images right away.
async function created(id?: number) {
  await navigateTo(id ? `/catalog/products/${id}?tab=variants` : '/catalog/products')
}
</script>

<template>
  <AdminPage
    title="Tambah produk"
    description="Simpan sebagai draf, lalu tambahkan varian dan gambar sebelum diterbitkan."
    :back="{ to: '/catalog/products', label: 'Daftar produk' }"
  >
    <ProductInfoForm @saved="created" />
  </AdminPage>
</template>
