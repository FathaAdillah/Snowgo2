<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/pesanan', key: route => route.path })
const base = '/orders/' + encodeURIComponent(String(useRoute().params.number))
const { data, status, refresh } = await useFetch<StoreRead<'/orders/{number}'>>('/api/v1' + base, { server: false, query: { include: 'totals' } })
const o = computed(() => data.value?.data)
const shipmentNumbers = computed(() => o.value?.shipment_numbers ?? [])
const { data: packages, status: trackingStatus, refresh: reloadTracking } = await useAsyncData(
  base + '/tracking',
  () => Promise.all(shipmentNumbers.value.map(async (number) => {
    try {
      const response = await $fetch<StoreRead<'/shipments/{number}'>>('/api/v1/shipments/' + encodeURIComponent(number))
      return { number, detail: response.data }
    } catch {
      return { number, detail: null }
    }
  })),
  { server: false, watch: [shipmentNumbers] }
)
const canComplete = computed(() => o.value?.status === 'CONFIRMED' && o.value.fulfillment_status === 'DELIVERED')
const hasBills = computed(() => Boolean(o.value?.invoice_numbers.length || o.value?.payment_numbers.length))
const showBillShortcut = computed(() => hasBills.value && ['UNPAID', 'PARTIALLY_PAID'].includes(o.value?.payment_status ?? '') && !['CANCELLED', 'EXPIRED', 'COMPLETED'].includes(o.value?.status ?? ''))
const fulfillment = computed(() => {
  const order = o.value
  if (!order || order.fulfillment_status !== 'READY_TO_PACK') return order?.fulfillment_status
  const active = (packages.value ?? []).flatMap(({ detail }) => detail?.status === 'PENDING' ? [detail] : [])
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
const write = useRetryableCustomerWrite()
const actionError = ref<HTMLElement | null>(null)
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
    await write(base + path, body)
    await refresh()
  })
  if (problem.value) {
    await nextTick()
    actionError.value?.focus()
  }
}
</script>

<template>
  <section class="stack">
    <NuxtLink to="/pesanan">← Pesanan saya</NuxtLink>
    <StoreResult
      :status="status"
      :empty="!o"
      empty-label="Detail pesanan belum tersedia."
      @retry="refresh()"
    >
      <template v-if="o">
        <header class="panel stack order-header">
          <div class="order-heading">
            <div>
              <p class="eyebrow">
                Detail pesanan
              </p>
              <h1>{{ o.number }}</h1>
            </div>
            <OrderStatusBadge :value="o.status" />
          </div>
          <dl class="status-grid">
            <div><dt>Jenis pesanan</dt><dd><OrderStatusBadge :value="o.method" /></dd></div>
            <div><dt>Pembayaran</dt><dd><OrderStatusBadge :value="o.payment_status" /></dd></div>
            <div><dt>Penyiapan dan pengiriman</dt><dd><OrderStatusBadge :value="fulfillment" /></dd></div>
          </dl>
          <p
            v-if="problem"
            ref="actionError"
            role="alert"
            tabindex="-1"
          >
            {{ problem }}
          </p>
          <div
            v-if="showBillShortcut || canComplete"
            class="actions"
          >
            <NuxtLink
              v-if="showBillShortcut"
              class="ui-button"
              data-tone="secondary"
              to="#tagihan"
            >
              Lihat tagihan
            </NuxtLink>
            <BaseButton
              v-if="canComplete"
              :disabled="busy"
              @click="act('/completions', {}, 'Konfirmasi pesanan selesai?')"
            >
              Selesaikan pesanan
            </BaseButton>
          </div>
          <small v-if="canComplete">Selesaikan pesanan setelah kamu menerima dan memeriksa barang.</small>
        </header>

        <section
          v-if="shipmentNumbers.length"
          class="panel stack"
          aria-labelledby="pelacakan"
        >
          <h2 id="pelacakan">
            Pelacakan paket
          </h2>
          <p
            v-if="trackingStatus === 'pending' || trackingStatus === 'idle'"
            role="status"
          >
            Memuat perjalanan paket…
          </p>
          <div
            v-if="trackingStatus === 'error' || packages?.some(parcel => !parcel.detail)"
            class="stack"
          >
            <p role="status">
              Sebagian atau seluruh detail pelacakan belum dapat dimuat.
            </p>
            <div class="actions">
              <BaseButton
                tone="secondary"
                :loading="trackingStatus === 'pending'"
                @click="reloadTracking()"
              >
                Muat ulang pelacakan
              </BaseButton>
            </div>
          </div>
          <article
            v-for="parcel in packages"
            :key="parcel.number"
            class="order-record stack"
          >
            <div class="order-heading">
              <h3>{{ [parcel.detail?.carrier_label, parcel.detail?.service_code].filter(Boolean).join(' · ') || 'Paket ' + parcel.number }}</h3>
              <OrderStatusBadge
                v-if="parcel.detail"
                :value="parcel.detail.status === 'PENDING' ? parcel.detail.packing_status : parcel.detail.status"
              />
            </div>
            <template v-if="parcel.detail">
              <p>Resi <strong>{{ parcel.detail.tracking_number || parcel.detail.provider_awb || 'belum tersedia' }}</strong></p>
              <details
                v-if="parcel.detail.tracking.length"
                class="order-disclosure"
                open
              >
                <summary>Perjalanan paket</summary>
                <ol class="order-timeline">
                  <li
                    v-for="(event, index) in [...parcel.detail.tracking].reverse()"
                    :key="index"
                  >
                    <div>
                      <OrderStatusBadge :value="event.status" />
                      <time :datetime="event.occurred_at">{{ wib.format(new Date(event.occurred_at)) }} WIB</time>
                    </div>
                  </li>
                </ol>
              </details>
              <p
                v-else
                class="order-note"
              >
                Belum ada pembaruan perjalanan dari kurir.
              </p>
            </template>
            <NuxtLink :to="'/pengiriman/' + parcel.number">Detail paket {{ parcel.number }} →</NuxtLink>
          </article>
        </section>

        <div class="order-columns">
          <div class="stack">
            <section class="panel stack">
              <h2>Produk pesanan</h2>
              <p
                v-if="!o.items.length"
                class="order-note"
              >
                Belum ada produk yang tercatat.
              </p>
              <div
                v-for="(item, index) in o.items"
                :key="item.id ?? index"
                class="order-record product-line"
              >
                <img
                  v-if="item.image_url"
                  :src="item.image_url"
                  alt=""
                  width="64"
                  height="64"
                >
                <div>
                  <strong>{{ item.name || 'Produk pesanan' }}</strong>
                  <p v-if="item.variant">
                    {{ item.variant }}
                  </p>
                  <p class="order-note">
                    {{ item.qty }} unit<span v-if="item.cancelled_qty"> · {{ item.cancelled_qty }} dibatalkan</span>
                  </p>
                </div>
                <span
                  v-if="item.unit_amount != null"
                  class="unit-price"
                >{{ rupiah(item.unit_amount) }} / unit</span>
              </div>
            </section>
            <section
              v-if="o.address || o.checkout_shipping"
              class="panel stack"
            >
              <h2>Tujuan pengiriman</h2>
              <div v-if="o.address">
                <strong>{{ o.address.recipient }}</strong>
                <p>{{ o.address.line1 }}</p>
                <p>{{ o.address.regions.district.name }} {{ o.address.postal_code }}</p>
              </div>
              <p v-if="o.checkout_shipping">
                Layanan pilihan: {{ o.checkout_shipping.carrier_label }} · {{ o.checkout_shipping.service_code }}
              </p>
            </section>
          </div>
          <section
            id="tagihan"
            class="panel stack"
            tabindex="-1"
            aria-labelledby="judul-tagihan"
          >
            <h2 id="judul-tagihan">
              Biaya dan tagihan
            </h2>
            <PriceBreakdown
              :amounts="o"
              total-label="Total pesanan"
            />
            <small v-if="hasExtraCharges">Biaya tambahan yang disetujui ditagih lewat invoice terpisah dan belum termasuk dalam total pesanan.</small>
            <p
              v-if="!hasBills"
              class="order-note"
            >
              Belum ada invoice atau pembayaran yang tercatat.
            </p>
            <ul
              v-else
              class="billing-links"
            >
              <li
                v-for="n in o.invoice_numbers"
                :key="'invoice-' + n"
              >
                <NuxtLink :to="'/invoice/' + n">Invoice {{ n }} →</NuxtLink>
              </li>
              <li
                v-for="n in o.payment_numbers"
                :key="'payment-' + n"
              >
                <NuxtLink :to="'/pembayaran/' + n">Pembayaran {{ n }} →</NuxtLink>
              </li>
            </ul>
          </section>
        </div>
        <article
          v-for="c in o.charge_consents"
          :key="c.id"
          class="panel stack"
        >
          <h2>Biaya tambahan · {{ rupiah(c.amount) }}</h2>
          <p><OrderStatusBadge :value="c.status" /> · Batas keputusan {{ wib.format(new Date(c.expires_at)) }} WIB</p>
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
        <details
          v-if="sourcing.length"
          class="panel order-disclosure"
          :open="!shipmentNumbers.length"
        >
          <summary>Progres pengadaan barang</summary>
          <div
            v-for="(item, index) in sourcing"
            :key="item.order_item_id ?? index"
            class="order-record stack"
          >
            <h3>{{ item.name || 'Produk pesanan' }}</h3>
            <p
              v-if="!item.milestones.length"
              class="order-note"
            >
              Belum ada tahap pengadaan yang tercatat.
            </p>
            <ol
              v-else
              class="order-timeline"
            >
              <li
                v-for="milestone in [...item.milestones].reverse()"
                :key="milestone.key"
              >
                <div>
                  <strong>{{ milestoneLabels[milestone.key] ?? 'Pembaruan pengadaan' }}</strong>
                  <time
                    v-if="milestone.reached_at"
                    :datetime="milestone.reached_at"
                  >{{ wib.format(new Date(milestone.reached_at)) }} WIB</time>
                </div>
              </li>
            </ol>
          </div>
        </details>
        <details
          v-if="o.history.length"
          class="panel order-disclosure"
        >
          <summary>Riwayat perubahan pesanan</summary>
          <ol class="order-timeline">
            <li
              v-for="(event, index) in [...o.history].sort((a, b) => Date.parse(b.occurred_at) - Date.parse(a.occurred_at))"
              :key="index"
            >
              <div>
                <OrderStatusBadge :value="event.to_status" />
                <time :datetime="event.occurred_at">{{ wib.format(new Date(event.occurred_at)) }} WIB</time>
              </div>
            </li>
          </ol>
        </details>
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
        <RefundForm
          v-if="(o.refundable_amount ?? 0) > 0"
          :order="o"
        />
      </template>
    </StoreResult>
  </section>
</template>

<style scoped>
.order-header { background: linear-gradient(135deg, var(--sheet), var(--ice)); }
.order-heading { display: flex; flex-wrap: wrap; align-items: flex-start; justify-content: space-between; gap: 8px 16px; }
.order-heading h1, .order-heading h3 { overflow-wrap: anywhere; }
.status-grid, .order-columns { display: grid; gap: 16px; }
.status-grid { grid-template-columns: repeat(auto-fit, minmax(min(100%, 152px), 1fr)); margin: 0; }
.status-grid dt, .order-note, .order-timeline time { color: var(--muted); font-size: .875rem; }
.status-grid dd { margin: 4px 0 0; }
.order-columns > *, .product-line > div { min-width: 0; }
@media (min-width: 960px) { .order-columns { grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); align-items: start; } }
.order-record { padding-block-start: 16px; border-block-start: 1px solid var(--line); min-width: 0; overflow-wrap: anywhere; }
.product-line { display: flex; flex-wrap: wrap; align-items: flex-start; gap: 8px 12px; }
.product-line img { flex: none; object-fit: contain; border-radius: var(--radius-input); }
.product-line > div { flex: 1 1 144px; }
.unit-price { color: var(--pink); font-weight: 700; }
.billing-links { list-style: none; padding: 12px 0 0; margin: 0; border-block-start: 1px solid var(--line); overflow-wrap: anywhere; }
.billing-links a { display: inline-flex; align-items: center; min-height: 44px; }
#tagihan { scroll-margin-top: 16px; }
.order-disclosure summary { cursor: pointer; min-height: 44px; align-content: center; font-weight: 700; }
.order-timeline { list-style: none; margin: 0; padding: 0; }
.order-timeline li { display: grid; grid-template-columns: 12px minmax(0, 1fr); gap: 12px; position: relative; padding: 8px 0; }
.order-timeline li::before { content: ''; z-index: 1; margin-top: 6px; width: 10px; height: 10px; border-radius: 50%; background: var(--action); }
.order-timeline li:not(:last-child)::after { content: ''; position: absolute; left: 4px; top: 16px; bottom: -16px; border-inline-start: 2px solid var(--line); }
.order-timeline time { display: block; margin-top: 4px; }
</style>
