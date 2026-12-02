import type { ApiError } from '@snowego/api-types'

type Method = 'POST' | 'PUT' | 'PATCH' | 'DELETE'

/** Readable message for a failed admin request: field errors first, then the API message. */
export function mutationError(error: unknown) {
  const data = (error as { data?: Partial<ApiError> }).data
  return Object.values(data?.errors ?? {}).flat().join(' ') || authErrorMessage(error)
}

/**
 * Direct mutations for low-risk, repeatable edits (ordering, uploads). Risky or step-up protected
 * changes still go through ConfirmAdminAction.
 */
export function useAdminMutation() {
  const { csrf } = useAdminAuth()
  const toast = useToast()
  const busy = ref(false)

  async function send<T = unknown>(url: string, method: Method, body?: Record<string, unknown> | FormData) {
    return $fetch<T>(url, {
      method, body,
      headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': await csrf(), 'Idempotency-Key': crypto.randomUUID() }
    })
  }

  /** Runs `work`, reports failure as a toast and returns whether it succeeded. */
  async function run(work: () => Promise<unknown>, success?: string) {
    if (busy.value) return false
    busy.value = true
    try {
      await work()
      if (success) toast.add({ title: success, color: 'success' })
      return true
    } catch (error) {
      toast.add({ title: 'Perubahan gagal disimpan', description: mutationError(error), color: 'error' })
      return false
    } finally {
      busy.value = false
    }
  }

  return { busy, send, run }
}

/**
 * Uploads a private file (API-FND-007) and waits for the malware scan, because records may only
 * reference files that are READY.
 */
export function useScannedUpload() {
  const { send } = useAdminMutation()

  async function upload(file: File, owner: { type: string, ref: string | number, collection: string }, timeoutMs = 60_000) {
    const form = new FormData()
    form.set('file', file)
    form.set('owner_type', owner.type)
    form.set('owner_ref', String(owner.ref))
    form.set('collection', owner.collection)
    const created = await send<{ data: { id: string } }>(`${inventoryApi}/files`, 'POST', form)
    const id = created.data.id
    const deadline = Date.now() + timeoutMs
    for (;;) {
      const state = await $fetch<{ data: { status: string } }>(`${inventoryApi}/files/${id}`, { cache: 'no-store' })
      if (state.data.status === 'READY') return id
      if (state.data.status === 'REJECTED' || state.data.status === 'DELETED') throw new Error('Berkas ditolak oleh pemindaian keamanan.')
      if (Date.now() > deadline) throw new Error('Pemindaian berkas belum selesai. Coba lagi beberapa saat.')
      await new Promise(resolve => setTimeout(resolve, 1500))
    }
  }

  return { upload }
}
