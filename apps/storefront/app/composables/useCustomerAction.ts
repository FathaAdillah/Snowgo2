import type { ApiError } from '@snowego/api-types'

export function focusCheckoutError(origin: Element | null, panel: HTMLElement | null, summary: HTMLElement | null) {
  if (document.activeElement !== origin && !(origin && !origin.isConnected && document.activeElement === document.body)) return
  const target = panel?.querySelector<HTMLElement>('[aria-invalid="true"]') ?? summary
  target?.focus()
}

export async function customerWrite<T = unknown>(path: string, method: 'POST' | 'PATCH' | 'PUT' | 'DELETE', body?: Record<string, unknown> | FormData, key = crypto.randomUUID()): Promise<T> {
  await $fetch('/sanctum/csrf-cookie', { credentials: 'same-origin', retry: 0 })
  const token = decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '')
  return await $fetch<T>('/api/v1' + path, { method, body, credentials: 'same-origin', retry: 0, headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': token, 'Idempotency-Key': key } }) as T
}
// Reuse the key when a committed response was lost. Each form owns its retry state.
export function useRetryableCustomerWrite() {
  let pending: { signature: string, key: ReturnType<typeof crypto.randomUUID> } | undefined
  return async function write<T = unknown>(path: string, body: Record<string, unknown>) {
    const signature = JSON.stringify([path, body])
    if (!pending || signature !== pending.signature) pending = { signature, key: crypto.randomUUID() }
    try {
      const result = await customerWrite<T>(path, 'POST', body, pending.key)
      pending = undefined
      return result
    } catch (err) {
      const failure = err as { status?: number, data?: { code?: string } }
      if (['PAYMENT_PROVIDER_UNAVAILABLE', 'PAYMENT_PROVIDER_FAILED'].includes(failure.data?.code ?? '')
        || (failure.status && failure.status < 500 && failure.data?.code !== 'REQUEST_IN_PROGRESS')) pending = undefined
      throw err
    }
  }
}

export function useCustomerAction() {
  const busy = ref(false)
  const notice = ref('')
  const problem = ref('')
  const fieldErrors = ref<NonNullable<ApiError['errors']>>({})
  async function run(action: () => Promise<unknown>, message = '') {
    if (busy.value) return
    busy.value = true
    problem.value = ''
    notice.value = ''
    fieldErrors.value = {}
    try {
      await action()
      notice.value = message
    } catch (err) {
      const data = (err as { data?: Partial<ApiError> }).data
      fieldErrors.value = data?.errors ?? {}
      problem.value = Object.values(fieldErrors.value).flat().join(' ') || data?.message || 'Permintaan gagal. Periksa koneksi dan coba lagi.'
    } finally {
      busy.value = false
    }
  }
  return { busy, notice, problem, fieldErrors, run }
}
