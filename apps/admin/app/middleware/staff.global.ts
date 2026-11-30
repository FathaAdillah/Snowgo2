import { hasPageAccess } from '~/composables/useAdminNavigation'
import { directorySources } from '~/composables/useDirectories'

export default defineNuxtRouteMiddleware(async (to) => {
  if (to.path === '/activate' || to.path === '/login') return
  const { refresh, can } = useAdminAuth()
  if (!await refresh()) return navigateTo('/login', { replace: true })
  const sources = to.name === 'admin-directory' ? directorySources(to.params.group) : null
  if (sources?.length === 0) throw createError({ statusCode: 404, statusMessage: 'Halaman tidak ditemukan' })
  if (!hasPageAccess(sources?.map(s => s.permission) ?? to.meta.permission, can)) {
    throw createError({ statusCode: 403, statusMessage: 'Tidak memiliki izin untuk halaman ini' })
  }
})
