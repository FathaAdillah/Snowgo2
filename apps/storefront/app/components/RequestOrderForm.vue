<script setup lang="ts">
const { busy, problem, run } = useCustomerAction()
const write = useRetryableCustomerWrite()
const title = ref('')
const description = ref('')
const budget = ref<number | ''>()
const target = ref('')
const item = () => ({ name: '', qty: 1, source_url: '', options: '' })
const items = ref([item()])
async function submit() {
  await run(async () => {
    const response = await write<{ data: { number: string } }>('/request-orders', {
      title: title.value, description: description.value, ...(typeof budget.value === 'number' ? { budget_amount: budget.value } : {}),
      ...(target.value ? { target_date: target.value } : {}),
      items: items.value.map(i => ({ name: i.name, qty: i.qty, ...(i.source_url ? { source_url: i.source_url } : {}), ...(i.options ? { options: i.options } : {}) }))
    })
    await navigateTo('/request-order/' + response.data.number)
  })
}
</script>

<template>
  <form
    class="panel stack"
    @submit.prevent="submit"
  >
    <h2>Pengajuan baru</h2>
    <label>Judul<input
      v-model="title"
      maxlength="160"
      required
    >
    </label>
    <label>Deskripsi<textarea
      v-model="description"
      required
      maxlength="5000"
    />
    </label>
    <div class="form-grid">
      <label>Budget (opsional)<input
        v-model.number="budget"
        type="number"
        min="0"
      >
      </label>
      <label>Target tanggal (opsional)<input
        v-model="target"
        type="date"
      >
      </label>
    </div>
    <fieldset
      v-for="(row, i) in items"
      :key="i"
      class="form-grid"
    >
      <legend>Barang {{ i + 1 }}</legend>
      <label>Nama barang<input
        v-model="row.name"
        required
      >
      </label>
      <label>Jumlah<input
        v-model.number="row.qty"
        required
        type="number"
        min="1"
        max="10000"
      >
      </label>
      <label>Tautan produk<input
        v-model="row.source_url"
        type="url"
      >
      </label>
      <label>Varian atau opsi<input v-model="row.options">
      </label>
      <button
        v-if="items.length > 1"
        class="subtle"
        type="button"
        @click="items.splice(i, 1)"
      >
        Hapus barang
      </button>
    </fieldset>
    <div class="actions">
      <button
        class="subtle"
        type="button"
        @click="items.push(item())"
      >
        Tambah barang
      </button>
      <button :disabled="busy">
        Kirim pengajuan
      </button>
    </div>
    <p
      v-if="problem"
      role="alert"
    >
      {{ problem }}
    </p>
  </form>
</template>
