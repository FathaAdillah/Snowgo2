/**
 * List filters mirrored in the URL query, so search and filter context survives opening a detail
 * page and coming back. Text changes are debounced; any filter change returns to page 1.
 */
export function useListFilters<F extends Record<string, string>>(defaults: F, toQuery: (filters: F) => Record<string, string | undefined>) {
  const route = useRoute()
  const router = useRouter()
  const initial = { ...defaults }
  for (const key of Object.keys(defaults)) {
    const value = route.query[key]
    if (typeof value === 'string' && value) (initial as Record<string, string>)[key] = value
  }
  const filters = reactive({ ...initial }) as F
  const startPage = Number(route.query.page)
  const params = ref<Record<string, string | number | undefined>>({ ...toQuery(filters), page: Number.isInteger(startPage) && startPage > 0 ? startPage : 1 })

  function remember(page: number) {
    const kept = Object.fromEntries(Object.entries(filters).filter(([key, value]) => value && value !== defaults[key]))
    void router.replace({ query: { ...kept, ...(page > 1 ? { page: String(page) } : {}) } })
  }
  watch(() => ({ ...filters }), (_, __, cleanup) => {
    const timer = setTimeout(() => {
      params.value = { ...toQuery(filters), page: 1 }
      remember(1)
    }, 300)
    cleanup(() => clearTimeout(timer))
  })
  function changePage(page: number) {
    params.value = { ...params.value, page }
    remember(page)
  }
  function reset() {
    Object.assign(filters, defaults)
  }
  const dirty = computed(() => Object.keys(defaults).some(key => filters[key] !== defaults[key]))
  return { filters, params, changePage, reset, dirty }
}
