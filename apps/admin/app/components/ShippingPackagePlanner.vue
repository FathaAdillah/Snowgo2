<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { formatNumber, formatRupiah } from '~/utils/format'
import { statusMeta } from '~/utils/status'

type Order = paths['/admin/orders']['get']['responses'][200]['content']['application/json']['data'][number]
type Rate = paths['/admin/shipment-rate-options']['get']['responses'][200]['content']['application/json']['data'][number]
type Line = { id: string, sku: string | null, name: string, variant: string | null, qty: number, max: number, weight_g: number | null }
const emit = defineEmits<{ saved: [], cancel: [] }>()
const { can } = useAdminAuth()
const order = ref<RemoteChoice>()
const warehouse = ref<RemoteChoice>()
const orderRows = ref<Order>()
const orderLoading = ref(false)
const orderProblem = ref('')
const lines = ref<Line[]>([])
const selectedLines = computed(() => lines.value.filter(line => line.qty > 0))
const unitCount = computed(() => selectedLines.value.reduce((sum, line) => sum + line.qty, 0))
const missingWeights = computed(() => selectedLines.value.filter(line => !line.weight_g || line.weight_g < 1))
const goodsWeight = computed(() => selectedLines.value.reduce((sum, line) => sum + (line.weight_g ?? 0) * line.qty, 0))
const selectionValid = computed(() => selectedLines.value.length > 0
  && lines.value.every(line => Number.isInteger(line.qty) && line.qty >= 0 && line.qty <= line.max))
const usesCheckoutRate = computed(() => orderRows.value?.method === 'READY_TO_SHIP' || !!orderRows.value?.checkout_shipping)
const measured = ref(false)
const measuredWeight = ref<number>()
const weight = computed(() => {
  if (!selectionValid.value) return undefined
  const value = measured.value && !usesCheckoutRate.value ? measuredWeight.value : missingWeights.value.length ? undefined : goodsWeight.value
  return value !== undefined && Number.isInteger(value) && value > 0 && value <= 2147483647 ? value : undefined
})
const rates = ref<Rate[]>([])
const ratesContext = ref('')
const chosenRate = ref<Rate>()
const rateProblem = ref('')
const loadingRates = ref(false)
const action = ref<InventoryAction>()
const orderChoice = (row: Order): RemoteChoice => ({ value: row.number, label: row.number, description: `${statusMeta(row.method).label} · ${statusMeta(row.fulfillment_status).label}` })
const warehouseChoice = (row: { id: number, code: string, name: string }): RemoteChoice => ({ value: row.id, label: `${row.code} · ${row.name}` })
let orderRequest = 0
let rateRequest = 0

async function loadOrder(next: RemoteChoice | undefined) {
  const request = ++orderRequest
  orderRows.value = undefined
  warehouse.value = undefined
  lines.value = []
  measured.value = false
  measuredWeight.value = undefined
  orderProblem.value = ''
  orderLoading.value = !!next
  if (!next) return
  try {
    const { data } = await $fetch<{ data: Order }>(`${inventoryApi}/orders/${encodeURIComponent(String(next.value))}`)
    if (request !== orderRequest) return
    orderRows.value = data
    lines.value = data.items.filter(item => item.id && item.packable_qty > 0).map(item => ({
      id: item.id!, sku: item.sku, name: item.name ?? 'Barang pesanan', variant: item.variant,
      qty: item.packable_qty, max: item.packable_qty, weight_g: item.weight_g
    }))
    if (!lines.value.length) orderProblem.value = 'Belum ada barang yang bisa dipaketkan. Periksa penerimaan barang atau paket yang sudah dibuat untuk pesanan ini.'
  } catch (error) {
    if (request === orderRequest) orderProblem.value = authErrorMessage(error)
  } finally {
    if (request === orderRequest) orderLoading.value = false
  }
}
watch(order, loadOrder)
const rateContext = computed(() => JSON.stringify([order.value?.value, warehouse.value?.value, weight.value, selectedLines.value.map(line => [line.id, line.qty])]))
watch(rateContext, () => {
  rateRequest++
  rates.value = []
  chosenRate.value = undefined
  rateProblem.value = ''
  loadingRates.value = false
}, { flush: 'sync' })

async function lookupRates() {
  if (!order.value || !warehouse.value || !weight.value || loadingRates.value) return
  const context = rateContext.value
  const request = ++rateRequest
  loadingRates.value = true
  rates.value = []
  chosenRate.value = undefined
  rateProblem.value = ''
  try {
    const result = await $fetch<{ data: Rate[] }>(`${inventoryApi}/shipment-rate-options`, {
      query: { order_number: String(order.value.value), warehouse_id: Number(warehouse.value.value), measured_weight_g: weight.value }
    })
    if (request === rateRequest && context === rateContext.value) {
      rates.value = result.data
      ratesContext.value = context
      if (!result.data.length) rateProblem.value = 'Belum ada layanan untuk pilihan ini. Periksa gudang, alamat penerima, dan berat paket.'
    }
  } catch (error) {
    if (request === rateRequest && context === rateContext.value) rateProblem.value = authErrorMessage(error)
  } finally {
    if (request === rateRequest) loadingRates.value = false
  }
}
const planValid = computed(() => !!(order.value && warehouse.value && orderRows.value?.status === 'CONFIRMED' && weight.value
  && (usesCheckoutRate.value ? orderRows.value.checkout_shipping?.service_code : chosenRate.value && ratesContext.value === rateContext.value)))
function plan() {
  if (!planValid.value) return
  action.value = {
    url: `${inventoryApi}/shipments`, method: 'POST',
    body: {
      order_number: String(order.value!.value), warehouse_id: Number(warehouse.value!.value),
      service_code: usesCheckoutRate.value ? orderRows.value!.checkout_shipping!.service_code : chosenRate.value!.service_code,
      ...(usesCheckoutRate.value ? {} : { service_id: chosenRate.value!.service_id, rate_key: chosenRate.value!.rate_key, measured_weight_g: weight.value }),
      items: selectedLines.value.map(line => ({ order_item_id: line.id, qty: line.qty }))
    },
    label: `Buat paket ${order.value!.value} · ${unitCount.value} unit · ${formatNumber(weight.value)} gram`
  }
}
</script>

<template>
  <USlideover
    :open="true"
    title="Rencanakan paket"
    description="Pilih barang yang akan dikirim. Berat dihitung dari berat SKU × jumlah barang."
    :ui="{ content: 'w-full sm:max-w-3xl' }"
    @update:open="open => { if (!open) emit('cancel') }"
  >
    <template #body>
      <div class="space-y-6">
        <section class="space-y-4">
          <h3 class="text-sm font-semibold">
            1. Pesanan & gudang
          </h3>
          <div class="grid gap-4 sm:grid-cols-2">
            <UFormField
              label="Pesanan"
              required
            >
              <RemoteSelect
                v-model="order"
                resource="orders"
                :query="{ status: 'CONFIRMED' }"
                :choice="orderChoice"
                placeholder="Pilih pesanan"
              />
            </UFormField>
            <UFormField
              label="Gudang pengirim"
              required
            >
              <RemoteSelect
                v-model="warehouse"
                resource="warehouses"
                :query="{ active: '1' }"
                :choice="warehouseChoice"
                :disabled="!orderRows"
                placeholder="Pilih gudang"
              />
            </UFormField>
          </div>
          <p
            v-if="orderLoading"
            role="status"
            class="text-sm text-muted"
          >
            Memuat barang pesanan…
          </p>
          <UAlert
            v-if="orderProblem"
            color="warning"
            variant="subtle"
            :title="orderProblem"
          />
        </section>
        <template v-if="orderRows && lines.length">
          <section class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="text-sm font-semibold">
                2. Barang yang dikirim
              </h3>
              <span class="text-xs text-muted">{{ selectedLines.length }} SKU · {{ unitCount }} unit dipilih</span>
            </div>
            <p class="text-sm text-muted">
              Jumlah tersedia sudah mengurangi barang yang masuk paket lain. Hapus centang untuk mengirim barang tersebut nanti.
            </p>
            <div class="divide-y divide-default overflow-hidden rounded-lg border border-default">
              <div
                v-for="line in lines"
                :key="line.id"
                class="grid gap-3 p-4 sm:grid-cols-[1fr_auto_auto]"
                :class="line.qty === 0 ? 'bg-muted/30' : ''"
              >
                <div class="flex gap-3">
                  <UCheckbox
                    :model-value="line.qty > 0"
                    :aria-label="`Pilih ${line.name}${line.sku ? ` (${line.sku})` : ''}`"
                    @update:model-value="checked => line.qty = checked ? line.max : 0"
                  />
                  <div class="min-w-0 space-y-1">
                    <p class="text-sm font-medium text-highlighted">
                      {{ line.name }}
                    </p>
                    <p
                      v-if="line.variant"
                      class="text-xs text-muted"
                    >
                      {{ line.variant }}
                    </p>
                    <p class="text-xs text-muted">
                      {{ line.sku ?? 'Tanpa SKU' }} · {{ line.weight_g ? `${formatNumber(line.weight_g)} g / unit` : 'Berat belum tersedia' }}
                    </p>
                  </div>
                </div>
                <UFormField
                  v-if="line.qty > 0"
                  :label="`Jumlah (maks. ${line.max})`"
                  class="ml-7 sm:ml-0"
                >
                  <UInput
                    v-model.number="line.qty"
                    type="number"
                    :min="0"
                    :max="line.max"
                    step="1"
                    :aria-label="`Jumlah ${line.sku ?? line.name}`"
                    class="w-28"
                  />
                </UFormField>
                <div class="ml-7 text-sm sm:ml-0 sm:w-24 sm:text-right">
                  <p class="mb-2 text-xs text-muted">
                    Berat barang
                  </p>
                  <p class="font-medium tabular-nums">
                    {{ line.qty === 0 ? 'Tidak dipilih' : line.weight_g ? `${formatNumber(line.weight_g * line.qty)} g` : 'Belum diisi' }}
                  </p>
                </div>
              </div>
            </div>
          </section>
          <section class="space-y-4 rounded-lg border border-primary/20 bg-primary/5 p-4">
            <UAlert
              v-if="!selectionValid"
              color="warning"
              variant="subtle"
              :title="selectedLines.length ? 'Jumlah barang harus bilangan bulat dan tidak melebihi sisa yang tersedia.' : 'Pilih setidaknya satu barang untuk paket ini.'"
            />
            <div class="flex flex-wrap items-start justify-between gap-3">
              <div>
                <h3 class="text-sm font-semibold">
                  Berat paket untuk pengiriman
                </h3>
                <p class="mt-1 text-xs text-muted">
                  {{ measured && !usesCheckoutRate ? 'Menggunakan hasil timbangan, termasuk kemasan.' : 'Dihitung dari berat SKU pada pesanan × jumlah terpilih.' }}
                </p>
              </div>
              <div
                aria-live="polite"
                class="text-right"
              >
                <p class="text-2xl font-semibold tabular-nums">
                  {{ weight ? `${formatNumber(weight)} g` : 'Belum lengkap' }}
                </p>
                <p
                  v-if="weight"
                  class="text-xs text-muted"
                >
                  {{ formatNumber(weight / 1000) }} kg
                </p>
              </div>
            </div>
            <UAlert
              v-if="missingWeights.length && !measured"
              color="warning"
              variant="subtle"
              title="Ada barang tanpa berat SKU."
              description="Lengkapi berat Varian & SKU, atau gunakan hasil timbangan untuk paket PO/RO."
            />
            <template v-if="!usesCheckoutRate">
              <UCheckbox
                v-model="measured"
                label="Gunakan hasil timbangan paket"
                description="Pilih jika berat aktual termasuk kemasan berbeda dari estimasi SKU."
              />
              <UFormField
                v-if="measured"
                label="Berat paket aktual (gram)"
                required
                help="Timbang seluruh barang terpilih beserta kemasannya."
              >
                <UInput
                  v-model.number="measuredWeight"
                  type="number"
                  min="1"
                  max="2147483647"
                  step="1"
                  placeholder="Masukkan hasil timbangan"
                  class="w-full sm:w-64"
                />
              </UFormField>
            </template>
          </section>
          <section class="space-y-3">
            <h3 class="text-sm font-semibold">
              3. Layanan pengiriman
            </h3>
            <div
              v-if="usesCheckoutRate"
              class="rounded-lg border border-default p-4"
            >
              <p class="text-sm font-medium">
                {{ orderRows.checkout_shipping?.carrier_label }} · {{ orderRows.checkout_shipping?.service_code }}
              </p>
              <p class="mt-1 text-sm text-muted">
                Layanan dan ongkir Ready Stock mengikuti pilihan pelanggan saat checkout.
              </p>
            </div>
            <template v-else-if="can('shipping.rate.view') && can('shipping.quote.create')">
              <p class="text-sm text-muted">
                Cek tarif setelah barang, jumlah, gudang, dan berat sudah sesuai. Perubahan pilihan memerlukan pengecekan tarif ulang.
              </p>
              <UButton
                label="Cek layanan & ongkir"
                icon="i-lucide-search"
                variant="outline"
                :disabled="!warehouse || !weight"
                :loading="loadingRates"
                @click="lookupRates"
              />
              <UAlert
                v-if="rateProblem"
                color="error"
                variant="subtle"
                :title="rateProblem"
              />
              <div
                v-if="rates.length"
                class="grid gap-2 sm:grid-cols-2"
              >
                <UButton
                  v-for="rate in rates"
                  :key="`${rate.service_id}:${rate.rate_key}`"
                  :variant="chosenRate?.rate_key === rate.rate_key ? 'soft' : 'outline'"
                  :color="chosenRate?.rate_key === rate.rate_key ? 'primary' : 'neutral'"
                  :aria-pressed="chosenRate?.rate_key === rate.rate_key"
                  class="justify-between p-3"
                  @click="chosenRate = rate"
                >
                  <span>{{ rate.carrier_label }} · {{ rate.service_code }}</span>
                  <span class="font-semibold">{{ formatRupiah(rate.amount) }}</span>
                </UButton>
              </div>
            </template>
            <p
              v-else
              class="text-sm text-muted"
            >
              Staf dengan izin cek tarif perlu melanjutkan pemilihan layanan pengiriman.
            </p>
          </section>
        </template>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full flex-wrap items-center justify-between gap-3">
        <div class="text-sm">
          <p class="font-medium">
            {{ unitCount }} unit · {{ weight ? `${formatNumber(weight)} g` : 'Berat belum lengkap' }}
          </p>
          <p class="text-xs text-muted">
            Paket dibuat setelah konfirmasi.
          </p>
        </div>
        <div class="flex gap-2">
          <UButton
            label="Batal"
            variant="outline"
            color="neutral"
            @click="emit('cancel')"
          />
          <UButton
            label="Tinjau paket"
            :disabled="!planValid"
            @click="plan"
          />
        </div>
      </div>
    </template>
  </USlideover>
  <ConfirmAdminAction
    v-if="action"
    :action="action"
    @cancel="action = undefined"
    @saved="emit('saved')"
  />
</template>
