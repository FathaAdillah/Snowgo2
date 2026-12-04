<script setup lang="ts">
import type { paths } from '@snowego/api-types'
import { statusMeta } from '~/utils/status'

definePageMeta({ permission: 'content.entry.view' })
type Page = paths['/admin/content']['get']['responses'][200]['content']['application/json']
type Entry = Page['data'][number]
const base = '/api/v1/admin/content'
const { can } = useAdminAuth()
const q = ref('')
const page = ref(1)
watch(q, () => {
  page.value = 1
})
const { data, status, refresh } = useFetch<Page>(base, { ...inventoryFetch, query: computed(() => ({ q: q.value || undefined, page: page.value })) })
const edit = ref<Entry>()
const preview = ref<Entry>()
const columns = [{ accessorKey: 'title', header: 'Judul' }, { accessorKey: 'slug', header: 'Slug' }, { accessorKey: 'type', header: 'Jenis' }, { accessorKey: 'status', header: 'Status editor' }, { id: 'actions', header: 'Aksi' }]
const { action, ask, finish } = useCaseAction(base, async () => {
  edit.value = undefined
  await refresh()
})
const editorHeading = ref<HTMLElement>()
async function open(row?: Entry, type: Entry['type'] = 'PAGE') {
  preview.value = undefined
  edit.value = row ? { ...row } : { id: 0, version: 0, title: '', slug: '', type, body: '', status: 'DRAFT', sort_order: 0, publish_at: null, media_id: null }
  await nextTick()
  editorHeading.value?.focus()
}
function save() {
  if (!edit.value) return
  const { id, version, publish_at, media_id, ...fields } = edit.value
  ask(id ? '/' + id : '', { ...fields, ...(id ? { version } : {}), publish_at: publish_at || null, media_id: media_id || null }, 'Simpan ' + fields.title, id ? 'PATCH' : 'POST')
}
</script>

<template>
  <section class="space-y-5">
    <h1 class="text-2xl font-bold">
      Konten Storefront
    </h1>
    <UCard>
      <div class="flex flex-wrap items-center justify-between gap-4">
        <div class="space-y-1">
          <h2 class="font-semibold">
            Banner beranda
          </h2>
          <p class="max-w-prose text-sm text-muted">
            Banner terbit tampil di bagian atas beranda. Pelanggan dapat membuka gambar untuk membaca isi konten. Angka urutan terkecil tampil lebih dulu.
          </p>
        </div>
        <UButton
          v-if="can('content.entry.create')"
          label="Buat banner"
          icon="i-lucide-image-plus"
          @click="open(undefined, 'BANNER')"
        />
      </div>
    </UCard>
    <InventoryListTable
      title="Halaman, FAQ dan banner"
      :rows="data?.data ?? []"
      :columns="columns"
      :meta="data?.meta"
      :status="status"
      @retry="refresh()"
      @page="page = $event"
    >
      <template #filters>
        <UInput
          v-model="q"
          aria-label="Cari judul"
          placeholder="Cari judul"
        />
        <UButton
          v-if="can('content.entry.create')"
          label="Buat konten"
          @click="open()"
        />
      </template>
      <template #actions="{ item }">
        <AdminRowAction
          :label="`Pratinjau ${item.title}`"
          icon="i-lucide-eye"
          @click="preview = item; edit = undefined"
        />
        <AdminRowAction
          v-if="can('content.entry.update')"
          :label="`Ubah ${item.title}`"
          icon="i-lucide-pencil"
          @click="open(item)"
        />
      </template>
    </InventoryListTable>
    <UCard v-if="preview">
      <ContentBannerPreview
        v-if="preview.type === 'BANNER' && preview.media_id"
        :key="preview.media_id"
        :media="preview.media_id"
        :title="preview.title"
      />
      <h2>{{ preview.title }}</h2>
      <div v-html="preview.body" />
      <UButton
        label="Tutup pratinjau"
        @click="preview = undefined"
      />
    </UCard>
    <form
      v-if="edit"
      class="grid gap-4 rounded-lg border border-default p-5"
      @submit.prevent="save"
    >
      <h2
        ref="editorHeading"
        tabindex="-1"
        class="font-semibold"
      >
        {{ edit.type === 'BANNER' ? 'Editor banner beranda' : 'Editor konten' }}
      </h2>
      <UFormField label="Judul">
        <UInput
          v-model="edit.title"
          required
          maxlength="160"
        />
      </UFormField>
      <UFormField label="Slug">
        <UInput
          v-model="edit.slug"
          required
          pattern="[a-z0-9]+(-[a-z0-9]+)*"
          :disabled="!!edit.id"
        />
      </UFormField>
      <UFormField label="Jenis">
        <StatusSelect
          v-model="edit.type"
          :items="['PAGE', 'FAQ', 'BANNER', 'FEATURED'].map(value => ({ value, label: statusMeta(value).label }))"
        />
      </UFormField>
      <UFormField label="Isi">
        <UTextarea
          v-model="edit.body"
          required
          :rows="7"
        />
      </UFormField>
      <ContentImagePicker v-model="edit.media_id" />
      <UFormField label="Urutan">
        <UInput
          v-model="edit.sort_order"
          type="number"
          min="0"
        />
      </UFormField>
      <UFormField label="Status">
        <StatusSelect
          v-model="edit.status"
          :items="['DRAFT', ...(can('content.entry.publish') ? ['PUBLISHED'] : []), ...(can('content.entry.archive') ? ['ARCHIVED'] : [])].map(value => ({ value, label: statusMeta(value).label }))"
        />
      </UFormField>
      <UFormField
        v-if="edit.status === 'PUBLISHED'"
        label="Waktu terbit (ISO 8601 beserta zona waktu, kosong untuk sekarang)"
      >
        <UInput
          :model-value="edit.publish_at ?? undefined"
          @update:model-value="edit.publish_at = String($event)"
        />
      </UFormField>
      <p
        v-if="edit.type === 'BANNER' && edit.status === 'PUBLISHED' && !edit.media_id"
        class="text-sm"
      >
        Pilih gambar untuk menerbitkan banner.
      </p>
      <div class="flex gap-2">
        <UButton
          :disabled="edit.type === 'BANNER' && edit.status === 'PUBLISHED' && !edit.media_id"
          type="submit"
          label="Simpan"
        /><UButton
          label="Batal"
          variant="outline"
          @click="edit = undefined"
        />
      </div>
    </form>
    <ConfirmAdminAction
      v-if="action"
      :action="action"
      @cancel="action = undefined"
      @saved="finish"
    />
  </section>
</template>
