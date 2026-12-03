<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { formatDateTime, formatRupiah } from '~/utils/format'

type BalanceResponse = paths['/admin/shipping-balance']['get']['responses'][200]['content']['application/json']
const { can } = useAdminAuth()
const visible = computed(() => can('shipping.shipment.view') && can('shipping.awb.create'))
const wallet = ref<BalanceResponse['data']>()
const loading = ref(false)
const problem = ref('')

async function refreshBalance() {
  if (!visible.value || loading.value) return
  loading.value = true
  problem.value = ''
  try {
    const response = await $fetch<BalanceResponse>(`${inventoryApi}/shipping-balance`)
    wallet.value = response.data
  } catch (error) {
    problem.value = authErrorMessage(error)
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <UCard v-if="visible">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div class="space-y-2">
        <div class="flex flex-wrap items-center gap-2">
          <h2 class="font-semibold">
            Saldo pengiriman
          </h2>
          <UBadge
            v-if="wallet"
            :color="wallet.environment === 'sandbox' ? 'warning' : 'neutral'"
            variant="soft"
          >
            {{ wallet.environment === 'sandbox' ? 'Sandbox · akun uji' : 'Production' }}
          </UBadge>
        </div>
        <p class="text-sm text-muted">
          Saldo akun toko di Komerce untuk membayar pengiriman. Pembayaran invoice pelanggan tercatat terpisah.
        </p>
        <div
          aria-live="polite"
          aria-atomic="true"
        >
          <p class="text-2xl font-semibold tabular-nums">
            {{ wallet ? formatRupiah(wallet.balance) : 'Belum diperiksa' }}
          </p>
          <template v-if="wallet">
            <p class="mt-1 text-sm text-muted">
              Pemeriksaan terakhir berhasil: {{ formatDateTime(wallet.checked_at) }}.
            </p>
            <p class="text-sm text-muted">
              {{ wallet.status === 'active' ? 'Akun aktif' : 'Status akun perlu diperiksa di Komerce' }}
              · Data provider: {{ formatDateTime(wallet.updated_at) }}.
            </p>
          </template>
        </div>
      </div>
      <UButton
        icon="i-lucide-refresh-cw"
        label="Perbarui saldo"
        :loading="loading"
        :disabled="loading"
        variant="outline"
        @click="refreshBalance"
      />
    </div>
    <p
      v-if="wallet?.balance === 0 && !problem"
      class="mt-3 text-sm text-warning"
    >
      Provider melaporkan saldo Rp0. Pemesanan kurir yang memerlukan saldo dapat ditolak.
    </p>
    <p
      v-if="problem"
      role="alert"
      class="mt-3 text-sm text-error"
    >
      {{ problem }}
      {{ wallet ? 'Nominal di atas adalah hasil pemeriksaan terakhir dan belum diperbarui.' : 'Belum ada saldo yang berhasil dibaca.' }}
    </p>
  </UCard>
</template>
