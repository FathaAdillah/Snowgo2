<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/pesanan' })
const page = ref(1)
const { data, status, refresh } = await useFetch<StoreRead<'/orders'>>('/api/v1/orders', { server: false, query: { page } })
</script>

<template>
  <section class="stack">
    <StoreHeading
      section="Ruang pelanggan"
      title="Pesanan saya"
      description="Pilih pesanan untuk melihat rincian barang, tagihan, dan perjalanan paket."
    />
    <StoreResult
      :status="status"
      :empty="!data?.data.length"
      empty-label="Belum ada pesanan."
      @retry="refresh()"
    >
      <NuxtLink
        v-for="o in data?.data"
        :key="o.number"
        class="list-row"
        :to="'/pesanan/' + o.number"
      >
        <div>
          <h3>{{ o.number }}</h3>
          <small><OrderStatusBadge :value="o.method" /> · <OrderStatusBadge :value="o.status" /> · {{ o.created_at }}</small>
        </div>
        <strong>{{ rupiah(o.total_amount) }}</strong>
      </NuxtLink>
    </StoreResult>
    <BasePagination
      v-if="data"
      :page="page"
      :last="data.meta.last_page"
      @change="page = $event"
    />
  </section>
</template>
