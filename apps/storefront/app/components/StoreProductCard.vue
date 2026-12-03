<script setup lang="ts">
defineProps<{ p: ProductCard }>()
function startingPrice(product: ProductCard) {
  const available = product.offers.filter(offer => offer.available)
  return Math.min(...(available.length ? available : product.offers).map(offer => offer.from_amount))
}
function nextPo(product: ProductCard) {
  return product.offers.find(o => o.ends_at && o.available) ?? product.offers.find(o => o.ends_at)
}
</script>

<template>
  <article class="catalog-item">
    <NuxtLink
      class="product-card"
      :to="'/produk/' + p.slug"
    >
      <div class="cover">
        <div class="card-methods"><span
          v-for="method in new Set(p.offers.map(o => o.method))"
          :key="method"
          :class="{ po: method === 'PO' }"
          :title="method === 'RTS' ? 'Siap kirim' : 'Preorder'"
        >{{ method }}</span></div>
        <img
          v-if="p.cover_url"
          :src="p.cover_url"
          alt=""
          loading="lazy"
        >
        <span v-else>Snowe GO</span>
      </div>
      <div class="card-copy">
        <small>{{ p.category_slugs.join(' · ') }}</small>
        <h3>{{ p.name }}</h3>
        <div v-if="p.offers.length">
          <small v-if="nextPo(p)?.origin">{{ nextPo(p)?.origin }}</small>
          <small v-if="!p.offers.some(offer => offer.available)">Belum tersedia</small>
          <p
            v-if="nextPo(p)?.ends_at"
            class="deadline"
          ><SnowIcon name="calendar" /> PO tutup {{ preorderDeadline(nextPo(p)!.ends_at!) }}</p>
          <p class="price">Mulai {{ rupiah(startingPrice(p)) }}</p>
        </div>
        <p v-else>Belum ada penawaran</p>
        <span class="card-detail">Lihat detail →</span>
      </div>
    </NuxtLink>
    <FavoriteButton
      :slug="p.slug"
      :name="p.name"
      compact
    />
  </article>
</template>

<style scoped>
.cover { position: relative; }
.card-methods { position: absolute; inset: .7rem auto auto .7rem; display: flex; gap: .3rem; }
.card-methods span { padding: .18rem .65rem; border-radius: 1rem; background: var(--mint); color: var(--success-ink); font-weight: 600; font-size: .82rem; }
.card-methods .po { background: var(--blush); color: var(--pink); }
.deadline { display: flex; align-items: center; gap: .3rem; background: var(--blush); color: var(--pink); border-radius: .55rem; padding: .4rem; font-size: .8rem; }
.deadline .snow-icon { width: 16px; height: 16px; }
.card-detail { display: block; padding: .45rem; margin-top: .5rem; text-align: center; border-radius: .6rem; background: var(--ice); color: var(--action-hover); }
</style>
