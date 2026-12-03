<script setup lang="ts">
const props = defineProps<{ slug: string, name: string }>()
const base = '/products/' + encodeURIComponent(props.slug) + '/reviews'
const page = ref(1)
const { data, status, refresh } = await useFetch<StoreRead<'/products/{slug}/reviews'>>('/api/v1' + base, { query: { page } })
const { data: mine, error, refresh: check } = useFetch<StoreRead<'/products/{slug}/reviews/mine'>>('/api/v1' + base + '/mine', { server: false, cache: 'no-store' })
const rating = ref<number>()
const comment = ref('')
const { run, busy, notice, problem } = useCustomerAction()
async function submit() {
  await run(async () => {
    await customerWrite(base, 'POST', { rating: rating.value, comment: comment.value.trim() })
    await check()
  }, 'Terima kasih! Ulasanmu menunggu persetujuan toko.')
}
</script>

<template>
  <section class="stack">
    <div><span class="eyebrow">Ulasan pembeli</span><h2>Penilaian untuk {{ name }}</h2></div>
    <div class="review-grid">
      <div class="panel stack">
        <StoreResult
          :status="status"
          :empty="!data?.data.length"
          empty-label="Belum ada ulasan yang disetujui untuk produk ini."
          @retry="refresh()"
        >
          <article
            v-for="(row, i) in data?.data"
            :key="i"
          >
            <strong>{{ row.rating }} / 5</strong> · Pembeli terverifikasi
            <p class="prose-copy">
              {{ row.comment }}
            </p>
          </article>
        </StoreResult>
        <BasePagination
          v-if="data"
          :page="page"
          :last="data.meta.last_page"
          @change="page = $event"
        />
      </div>
      <aside class="panel stack">
        <h3>Ulasan terbuka setelah pesanan selesai</h3>
        <form
          v-if="mine?.data.eligible"
          @submit.prevent="submit"
        >
          <label>Penilaian<select
            v-model="rating"
            required
          ><option
            disabled
            :value="undefined"
          >Pilih bintang</option><option
            v-for="n in 5"
            :key="n"
            :value="n"
          >{{ n }} bintang</option></select></label>
          <label>Komentar<textarea
            v-model="comment"
            required
            maxlength="1500"
          /></label>
          <BaseButton
            type="submit"
            :loading="busy"
            :disabled="!rating || !comment.trim()"
          >
            Kirim untuk ditinjau
          </BaseButton>
        </form>
        <p v-else-if="mine?.data.status">
          {{ mine.data.status === 'PENDING' ? 'Ulasanmu sedang ditinjau toko.' : mine.data.status === 'APPROVED' ? 'Ulasanmu sudah diterbitkan.' : 'Ulasanmu tidak diterbitkan.' }}
        </p>
        <p v-else>
          Hanya pelanggan yang telah menyelesaikan pesanan produk ini yang dapat memberi bintang dan komentar.
        </p>
        <NuxtLink
          v-if="error?.statusCode === 401"
          :to="{ path: '/masuk', query: { next: '/produk/' + slug } }"
        >Masuk untuk memeriksa pesananmu</NuxtLink>
        <button
          v-else-if="error && error.statusCode !== 403"
          @click="check()"
        >
          Periksa kembali kelayakan ulasan
        </button>
        <p
          v-if="problem"
          role="alert"
        >
          {{ problem }}
        </p><p
          v-if="notice"
          role="status"
        >
          {{ notice }}
        </p>
      </aside>
    </div>
  </section>
</template>

<style scoped>
.review-grid { display:grid; align-items:start; grid-template-columns:2fr 1fr; gap:var(--s4); }
.review-grid article { overflow-wrap:anywhere; }
@media(max-width:700px) { .review-grid { grid-template-columns:minmax(0,1fr); } }
</style>
