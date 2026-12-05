<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/akun/alamat' })
type Address = StoreRead<'/addresses'>['data'][number]
const page = ref(1)
const { data, error, refresh } = await useFetch<StoreRead<'/addresses'>>('/api/v1/addresses', { server: false, query: { page } })
const edit = ref<Address>()
const location = ref<Record<string, string> | null>(null)
const replacing = ref(false)
const session = ref(0)
const { busy, notice, problem, run } = useCustomerAction()
const recipientInput = useTemplateRef<HTMLInputElement>('recipientInput')
let opener: HTMLElement | null = null
async function open(a?: Address) {
  if (!edit.value) opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
  session.value++
  location.value = null
  replacing.value = !a
  problem.value = notice.value = ''
  edit.value = a ? { ...a } : { id: '', recipient: '', phone: '', line1: '', line2: '', postal_code: '', district_code: '', is_default: false, scope: 'domestic', location_label: '' }
  await nextTick()
  recipientInput.value?.focus()
}
async function close() {
  edit.value = undefined
  await nextTick()
  opener?.focus()
  opener = null
}
async function save() {
  if (!edit.value || (replacing.value && !location.value)) return
  const { id, recipient, line1, line2, postal_code, is_default } = edit.value
  const digits = edit.value.phone.replace(/[\s()-]/g, '')
  const phone = (location.value?.scope ?? edit.value.scope) === 'domestic' ? digits.replace(/^0/, '+62') : digits
  const body = { recipient, phone, line1, line2, postal_code, is_default, ...(replacing.value ? { location: location.value } : {}) }
  await run(async () => {
    await customerWrite(id ? '/addresses/' + id : '/addresses', id ? 'PATCH' : 'POST', body)
    await refresh()
  }, 'Alamat tersimpan.')
  if (notice.value) await close()
}
async function remove(id: string) {
  if (!window.confirm('Hapus alamat ini?')) return
  await run(async () => {
    await customerWrite('/addresses/' + id, 'DELETE')
    edit.value = undefined
    await refresh()
  }, 'Alamat dihapus.')
}
</script>

<template>
  <section class="stack">
    <StoreHeading
      section="Akun saya"
      title="Alamat pengiriman"
      description="Kelola alamat penerima untuk checkout berikutnya."
    />
    <p
      v-if="error"
      role="alert"
    >
      Alamat gagal dimuat. <button @click="refresh()">
        Coba lagi
      </button>
    </p>
    <template v-else-if="data">
      <AddressCard
        v-for="a in data.data"
        :key="a.id"
        :address="a"
        @edit="open(a)"
        @remove="remove(a.id)"
      />
      <p v-if="!data.data.length">
        Belum ada alamat tersimpan.
      </p>
      <BasePagination
        :page="page"
        :last="data.meta.last_page"
        @change="page = $event"
      />
    </template>
    <p
      v-else
      role="status"
    >
      Memuat alamat…
    </p>
    <div>
      <BaseButton
        :disabled="busy"
        @click="open()"
      >
        Tambah alamat
      </BaseButton>
    </div>
    <form
      v-if="edit"
      class="panel stack"
      @submit.prevent="save"
    >
      <h2>{{ edit.id ? 'Ubah alamat' : 'Tambah alamat' }}</h2>
      <div class="form-grid address-contact-grid">
        <label>Penerima<input
          ref="recipientInput"
          v-model="edit.recipient"
          required
          autocomplete="shipping name"
          maxlength="120"
        >
        </label>
        <label>Telepon<input
          v-model="edit.phone"
          required
          type="tel"
          autocomplete="shipping tel"
        >
        </label>
        <label>Jalan dan nomor rumah<input
          v-model="edit.line1"
          required
          autocomplete="shipping address-line1"
          maxlength="255"
        >
        </label>
        <label>Detail tambahan (opsional)<input
          v-model="edit.line2"
          autocomplete="shipping address-line2"
          maxlength="255"
        >
        </label>
      </div>
      <ShippingAddressPicker
        v-if="replacing"
        :key="session"
        :initial-scope="edit.scope"
        @change="location = $event"
        @postal="edit.postal_code = $event"
      />
      <div v-else>
        <strong>Wilayah tersimpan</strong><p>{{ edit.location_label }}</p><BaseButton
          tone="secondary"
          @click="replacing = true"
        >
          Ganti wilayah
        </BaseButton>
      </div>
      <label class="address-postal">Kode pos<input
        v-model="edit.postal_code"
        required
        autocomplete="shipping postal-code"
        maxlength="12"
      >
      </label>
      <label>
        <span>
          <input
            v-model="edit.is_default"
            type="checkbox"
          > Gunakan sebagai alamat utama</span>
      </label>
      <p
        v-if="problem"
        role="alert"
      >
        {{ problem }}
      </p>
      <div class="actions">
        <BaseButton
          type="submit"
          :loading="busy"
          :disabled="replacing && !location"
        >
          Simpan
        </BaseButton>
        <BaseButton
          tone="secondary"
          :disabled="busy"
          @click="close()"
        >
          Batal
        </BaseButton>
      </div>
    </form>
    <p
      v-if="problem && !edit"
      role="alert"
    >
      {{ problem }}
    </p>
    <p
      v-if="notice"
      role="status"
    >
      {{ notice }}
    </p>
  </section>
</template>

<style scoped>
.address-contact-grid label,
.address-contact-grid input {
  min-inline-size: 0;
}

@media (min-width: 721px) {
  .address-contact-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.address-postal {
  max-inline-size: 15rem;
}
</style>
