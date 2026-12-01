<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import { directories } from '~/composables/useDirectories'

type Page = paths['/admin/preorder-campaigns']['get']['responses'][200]['content']['application/json']
type Row = Page['data'][number]
type Step = { action: string, from: string[], label: string, icon: string }
const steps: Step[] = [
  { action: 'SCHEDULE', from: ['DRAFT'], label: 'Jadwalkan', icon: 'i-lucide-calendar-clock' },
  { action: 'OPEN', from: ['SCHEDULED'], label: 'Buka', icon: 'i-lucide-door-open' },
  { action: 'CLOSE', from: ['OPEN'], label: 'Tutup', icon: 'i-lucide-lock' },
  { action: 'START_PROCUREMENT', from: ['CLOSED'], label: 'Mulai pengadaan', icon: 'i-lucide-shopping-bag' },
  { action: 'FULFILL', from: ['IN_PROCUREMENT'], label: 'Mulai pemenuhan', icon: 'i-lucide-package-check' },
  { action: 'COMPLETE', from: ['FULFILLING'], label: 'Selesaikan', icon: 'i-lucide-circle-check' },
  { action: 'CANCEL', from: ['DRAFT', 'SCHEDULED', 'OPEN', 'CLOSED', 'IN_PROCUREMENT', 'FULFILLING'], label: 'Batalkan', icon: 'i-lucide-ban' }
]
const { can } = useAdminAuth()
const allowed = (step: Step) => can('preorders.campaign.manage') && can(`preorders.campaign.${step.action.toLowerCase()}`)
// Mirrors CampaignWindow guards that the list counters can show; receipt-gated FULFILL is left to the API.
const total = (row: Row, key: 'reserved_qty' | 'confirmed_qty') => row.variants.reduce((sum, v) => sum + v[key], 0)
function ready(row: Row, action: string) {
  const reserved = total(row, 'reserved_qty')
  const confirmed = total(row, 'confirmed_qty')
  if (action === 'START_PROCUREMENT') return reserved === 0 && confirmed > 0
  if (action === 'COMPLETE') return reserved === 0 && confirmed === 0
  if (action === 'CANCEL') return confirmed === 0 || row.status === 'IN_PROCUREMENT'
  return true
}
const available = (row: Row) => steps.filter(step => step.from.includes(row.status) && allowed(step) && ready(row, step.action))
const page = ref(1)
const url = `${inventoryApi}/preorder-campaigns`
const { data, status, refresh } = useFetch<Page>(url, { ...inventoryFetch, query: { page } })
const rows = computed(() => (data.value?.data ?? []).map(row => ({ ...row, id: row.number })))
const campaign = (item: unknown) => item as Row
const columns = computed(() => [...directories.preorders[0]!.columns, ...(steps.some(allowed) ? [{ id: 'actions', header: 'Aksi' }] : [])])
const action = ref<InventoryAction>()
function act(row: Row, step: Step) {
  action.value = { url: `${url}/${encodeURIComponent(row.number)}/actions/${step.action}`, method: 'POST', body: {}, label: `${step.label} kampanye ${row.name}?` }
}
async function saved() {
  action.value = undefined
  await refresh()
}
</script>

<template>
  <InventoryListTable
    title="Kampanye Preorder"
    :columns="columns"
    :rows="rows"
    :status="status"
    :meta="data?.meta"
    @page="page = $event"
    @retry="refresh()"
  >
    <template #actions="{ item }">
      <AdminRowAction
        v-for="step in available(campaign(item))"
        :key="step.action"
        :label="`${step.label} kampanye ${campaign(item).name}`"
        :icon="step.icon"
        :color="step.action === 'CANCEL' ? 'error' : undefined"
        @click="act(campaign(item), step)"
      />
    </template>
  </InventoryListTable>
  <ConfirmAdminAction
    v-if="action"
    :action="action"
    @cancel="action = undefined"
    @saved="saved"
  />
</template>
