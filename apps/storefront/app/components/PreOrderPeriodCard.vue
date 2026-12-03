<script setup lang="ts">
type Offer = StoreRead<'/products/{slug}'>['data']['variants'][number]['offers'][number]
const props = defineProps<{ offer: Offer }>()
const now = ref<number>()
let timer: ReturnType<typeof setInterval>
onMounted(() => {
  now.value = Date.now()
  timer = setInterval(() => {
    now.value = Date.now()
  }, 30000)
})
onUnmounted(() => clearInterval(timer))
const remaining = computed(() => {
  if (!now.value || !props.offer.ends_at) return ''
  const minutes = Math.ceil((Date.parse(props.offer.ends_at) - now.value) / 60000)
  if (minutes <= 0) return 'Periode pemesanan berakhir'
  if (minutes >= 1440) return `${Math.floor(minutes / 1440)} hari ${Math.floor(minutes % 1440 / 60)} jam lagi`
  return `${Math.floor(minutes / 60)} jam ${minutes % 60} menit lagi`
})
</script>

<template>
  <div class="preorder-period">
    <span class="eyebrow">Jadwal pemesanan</span>
    <h2>Periode PO</h2>
    <dl class="po-clock">
      <div><dt>Mulai</dt><dd>{{ offer.starts_at ? preorderDeadline(offer.starts_at) : '—' }}</dd></div>
      <div><dt>Tutup</dt><dd>{{ offer.ends_at ? preorderDeadline(offer.ends_at) : '—' }}</dd></div>
      <div><dt>Sisa waktu</dt><dd>{{ remaining || 'Menghitung…' }}</dd></div>
    </dl>
    <small>Pesanan diterima sampai waktu penutupan di atas (WIB).</small>
    <p v-if="offer.transport_mode">
      Pengiriman: {{ offer.transport_mode === 'AIR' ? 'Kargo udara' : offer.transport_mode === 'SEA' ? 'Kargo laut' : 'Moda lainnya' }}
    </p>
    <p v-if="offer.transport_estimate">
      Estimasi perjalanan: {{ offer.transport_estimate }}
    </p>
    <p v-if="offer.import_estimate">
      Estimasi biaya impor: {{ offer.import_estimate }}
    </p>
    <p v-if="offer.ready_eta_from && offer.ready_eta_to">
      Perkiraan siap: {{ customerDate(offer.ready_eta_from) }} – {{ customerDate(offer.ready_eta_to) }}
    </p>
    <p>Ongkir lokal dan biaya impor, jika ada, ditagihkan melalui invoice terpisah dari pembayaran barang.</p>
    <details
      v-if="offer.terms"
      class="po-terms"
    >
      <summary>Ketentuan preorder</summary><p class="prose-copy">
        {{ offer.terms }}
      </p>
    </details>
  </div>
</template>

<style scoped>
.po-clock { display:grid; grid-template-columns:repeat(auto-fit,minmax(8rem,1fr)); gap:var(--s2); margin-block:var(--s2); }
.po-clock div { padding:var(--s3); background:var(--sheet); border:1px solid var(--edge); border-radius:var(--radius-input); }
.po-clock dt { font-size:.8rem; color:var(--muted); }
.po-clock dd { margin:0; font-weight:600; }
</style>
