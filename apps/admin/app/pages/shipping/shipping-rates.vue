<script setup lang="ts">
definePageMeta({ permission: 'shipping.rate.view' })
const { user } = useAdminAuth()
const fields = { service_id: 'ID layanan', origin_region_id: 'ID kecamatan asal', destination_region_id: 'ID kecamatan tujuan', base_amount: 'Tarif dasar (Rp)', amount_per_kg: 'Per kg (Rp)', eta_min_days: 'ETA minimum (hari)', eta_max_days: 'ETA maksimum (hari)' }
</script>

<template>
  <UAlert
    v-if="user?.modes.shipping === 'rajaongkir'"
    color="info"
    title="Menu ini tidak dipakai pada mode RajaOngkir"
  />
  <ShippingMasterTable
    v-else
    resource="shipping-rates"
    grant="shipping.rate"
    title="Tarif Kirim"
    :fields="fields"
  />
</template>
