<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/pesanan', key: route => route.path })
const base = '/orders/' + encodeURIComponent(String(useRoute().params.number))
const { data, status, refresh } = await useFetch<StoreRead<'/orders/{number}'>>('/api/v1' + base, { server: false, query: { include: 'totals' } })
const o = computed(() => data.value?.data)
const shipmentNumbers = computed(() => o.value?.shipment_numbers ?? [])
const { data: packages, status: trackingStatus, refresh: reloadTracking } = await useAsyncData(
  base + '/tracking',
  () => Promise.all(shipmentNumbers.value.map(async (number) => {
    const response = await $fetch<StoreRead<'/shipments/{number}'>>('/api/v1/shipments/' + encodeURIComponent(number))
    return response.data
  })),
  { server: false, watch: [shipmentNumbers] }
)
const fulfillment = computed(() => {
  const order = o.value
  if (!order || order.fulfillment_status !== 'READY_TO_PACK') return order?.fulfillment_status
  const active = (packages.value ?? []).filter(s => s.status === 'PENDING')
  if (!active.length) return order.fulfillment_status
  const covered = order.items.every(i => active.flatMap(s => s.items).filter(line => line.order_item_id === i.id)
    .reduce((sum, line) => sum + line.qty, 0) >= i.qty - i.cancelled_qty)
  if (covered && active.every(s => s.packing_status === 'READY_FOR_DISPATCH')) return 'READY_FOR_DISPATCH'
  if (covered && active.every(s => ['PACKED', 'READY_FOR_DISPATCH'].includes(s.packing_status))) return 'PACKED'
  return active.some(s => s.packing_status !== 'PENDING') ? 'PACKING' : order.fulfillment_status
})
// Accepted consents may later be voided or reissued, so the invoices remain the source of truth for amounts.
const hasExtraCharges = computed(() => (o.value?.charge_consents ?? []).some(c => c.status === 'ACCEPTED'))
const { busy, problem, run } = useCustomerAction()
const reason = ref('')
const wib = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' })
const milestoneLabels: Record<string, string> = {
  ORDERED: 'Barang sudah dipesankan',
  ARRIVED_IN_INDONESIA: 'Barang sudah sampai di Indonesia',
  AT_WAREHOUSE: 'Barang sudah sampai di gudang'
}
const sourcing = computed(() => (o.value?.sourcing ?? []).map(s => ({ ...s, milestones: s.milestones.filter(m => m.reached_at) })))
async function act(path: string, body: Record<string, unknown>, question: string) {
  if (!window.confirm(question)) return
  await run(async () => {
    await customerWrite(base + path, 'POST', body)
    await refresh()
  })
}
</script>

<template>
  <section class="stack">
    <NuxtLink to="/pesanan">← Pesanan saya</NuxtLink>
    <StoreResult
      :status="status"
      @retry="refresh()"
    >
      <template v-if="o">
        <header class="panel stack">
          <small>Detail pesanan</small>
          <h1>{{ o.number }}</h1>
          <div class="status-grid">
            <div><small>Jenis pesanan</small><OrderStatusBadge :value="o.method" /></div>
            <div><small>Pesanan</small><OrderStatusBadge :value="o.status" /></div>
            <div><small>Pembayaran</small><OrderStatusBadge :value="o.payment_status" /></div>
            <div><small>Pemenuhan barang</small><OrderStatusBadge :value="fulfillment" /></div>
          </div>
        </header>
        <div class="order-columns">
          <div class="panel stack">
            <h2>Produk pesanan</h2>
            <div
              v-for="(i, n) in o.items"
              :key="i.id ?? n"
              class="list-row"
            >
              <div class="ordered-product">
                <img
                  v-if="i.image_url"
                  :src="i.image_url"
                  alt=""
                  width="64"
                  height="64"
                ><span>{{ i.qty }} × {{ i.name }} {{ i.variant }}</span>
              </div>
              <span>{{ i.unit_amount != null ? rupiah(i.unit_amount) + ' / unit' : '' }}</span>
            </div>
          </div>
          <div class="panel stack">
            <h2>Rincian biaya</h2>
            <PriceBreakdown
              :amounts="o"
              total-label="Total pesanan"
            />
            <small v-if="hasExtraCharges">Total ini belum termasuk biaya tambahan yang disetujui; biaya tersebut ditagih lewat invoice terpisah di bawah.</small>
          </div>
        </div>
        <div class="panel stack">
          <h2>Tagihan dan pengiriman</h2>
          <p v-if="o.address">
            {{ o.address.recipient }} · {{ o.address.line1 }} · {{ o.address.regions.district.name }} {{ o.address.postal_code }}
          </p>
          <NuxtLink
            v-for="n in o.invoice_numbers"
            :key="n"
            :to="'/invoice/' + n"
          >Invoice {{ n }} →</NuxtLink>
          <NuxtLink
            v-for="n in o.payment_numbers"
            :key="n"
            :to="'/pembayaran/' + n"
          >Pembayaran {{ n }} →</NuxtLink>
          <NuxtLink
            v-for="n in o.shipment_numbers"
            :key="n"
            :to="'/pengiriman/' + n"
          >Lacak paket {{ n }} →</NuxtLink>
          <p v-if="o.checkout_shipping">
            {{ o.checkout_shipping.carrier_label }} · {{ o.checkout_shipping.service_code }} · {{ rupiah(o.checkout_shipping.amount) }}
          </p>
        </div>
        <section
          v-if="shipmentNumbers.length"
          class="panel stack"
        >
          <h2>Pelacakan paket</h2>
          <p
            v-if="trackingStatus === 'pending'"
            role="status"
          >
            Memuat perjalanan paket...
          </p>
          <button
            v-else-if="trackingStatus === 'error'"
            @click="reloadTracking()"
          >
            Muat ulang pelacakan
          </button>
          <article
            v-for="parcel in packages"
            :key="parcel.number"
            class="stack"
          >
            <strong>{{ parcel.carrier_label }} · {{ parcel.service_code }}</strong>
            <NuxtLink :to="'/pengiriman/' + parcel.number">{{ parcel.number }}</NuxtLink>
            <OrderStatusBadge :value="parcel.status === 'PENDING' ? parcel.packing_status : parcel.status" />
            <p>Resi {{ parcel.tracking_number || parcel.provider_awb || 'belum tersedia' }}</p>
            <ol
              v-if="parcel.tracking.length"
              class="procurement-tracking"
            >
              <li
                v-for="(event, index) in parcel.tracking"
                :key="index"
              >
                <span aria-hidden="true">&#10003;</span><OrderStatusBadge :value="event.status" />
                <time :datetime="event.occurred_at">{{ wib.format(new Date(event.occurred_at)) }} WIB</time>
              </li>
            </ol>
            <small v-else>Belum ada pembaruan perjalanan dari kurir.</small>
          </article>
        </section>
        <div
          v-if="sourcing.length"
          class="panel stack"
        >
          <h2>Status pengadaan barang</h2>
          <div
            v-for="(s, si) in sourcing"
            :key="s.order_item_id ?? si"
            class="stack"
          >
            <p><strong>{{ s.name }}</strong></p>
            <p v-if="!s.milestones.length">
              Menunggu pengadaan. Belum ada tahap pengadaan yang tercatat.
            </p>
            <ol
              v-else
              class="procurement-tracking"
            >
              <li
                v-for="m in s.milestones"
                :key="m.key"
              >
                <span aria-hidden="true">✓</span>
                {{ milestoneLabels[m.key] ?? 'Pembaruan pengadaan' }}
                <time
                  v-if="m.reached_at"
                  :datetime="m.reached_at"
                >· {{ wib.format(new Date(m.reached_at)) }} WIB</time>
              </li>
            </ol>
          </div>
          <small v-if="o.shipment_numbers.length">Lacak paket melalui tautan pengiriman di atas.</small>
        </div>
        <article
          v-for="c in o.charge_consents"
          :key="c.id"
          class="panel stack"
        >
          <h2>Biaya tambahan · {{ rupiah(c.amount) }}</h2>
          <p><OrderStatusBadge :value="c.status" /> · {{ c.expires_at }}</p>
          <p
            v-for="(l, i) in c.lines"
            :key="i"
          >
            {{ l.description }} · {{ rupiah(l.amount) }}
          </p>
          <div
            v-if="c.status === 'PROPOSED'"
            class="actions"
          >
            <button
              :disabled="busy"
              @click="act('/charge-consents/' + c.id + '/decisions', { decision: 'ACCEPT' }, 'Setujui biaya tambahan ini?')"
            >
              Setujui biaya
            </button>
            <button
              class="subtle"
              :disabled="busy"
              @click="act('/charge-consents/' + c.id + '/decisions', { decision: 'REJECT' }, 'Tolak biaya tambahan?')"
            >
              Tolak
            </button>
          </div>
        </article>
        <div class="panel stack">
          <h2>Riwayat</h2>
          <p
            v-for="(h, i) in o.history"
            :key="i"
          >
            {{ wib.format(new Date(h.occurred_at)) }} WIB · <OrderStatusBadge :value="h.to_status" />
          </p>
        </div>
        <details
          v-if="o.status === 'PENDING_PAYMENT' && o.payment_status === 'UNPAID'"
          class="panel"
        >
          <summary>Batalkan pesanan</summary>
          <form @submit.prevent="act('/cancellations', { reason_code: reason }, 'Batalkan pesanan ini?')">
            <ReasonChoice
              v-model="reason"
              domain="orders"
            />
            <button :disabled="busy || !reason">
              Konfirmasi pembatalan
            </button>
          </form>
        </details>
        <button
          v-if="o.status === 'CONFIRMED' && o.fulfillment_status === 'DELIVERED'"
          :disabled="busy"
          @click="act('/completions', {}, 'Konfirmasi pesanan selesai?')"
        >
          Selesaikan pesanan
        </button>
        <RefundForm
          v-if="(o.refundable_amount ?? 0) > 0"
          :order="o"
        />
      </template>
    </StoreResult>
    <p
      v-if="problem"
      role="alert"
    >
      {{ problem }}
    </p>
  </section>
</template>

<style scoped>
.ordered-product { display: flex; align-items: center; gap: 12px; min-width: 0; }
.ordered-product img { flex: none; object-fit: contain; border-radius: var(--radius-input); }
.status-grid, .order-columns { display: grid; gap: 16px; }
.status-grid { grid-template-columns: repeat(auto-fit,minmax(132px,1fr)); }
.status-grid > div { display: grid; justify-items: start; gap: 6px; }
.order-columns > * { min-width: 0; }
@media (min-width: 768px) { .order-columns { grid-template-columns: 1.4fr 1fr; align-items: start; } }
.procurement-tracking li { position: relative; }
.procurement-tracking li:not(:last-child)::after { content: ''; position: absolute; left: 13px; top: 44px; bottom: -16px; width: 2px; background: var(--primary); opacity: .3; }

.procurement-tracking { list-style: none; padding: 0; margin: 0; }
.procurement-tracking li { display: grid; grid-template-columns: 28px 1fr; gap: 8px 12px; padding: 16px 0;  }
.procurement-tracking li > span { display: grid; place-items: center; width: 28px; height: 28px; border-radius: 50%; background: var(--primary); color: white; }
.procurement-tracking time { grid-column: 2; color: var(--muted); font-size: .875rem; }
</style>
