import { defineStore } from 'pinia'
import { computed, reactive, ref, shallowRef } from 'vue'
import { ApiError, type ListFetcher } from '../../api'
import type { ListParams, PaginationMeta, QueryValue } from '../../types/api'

/** Page sizes offered by every table; the API caps per_page at 100 */
export const PER_PAGE_OPTIONS = [15, 30, 50] as const
export const DEFAULT_PER_PAGE = PER_PAGE_OPTIONS[0]

/** A page younger than this is shown as is on a revisit; older ones are shown and refreshed */
const FRESH_FOR_MS = 15_000

export type ListFilters = Record<string, QueryValue>

/** Mutations a list store can run for its views, keeping its cached page in step */
export interface ListMutations<T, TPayload> {
  create?: (payload: TPayload) => Promise<T>
  update?: (id: number, payload: Partial<TPayload>) => Promise<T>
  remove?: (id: number) => Promise<unknown>
}

export interface ListStoreOptions<T, F extends ListFilters, TPayload> {
  fetch: ListFetcher<T>
  /**
   * Default filters. Called whenever the defaults are needed (reset, URL parsing), so a default
   * such as "today" is always current
   */
  filters: () => F
  /** Filters whose URL value is parsed as a number (those with a null default) */
  numeric?: readonly (keyof F & string)[]
  mutations?: ListMutations<T, TPayload>
}

/** Stores created by defineListStore, so a sign-out can clear every one of them */
const registry = new Set<{ reset: () => void; invalidate: () => void }>()

/** Forget every cached list: sign-out, or another account signing in */
export function resetListStores(): void {
  registry.forEach((store) => store.reset())
}

/** Keep the lists but refetch them on next use (e.g. the time zone changed: wall times move) */
export function invalidateListStores(): void {
  registry.forEach((store) => store.invalidate())
}

/**
 * A Pinia store holding one server-paginated, filterable collection (PrimeVue DataTable in lazy
 * mode) for its views: the current page, its filters and its rows survive navigation, so going
 * back to a table shows it where it was, at once, while a stale page refreshes underneath.
 *
 * - Requests are race free: a newer request aborts the one in flight (fast typing, quick paging).
 * - Deleting the last row of the last page steps back to the new last page.
 * - Mutations update the cached page (update: in place; create/remove: refetch the page).
 *
 *   export const usePatientsStore = defineListStore('patients', {
 *     fetch: patientsApi.list,
 *     filters: () => ({ search: '' }),
 *     mutations: patientsApi
 *   })
 */
export function defineListStore<T extends { id: number }, F extends ListFilters, TPayload = Partial<T>>(
  id: string,
  options: ListStoreOptions<T, F, TPayload>
) {
  return defineStore(`list:${id}`, () => {
    const items = shallowRef<T[]>([])
    const meta = shallowRef<PaginationMeta | null>(null)
    const filters = reactive(options.filters()) as F
    const page = ref(1)
    const perPage = ref<number>(DEFAULT_PER_PAGE)
    const loading = ref(false)
    const error = shallowRef<ApiError | null>(null)
    /** When the page in `items` arrived (0 = never, or invalidated) */
    const loadedAt = ref(0)
    /** The request that produced `items`: a revisit with the same one can skip the fetch */
    let loadedKey = ''
    let inFlight: AbortController | null = null

    const total = computed(() => meta.value?.total ?? 0)
    /** Offset of the first row, as DataTable's `first` */
    const first = computed(() => (page.value - 1) * perPage.value)
    const params = (): ListParams => ({ ...filters, page: page.value, per_page: perPage.value })
    const requestKey = () => JSON.stringify(params())

    /** Load the current page. Rejects with an ApiError (never for a superseded request) */
    async function fetch(): Promise<void> {
      inFlight?.abort()
      const controller = (inFlight = new AbortController())
      const key = requestKey()
      loading.value = true
      error.value = null
      try {
        const response = await options.fetch(params(), { signal: controller.signal })
        if (controller !== inFlight) return
        // The page ran past the end (rows deleted, here or by someone else): show the last one
        if (response.data.length === 0 && page.value > 1 && response.meta.last_page < page.value) {
          page.value = Math.max(1, response.meta.last_page)
          return await fetch()
        }
        items.value = response.data
        meta.value = response.meta
        loadedKey = key
        loadedAt.value = Date.now()
      } catch (err) {
        const apiError = ApiError.from(err)
        if (controller !== inFlight || apiError.isCanceled) return
        error.value = apiError
        throw apiError
      } finally {
        if (controller === inFlight) {
          loading.value = false
          inFlight = null
        }
      }
    }

    /** Fetch unless the cached page is the one asked for and still fresh */
    function ensure(): Promise<void> {
      const fresh = loadedAt.value > 0 && Date.now() - loadedAt.value < FRESH_FOR_MS
      return fresh && loadedKey === requestKey() ? Promise.resolve() : fetch()
    }

    function setPage(nextPage: number, rows: number = perPage.value): Promise<void> {
      page.value = Math.max(1, Math.floor(nextPage))
      perPage.value = rows
      return fetch()
    }

    /** Apply the filters (already changed through v-model, or `patch`) from page 1 */
    function applyFilters(patch: Partial<F> = {}): Promise<void> {
      Object.assign(filters, patch)
      page.value = 1
      return fetch()
    }

    /**
     * Swap in a fresh copy of a row (after an update or an action on it). It stays where it is
     * for now; it may sort elsewhere or no longer match the filters, so the next visit refetches
     */
    function upsert(item: T): void {
      if (items.value.some((existing) => existing.id === item.id)) {
        items.value = items.value.map((existing) => (existing.id === item.id ? item : existing))
      }
      invalidate()
    }

    function restore(state: { page: number; perPage: number; filters: F }): void {
      page.value = state.page
      perPage.value = state.perPage
      Object.assign(filters, state.filters)
    }

    function invalidate(): void {
      loadedAt.value = 0
    }

    function reset(): void {
      inFlight?.abort()
      inFlight = null
      items.value = []
      meta.value = null
      // Same keys every time (the defaults define them), so assigning restores every filter
      Object.assign(filters, options.filters())
      page.value = 1
      perPage.value = DEFAULT_PER_PAGE
      loading.value = false
      error.value = null
      loadedAt.value = 0
      loadedKey = ''
    }

    function mutation<K extends keyof ListMutations<T, TPayload>>(name: K): NonNullable<ListMutations<T, TPayload>[K]> {
      const fn = options.mutations?.[name]
      if (!fn) throw new Error(`list:${id} has no ${String(name)} mutation`)
      return fn as NonNullable<ListMutations<T, TPayload>[K]>
    }

    /** Create, then reload the page (the new row's position depends on the sort) */
    async function create(payload: TPayload): Promise<T> {
      const created = await mutation('create')(payload)
      invalidate()
      await fetch().catch(() => {})
      return created
    }

    /** Update, then show the API's copy of the row in place */
    async function update(rowId: number, payload: Partial<TPayload>): Promise<T> {
      const updated = await mutation('update')(rowId, payload)
      upsert(updated)
      return updated
    }

    /** Remove, then reload the page so the next row moves up */
    async function remove(rowId: number): Promise<void> {
      await mutation('remove')(rowId)
      items.value = items.value.filter((item) => item.id !== rowId)
      invalidate()
      await fetch().catch(() => {})
    }

    const store = {
      items,
      meta,
      filters,
      page,
      perPage,
      loading,
      error,
      loadedAt,
      total,
      first,
      defaults: options.filters,
      numeric: options.numeric ?? [],
      fetch,
      ensure,
      setPage,
      applyFilters,
      restore,
      upsert,
      create,
      update,
      remove,
      invalidate,
      reset
    }
    registry.add(store)
    return store
  })
}

/** What views and composables use of a list store (Pinia unwraps the refs) */
export interface ListStore<T, F extends ListFilters> {
  readonly items: T[]
  readonly total: number
  readonly first: number
  readonly page: number
  readonly perPage: number
  readonly loading: boolean
  filters: F
  defaults: () => F
  numeric: readonly string[]
  fetch(): Promise<void>
  ensure(): Promise<void>
  setPage(page: number, rows?: number): Promise<void>
  applyFilters(patch?: Partial<F>): Promise<void>
  /** Restore page, page size and filters (from the URL) without fetching */
  restore(state: { page: number; perPage: number; filters: F }): void
}
