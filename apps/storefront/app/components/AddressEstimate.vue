<script setup lang="ts">
defineProps<{ id: string }>()
const weight = ref(1000)
const rates = ref<StoreRead<'/addresses/{id}/shipping-estimate'>['data']>()
const { busy, problem, run } = useCustomerAction()
async function estimate(id: string) {
  rates.value = undefined
  await run(async () => {
    const response = await $fetch<StoreRead<'/addresses/{id}/shipping-estimate'>>(`/api/v1/addresses/${encodeURIComponent(id)}/shipping-estimate`, { query: { weight: weight.value }, retry: 0 })
    rates.value = response.data
  })
}
</script>

<template>
  <details>
    <summary>Cek estimasi ongkir</summary>
    <form
      class="stack"
      @submit.prevent="estimate(id)"
    >
      <label>Berat paket (gram)<input
        v-model.number="weight"
        type="number"
        min="1"
        max="100000"
        required
        :disabled="busy"
        @input="rates = undefined"
      ></label>
      <BaseButton
        type="submit"
        :loading="busy"
      >
        Cek estimasi
      </BaseButton>
      <small>Perkiraan dari RajaOngkir, bukan tarif checkout atau tagihan.</small>
      <p
        v-if="problem"
        role="alert"
      >
        {{ problem }}
      </p>
      <p v-if="rates && !rates.length">
        Belum ada layanan tersedia.
      </p>
      <ul v-if="rates?.length">
        <li
          v-for="(rate, i) in rates"
          :key="i"
        >
          {{ rate.carrier }} · {{ rate.service }} · {{ new Intl.NumberFormat('id-ID', { style: 'currency', currency: rate.currency }).format(rate.amount) }} {{ rate.eta }}
        </li>
      </ul>
    </form>
  </details>
</template>
