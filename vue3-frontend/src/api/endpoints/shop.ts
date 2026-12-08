import { http, type ListFetcher } from '../http'
import type { Paginated, Resource } from '../../types/api'
import type { Cart, CatalogProduct, Order, Payment } from '../../types/models'

/** Most products one catalogue lookup by id returns (the API's cap) */
export const CATALOG_IDS_MAX = 100

const listCatalog: ListFetcher<CatalogProduct> = (params, options) =>
  http.get<Paginated<CatalogProduct>>('/shop/products', params, { signal: options?.signal })

/** The shop's public catalogue: no account needed */
export const catalogApi = {
  /** Filters: search, category, in_stock */
  list: listCatalog,
  /** The current state of these products (a guest's cart); products off sale are left out */
  byIds: (ids: number[]) =>
    ids.length
      ? listCatalog({ ids: ids.slice(0, CATALOG_IDS_MAX).join(','), per_page: CATALOG_IDS_MAX }).then((r) => r.data)
      : Promise.resolve([] as CatalogProduct[])
}

export interface CartLineInput {
  product_id: number
  quantity: number
}

/** `currency` prices the subtotal (omitted: the customer's display currency) */
const withCurrency = (currency?: string | null) => (currency ? { currency } : {})

/** The signed-in customer's own cart (shop.cart). Every call answers with the whole cart */
export const cartApi = {
  get: (currency?: string | null) => http.get<Resource<Cart>>('/marketplace/cart', withCurrency(currency)).then((r) => r.data),
  /** Set a product's quantity (0 removes it) */
  setQuantity: (productId: number, quantity: number, currency?: string | null) =>
    http.put<Resource<Cart>>(`/marketplace/cart/items/${productId}`, { quantity, ...withCurrency(currency) }).then((r) => r.data),
  remove: (productId: number, currency?: string | null) =>
    http.delete<Resource<Cart>>(`/marketplace/cart/items/${productId}`, { params: withCurrency(currency) }).then((r) => r.data),
  clear: (currency?: string | null) =>
    http.delete<Resource<Cart>>('/marketplace/cart', { params: withCurrency(currency) }).then((r) => r.data),
  /** Add the cart a guest built in the browser (once, after signing in) */
  merge: (items: CartLineInput[], currency?: string | null) =>
    http.post<Resource<Cart>>('/marketplace/cart/merge', { items, ...withCurrency(currency) }).then((r) => r.data),
  /** Place an order from the cart, billed in `currency`; the cart is emptied */
  checkout: (currency?: string | null) =>
    http.post<Resource<Order>>('/marketplace/cart/checkout', withCurrency(currency)).then((r) => r.data)
}

const listMyOrders: ListFetcher<Order> = (params, options) =>
  http.get<Paginated<Order>>('/marketplace/my/orders', params, { signal: options?.signal })

/** The orders the signed-in customer bought (never anyone else's) */
export const myOrdersApi = {
  list: listMyOrders,
  show: (id: number) => http.get<Resource<Order>>(`/marketplace/my/orders/${id}`).then((r) => r.data),
  /** Card checkout for a pending order; optionally in another currency */
  pay: (id: number, currency?: string | null) =>
    http.post<Resource<Payment>>(`/marketplace/my/orders/${id}/payments`, withCurrency(currency)).then((r) => r.data),
  /** Pending, unpaid orders only: the stock goes back on sale */
  cancel: (id: number) => http.post<Resource<Order>>(`/marketplace/my/orders/${id}/cancel`).then((r) => r.data)
}
