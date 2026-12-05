<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/invoice', key: route => route.path })
const base = '/invoices/' + encodeURIComponent(String(useRoute().params.number))
const { data, status, refresh } = await useFetch<StoreRead<'/invoices/{number}'>>('/api/v1' + base, { server: false })
const { data: banks, status: bankStatus, refresh: retryBanks } = await useFetch<StoreRead<'/bank-accounts'>>('/api/v1/bank-accounts', { server: false })
const { data: providerModes } = await useFetch<{ data: { payment: string, shipping: string } }>('/api/v1/provider-modes', { server: false })
const i = computed(() => data.value?.data)
const manualPayment = computed(() => providerModes.value?.data.payment === 'manual')
const { data: gatewayMethods, status: methodStatus, refresh: retryMethods } = await useFetch<{ data: Array<{ payment_type: string, display_name: string, bank_code: string, logo_url: string, min_amount: number, max_amount: number, currency: string }> }>('/api/v1/payment-methods', {
  server: false,
  query: computed(() => ({ amount: i.value?.total_amount ?? 0 }))
})
const bank = ref('')
const paymentType = ref('va')
const channel = ref('')
const { busy, problem, run } = useCustomerAction()
const write = useRetryableCustomerWrite()
async function pay() {
  if (!i.value) return
  const body = manualPayment.value
    ? { invoice_numbers: [i.value.number], bank_account_code: bank.value }
    : { invoice_numbers: [i.value.number], payment_type: paymentType.value, ...(paymentType.value === 'va' ? { channel_code: channel.value } : {}) }
  const response = await write<{ data: { number: string } }>('/payments', body)
  await navigateTo('/pembayaran/' + response.data.number)
}
const vaMethods = computed(() => (gatewayMethods.value?.data ?? []).filter(method => method.payment_type === 'va'))
const qrisMethod = computed(() => (gatewayMethods.value?.data ?? []).find(method => method.payment_type === 'qris'))
watch([vaMethods, qrisMethod], ([banks, qris]) => {
  if (!banks.length && qris) paymentType.value = 'qris'
})
</script>

<template>
  <section class="stack">
    <NuxtLink to="/invoice">← Semua tagihan</NuxtLink>
    <StoreHeading
      section="Pusat pembayaran"
      title="Detail tagihan"
      description="Periksa rincian biaya dan batas pembayaran pesananmu."
    />
    <StoreResult
      :status="status"
      @retry="refresh()"
    >
      <template v-if="i">
        <div class="panel stack">
          <h2>{{ i.number }}</h2>
          <NuxtLink :to="'/pesanan/' + i.order_number">{{ i.order_number }}</NuxtLink>
          <p>{{ invoiceState[i.status] }} · {{ customerInvoiceTitle(i) }} · Jatuh tempo {{ customerDate(i.due_at) }}</p>
          <div
            v-for="(line, index) in i.items"
            :key="index"
            class="list-row"
          >
            {{ line.qty }} × {{ line.description }} <strong>{{ rupiah(line.amount) }}</strong>
          </div>
          <PriceBreakdown
            :amounts="i"
            total-label="Total tagihan"
          />
          <PrivateDownload
            v-if="i.pdf_ready"
            :path="base + '/pdf'"
            label="Unduh PDF privat"
          />
          <p v-else>
            PDF <OrderStatusBadge :value="i.pdf_status" />. <button @click="refresh()">
              Periksa lagi
            </button>
          </p>
        </div>
        <form
          v-if="i.status === 'ISSUED' && manualPayment"
          class="panel stack"
          @submit.prevent="run(pay)"
        >
          <h2>Bayar melalui transfer</h2>
          <StoreResult
            :status="bankStatus"
            :empty="!banks?.data.length"
            empty-label="Belum ada rekening aktif."
            @retry="retryBanks()"
          >
            <label>Rekening tujuan<select
              v-model="bank"
              required
            >
              <option
                value=""
                disabled
              >Pilih bank</option>
              <option
                v-for="b in banks?.data"
                :key="b.code"
                :value="b.code"
              >{{ b.bank_code }} · {{ b.holder_name }} · {{ b.masked_number }}</option>
            </select>
            </label>
            <button :disabled="busy || !bank">
              Dapatkan instruksi transfer
            </button>
          </StoreResult>
        </form>
        <form
          v-else-if="i.status === 'ISSUED' && providerModes && !manualPayment"
          class="panel stack"
          @submit.prevent="run(pay)"
        >
          <h2>Bayar online (VA/QRIS)</h2>
          <StoreResult
            :status="methodStatus"
            :empty="!gatewayMethods?.data.length"
            empty-label="Tidak ada metode pembayaran untuk nominal invoice ini."
            @retry="retryMethods()"
          >
            <label>Metode pembayaran
              <select v-model="paymentType">
                <option
                  value="va"
                  :disabled="!vaMethods.length"
                >Virtual Account</option>
                <option
                  value="qris"
                  :disabled="!qrisMethod"
                >QRIS</option>
              </select>
            </label>
            <label v-if="paymentType === 'va'">Bank
              <select
                v-model="channel"
                required
              >
                <option
                  value=""
                  disabled
                >Pilih bank</option>
                <option
                  v-for="method in vaMethods"
                  :key="method.bank_code"
                  :value="method.bank_code"
                >
                  {{ method.display_name }}
                </option>
              </select>
            </label>
            <p v-if="paymentType === 'qris' && qrisMethod">
              {{ qrisMethod.display_name }} · minimum {{ rupiah(qrisMethod.min_amount) }}
            </p>
            <button :disabled="busy || (paymentType === 'va' && !channel) || (paymentType === 'qris' && !qrisMethod)">
              Buat instruksi pembayaran
            </button>
          </StoreResult>
        </form>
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
