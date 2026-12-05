<script setup lang="ts">
definePageMeta({ middleware: 'customer', accountSection: '/akun/profil' })
const { data, error, refresh } = await useFetch<StoreRead<'/profile'>>('/api/v1/profile', { server: false })
const { busy, problem, notice, run } = useCustomerAction()
const security = useCustomerAction()
const allDevices = useCustomerAction()
const logoutDialog = useTemplateRef('logoutDialog')
const profile = reactive({ display_name: '', phone: '', marketing_opt_in: false })
watch(data, (v) => {
  if (v) Object.assign(profile, { display_name: v.data.display_name, phone: v.data.phone || '', marketing_opt_in: v.data.marketing_opt_in })
}, { immediate: true })
async function save() {
  await run(async () => {
    await customerWrite('/profile', 'PATCH', { ...profile, phone: profile.phone || null })
    await refresh()
  }, 'Profil tersimpan.')
}
async function logout() {
  await customerWrite('/auth/logout', 'POST')
  clearNuxtData()
  await navigateTo('/')
}
async function requestPasswordReset() {
  const email = data.value?.data.email
  if (!email) return
  await security.run(() => customerWrite('/auth/password-reset-requests', 'POST', { email }), 'Periksa email akunmu untuk tautan atur ulang password.')
}
async function logoutAll() {
  await allDevices.run(async () => {
    await customerWrite('/auth/logout-all', 'POST')
    logoutDialog.value?.close()
    clearNuxtData()
    await navigateTo('/masuk')
  })
}
</script>

<template>
  <section class="stack">
    <StoreHeading
      section="Akun saya"
      title="Profil saya"
      description="Perbarui nama, nomor telepon, dan preferensi kabar toko."
    />
    <div class="panel stack">
      <p
        v-if="error"
        role="alert"
      >
        Profil gagal dimuat. <button @click="refresh()">
          Coba lagi
        </button>
      </p>
      <form
        v-else-if="data"
        @submit.prevent="save"
      >
        <p>{{ data.data.email }}</p>
        <label>Nama<input
          v-model="profile.display_name"
          required
          autocomplete="name"
        >
        </label>
        <label>Telepon<input
          v-model="profile.phone"
          type="tel"
          autocomplete="tel"
        >
        </label>
        <label>
          <span>
            <input
              v-model="profile.marketing_opt_in"
              type="checkbox"
            > Saya ingin menerima kabar promosi</span>
        </label>
        <div>
          <button :disabled="busy">
            Simpan profil
          </button>
        </div>
      </form>
      <p
        v-else
        role="status"
      >
        Memuat profil…
      </p>
      <p
        v-if="problem"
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
      <div>
        <button
          class="subtle"
          :disabled="busy"
          @click="run(logout)"
        >
          Keluar
        </button>
      </div>
    </div>
    <section class="panel stack">
      <h2>Keamanan akun</h2>
      <p>Atur ulang password melalui email akunmu. Setelah password diganti, semua perangkat harus masuk kembali.</p>
      <div class="actions">
        <BaseButton
          tone="secondary"
          :disabled="!data"
          :loading="security.busy.value"
          @click="requestPasswordReset"
        >
          Kirim tautan reset password
        </BaseButton>
        <BaseButton
          tone="danger"
          @click="logoutDialog?.open()"
        >
          Keluar dari semua perangkat
        </BaseButton>
      </div>
      <p
        v-if="security.problem.value"
        role="alert"
      >
        {{ security.problem.value }}
      </p>
      <p
        v-if="security.notice.value"
        role="status"
      >
        {{ security.notice.value }}
      </p>
    </section>
    <BaseModal
      ref="logoutDialog"
      label="Keluar dari semua perangkat?"
    >
      <div class="stack">
        <p>Kamu akan keluar dari semua sesi Snowe GO, termasuk sesi di perangkat ini.</p>
        <p
          v-if="allDevices.problem.value"
          role="alert"
        >
          {{ allDevices.problem.value }}
        </p>
        <div class="actions">
          <BaseButton
            tone="danger"
            :loading="allDevices.busy.value"
            @click="logoutAll"
          >
            Ya, keluar dari semua perangkat
          </BaseButton>
        </div>
      </div>
    </BaseModal>
  </section>
</template>
