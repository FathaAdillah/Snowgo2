<script setup lang="ts">
type Choice = StoreRead<'/shipping-locations'>['data'][number]
const emit = defineEmits<{ change: [value: Record<string, string> | null], postal: [value: string] }>()
const props = defineProps<{ initialScope?: string }>()
const scope = ref(props.initialScope || 'domestic')
const levels = ['province', 'city', 'district', 'sub-district'] as const
const labels = ['Provinsi', 'Kabupaten / kota', 'Kecamatan', 'Kelurahan / desa']
const rows = ref<Choice[][]>([[], [], [], []])
const selected = ref(['', '', '', ''])
const loading = ref(false)
const failure = ref('')
const countries = ref<Choice[]>([])
const query = ref('')
const country = ref('')
const quick = ref(true)
const searching = computed(() => scope.value === 'international' || quick.value)
const locality = ref('')
const searched = ref(false)
let revision = 0
let lastLevel = 0
function publish() {
  if (scope.value === 'international') {
    emit('change', country.value && locality.value.trim() ? { scope: scope.value, country: country.value, locality: locality.value.trim() } : null)
  } else if (quick.value) {
    emit('change', country.value ? { scope: 'domestic', search_id: country.value } : null)
  } else {
    emit('change', selected.value[2] && !loading.value && !failure.value && (!rows.value[3]?.length || selected.value[3])
      ? { scope: scope.value, ...Object.fromEntries(levels.flatMap((level, i) => selected.value[i] ? [[level, selected.value[i]!]] : [])) }
      : null)
  }
}
async function load(index: number) {
  const rev = ++revision
  lastLevel = index
  failure.value = ''
  loading.value = true
  searched.value = false
  publish()
  const foreign = scope.value === 'international'
  try {
    const response = await $fetch<StoreRead<'/shipping-locations'>>('/api/v1/shipping-locations', {
      query: searching.value ? { level: foreign ? 'country' : 'domestic', q: query.value.trim() } : { level: levels[index], ...(index > 0 ? { parent: selected.value[index - 1] } : {}) }
    })
    if (rev !== revision) return
    if (searching.value) {
      countries.value = response.data
    } else rows.value[index] = response.data
    searched.value = true
  } catch (err) {
    if (rev === revision) failure.value = (err as { data?: { message?: string } }).data?.message || 'Daftar wilayah tidak dapat dimuat.'
  } finally {
    if (rev === revision) {
      loading.value = false
      publish()
    }
  }
}
function reset() {
  revision++
  loading.value = false
  failure.value = ''
  selected.value = ['', '', '', '']
  rows.value = [[], [], [], []]
  country.value = query.value = locality.value = ''
  searched.value = false
  countries.value = []
  emit('postal', '')
  publish()
  if (!searching.value) void load(0)
}
function choose(i: number) {
  revision++
  failure.value = ''
  loading.value = false
  selected.value.fill('', i + 1)
  rows.value.fill([], i + 1)
  emit('postal', rows.value[i]?.find(r => r.id === selected.value[i])?.zip || '')
  if (i < 3 && selected.value[i]) void load(i + 1)
  else publish()
}
watch(query, (_, __, cleanup) => {
  country.value = ''
  countries.value = []
  searched.value = false
  revision++
  loading.value = false
  failure.value = ''
  publish()
  if (!searching.value || query.value.trim().length < 2) return
  const timer = setTimeout(() => load(0), 400)
  cleanup(() => clearTimeout(timer))
}, { flush: 'sync' })
onUnmounted(() => revision++)
</script>

<template>
  <fieldset class="stack shipping-address-picker">
    <legend>Tujuan pengiriman</legend>
    <label>Jenis alamat<select
      v-model="scope"
      @change="reset"
    ><option value="domestic">Indonesia (domestik)</option><option value="international">Luar negeri (internasional)</option></select></label>
    <label v-if="scope === 'domestic'">Cara memilih wilayah<select
      v-model="quick"
      @change="reset"
    ><option :value="true">Cari nama wilayah atau kode pos</option><option :value="false">Pilih bertahap dari provinsi</option></select></label>
    <div
      v-if="!searching"
      class="form-grid address-region-grid"
    >
      <label
        v-for="(level, i) in levels"
        :key="level"
      >{{ labels[i] }}
        <select
          v-model="selected[i]"
          :disabled="!rows[i]?.length"
          :required="i < 3 || !!rows[3]?.length"
          @change="choose(i)"
        >
          <option value="">{{ i > 0 && !selected[i - 1] ? `Pilih ${labels[i - 1]?.toLowerCase()} dahulu` : `Pilih ${labels[i]?.toLowerCase()}` }}</option>
          <option
            v-for="r in rows[i]"
            :key="r.id"
            :value="r.id"
          >{{ r.name }}</option>
        </select>
      </label>
      <p
        v-if="searched && !loading && lastLevel < 3 && !rows[lastLevel]?.length"
        class="address-region-empty"
        role="status"
      >
        {{ labels[lastLevel] }} belum tersedia. Coba pilih wilayah lain atau gunakan pencarian.
      </p>
    </div>
    <template v-else>
      <p v-if="scope === 'international'">
        Alamat luar negeri dapat disimpan. Checkout pengiriman internasional belum tersedia.
      </p>
      <label>{{ scope === 'international' ? 'Cari negara' : 'Cari kecamatan, kelurahan atau kode pos' }}<input
        v-model="query"
        type="search"
        :placeholder="scope === 'international' ? 'Misalnya Japan' : 'Misalnya Wonokromo'"
        maxlength="80"
      ></label>
      <label>Pilih tujuan<select
        v-model="country"
        required
        :disabled="!countries.length"
        @change="emit('postal', countries.find(r => r.id === country)?.zip || ''); publish()"
      ><option value="">Pilih hasil pencarian</option><option
        v-for="r in countries"
        :key="r.id"
        :value="r.id"
      >{{ r.name }}</option></select></label>
      <small v-if="searched && !countries.length">Tujuan tidak ditemukan. Coba kata kunci lain.</small>
      <label v-if="scope === 'international'">Kota / wilayah tujuan<input
        v-model="locality"
        required
        maxlength="120"
        @input="publish"
      ></label>
    </template>
    <small
      v-if="loading"
      role="status"
    >Memuat wilayah RajaOngkir…</small>
    <div
      v-if="failure"
      role="alert"
    >
      {{ failure }} <BaseButton
        tone="secondary"
        @click="load(lastLevel)"
      >
        Coba lagi
      </BaseButton>
    </div>
  </fieldset>
</template>

<style scoped>
.shipping-address-picker,
.shipping-address-picker label,
.shipping-address-picker select {
  min-inline-size: 0;
}

.shipping-address-picker select {
  inline-size: 100%;
}

.address-region-grid {
  grid-template-columns: repeat(auto-fit, minmax(min(15rem, 100%), 1fr));
}

@media (min-width: 721px) {
  .address-region-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.address-region-empty {
  grid-column: 1 / -1;
  color: var(--muted);
}
</style>
