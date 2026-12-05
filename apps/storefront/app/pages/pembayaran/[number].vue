<script setup lang="ts">
import QRCode from 'qrcode'

definePageMeta({ middleware: 'customer', accountSection: '/invoice', key: route => route.path })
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
  <section class="stack payment-page">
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
        <div class="panel stack payment-details">
          <h2>{{ payment.number }}</h2>
          <p><OrderStatusBadge :value="payment.status" /> · Batas waktu {{ paymentDeadline?.startsWith('9999') ? 'tanpa batas' : paymentDeadline ? new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' }).format(new Date(paymentDeadline)) + ' WIB' : 'Belum tersedia' }}</p>
          <div class="payment-amount">
            <small>Nominal pembayaran</small><strong>{{ rupiah(payment.amount) }}</strong>
          </div>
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
          v-else-if="manualPayment && payment.status === 'UNPAID'"
          class="panel stack"
        >
          <h2>Bukti transfer</h2>
          <PrivateEvidence
            :key="payment.number + ':' + (payment.proof_ids?.length ?? 0)"
            :initial="payment.pending_proof"
            :locked="busy"
            accept="image/jpeg,image/png,image/webp,application/pdf"
            owner="payment"
            :number="payment.number"
            collection="payment_proof"
            @ready="proof = $event"
          />
          <button
            :disabled="busy || !proof"
            @click="run(submit, 'Bukti dikirim untuk diperiksa finance.')"
          >
            {{ busy && proof ? 'Mengirim bukti...' : 'Kirim bukti pembayaran' }}
          </button>
        </section>
        <section
          v-else-if="manualPayment && ['WAITING_CONFIRMATION', 'UNDER_REVIEW', 'PAID', 'REJECTED'].includes(payment.status)"
          class="panel stack"
        >
          <h2>Bukti transfer</h2>
          <div role="status">
            <strong v-if="payment.status === 'PAID'">Bukti pembayaran terverifikasi</strong>
            <strong v-else-if="payment.status === 'REJECTED'">Bukti pembayaran ditolak</strong>
            <strong v-else-if="payment.status === 'UNDER_REVIEW'">Bukti sedang diperiksa oleh Finance</strong>
            <strong v-else>Bukti sudah diterima dan menunggu pemeriksaan Finance</strong>
          </div>
          <template v-if="payment.status === 'REJECTED'">
            <p>Buka tagihan untuk membuat instruksi pembayaran baru dan mengunggah bukti pengganti.</p>
            <NuxtLink
              v-for="invoice in payment.invoice_numbers"
              :key="invoice"
              :to="'/invoice/' + invoice"
            >Kirim ulang bukti untuk {{ invoice }}</NuxtLink>
          </template>
        </section>
        <div class="actions">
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
        </div>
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

<style scoped>
.payment-page { max-width:60rem; margin-inline:auto; }
.payment-details h2 { font-size:1.1rem; overflow-wrap:anywhere; }
.payment-amount { display:grid; gap:var(--s1); padding-block:var(--s4); border-block:1px solid var(--edge); }
.payment-amount strong { font:600 clamp(1.6rem,4vw,2.1rem)/1.2 var(--display); }
</style>
