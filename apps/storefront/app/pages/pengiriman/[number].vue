<script setup lang="ts">
definePageMeta({ middleware: 'customer' })
const route = useRoute()
const number = encodeURIComponent(String(route.params.number))
const shipment = await useRequestFetch()<StoreRead<'/shipments/{number}'>>('/api/v1/shipments/' + number)
await navigateTo({ path: '/pesanan/' + encodeURIComponent(shipment.data.order_number), hash: '#pelacakan' }, { replace: true, redirectCode: 302 })
</script>

<template>
  <div />
</template>
