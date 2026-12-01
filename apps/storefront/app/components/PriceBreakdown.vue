<script setup lang="ts">
defineProps<{
  amounts: {
    subtotal_amount?: number
    discount_amount?: number
    tax_amount?: number
    shipping_amount?: number
    total_amount: number
  }
  totalLabel: string
}>()
</script>

<template>
  <dl class="price-breakdown">
    <template v-if="amounts.subtotal_amount != null">
      <dt>Subtotal</dt><dd>{{ rupiah(amounts.subtotal_amount) }}</dd>
    </template>
    <template v-if="amounts.discount_amount != null">
      <dt>Diskon</dt><dd>{{ rupiah(amounts.discount_amount ? -amounts.discount_amount : 0) }}</dd>
    </template>
    <template v-if="amounts.tax_amount != null">
      <dt>Pajak</dt><dd>{{ rupiah(amounts.tax_amount) }}</dd>
    </template>
    <template v-if="amounts.shipping_amount != null">
      <dt>Ongkir</dt><dd>{{ rupiah(amounts.shipping_amount) }}</dd>
    </template>
    <dt><strong>{{ totalLabel }}</strong></dt><dd><strong>{{ rupiah(amounts.total_amount) }}</strong></dd>
  </dl>
</template>

<style scoped>
.price-breakdown {
  display: grid;
  grid-template-columns: 1fr auto;
  gap: .4rem 1rem;
  margin: 0;
}
.price-breakdown dd {
  margin: 0;
  text-align: end;
  font-variant-numeric: tabular-nums;
}
</style>
