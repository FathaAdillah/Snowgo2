/** Active tab mirrored in `?tab=` so links, reloads and the back button keep the staff member's place. */
export function useRouteTab(allowed: () => string[]) {
  const route = useRoute()
  const router = useRouter()
  return computed<string>({
    get() {
      const current = String(route.query.tab ?? '')
      return allowed().includes(current) ? current : allowed()[0] ?? ''
    },
    set(value) {
      void router.replace({ query: { ...route.query, tab: value } })
    }
  })
}
