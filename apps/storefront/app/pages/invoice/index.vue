<script setup lang="ts">
definePageMeta({ middleware: 'customer' })
useHead({ title: 'Tagihan saya · Snowe GO' })
const filters = [{ value: '', label: 'Semua tagihan' }, { value: 'ISSUED', label: 'Perlu dibayar' }, { value: 'PAID', label: 'Lunas' }, { value: 'VOID', label: 'Dibatalkan' }] as const
const active = ref<typeof filters[number]['value']>('')
const page = ref(1)
function select(value: typeof active.value) {
  page.value = 1
  active.value = value
}
const { data, status, refresh } = await useFetch<StoreRead<'/invoices'>>('/api/v1/invoices', { server: false, query: computed(() => ({ page: page.value, status: active.value || undefined })) })
</script>

<template>
  <div class="account-shell">
    <CustomerLinks />
    <section class="stack">
      <header class="panel">
        <span class="eyebrow">Pusat pembayaran</span>
        <h1>Tagihan saya</h1>
        <p>Uang muka, pelunasan, dan biaya tambahan pesananmu dalam satu daftar.</p>
      </header>
      <div
        class="actions invoice-filters"
        aria-label="Filter status tagihan"
      >
        <button
          v-for="f in filters"
          :key="f.label"
          :aria-pressed="active === f.value"
          @click="select(f.value)"
        >
          {{ f.label }}
        </button>
      </div>
      <StoreResult
        :status="status"
        :empty="!data?.data.length"
        @retry="refresh()"
      >
        <template #empty>
          <div class="panel empty-bill">
            <SnowIcon name="box" /><h2>Belum ada tagihan di sini</h2><p>Tagihan muncul saat pesanan dibuat atau sudah waktunya melunasi.</p><NuxtLink to="/pesanan">Lihat pesanan saya →</NuxtLink>
          </div>
        </template>
        <NuxtLink
          v-for="bill in data?.data"
          :key="bill.number"
          class="list-row"
          :to="'/invoice/' + bill.number"
        >
          <div><strong>{{ invoicePurpose[bill.purpose] }}</strong><p>{{ bill.number }} · {{ invoiceState[bill.status] }}</p><small v-if="bill.status === 'ISSUED'">Jatuh tempo {{ customerDate(bill.due_at) }}</small></div>
          <strong>{{ rupiah(bill.total_amount) }}</strong>
        </NuxtLink>
      </StoreResult>
      <div
        v-if="data && data.meta.total"
        class="actions"
      >
        <button
          :disabled="page === 1"
          @click="page--"
        >
          Sebelumnya
        </button>
        <span>{{ data.meta.page }} / {{ data.meta.last_page }} · {{ data.meta.total }} tagihan</span>
        <button
          :disabled="page >= data.meta.last_page"
          @click="page++"
        >
          Berikutnya
        </button>
      </div>
    </section>
  </div>
</template>
