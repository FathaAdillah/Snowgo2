<script setup lang="ts">
const props = defineProps<{ shipment: StoreRead<'/shipments/{number}'>['data'] }>()
const quantities = reactive<Record<string, number>>({})
const note = ref('')
const reason = ref('')
const { busy, problem, run } = useCustomerAction()
const write = useRetryableCustomerWrite()
const selectedItems = computed(() => props.shipment.items.flatMap((item) => {
  const qty = quantities[item.id] ?? 0
  return Number.isInteger(qty) && qty > 0 && qty <= item.qty ? [{ shipment_item_id: item.id, qty }] : []
}))
async function claim() {
  if (!selectedItems.value.length || !reason.value) return
  const response = await write<{ data: { number: string } }>('/returns', {
    order_number: props.shipment.order_number,
    shipment_number: props.shipment.number,
    reason_code: reason.value,
    items: selectedItems.value,
    ...(note.value ? { note: note.value } : {})
  })
  await navigateTo('/purnajual/retur/' + response.data.number)
}
</script>

<template>
  <details
    class="shipment-return"
  >
    <summary>Ajukan retur</summary>
    <form @submit.prevent="run(claim)">
      <label
        v-for="item in shipment.items"
        :key="item.id"
      >{{ item.name }} · jumlah diretur<input
        v-model.number="quantities[item.id]"
        placeholder="0"
        type="number"
        min="0"
        :max="item.qty"
      >
      </label>
      <ReasonChoice
        v-model="reason"
        domain="returns"
      />
      <label>Catatan<textarea
        v-model="note"
        maxlength="1000"
      />
      </label>
      <button :disabled="busy || !reason || !selectedItems.length">
        Kirim klaim retur
      </button>
      <p
        v-if="problem"
        role="alert"
      >
        {{ problem }}
      </p>
    </form>
  </details>
</template>

<style scoped>
.shipment-return summary { cursor: pointer; min-height: 44px; align-content: center; font-weight: 700; }
</style>
