<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import type { InventoryAction } from '~/composables/useInventory'
import type { RemoteChoice } from '~/utils/labels'
import { formatRupiah, localInputToIso } from '~/utils/format'

type Campaign = paths['/admin/preorder-campaigns/{number}']['get']['responses'][200]['content']['application/json']['data']
type VariantRow = { sku: string, name?: string | null, product_name?: string | null }

const props = defineProps<{ campaign?: Campaign }>()
const emit = defineEmits<{ saved: [], cancel: [] }>()
const product = ref<RemoteChoice>()

const toLocal = (iso: string) => {
  const d = new Date(iso)
  return Number.isNaN(d.getTime()) ? '' : new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16)
}
const form = ref({
  slug: props.campaign?.slug ?? '',
  name: props.campaign?.name ?? '',
  starts_at: props.campaign ? toLocal(props.campaign.starts_at) : '',
  ends_at: props.campaign ? toLocal(props.campaign.ends_at) : '',
  ready_eta_from: props.campaign?.ready_eta_from ?? '',
  ready_eta_to: props.campaign?.ready_eta_to ?? '',
  ship_eta_from: props.campaign?.ship_eta_from ?? '',
  ship_eta_to: props.campaign?.ship_eta_to ?? '',
  origin: props.campaign?.origin ?? '',
  transport_mode: props.campaign?.transport_mode ?? 'AIR',
  transport_estimate: props.campaign?.transport_estimate ?? '',
  import_estimate: props.campaign?.import_estimate ?? '',
  payment_scheme: props.campaign?.payment_scheme ?? 'FULL_ONLY',
  terms: props.campaign?.terms ?? ''
})
type Line = { pick?: RemoteChoice, sku: string, unit_amount?: number, deposit_unit_amount?: number, quota?: number, min_qty: number, max_qty: number }
const lines = ref<Line[]>(props.campaign?.variants.map(v => ({ sku: v.sku, pick: { value: v.sku, label: v.sku }, unit_amount: v.unit_amount, deposit_unit_amount: v.deposit_unit_amount ?? undefined, quota: v.quota ?? 0, min_qty: v.min_qty, max_qty: v.max_qty })) ?? [])
const variantChoice = (row: VariantRow): RemoteChoice => ({
  value: row.sku,
  label: row.sku,
  description: [row.product_name, row.name].filter(Boolean).join(' · ')
})
const depositAllowed = computed(() => form.value.payment_scheme !== 'FULL_ONLY')
const depositPercent = ref<number>()
const depositBps = computed(() => depositAllowed.value ? Math.round(Number(depositPercent.value ?? 0) * 100) : 0)
const percentSelected = computed(() => depositAllowed.value && depositPercent.value != null && String(depositPercent.value) !== '')
const problem = ref('')
const action = ref<InventoryAction>()
function depositFor(line: Line) {
  if (!depositAllowed.value) return null
  if (!percentSelected.value) return line.deposit_unit_amount ? Number(line.deposit_unit_amount) : null
  const price = Number(line.unit_amount)
  if (!Number.isSafeInteger(price) || price <= 0 || !(depositBps.value > 0 && depositBps.value < 10000)) return null
  return Number((BigInt(price) * BigInt(depositBps.value) + 5000n) / 10000n)
}
function lineSku(line: Line) {
  if (line.pick) line.sku = String(line.pick.value)
}
function submit() {
  problem.value = ''
  const variants = lines.value.filter(l => l.sku).map(l => ({
    sku: l.sku, unit_amount: Number(l.unit_amount), quota: Number(l.quota ?? 0),
    min_qty: Number(l.min_qty), max_qty: Number(l.max_qty),
    deposit_unit_amount: depositFor(l)
  }))
  if (!variants.length) return
  if (variants.some(v => (percentSelected.value || form.value.payment_scheme === 'DEPOSIT_ONLY' || v.deposit_unit_amount !== null)
    && (v.deposit_unit_amount === null || v.deposit_unit_amount < 1 || v.deposit_unit_amount >= v.unit_amount))) {
    problem.value = 'DP setiap varian harus minimal Rp1 dan lebih kecil dari harga PO. Sesuaikan persentase atau nominalnya.'
    return
  }
  const body = {
    ...form.value,
    starts_at: localInputToIso(form.value.starts_at),
    ends_at: localInputToIso(form.value.ends_at),
    variants
  }
  action.value = props.campaign
    ? { url: `${inventoryApi}/preorder-campaigns/${encodeURIComponent(props.campaign.number)}`, method: 'PATCH', body, label: `Simpan perubahan kampanye ${form.value.name}?` }
    : { url: `${inventoryApi}/preorder-campaigns`, method: 'POST', body: { ...body, slug: form.value.slug }, label: `Buat kampanye ${form.value.name}?` }
}
async function saved() {
  action.value = undefined
  emit('saved')
}
</script>

<template>
  <form
    class="space-y-4"
    @submit.prevent="submit"
  >
    <h3 class="font-semibold">
      Informasi kampanye
    </h3>
    <div class="grid gap-4 sm:grid-cols-2">
      <UFormField
        label="Nama kampanye"
        required
      >
        <UInput
          v-model="form.name"
          required
          maxlength="160"
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Alamat tautan kampanye"
        required
        help="Gunakan huruf kecil dan tanda hubung, misalnya album-aurora."
      >
        <UInput
          v-model="form.slug"
          required
          pattern="[a-z0-9]+(-[a-z0-9]+)*"
          maxlength="160"
          class="w-full"
        />
      </UFormField>
    </div>
    <h3 class="font-semibold">
      Jadwal pemesanan dan pengiriman
    </h3>
    <div class="grid gap-4 sm:grid-cols-2">
      <UFormField
        label="Mulai preorder"
        required
        help="Gunakan waktu setempat pada perangkat Anda."
      >
        <UInput
          v-model="form.starts_at"
          type="datetime-local"
          required
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Tutup preorder"
        required
      >
        <UInput
          v-model="form.ends_at"
          type="datetime-local"
          required
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Estimasi siap (dari)"
        required
      >
        <UInput
          v-model="form.ready_eta_from"
          type="date"
          required
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Estimasi siap (sampai)"
        required
      >
        <UInput
          v-model="form.ready_eta_to"
          type="date"
          required
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Estimasi kirim (dari)"
        required
      >
        <UInput
          v-model="form.ship_eta_from"
          type="date"
          required
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Estimasi kirim (sampai)"
        required
      >
        <UInput
          v-model="form.ship_eta_to"
          type="date"
          required
          class="w-full"
        />
      </UFormField>
      <UFormField
        label="Negara/area asal"
        required
      >
        <UInput
          v-model="form.origin"
          required
          maxlength="80"
          class="w-full"
        />
      </UFormField>
      <UFormField label="Estimasi durasi pengiriman" help="Opsional. Contoh: 3–4 minggu.">
        <UInput v-model="form.transport_estimate" maxlength="120" class="w-full" />
      </UFormField>
      <UFormField label="Estimasi biaya impor per unit" help="Opsional. Contoh: Rp10.000–30.000 per unit. Bukan nominal invoice.">
        <UInput v-model="form.import_estimate" maxlength="120" class="w-full" />
      </UFormField>
      <UFormField label="Moda kirim">
        <USelect
          v-model="form.transport_mode"
          :items="[{ value: 'AIR', label: 'Udara' }, { value: 'SEA', label: 'Laut' }, { value: 'OTHER', label: 'Lainnya' }]"
          class="w-full"
        />
      </UFormField>
    </div>
    <h3 class="font-semibold">
      Pembayaran pelanggan
    </h3>
    <div class="grid gap-4 sm:grid-cols-2">
      <UFormField
        label="Skema pembayaran"
        help="Tentukan apakah pelanggan boleh membayar uang muka lalu melunasi sisanya."
      >
        <USelect
          v-model="form.payment_scheme"
          :items="[{ value: 'FULL_ONLY', label: 'Bayar penuh saja' }, { value: 'DEPOSIT_ONLY', label: 'Wajib DP' }, { value: 'FULL_OR_DEPOSIT', label: 'Penuh atau DP' }]"
          class="w-full"
        />
      </UFormField>
      <UFormField
        v-if="depositAllowed"
        label="Persentase DP (%)"
        help="Dihitung dari harga PO setiap SKU sebelum pajak dan biaya lain. Kosongkan untuk mengisi nominal DP per unit."
      >
        <UInput
          v-model.number="depositPercent"
          type="number"
          min="0.01"
          max="99.99"
          step="0.01"
          class="w-full"
        />
      </UFormField>
    </div>
    <UFormField
      label="Syarat & ketentuan"
      required
    >
      <UTextarea
        v-model="form.terms"
        required
        maxlength="5000"
        class="w-full"
      />
    </UFormField>
    <fieldset class="space-y-3">
      <legend class="text-sm font-medium">
        Produk dan varian yang dijual
      </legend>
      <UFormField
        v-if="!campaign"
        label="Produk preorder"
        help="Satu kampanye untuk satu produk. Tambahkan SKU dari produk ini saja."
      >
        <RemoteSelect
          v-model="product"
          resource="products"
          :choice="(p: { id: number, name: string }) => ({ value: p.id, label: p.name })"
          placeholder="Pilih produk katalog"
          :disabled="lines.some(l => !!l.sku)"
        />
      </UFormField>
      <p class="text-xs text-muted">
        Kuota adalah jumlah maksimal yang bisa dipesan pelanggan per varian. Min/maks adalah batas jumlah per pesanan.
      </p>
      <div
        v-for="(line, i) in lines"
        :key="i"
        class="space-y-2 rounded-lg border border-default p-3"
      >
        <div class="flex items-end gap-2">
          <UFormField
            label="SKU varian"
            required
            class="flex-1"
          >
            <RemoteSelect
              v-model="line.pick"
              resource="variants"
              :query="product ? { product_id: Number(product.value) } : undefined"
              :disabled="!campaign && !product"
              :choice="variantChoice"
              placeholder="Cari SKU"
              @update:model-value="lineSku(line)"
            />
          </UFormField>
          <AdminRowAction
            :label="`Hapus baris ${i + 1}`"
            icon="i-lucide-minus"
            @click="lines.splice(i, 1)"
          />
        </div>
        <div class="grid gap-3 sm:grid-cols-3">
          <UFormField label="Harga PO (Rp)">
            <UInput
              v-model.number="line.unit_amount"
              type="number"
              min="1"
              required
              class="w-full"
            />
          </UFormField>
          <UFormField
            v-if="depositAllowed"
            label="DP/unit (Rp)"
          >
            <p
              v-if="percentSelected"
              class="py-2 text-sm font-medium"
            >
              {{ formatRupiah(depositFor(line)) }}
            </p>
            <UInput
              v-else
              v-model.number="line.deposit_unit_amount"
              type="number"
              min="1"
              :required="form.payment_scheme === 'DEPOSIT_ONLY'"
              class="w-full"
            />
          </UFormField>
          <UFormField label="Kuota">
            <UInput
              v-model.number="line.quota"
              type="number"
              min="0"
              required
              class="w-full"
            />
          </UFormField>
          <UFormField label="Min/pesanan">
            <UInput
              v-model.number="line.min_qty"
              type="number"
              min="1"
              required
              class="w-full"
            />
          </UFormField>
          <UFormField label="Maks/pesanan">
            <UInput
              v-model.number="line.max_qty"
              type="number"
              min="1"
              required
              class="w-full"
            />
          </UFormField>
        </div>
      </div>
      <UButton
        variant="outline"
        icon="i-lucide-plus"
        label="Tambah varian"
        :disabled="lines.length >= 200"
        @click="lines.push({ sku: '', min_qty: 1, max_qty: 1 })"
      />
    </fieldset>
    <p
      v-if="problem"
      class="text-sm text-error"
      role="alert"
    >
      {{ problem }}
    </p>
    <div class="flex justify-end gap-2">
      <UButton
        variant="outline"
        color="neutral"
        label="Batal"
        @click="emit('cancel')"
      />
      <UButton
        type="submit"
        label="Tinjau kampanye"
        :disabled="!lines.length || lines.some(l => !l.sku || !l.unit_amount || l.quota === undefined)"
      />
    </div>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @saved="saved"
      @cancel="action = undefined"
    />
  </form>
</template>
