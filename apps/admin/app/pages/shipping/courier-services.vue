<script setup lang="ts">
definePageMeta({ permission: 'shipping.service.view' })
const { user } = useAdminAuth()
const fields = { courier_id: 'ID kurir', code: 'Kode', name: 'Nama' }
</script>

<template>
  <UAlert
    v-if="user?.modes.shipping === 'rajaongkir'"
    color="info"
    title="Menu ini tidak dipakai pada mode RajaOngkir"
  />
  <ShippingMasterTable
    v-else
    resource="courier-services"
    grant="shipping.service"
    title="Layanan Kurir"
    :fields="fields"
  />
</template>
