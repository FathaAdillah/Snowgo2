<script setup lang="ts">
defineProps<{ error?: string }>()
const model = defineModel<string>({ required: true })
const errorId = useId()
const page = ref(1)
const { data, status, refresh } = await useFetch<StoreRead<'/addresses'>>('/api/v1/addresses', { server: false, query: { page, per_page: 100 } })
watch(data, (rows) => {
  const eligible = rows?.data.filter(a => a.scope !== 'international')
  if (eligible && !eligible.some(a => a.id === model.value)) model.value = (eligible.find(a => a.is_default) ?? eligible[0])?.id ?? ''
}, { immediate: true })
</script>

<template>
  <div>
    <StoreResult
      :status="status"
      :empty="!data?.data.length"
      empty-label="Tambahkan alamat pengiriman untuk melanjutkan."
      @retry="refresh()"
    >
      <label>Alamat pengiriman<select
        v-model="model"
        :aria-invalid="error ? true : undefined"
        :aria-describedby="error ? errorId : undefined"
        required
      >
        <option
          value=""
          disabled
        >Pilih alamat</option>
        <option
          v-for="a in data?.data"
          :key="a.id"
          :value="a.id"
          :disabled="a.scope === 'international'"
        >{{ a.recipient }} · {{ a.line1 }}, {{ a.postal_code }}{{ a.scope === 'international' ? ' · Checkout internasional belum tersedia' : '' }}</option>
      </select>
      </label>
      <small
        v-if="error"
        :id="errorId"
      >{{ error }}</small>
    </StoreResult>
    <div
      v-if="status === 'success' && data"
      class="actions"
    >
      <button
        v-if="page > 1"
        type="button"
        @click="page--"
      >
        Alamat sebelumnya
      </button>
      <button
        v-if="page < data.meta.last_page"
        type="button"
        @click="page++"
      >
        Alamat berikutnya
      </button>
    </div>
    <NuxtLink
      class="address-manage-link"
      to="/akun/alamat"
    >Kelola alamat</NuxtLink>
  </div>
</template>

<style scoped>
.address-manage-link {
  display: inline-flex;
  align-items: center;
  min-height: 24px;
  margin-top: 4px;
  text-decoration: underline;
}
</style>
