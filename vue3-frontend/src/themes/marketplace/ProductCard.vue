<template>
  <BaseCard class="product-card" padding="none" interactive>
    <div class="product-card__media">
      <img
        v-if="product.image"
        class="product-card__image"
        :src="product.image.urls.card ?? product.image.urls.thumb"
        :alt="product.name"
        loading="lazy"
        decoding="async"
      />
      <i v-else :class="categoryIcon(product.category)" aria-hidden="true"></i>
      <Tag class="product-card__stock" :value="stockLabel" :severity="stockSeverity" rounded />
    </div>

    <div class="product-card__content">
      <span v-if="product.category" class="product-card__category">{{ categoryLabel }}</span>
      <h3 class="product-card__name">{{ product.name }}</h3>
      <p v-if="product.description" class="product-card__description">{{ product.description }}</p>
    </div>

    <template #footer>
      <MoneyAmount class="product-card__price" :cents="product.price_cents" :currency="product.currency" />
      <Button
        class="product-card__add"
        :label="inCart ? t('cart.addOneMore', { count: inCart }) : t('cards.addToCart')"
        icon="pi pi-cart-plus"
        size="small"
        :loading="loading"
        :disabled="!product.is_available || inCart >= product.stock"
        @click="emit('add', product)"
      />
    </template>
  </BaseCard>
</template>

<script lang="ts" setup>
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from 'primevue/button'
import Tag from 'primevue/tag'
import BaseCard from '../../components/shared/cards/BaseCard.vue'
import MoneyAmount from '../../components/shared/MoneyAmount.vue'
import { categoryIcon } from './categories'
import type { CatalogProduct } from '../../types/models'

const LOW_STOCK_THRESHOLD = 10

const props = withDefaults(defineProps<{
  product: CatalogProduct
  /** Units already in the cart (the button says so, and stops at the stock) */
  inCart?: number
  loading?: boolean
}>(), { inCart: 0, loading: false })
const emit = defineEmits<{ add: [product: CatalogProduct] }>()

const { t, te } = useI18n()

const categoryLabel = computed(() => {
  const key = `marketplace.categories.${props.product.category}`
  return te(key) ? t(key) : props.product.category
})

const stockLabel = computed(() => {
  if (!props.product.is_available) return t('cards.soldOut')
  if (props.product.stock < LOW_STOCK_THRESHOLD) return t('cards.lowStock', { count: props.product.stock })
  return t('cards.inStock')
})

const stockSeverity = computed(() => {
  if (!props.product.is_available) return 'danger'
  if (props.product.stock < LOW_STOCK_THRESHOLD) return 'warn'
  return 'success'
})
</script>

<style scoped>
.product-card {
  height: 100%;
}
.product-card__media {
  position: relative;
  display: grid;
  place-items: center;
  height: 140px;
  overflow: hidden;
  color: var(--primary);
  background:
    radial-gradient(circle at 75% 20%, var(--accent-soft), transparent 55%),
    linear-gradient(135deg, var(--surface-elevated), var(--primary-soft));
}
.product-card__image {
  width: 100%;
  height: 100%;
  object-fit: cover;
}
/* primeicons sets its own font-size on .pi, so size the icon directly */
.product-card__media > .pi {
  font-size: 2.75rem;
  filter: drop-shadow(0 6px 12px color-mix(in srgb, var(--primary) 25%, transparent));
}
.product-card__stock {
  position: absolute;
  top: 0.75rem;
  right: 0.75rem;
}
.product-card__content {
  padding: 1rem 1.1rem;
}
.product-card__category {
  color: var(--muted);
  font-size: 0.75rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.1em;
}
.product-card__name {
  font-size: 1.05rem;
  margin: 0.25rem 0 0.4rem;
}
.product-card__description {
  margin: 0;
  color: var(--muted);
  font-size: 0.88rem;
  line-height: 1.45;
  display: -webkit-box;
  -webkit-line-clamp: 2;
  line-clamp: 2;
  -webkit-box-orient: vertical;
  overflow: hidden;
}
.product-card__price {
  font-size: 1.15rem;
  font-weight: 800;
}
.product-card__add {
  margin-left: auto;
}
</style>
