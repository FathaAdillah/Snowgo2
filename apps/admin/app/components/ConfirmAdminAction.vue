<script setup lang="ts">
import type { ApiError } from '@snowego/api-types'

const props = withDefaults(defineProps<{
  action: { url: string, method: 'POST' | 'PUT' | 'PATCH' | 'DELETE', body?: Record<string, unknown>, label: string }
  successMessage?: string | false
}>(), { successMessage: 'Perubahan tersimpan' })
const emit = defineEmits<{ saved: [response: unknown], cancel: [], failed: [error: unknown] }>()
const { stepUp, csrf } = useAdminAuth()
const toast = useToast()
const key = crypto.randomUUID()
const verify = ref(false)
const password = ref('')
const code = ref('')
const busy = ref(false)
const notice = ref('')
const passwordInput = useTemplateRef('passwordInput')
const returnFocus = import.meta.client ? document.activeElement : null

onUnmounted(() => {
  requestAnimationFrame(() => {
    if (document.activeElement === document.body && returnFocus instanceof HTMLElement && returnFocus.isConnected) {
      returnFocus.focus()
    }
  })
})

async function submit() {
  if (busy.value) return
  busy.value = true
  notice.value = ''
  try {
    if (verify.value) {
      await stepUp(password.value, code.value)
      verify.value = false
    }
    const response = await $fetch(props.action.url, {
      method: props.action.method, body: props.action.body,
      headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': key }
    })
    if (props.successMessage !== false) toast.add({ title: props.successMessage ?? 'Perubahan tersimpan', color: 'success' })
    emit('saved', response)
  } catch (err) {
    emit('failed', err)
    const data = (err as { data?: Partial<ApiError> }).data
    if (data?.code === 'STEP_UP_REQUIRED') verify.value = true
    else notice.value = Object.values(data?.errors ?? {}).flat().join(' ') || authErrorMessage(err)
  } finally {
    password.value = code.value = ''
    busy.value = false
    if (verify.value) {
      await nextTick()
      passwordInput.value?.inputRef?.focus()
    }
  }
}
</script>

<template>
  <UModal
    :open="true"
    :dismissible="!busy"
    title="Konfirmasi perubahan"
    :ui="{ content: 'confirm-admin-dialog' }"
    :description="action.label"
    @update:open="open => { if (!open && !busy) emit('cancel') }"
  >
    <template #body>
      <form
        class="space-y-4"
        @submit.prevent="submit"
      >
        <UAlert
          v-if="notice"
          id="confirmation-error"
          role="alert"
          color="error"
          :title="notice"
        />
        <template v-if="verify">
          <p
            id="step-up-instructions"
            class="text-sm text-muted"
          >
            Masukkan password dan kode authenticator baru untuk melanjutkan.
          </p>
          <UFormField label="Password">
            <UInput
              ref="passwordInput"
              v-model="password"
              type="password"
              autocomplete="current-password"
              :aria-describedby="notice ? 'step-up-instructions confirmation-error' : 'step-up-instructions'"
              required
              class="w-full"
            />
          </UFormField>
          <UFormField label="Kode authenticator">
            <UInput
              v-model="code"
              autocomplete="one-time-code"
              :aria-describedby="notice ? 'step-up-instructions confirmation-error' : 'step-up-instructions'"
              inputmode="numeric"
              pattern="[0-9]{6}"
              maxlength="6"
              required
              class="w-full"
            />
          </UFormField>
        </template>
        <div class="flex justify-end gap-2">
          <UButton
            label="Batal"
            type="button"
            variant="outline"
            :disabled="busy"
            @click="emit('cancel')"
          />
          <UButton
            label="Konfirmasi"
            type="submit"
            :loading="busy"
          />
        </div>
      </form>
    </template>
  </UModal>
</template>
