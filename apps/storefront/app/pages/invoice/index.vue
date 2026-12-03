<script setup lang="ts">
definePageMeta({ middleware: 'customer' })
useHead({ title: 'Tagihan saya · Snowe GO' })
const filters = [{ value: '', label: 'Semua tagihan' }, { value: 'ISSUED', label: 'Perlu dibayar' }, { value: 'PAID', label: 'Lunas' }, { value: 'VOID', label: 'Dibatalkan' }] as const
const groups = [
  { value: '', label: 'Semua tagihan', help: 'Seluruh biaya pesanan', icon: 'layers' },
  { value: 'payment', label: 'Pembayaran barang', help: 'Bayar penuh, DP & pelunasan', icon: 'shopping-bag' },
  { value: 'tax', label: 'Pajak & kirim luar negeri', help: 'Pajak impor dan ongkir internasional', icon: 'globe' },
  { value: 'shipping', label: 'Ongkir lokal', help: 'Tagihan kirim terpisah untuk PO dan Request Order', icon: 'truck' }
] as const
const route = useRoute()
const group = computed(() => groups.find(g => g.value === route.query.group)?.value ?? '')
const active = computed(() => filters.find(f => f.value === route.query.status)?.value ?? '')
const page = computed(() => {
  const n = Number(route.query.page)
  return Number.isSafeInteger(n) && n > 0 ? n : 1
})
const draft = ref(active.value)
watch(active, (value) => {
  draft.value = value
})
function destination(g = group.value, s = active.value, p = 1) {
  return { path: '/invoice', query: { group: g || undefined, status: s || undefined, page: p > 1 ? p : undefined } }
}
const { data, status, refresh } = await useFetch<StoreRead<'/invoices'>>('/api/v1/invoices', { server: false, query: computed(() => ({ page: page.value, status: active.value || undefined, group: group.value || undefined, summary: '1' })) })
const counts = computed(() => data.value?.meta.summary)
</script>

<template>
  <div class="account-shell">
    <CustomerLinks />
    <section class="stack billing-center">
      <StoreHeading
        section="Pusat pembayaran"
        title="Invoice &amp; tagihan"
        description="Semua DP, pelunasan, pajak, dan biaya pengirimanmu dalam satu daftar."
      />
      <dl
        class="bill-grid bill-counts"
        aria-label="Ringkasan semua tagihan"
      >
        <div><dt>Total invoice</dt><dd>{{ counts?.total ?? '—' }}</dd></div>
        <div><dt>Perlu dibayar</dt><dd>{{ counts?.issued ?? '—' }}</dd><NuxtLink :to="destination('', 'ISSUED')">Lihat tagihan aktif →</NuxtLink></div>
        <div><dt>Sudah lunas</dt><dd>{{ counts?.paid ?? '—' }}</dd></div>
        <div><dt>Halaman</dt><dd>{{ page }}</dd></div>
      </dl>
      <nav
        class="bill-grid bill-groups"
        aria-label="Jenis tagihan"
      >
        <NuxtLink
          v-for="g in groups"
          :key="g.label"
          :to="destination(g.value)"
          :aria-current="g.value === group ? 'true' : undefined"
        >
          <SnowIcon :name="g.icon" /><span><strong>{{ g.label }}</strong><small>{{ g.help }}</small></span>
        </NuxtLink>
      </nav>
      <form
        class="bill-filter"
        @submit.prevent="navigateTo(destination(group, draft))"
      >
        <select
          v-model="draft"
          aria-label="Status invoice"
        >
          <option
            v-for="f in filters"
            :key="f.label"
            :value="f.value"
          >
            {{ f.value ? f.label : 'Semua status invoice' }}
          </option>
        </select>
        <button type="submit">
          Terapkan filter
        </button>
      </form>
      <StoreResult
        :status="status"
        :empty="!data?.data.length"
        @retry="refresh()"
      >
        <template #empty>
          <div class="panel empty-bill bill-empty">
            <SnowIcon name="box" />
            <h2>{{ group || active ? 'Tidak ada tagihan yang cocok' : 'Belum ada tagihan' }}</h2>
            <p>{{ group || active ? 'Coba jenis atau status lain untuk melihat tagihanmu.' : 'Tagihan muncul saat pesanan dibuat atau sudah waktunya melunasi.' }}</p>
            <NuxtLink
              v-if="group || active || page > 1"
              to="/invoice"
            >Tampilkan semua tagihan →</NuxtLink>
            <NuxtLink
              v-else
              to="/pesanan"
            >Lihat pesanan saya →</NuxtLink>
          </div>
        </template>
        <NuxtLink
          v-for="bill in data?.data"
          :key="bill.number"
          class="list-row"
          :to="'/invoice/' + bill.number"
        >
          <div><strong>{{ customerInvoiceTitle(bill) }}</strong><p>{{ bill.number }} · {{ invoiceState[bill.status] }}</p><small v-if="bill.status === 'ISSUED'">Jatuh tempo {{ customerDate(bill.due_at) }}</small></div>
          <strong>{{ rupiah(bill.total_amount) }}</strong>
        </NuxtLink>
      </StoreResult>
      <div
        v-if="data && status === 'success'"
        class="actions"
      >
        <NuxtLink
          v-if="page > 1"
          :to="destination(group, active, page - 1)"
        >
          Sebelumnya
        </NuxtLink>
        <small>{{ data.data.length }} dari {{ data.meta.total }} tagihan</small>
        <NuxtLink
          v-if="page < data.meta.last_page"
          :to="destination(group, active, page + 1)"
        >
          Berikutnya
        </NuxtLink>
      </div>
    </section>
  </div>
</template>

<style scoped>
.billing-center { gap: 1rem; min-width: 0; }
.billing-center header h1 { margin: .3rem 0; }
.bill-grid { display: grid; grid-template-columns: repeat(4,minmax(0,1fr)); gap: .65rem; }
.bill-counts > div,.bill-groups a,.bill-filter { background: var(--sheet); border: 1px solid var(--line); border-radius: 12px; padding: .85rem; }
.bill-counts dt,.bill-groups small { color: var(--muted); font-size: .8rem; }
.bill-counts dd { font-weight: 600; font-size: 1.75rem; line-height: 1.35; }
.bill-counts a,.bill-empty a { color: var(--action); text-decoration: underline; }
.bill-counts a { font-size: .78rem; }
.bill-groups a { display: flex; gap: .6rem; align-items: center; }
.bill-groups strong,.bill-groups small { display: block; }
.bill-groups [aria-current=true] { background: var(--ice); border-color: var(--control-border); }
.bill-filter { display: flex; gap: .6rem; }
.bill-filter select { flex: 1; min-width: 0; }
.bill-empty { padding: clamp(2rem,6vw,5rem) 1rem; border: 1px dashed var(--edge); }
.bill-empty .snow-icon { background: var(--blush); border-radius: 50%; width: 3rem; height: 3rem; padding: .7rem; color: var(--pink); }
@media(max-width: 1000px) { .bill-grid { grid-template-columns: repeat(2,minmax(0,1fr)); } }
@media(max-width: 480px) { .bill-filter { flex-direction: column; } .bill-groups a { align-items: start; flex-direction: column; } }
</style>
