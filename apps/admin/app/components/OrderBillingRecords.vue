<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InvoicePage } from '~/composables/useInvoices'
import { invoicePurpose } from '~/composables/useInvoices'
import { formatDateTime, formatRupiah } from '~/utils/format'

type Payments = paths['/admin/payments']['get']['responses'][200]['content']['application/json']
const props = defineProps<{ kind: 'invoices' | 'payments', order: string, revision: number }>()
const invoices = props.kind === 'invoices'
const title = invoices ? 'Invoice' : 'Pembayaran'
const page = ref(1)
const { data, status, refresh } = useFetch<InvoicePage | Payments>('/api/v1/admin/' + props.kind, {
  ...inventoryFetch,
  query: { order: props.order, page },
  watch: [() => props.revision]
})
const rows = computed(() => (data.value?.data ?? []).map((record) => {
  if ('purpose' in record) {
    return {
      ...record, label: invoicePurpose[record.purpose], amount: record.total_amount,
      date: 'Jatuh tempo ' + formatDateTime(record.due_at), to: '/invoices/' + record.number
    }
  }
  return {
    ...record, label: record.provider === 'MANUAL' ? 'Transfer manual' : [record.provider, record.channel].filter(Boolean).join(' '),
    date: 'Dibuat ' + formatDateTime(record.created_at), to: '/finance/payments/' + record.number
  }
}))
</script>

<template>
  <section class="mt-5 border-t border-default pt-4">
    <h3 class="mb-2 font-semibold">
      {{ title }}
    </h3>
    <p
      v-if="status === 'error'"
      role="alert"
      class="text-sm"
    >
      Gagal memuat {{ title.toLowerCase() }}.
      <UButton
        variant="link"
        label="Coba lagi"
        @click="refresh()"
      />
    </p>
    <p
      v-else-if="!data"
      role="status"
      class="text-sm text-muted"
    >
      Memuat {{ title.toLowerCase() }}…
    </p>
    <p
      v-else-if="!rows.length"
      class="text-sm text-muted"
    >
      Belum ada {{ title.toLowerCase() }} untuk pesanan ini.
    </p>
    <ul
      v-else
      class="divide-y divide-default"
    >
      <li
        v-for="record in rows"
        :key="record.number"
        class="space-y-1 py-3 text-sm"
      >
        <div class="flex flex-wrap items-center justify-between gap-2">
          <NuxtLink
            :to="record.to"
            class="break-all font-medium text-primary hover:underline"
          >{{ record.number }}</NuxtLink>
          <StatusBadge :value="record.status" />
        </div>
        <div class="flex flex-wrap justify-between gap-2">
          <span>{{ record.label }}</span>
          <strong>{{ formatRupiah(record.amount) }}</strong>
        </div>
        <p class="text-xs text-muted">
          {{ record.date }}
        </p>
        <p
          v-if="'invoice_numbers' in record && record.invoice_numbers.length"
          class="break-words text-xs text-muted"
        >
          Invoice terkait · {{ record.invoice_numbers.join(', ') }}
        </p>
      </li>
    </ul>
    <UPagination
      v-if="data && data.meta.total > data.meta.per_page"
      v-model:page="page"
      :total="data.meta.total"
      :items-per-page="data.meta.per_page"
      size="xs"
    />
  </section>
</template>
