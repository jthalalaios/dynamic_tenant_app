<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.shop')" :title="t('shop.title')" :subtitle="t('shop.subtitle')">
      <template #actions>
        <RouterLink :to="{ name: 'cart' }" class="p-button p-component shop__cart-link">
          <i class="pi pi-shopping-cart" aria-hidden="true"></i>
          <span>{{ t('cart.open', { count: cart.count }) }}</span>
        </RouterLink>
      </template>
    </PageHeader>

    <BaseCard>
      <div class="table-toolbar">
        <div class="table-toolbar__filters">
          <IconField>
            <InputIcon class="pi pi-search" />
            <InputText v-model="search" :placeholder="t('shop.search')" :aria-label="t('shop.search')" maxlength="100" @input="applyDebounced" />
          </IconField>
          <Select
            v-model="category"
            :options="categoryOptions"
            optionLabel="label"
            optionValue="value"
            :placeholder="t('shop.allCategories')"
            showClear
            :aria-label="t('marketplace.products.category')"
            @change="apply"
          />
          <label class="shop__toggle">
            <ToggleSwitch v-model="inStockOnly" @change="apply" />
            <span>{{ t('shop.inStockOnly') }}</span>
          </label>
        </div>
      </div>

      <div v-if="loading && !products.length" class="shop__grid">
        <Skeleton v-for="n in 8" :key="n" height="18rem" borderRadius="18px" />
      </div>
      <p v-else-if="!products.length" class="muted shop__empty">{{ t('shop.empty') }}</p>
      <div v-else class="shop__grid" :class="{ 'is-loading': loading }">
        <ProductCard
          v-for="product in products"
          :key="product.id"
          :product="product"
          :inCart="cart.quantityOf(product.id)"
          :loading="cart.busyId === product.id"
          @add="addToCart"
        />
      </div>

      <Paginator
        v-if="total > perPage"
        :rows="perPage"
        :totalRecords="total"
        :first="(page - 1) * perPage"
        template="FirstPageLink PrevPageLink PageLinks NextPageLink LastPageLink"
        @page="(e) => goTo(e.page + 1)"
      />
    </BaseCard>
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import IconField from 'primevue/iconfield'
import InputIcon from 'primevue/inputicon'
import InputText from 'primevue/inputtext'
import Paginator from 'primevue/paginator'
import Select from 'primevue/select'
import Skeleton from 'primevue/skeleton'
import ToggleSwitch from 'primevue/toggleswitch'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import ProductCard from './ProductCard.vue'
import { CATALOG_CATEGORIES } from './categories'
import { ApiError, catalogApi } from '../../api'
import { useCartStore } from '../../stores'
import { useAddToCart } from '../../composables/useAddToCart'
import { useNotify } from '../../composables/useNotify'
import type { CatalogProduct } from '../../types/models'

/**
 * The shop's public catalogue, server paginated. Guests and customers add to the same cart
 * (the cart store knows where it lives); the filters and page live in the URL (?page=2&search=…).
 */
const PER_PAGE = 12
const SEARCH_DEBOUNCE_MS = 300

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const notify = useNotify()
const cart = useCartStore()
const { add: addToCart } = useAddToCart()

const one = (value: unknown) => (typeof value === 'string' ? value : '')
const search = ref(one(route.query.search).slice(0, 100))
const category = ref<string | null>(one(route.query.category) || null)
const inStockOnly = ref(route.query.in_stock === '1')
const page = ref(Math.max(1, Number(one(route.query.page)) || 1))
const perPage = PER_PAGE

const products = ref<CatalogProduct[]>([])
const total = ref(0)
const loading = ref(false)
let inFlight: AbortController | null = null
let searchTimer: ReturnType<typeof setTimeout> | undefined

const categoryOptions = computed(() => CATALOG_CATEGORIES.map((value) => ({ value, label: t(`marketplace.categories.${value}`) })))

async function load(): Promise<void> {
  inFlight?.abort()
  const controller = (inFlight = new AbortController())
  loading.value = true
  try {
    const response = await catalogApi.list(
      { page: page.value, per_page: perPage, search: search.value.trim(), category: category.value, in_stock: inStockOnly.value ? 1 : undefined },
      { signal: controller.signal }
    )
    // Past the last page (a shared link, products removed since): show the last one
    if (!response.data.length && page.value > 1 && response.meta.last_page < page.value) {
      page.value = Math.max(1, response.meta.last_page)
      return await load()
    }
    products.value = response.data
    total.value = response.meta.total
  } catch (err) {
    if (!(err instanceof ApiError && err.isCanceled)) notify.error(err)
  } finally {
    if (controller === inFlight) {
      loading.value = false
      inFlight = null
    }
  }
}

/** Mirror the state in the URL (replace: paging does not flood the history) */
function writeQuery(): void {
  const query: Record<string, string> = {}
  if (search.value.trim()) query.search = search.value.trim()
  if (category.value) query.category = category.value
  if (inStockOnly.value) query.in_stock = '1'
  if (page.value > 1) query.page = String(page.value)
  void router.replace({ query })
}

function apply(): void {
  clearTimeout(searchTimer)
  page.value = 1
  writeQuery()
  void load()
}

function applyDebounced(): void {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(apply, SEARCH_DEBOUNCE_MS)
}

function goTo(next: number): void {
  page.value = next
  writeQuery()
  void load()
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

onMounted(() => {
  void load()
  // Fresh stock and prices for what is already in the cart
  void cart.load().catch(() => {})
})
onUnmounted(() => {
  clearTimeout(searchTimer)
  inFlight?.abort()
})
</script>

<style scoped>
.shop__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
  gap: 1.1rem;
  margin: 0.5rem 0 1rem;
  transition: opacity 160ms ease;
}
.shop__grid.is-loading {
  opacity: 0.6;
}
.shop__empty {
  padding: 2rem 0;
  text-align: center;
}
.shop__toggle {
  display: inline-flex;
  align-items: center;
  gap: 0.5rem;
  cursor: pointer;
}
.shop__cart-link {
  display: inline-flex;
  gap: 0.5rem;
  text-decoration: none;
}
</style>
