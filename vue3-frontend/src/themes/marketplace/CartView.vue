<template>
  <main class="page">
    <PageHeader :eyebrow="t('nav.shop')" :title="t('cart.title')" :subtitle="t('cart.subtitle')" />

    <div class="cart">
      <BaseCard class="cart__lines">
        <div v-if="cart.loading && !cart.lines.length" class="cart__skeleton">
          <Skeleton v-for="n in 3" :key="n" height="4.5rem" borderRadius="14px" />
        </div>

        <div v-else-if="!cart.lines.length" class="cart__empty">
          <i class="pi pi-shopping-cart" aria-hidden="true"></i>
          <p>{{ t('cart.empty') }}</p>
          <Button :label="t('shop.browseAll')" icon="pi pi-shop" @click="router.push({ name: 'shop' })" />
        </div>

        <ul v-else class="cart__list">
          <li v-for="line in cart.lines" :key="line.product.id" class="cart-line" :class="{ 'is-unavailable': !line.available }">
            <div class="cart-line__media">
              <img v-if="line.product.image" :src="line.product.image.urls.thumb ?? line.product.image.urls.card" alt="" loading="lazy" decoding="async" />
              <i v-else :class="categoryIcon(line.product.category)" aria-hidden="true"></i>
            </div>

            <div class="cart-line__info">
              <strong>{{ line.product.name }}</strong>
              <MoneyAmount :cents="line.product.price_cents" :currency="line.product.currency" />
              <small v-if="!line.available" class="cart-line__warning">
                <i class="pi pi-exclamation-triangle" aria-hidden="true"></i>
                {{ unavailableReason(line) }}
              </small>
            </div>

            <InputNumber
              class="cart-line__qty"
              :modelValue="line.quantity"
              :min="1"
              :max="Math.max(1, Math.min(line.product.stock || line.quantity, CART_MAX_QUANTITY))"
              showButtons
              buttonLayout="horizontal"
              incrementButtonIcon="pi pi-plus"
              decrementButtonIcon="pi pi-minus"
              :inputStyle="{ width: '3.2rem', textAlign: 'center' }"
              :disabled="cart.busyId === line.product.id || !line.product.is_available"
              :aria-label="t('cart.quantity', { name: line.product.name })"
              @update:modelValue="(value: number | null) => changeQuantity(line, value)"
            />

            <MoneyAmount class="cart-line__total" :cents="line.product.price_cents * line.quantity" :currency="line.product.currency" />

            <Button
              class="cart-line__remove"
              icon="pi pi-trash"
              severity="danger"
              text
              rounded
              :loading="cart.busyId === line.product.id"
              :aria-label="t('cart.remove', { name: line.product.name })"
              @click="remove(line)"
            />
          </li>
        </ul>

        <div v-if="cart.lines.length" class="cart__footer-actions">
          <Button :label="t('shop.continueShopping')" icon="pi pi-arrow-left" text @click="router.push({ name: 'shop' })" />
          <Button :label="t('cart.clear')" icon="pi pi-times" severity="secondary" text @click="confirmClear" />
        </div>
      </BaseCard>

      <BaseCard class="cart__summary" as="aside" :aria-label="t('cart.summary')">
        <div class="summary">
          <h2 class="summary__title"><i class="pi pi-receipt" aria-hidden="true"></i>{{ t('cart.summary') }}</h2>

          <dl class="summary__rows">
            <div class="summary__row">
              <dt>{{ t('cart.itemsLabel') }}</dt>
              <dd>{{ cart.count }}</dd>
            </div>
            <div class="summary__row summary__row--total">
              <dt>{{ t('cart.subtotal') }}</dt>
              <dd v-if="cart.subtotal">{{ fmt.money(cart.subtotal.cents, cart.subtotal.currency) }}</dd>
              <dd v-else class="summary__no-rates">{{ t('payments.noRates') }}</dd>
            </div>
          </dl>

          <p class="summary__note"><i class="pi pi-info-circle" aria-hidden="true"></i><span>{{ t('cart.totalNote') }}</span></p>
          <Message v-if="cart.hasUnavailable" severity="warn" size="small" :closable="false">{{ t('cart.unavailableNote') }}</Message>

          <!-- Customers check out; everyone else needs an account first (the cart comes along) -->
          <div class="summary__actions">
            <template v-if="cart.mode === 'account'">
              <Button
                :label="t('cart.checkout')"
                icon="pi pi-check"
                :loading="checkingOut"
                :disabled="!canCheckout"
                @click="checkout"
              />
            </template>
            <template v-else-if="user.user && user.mustVerifyEmail">
              <p class="summary__lead">{{ t('cart.verifyToCheckout') }}</p>
              <Button :label="t('auth.verifyEmailTitle')" icon="pi pi-envelope" @click="router.push({ name: 'verify-email' })" />
            </template>
            <template v-else-if="user.user">
              <p class="summary__lead">{{ t('cart.noCheckoutPermission') }}</p>
            </template>
            <template v-else>
              <p class="summary__lead">{{ t('cart.accountNeeded') }}</p>
              <Button
                :label="t('cart.createAccount')"
                icon="pi pi-user-plus"
                :disabled="!cart.lines.length"
                @click="router.push({ name: 'register', query: { redirect: '/cart' } })"
              />
              <Button
                :label="t('cart.signInToCheckout')"
                icon="pi pi-sign-in"
                size="small"
                text
                @click="router.push({ name: 'signin', query: { redirect: '/cart' } })"
              />
            </template>
          </div>
        </div>
      </BaseCard>
    </div>
  </main>
</template>

<script lang="ts" setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useConfirm } from 'primevue/useconfirm'
import Button from 'primevue/button'
import InputNumber from 'primevue/inputnumber'
import Message from 'primevue/message'
import Skeleton from 'primevue/skeleton'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import MoneyAmount from '../../components/shared/MoneyAmount.vue'
import PageHeader from '../../components/shared/PageHeader.vue'
import { categoryIcon } from './categories'
import { CART_MAX_QUANTITY, invalidateListStores, useCartStore, usePreferencesStore, useUserStore, type CartViewLine } from '../../stores'
import { useFormatters } from '../../composables/useFormatters'
import { useNotify } from '../../composables/useNotify'

/**
 * The cart: guests and customers alike. Checking out needs a customer account: guests are
 * offered to create one (or sign in) and come back here with the same cart, merged into the
 * account. Checkout turns the cart into a pending order, paid from "My orders".
 */
const { t } = useI18n()
const router = useRouter()
const confirm = useConfirm()
const notify = useNotify()
const fmt = useFormatters()
const cart = useCartStore()
const user = useUserStore()
const prefs = usePreferencesStore()
const checkingOut = ref(false)

const canCheckout = computed(() => cart.lines.length > 0 && !cart.hasUnavailable && cart.busyId === null)

function unavailableReason(line: CartViewLine): string {
  if (!line.product.is_available) return t('cart.offSale')
  return t('cards.lowStock', { count: line.product.stock })
}

async function changeQuantity(line: CartViewLine, value: number | null): Promise<void> {
  if (value === null || value === line.quantity) return
  try {
    await cart.setQuantity(line.product, value)
  } catch (err) {
    notify.error(err)
    void cart.load().catch(() => {})
  }
}

async function remove(line: CartViewLine): Promise<void> {
  try {
    await cart.remove(line.product)
  } catch (err) {
    notify.error(err)
  }
}

function confirmClear(): void {
  confirm.require({
    header: t('common.confirmDeleteTitle'),
    message: t('cart.clearConfirm'),
    icon: 'pi pi-exclamation-triangle',
    rejectProps: { label: t('common.cancel'), text: true },
    acceptProps: { label: t('cart.clear'), severity: 'danger' },
    accept: () => cart.clear().catch((err) => notify.error(err))
  })
}

async function checkout(): Promise<void> {
  checkingOut.value = true
  try {
    const order = await cart.checkout()
    // Order lists cached for the tables are now out of date
    invalidateListStores()
    notify.success(t('cart.placed', { number: order.number }))
    await router.push({ name: 'market.my-orders', query: { placed: order.number } })
  } catch (err) {
    notify.error(err)
    // Stock may have moved: show the cart as it is now
    void cart.load().catch(() => {})
  } finally {
    checkingOut.value = false
  }
}

onMounted(() => void cart.load().catch((err) => notify.error(err)))
// The subtotal is priced in the display currency
watch(() => prefs.currency, () => void cart.load().catch(() => {}))
</script>

<style scoped>
.cart {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 1.25rem;
  align-items: start;
}
.cart__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.75rem;
}
.cart-line {
  display: grid;
  grid-template-columns: 64px minmax(0, 1fr) auto 7rem auto;
  align-items: center;
  gap: 0.9rem;
  padding: 0.65rem;
  border: 1px solid var(--border);
  border-radius: 14px;
  background: var(--surface);
}
.cart-line.is-unavailable {
  border-color: color-mix(in srgb, var(--p-orange-500, #f59e0b) 55%, var(--border));
}
.cart-line__media {
  display: grid;
  place-items: center;
  width: 64px;
  height: 64px;
  border-radius: 12px;
  overflow: hidden;
  color: var(--primary);
  background: linear-gradient(135deg, var(--surface-elevated), var(--primary-soft));
}
.cart-line__media img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
.cart-line__media .pi {
  font-size: 1.5rem;
}
.cart-line__info {
  display: grid;
  gap: 0.2rem;
  min-width: 0;
}
.cart-line__info strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.cart-line__warning {
  color: var(--p-orange-600, #d97706);
}
.cart-line__total {
  font-weight: 700;
  text-align: right;
}
.cart__empty {
  display: grid;
  justify-items: center;
  gap: 0.75rem;
  padding: 2.5rem 1rem;
  color: var(--muted);
}
.cart__empty .pi-shopping-cart {
  font-size: 2.2rem;
  color: var(--primary);
}
.cart__skeleton {
  display: grid;
  gap: 0.75rem;
}
.cart__footer-actions {
  display: flex;
  justify-content: space-between;
  margin-top: 0.75rem;
}
/* BaseCard fills its grid area by default: here each card keeps its own height */
.cart__lines,
.cart__summary {
  height: auto;
}
.cart__summary {
  position: sticky;
  top: 5.5rem;
}
.summary {
  display: grid;
  gap: 1rem;
}
.summary__title {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin: 0;
  font-size: 1.1rem;
}
.summary__title .pi {
  color: var(--primary);
}
.summary__rows {
  display: grid;
  gap: 0.6rem;
  margin: 0;
}
.summary__row {
  display: flex;
  justify-content: space-between;
  align-items: baseline;
  gap: 1rem;
}
.summary__row dt {
  color: var(--muted);
}
.summary__row dd {
  margin: 0;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
}
.summary__row--total {
  padding-top: 0.75rem;
  border-top: 1px dashed var(--border);
}
.summary__row--total dt {
  color: var(--text);
  font-weight: 700;
}
.summary__row--total dd {
  font-size: 1.35rem;
  font-weight: 800;
}
.summary__row--total .summary__no-rates {
  font-size: 0.85rem;
  font-weight: 400;
  color: var(--muted);
}
.summary__note {
  display: flex;
  gap: 0.5rem;
  margin: 0;
  padding: 0.6rem 0.75rem;
  border-radius: 10px;
  background: var(--surface-elevated);
  color: var(--muted);
  font-size: 0.8rem;
  line-height: 1.45;
}
.summary__note .pi {
  margin-top: 0.15rem;
  font-size: 0.8rem;
}
.summary__actions {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.6rem;
  padding-top: 0.25rem;
  text-align: center;
}
.summary__lead {
  margin: 0;
  max-width: 26ch;
  color: var(--muted);
  font-size: 0.9rem;
  line-height: 1.5;
}
@media (max-width: 900px) {
  .cart {
    grid-template-columns: 1fr;
  }
  .cart__summary {
    position: static;
  }
}
.cart__footer-actions :deep(.p-button-label) {
  white-space: nowrap;
}
/* Phones: product on the first row (full name), quantity, total and remove on the second */
@media (max-width: 600px) {
  .cart-line {
    grid-template-columns: 56px auto minmax(0, 1fr) auto;
    grid-template-areas:
      'media info info info'
      'qty qty total remove';
    row-gap: 0.6rem;
  }
  .cart-line__media { grid-area: media; width: 56px; height: 56px; }
  .cart-line__info { grid-area: info; }
  .cart-line__info strong { white-space: normal; }
  .cart-line__qty { grid-area: qty; }
  .cart-line__total { grid-area: total; }
  .cart-line__remove { grid-area: remove; }
  .cart__footer-actions {
    flex-wrap: wrap;
    gap: 0.25rem;
  }
}
</style>
