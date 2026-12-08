import { useI18n } from 'vue-i18n'
import { CART_MAX_LINES, CartFullError, useCartStore } from '../stores'
import type { CatalogProduct } from '../types/models'
import { useNotify } from './useNotify'

/**
 * "Add to cart" for product cards: guests and customers alike (the cart store knows where the
 * cart lives), with the outcome as a toast. Checking out is what needs an account.
 */
export function useAddToCart() {
  const cart = useCartStore()
  const notify = useNotify()
  const { t } = useI18n()

  async function add(product: CatalogProduct): Promise<void> {
    const before = cart.quantityOf(product.id)
    try {
      await cart.add(product)
    } catch (err) {
      if (err instanceof CartFullError) notify.warn(t('cart.full', { max: CART_MAX_LINES }))
      else notify.error(err)
      return
    }

    if (cart.quantityOf(product.id) === before) {
      notify.warn(t('cart.noMoreStock', { name: product.name, count: product.stock }))
      return
    }
    notify.success(t('cards.addedToCart', { name: product.name }), t('cards.addToCart'))
  }

  return { add }
}
