<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/request-order' })
const page = ref(1)
const { data, status, refresh } = await useFetch<StoreRead<'/request-orders'>>('/api/v1/request-orders', { server: false, query: { page } })
</script>

<template>
  <section class="stack">
    <StoreHeading
      section="Titip cari"
      title="Request Order"
      description="Ajukan barang dari luar negeri. Tinjau harga dan setujui penawaran sebelum pesanan dibuat."
    />
    <RequestOrderForm />
    <h2>Pengajuan saya</h2>
    <StoreResult
      :status="status"
      :empty="!data?.data.length"
      empty-label="Belum ada pengajuan."
      @retry="refresh()"
    >
      <NuxtLink
        v-for="r in data?.data"
        :key="r.number"
        class="list-row"
        :to="'/request-order/' + r.number"
      >{{ r.title }} <OrderStatusBadge :value="r.status" />
      </NuxtLink>
    </StoreResult>
    <div class="actions">
      <button
        v-if="page > 1"
        @click="page--"
      >
        Sebelumnya
      </button>
      <button
        v-if="data && page < data.meta.last_page"
        @click="page++"
      >
        Berikutnya
      </button>
    </div>
  </section>
</template>
