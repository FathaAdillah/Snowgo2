<script setup lang="ts">
import QRCode from 'qrcode'

definePageMeta({ middleware: 'customer', key: route => route.path })
const base = '/payments/' + encodeURIComponent(String(useRoute().params.number))
const { data, status, refresh } = await useFetch<StoreRead<'/payments/{number}'>>('/api/v1' + base, { server: false })
const { data: providerModes } = await useFetch<{ data: { payment: string, shipping: string } }>('/api/v1/provider-modes', { server: false })
const payment = computed(() => data.value?.data)
// Background polling must not unmount the proof uploader or a pending file picker.
const viewStatus = computed(() => payment.value ? 'success' : status.value)
const paymentDeadline = computed(() => {
  const localExpiry = payment.value?.expires_at
  const providerExpiry = payment.value?.provider_expires_at
  if (!localExpiry) return providerExpiry
  if (!providerExpiry) return localExpiry

  return Date.parse(providerExpiry) < Date.parse(localExpiry) ? providerExpiry : localExpiry
})
const qrImage = ref('')
watch(() => payment.value?.qr_string, async (value) => {
  qrImage.value = value ? await QRCode.toDataURL(value, { width: 256, margin: 1 }) : ''
}, { immediate: true })
const manualPayment = computed(() => payment.value?.provider === 'MANUAL')
const hasGatewayInstructions = computed(() => Boolean(payment.value?.account_number || payment.value?.qr_string || payment.value?.payment_url))
const gatewayInstructionsUnavailable = computed(() => providerModes.value?.data.payment === 'rajaongkir'
  && payment.value?.provider === 'KOMERCE'
  && !hasGatewayInstructions.value)
const proof = ref('')
let poll: ReturnType<typeof setInterval> | undefined
const { busy, notice, problem, run } = useCustomerAction()
async function copyAccountNumber() {
  if (payment.value?.account_number) await navigator.clipboard.writeText(payment.value.account_number)
}
onMounted(() => {
  poll = setInterval(async () => {
    if (payment.value && ['PAID', 'EXPIRED', 'CANCELLED', 'REJECTED'].includes(payment.value.status)) {
      if (poll) clearInterval(poll)
      return
    }
    await refresh()
  }, 5000)
})
onBeforeUnmount(() => {
  if (poll) clearInterval(poll)
})
async function submit() {
  await customerWrite(base + '/proofs', 'POST', { file_id: proof.value })
  proof.value = ''
  await refresh()
}
async function cancel() {
  if (!window.confirm('Batalkan instruksi transfer ini?')) return
  await run(async () => {
    await customerWrite(base + '/cancellations', 'POST')
    await refresh()
  })
}
</script>

<template>
  <section class="stack">
    <StoreHeading
      section="Pusat pembayaran"
      title="Instruksi pembayaran"
      description="Gunakan metode dan nominal yang tercantum pada transaksi ini."
    />
    <StoreResult
      :status="viewStatus"
      @retry="refresh()"
    >
      <template v-if="payment">
        <div class="panel stack">
          <h2>{{ payment.number }}</h2>
          <p><OrderStatusBadge :value="payment.status" /> · Batas waktu {{ paymentDeadline?.startsWith('9999') ? 'tanpa batas' : paymentDeadline }}</p>
          <strong>{{ rupiah(payment.amount) }}</strong>
          <div
            v-if="payment.provider === 'KOMERCE'"
            class="stack"
          >
            <p>Metode: {{ payment.channel?.toUpperCase() || 'QRIS' }} · Referensi: {{ payment.external_ref }}</p>
            <div v-if="payment.account_number">
              <h3>Nomor Virtual Account</h3>
              <strong>{{ payment.account_number }}</strong>
              <button
                class="subtle"
                @click="copyAccountNumber"
              >
                Salin nomor
              </button>
            </div>
            <div v-if="payment.qr_string">
              <h3>QRIS</h3>
              <img
                v-if="qrImage"
                :src="qrImage"
                alt="Kode QRIS pembayaran"
              >
              <a
                v-if="payment.payment_url"
                :href="payment.payment_url"
                target="_blank"
                rel="noopener"
              >Buka halaman pembayaran</a>
            </div>
          </div>
          <div v-if="manualPayment && payment.account_number">
            <h3>Rekening tujuan</h3>
            <p>{{ payment.bank_code }} · {{ payment.holder_name }}</p>
            <strong>{{ payment.account_number }}</strong>
          </div>
          <NuxtLink
            v-for="n in payment.invoice_numbers"
            :key="n"
            :to="'/invoice/' + n"
          >Invoice {{ n }}</NuxtLink>
        </div>
        <section
          v-if="gatewayInstructionsUnavailable"
          class="panel"
        >
          <BaseAlert
            title="Pembayaran online (VA/QRIS) sedang disiapkan. Hubungi toko."
          />
        </section>
        <section
          v-else-if="manualPayment && ['UNPAID', 'WAITING_CONFIRMATION'].includes(payment.status)"
          class="panel stack"
        >
          <h2>Bukti transfer</h2>
          <PrivateEvidence
            owner="payment"
            :number="payment.number"
            collection="payment_proof"
            @ready="proof = $event"
          />
          <button
            :disabled="busy || !proof"
            @click="run(submit, 'Bukti dikirim untuk diperiksa finance.')"
          >
            Kirim bukti yang sudah diperiksa
          </button>
        </section>
        <button
          v-if="payment.status === 'UNPAID'"
          class="subtle"
          :disabled="busy"
          @click="cancel"
        >
          Batalkan instruksi
        </button>
        <button
          class="subtle"
          @click="refresh()"
        >
          Perbarui status
        </button>
      </template>
    </StoreResult>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
    <p
      v-if="problem"
      role="alert"
    >
      {{ problem }}
    </p>
  </section>
</template>
