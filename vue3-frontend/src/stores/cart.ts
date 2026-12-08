import { defineStore } from 'pinia'
import { computed, ref, shallowRef } from 'vue'
import { cartApi, catalogApi, type CartLineInput } from '../api'
import { storage } from '../helpers/storage'
import type { Cart, CatalogProduct, Order } from '../types/models'
import { useAccessStore } from './access'
import { useCurrencyStore } from './currency'
import { usePreferencesStore } from './preferences'
import { useUserStore } from './user'

const GUEST_KEY = 'cart.guest'

/** Same caps as the API (CartService), so a guest cart always merges in whole */
export const CART_MAX_LINES = 50
export const CART_MAX_QUANTITY = 99

/** A line of the cart as every view shows it, whoever holds the cart */
export interface CartViewLine {
  product: CatalogProduct
  quantity: number
  /** Can be checked out as it stands: for sale, enough stock */
  available: boolean
}

interface GuestLine {
  /** Snapshot from the catalogue, refreshed by load() */
  product: CatalogProduct
  quantity: number
}

/**
 * The shop cart, for guests and customers alike:
 *
 * - `account`: a signed-in, verified shop member with shop.cart. The cart lives on the API, so it
 *   follows the account across devices; every change answers with the whole cart.
 * - `guest`: anyone else browsing the shop (signed out, or still confirming their email). The cart
 *   lives in this browser; checking out asks them to create an account (or sign in), and it is
 *   merged into their account's cart as soon as they can use one (syncAccount()).
 * - `none`: a clinic account. No shop, no cart.
 */
export const useCartStore = defineStore('cart', () => {
  const user = useUserStore()
  const access = useAccessStore()
  const prefs = usePreferencesStore()

  const guestLines = ref<GuestLine[]>(readGuestLines())
  const server = shallowRef<Cart | null>(null)
  const loading = ref(false)
  /** Product being changed (spinner on its row / button) */
  const busyId = ref<number | null>(null)

  const mode = computed<'account' | 'guest' | 'none'>(() => {
    if (!user.user) return 'guest'
    if (user.tenantType !== 'marketplace') return 'none'
    return !user.mustVerifyEmail && access.can('shop.cart') ? 'account' : 'guest'
  })

  const lines = computed<CartViewLine[]>(() =>
    mode.value === 'account'
      ? (server.value?.items ?? []).map((line) => ({ product: line.product, quantity: line.quantity, available: line.is_available }))
      : guestLines.value.map((line) => ({
          product: line.product,
          quantity: line.quantity,
          available: line.product.is_available && line.product.stock >= line.quantity
        }))
  )

  const count = computed(() => lines.value.reduce((sum, line) => sum + line.quantity, 0))
  const hasUnavailable = computed(() => lines.value.some((line) => !line.available))
  const quantityOf = (productId: number) => lines.value.find((line) => line.product.id === productId)?.quantity ?? 0

  /**
   * Subtotal of the lines that can be bought. Customers: the API's, priced like checkout.
   * Guests: estimated here with the published rates (null when a rate is missing).
   */
  const subtotal = computed<{ cents: number; currency: string } | null>(() => {
    if (mode.value === 'account') {
      const cart = server.value
      return cart && cart.subtotal_cents !== null ? { cents: cart.subtotal_cents, currency: cart.currency } : null
    }

    const currencies = useCurrencyStore()
    const target = prefs.currency
    let cents = 0
    for (const line of lines.value) {
      if (!line.available) continue
      const unit = currencies.convert(line.product.price_cents, line.product.currency, target)
      if (unit === null) return null
      cents += unit * line.quantity
    }
    return { cents, currency: target }
  })

  // --- guest storage ---------------------------------------------------------------------------

  function readGuestLines(): GuestLine[] {
    const stored = storage.getJson<GuestLine[]>(GUEST_KEY)
    if (!Array.isArray(stored)) return []
    return stored
      .filter((line) => line && typeof line.quantity === 'number' && line.product && Number.isSafeInteger(line.product.id))
      .map((line) => ({ product: line.product, quantity: Math.min(Math.max(1, Math.floor(line.quantity)), CART_MAX_QUANTITY) }))
      .slice(0, CART_MAX_LINES)
  }

  function writeGuestLines(next: GuestLine[]): void {
    guestLines.value = next
    if (next.length) storage.setJson(GUEST_KEY, next)
    else storage.remove(GUEST_KEY)
  }

  /** The guest cart, with each quantity capped by the product's stock and the per-line cap */
  function setGuestQuantity(product: CatalogProduct, quantity: number): void {
    const capped = Math.min(Math.floor(quantity), product.stock, CART_MAX_QUANTITY)
    const others = guestLines.value.filter((line) => line.product.id !== product.id)
    const exists = others.length !== guestLines.value.length

    if (capped < 1) {
      writeGuestLines(others)
      return
    }
    if (!exists && guestLines.value.length >= CART_MAX_LINES) {
      throw new CartFullError()
    }

    const next = guestLines.value.map((line) => (line.product.id === product.id ? { product, quantity: capped } : line))
    writeGuestLines(exists ? next : [...next, { product, quantity: capped }])
  }

  // --- actions ---------------------------------------------------------------------------------

  /** Refresh the cart: the account's from the API, or the guest's products from the catalogue */
  async function load(): Promise<void> {
    if (mode.value === 'none') return
    loading.value = true
    try {
      if (mode.value === 'account') {
        server.value = await cartApi.get(prefs.currency)
        return
      }
      if (!guestLines.value.length) return
      const fresh = new Map((await catalogApi.byIds(guestLines.value.map((line) => line.product.id))).map((p) => [p.id, p]))
      // Products the catalogue no longer lists were taken off sale: kept, shown as unavailable
      writeGuestLines(
        guestLines.value.map((line) => ({ ...line, product: fresh.get(line.product.id) ?? { ...line.product, is_available: false } }))
      )
    } finally {
      loading.value = false
    }
  }

  /** Put `quantity` more units of a product in the cart (capped by its stock) */
  function add(product: CatalogProduct, quantity = 1): Promise<void> {
    return setQuantity(product, quantityOf(product.id) + quantity)
  }

  /** Set how many units of a product the cart holds (0 removes it) */
  async function setQuantity(product: CatalogProduct, quantity: number): Promise<void> {
    if (mode.value === 'none') return
    if (mode.value === 'guest') {
      setGuestQuantity(product, quantity)
      return
    }
    busyId.value = product.id
    try {
      server.value = await cartApi.setQuantity(product.id, Math.max(0, Math.min(quantity, CART_MAX_QUANTITY)), prefs.currency)
    } finally {
      busyId.value = null
    }
  }

  async function remove(product: CatalogProduct): Promise<void> {
    if (mode.value === 'guest') {
      writeGuestLines(guestLines.value.filter((line) => line.product.id !== product.id))
      return
    }
    if (mode.value !== 'account') return
    busyId.value = product.id
    try {
      server.value = await cartApi.remove(product.id, prefs.currency)
    } finally {
      busyId.value = null
    }
  }

  async function clear(): Promise<void> {
    if (mode.value === 'guest') writeGuestLines([])
    else if (mode.value === 'account') server.value = await cartApi.clear(prefs.currency)
  }

  /** Customers only: turn the cart into an order billed in their display currency */
  async function checkout(): Promise<Order> {
    if (mode.value !== 'account') throw new Error('Checking out needs a customer account')
    const order = await cartApi.checkout(prefs.currency)
    server.value = server.value ? { ...server.value, items: [], count: 0, subtotal_cents: 0 } : null
    return order
  }

  /**
   * After a session is applied (sign in, sign up, email confirmed, reload): load the account's
   * cart, adding the guest cart to it first. The guest cart is only forgotten once the API took
   * it, so a failed merge is retried on the next session refresh rather than lost.
   */
  async function syncAccount(): Promise<void> {
    if (mode.value !== 'account') {
      server.value = null
      return
    }
    try {
      if (guestLines.value.length) {
        const items: CartLineInput[] = guestLines.value.map((line) => ({ product_id: line.product.id, quantity: line.quantity }))
        server.value = await cartApi.merge(items, prefs.currency)
        writeGuestLines([])
      } else {
        server.value = await cartApi.get(prefs.currency)
      }
    } catch {
      // The badge simply stays empty until the cart page loads it again
    }
  }

  /** Signed out: the account's cart stays on the API; this browser starts a new guest cart */
  function resetAccount(): void {
    server.value = null
    busyId.value = null
  }

  return {
    mode,
    lines,
    count,
    subtotal,
    hasUnavailable,
    loading,
    busyId,
    quantityOf,
    load,
    add,
    setQuantity,
    remove,
    clear,
    checkout,
    syncAccount,
    resetAccount
  }
})

/** The guest cart already holds CART_MAX_LINES different products */
export class CartFullError extends Error {
  constructor() {
    super('cart_full')
    this.name = 'CartFullError'
  }
}
