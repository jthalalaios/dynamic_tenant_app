import { computed, onUnmounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter, type LocationQuery } from 'vue-router'
import type { DataTablePageEvent } from 'primevue/datatable'
import { DEFAULT_PER_PAGE, PER_PAGE_OPTIONS, type ListFilters, type ListStore } from '../stores/lists/defineListStore'
import { usePreferencesStore } from '../stores/preferences'
import { useNotify } from './useNotify'

const SEARCH_DEBOUNCE_MS = 300

export interface ListTableOptions {
  /** Mirror page, page size and filters in the URL (shareable, survives reloads). Default true */
  syncRoute?: boolean
}

/**
 * Binds a list store (stores/lists) to a lazy PrimeVue DataTable and, by default, to the URL:
 *
 *   const patients = usePatientsStore()
 *   const table = useListTable(patients)
 *   <InputText v-model="patients.filters.search" @input="table.applyDebounced" />
 *   <DataTable v-bind="table.bindings.value" @page="table.onPage">
 *
 * The URL wins when it names the table's state (?page=3&search=ann: a shared link, a reload,
 * back / forward); without it, the store's state is kept (coming back to the page). Paging and
 * filtering write the URL (replace, so history is not flooded). Loading never writes it: views
 * clean their own flags (?new=1, ?payment=…) on mount, and two navigations started together would
 * race. Query keys the table does not own are always left alone.
 * Errors surface as toasts; superseded requests are dropped silently.
 */
export function useListTable<T, F extends ListFilters>(store: ListStore<T, F>, options: ListTableOptions = {}) {
  const syncRoute = options.syncRoute ?? true
  const { t } = useI18n()
  const notify = useNotify()
  const route = useRoute()
  const router = useRouter()
  const prefs = usePreferencesStore()
  const routeName = route.name
  const filterKeys = Object.keys(store.defaults())
  const ownedKeys = new Set(['page', 'per_page', ...filterKeys])
  /** The table's part of the URL as last written here, to tell our own navigations apart */
  let written = ''

  /** Settles once the request is done; failures become a toast, never a rejection */
  const report = (promise: Promise<unknown>): Promise<void> =>
    promise.then(
      () => undefined,
      (err: unknown) => notify.error(err)
    )

  // --- URL <-> store -----------------------------------------------------------------------

  function single(value: LocationQuery[string]): string | undefined {
    const raw = Array.isArray(value) ? value[0] : value
    return raw === null || raw === undefined ? undefined : raw
  }

  function parseFilter(key: string, raw: string, fallback: F[keyof F]): F[keyof F] {
    const numeric = store.numeric.includes(key) || typeof fallback === 'number'
    if (!numeric) return raw as F[keyof F]
    if (raw === '') return null as F[keyof F]
    const value = Number(raw)
    return (Number.isSafeInteger(value) && value >= 0 ? value : fallback) as F[keyof F]
  }

  /** Apply the URL's state to the store; false when the URL says nothing about this table */
  function readQuery(query: LocationQuery): boolean {
    if (!Object.keys(query).some((key) => ownedKeys.has(key))) return false

    const defaults = store.defaults()
    const filters = { ...defaults }
    for (const key of filterKeys) {
      const raw = single(query[key])
      if (raw !== undefined) filters[key as keyof F] = parseFilter(key, raw.slice(0, 200), defaults[key as keyof F])
    }
    const page = Number(single(query.page))
    const perPage = Number(single(query.per_page))

    store.restore({
      page: Number.isSafeInteger(page) && page >= 1 ? page : 1,
      perPage: (PER_PAGE_OPTIONS as readonly number[]).includes(perPage) ? perPage : DEFAULT_PER_PAGE,
      filters
    })
    return true
  }

  /** The store's state as query values, defaults left out so plain URLs stay plain */
  function stateQuery(): Record<string, string> {
    const defaults = store.defaults()
    const query: Record<string, string> = {}
    if (store.page > 1) query.page = String(store.page)
    if (store.perPage !== DEFAULT_PER_PAGE) query.per_page = String(store.perPage)
    for (const key of filterKeys) {
      const value = store.filters[key]
      if (value !== defaults[key]) query[key] = value === null || value === undefined ? '' : String(value)
    }
    return query
  }

  const fingerprint = (query: Record<string, unknown>) =>
    JSON.stringify(Object.entries(query).filter(([key]) => ownedKeys.has(key)).sort(([a], [b]) => a.localeCompare(b)))

  function writeQuery(): void {
    if (!syncRoute || route.name !== routeName) return
    const own = stateQuery()
    written = fingerprint(own)
    if (written === fingerprint(route.query)) return
    const foreign = Object.fromEntries(Object.entries(route.query).filter(([key]) => !ownedKeys.has(key)))
    void router.replace({ query: { ...foreign, ...own } })
  }

  // Back / forward, or a link to this page with other parameters
  if (syncRoute) {
    watch(
      () => route.query,
      (query) => {
        if (route.name !== routeName || fingerprint(query) === written) return
        if (readQuery(query)) {
          written = fingerprint(query)
          void report(store.fetch())
        }
      }
    )
  }

  // --- actions -------------------------------------------------------------------------------

  let searchTimer: ReturnType<typeof setTimeout> | undefined
  onUnmounted(() => clearTimeout(searchTimer))

  /** First visit, or back to the page: the URL's state, else the store's; fetch if stale */
  function load(): Promise<void> {
    if (syncRoute) readQuery(route.query)
    written = fingerprint(route.query)
    return report(store.ensure())
  }

  /** Refetch the current page (after an action changed rows on the server) */
  function reload(): Promise<void> {
    return report(store.fetch())
  }

  /** Filters changed (v-model on store.filters): from page 1 */
  function apply(): Promise<void> {
    clearTimeout(searchTimer)
    const done = store.applyFilters()
    writeQuery()
    return report(done)
  }

  /** For text inputs: wait until typing pauses */
  function applyDebounced(): void {
    clearTimeout(searchTimer)
    searchTimer = setTimeout(() => void apply(), SEARCH_DEBOUNCE_MS)
  }

  function goTo(page: number, rows?: number): Promise<void> {
    const done = store.setPage(page, rows)
    writeQuery()
    return report(done)
  }

  function onPage(event: DataTablePageEvent): void {
    void goTo(event.page + 1, event.rows)
  }

  // --- DataTable ------------------------------------------------------------------------------

  const count = (value: number) => value.toLocaleString(prefs.intl)

  /** "16–30 of 100,003", already filled in (PrimeVue's {placeholders} would clash with i18n's) */
  const pageReport = computed(() =>
    store.total === 0
      ? ''
      : t('common.pageReport', {
          first: count(store.first + 1),
          last: count(Math.min(store.first + store.perPage, store.total)),
          total: count(store.total)
        })
  )

  /** Props for a lazy, server-paginated <DataTable> */
  const bindings = computed(() => ({
    lazy: true,
    paginator: true,
    value: store.items,
    totalRecords: store.total,
    rows: store.perPage,
    first: store.first,
    loading: store.loading,
    dataKey: 'id',
    rowsPerPageOptions: [...PER_PAGE_OPTIONS],
    paginatorTemplate: 'FirstPageLink PrevPageLink PageLinks NextPageLink LastPageLink CurrentPageReport RowsPerPageDropdown',
    currentPageReportTemplate: pageReport.value
  }))

  return { bindings, load, reload, apply, applyDebounced, goTo, onPage }
}
