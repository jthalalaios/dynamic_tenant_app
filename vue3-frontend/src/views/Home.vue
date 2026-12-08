<script lang="ts" setup>
import { ref, computed, watch } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useToast } from 'primevue/usetoast'
import Button from 'primevue/button'
import Carousel from 'primevue/carousel'
import Skeleton from 'primevue/skeleton'
import BaseCard from '../components/shared/cards/BaseCard.vue'
import StatCard from '../components/shared/cards/StatCard.vue'
import FeatureCard from '../components/shared/cards/FeatureCard.vue'
import VisitorCard from '../themes/doctor/VisitorCard.vue'
import ProductCard from '../themes/marketplace/ProductCard.vue'
import { useClinicHome } from '../themes/doctor/useClinicHome'
import { getDomainForTheme } from '../config/appDomains'
import { catalogApi } from '../api'
import { useAccessStore, useAuthStore, useCartStore, useThemeStore, useUserStore } from '../stores'
import { useAddToCart } from '../composables/useAddToCart'
import { workspaceLinkFor } from '../config/navigation'
import type { Visitor } from '../types/app'
import type { CatalogProduct } from '../types/models'

const router = useRouter()
const auth = useAuthStore()
const user = useUserStore()
const access = useAccessStore()
const themeStore = useThemeStore()
const toast = useToast()
const { t } = useI18n()

const domain = computed(() => getDomainForTheme(themeStore.currentThemeName))
const isDoctor = computed(() => domain.value.id === 'doctor')

const content = computed(() => {
  const key = domain.value.id
  return {
    experience: t(`home.${key}.experience`),
    heroTitle: t(`home.${key}.heroTitle`),
    heroSubtitle: t(`home.${key}.heroSubtitle`),
    ctaLabel: t(`home.${key}.ctaLabel`),
    carouselTitle: t(`home.${key}.carouselTitle`),
    metrics: domain.value.metrics.map((m) => ({
      ...m,
      label: t(`home.${key}.metrics.${m.key}.title`),
      value: t(`home.${key}.metrics.${m.key}.value`),
      caption: t(`home.${key}.metrics.${m.key}.caption`)
    })),
    features: domain.value.features.map((f) => ({
      ...f,
      title: t(`home.${key}.features.${f.key}.title`),
      body: t(`home.${key}.features.${f.key}.body`)
    }))
  }
})

/**
 * Shop: the real catalogue, open to everyone. Guests fill a cart in this browser; checking it out
 * is what needs an account (the cart then moves to it). Clinic accounts get no shop.
 */
const HOME_PRODUCTS = 8
const cart = useCartStore()
const { add: addToCart } = useAddToCart()
const products = ref<CatalogProduct[]>([])
const productsLoaded = ref(false)

async function loadProducts(): Promise<void> {
  try {
    products.value = (await catalogApi.list({ in_stock: 1, per_page: HOME_PRODUCTS })).data
  } catch {
    products.value = []
  } finally {
    productsLoaded.value = true
  }
}

// Also when a guest previews the shop theme from the clinic's
watch(isDoctor, (doctor) => {
  if (!doctor && !productsLoaded.value) void loadProducts()
}, { immediate: true })

// One card beside the hero text on desktop; two once the hero stacks full-width; one on phones
const carouselResponsive = [
  { breakpoint: '1024px', numVisible: 2, numScroll: 1 },
  { breakpoint: '640px', numVisible: 1, numScroll: 1 }
]

const signedIn = computed(() => auth.isAuthenticated)

/**
 * Clinic: real data, by role, never samples. Doctors and administrators get today's check-in
 * queue and numbers; any other signed-in clinic account only their own upcoming visits; guests
 * nothing (no queue, no numbers): patients' visits are never shown to anyone else.
 */
const clinic = useClinicHome(isDoctor)
const showAside = computed(() =>
  isDoctor.value ? clinic.mode.value !== 'none' : cart.mode !== 'none' && (!productsLoaded.value || products.value.length > 0)
)
const asideTitle = computed(() => (clinic.mode.value === 'mine' ? t('home.doctor.myVisitsTitle') : content.value.carouselTitle))

/** "At a glance": the shop's showcase numbers, or the clinic's live ones for doctors only */
interface GlanceCard {
  key: string
  label: string
  value: string | number
  caption: string
  icon: string
  trend?: string
  trendDirection?: 'up' | 'down'
}

const glance = computed<GlanceCard[]>(() => {
  if (!isDoctor.value) return content.value.metrics
  const s = clinic.stats.value
  if (clinic.mode.value !== 'queue' || !s) return []
  return [
    { key: 'waiting', label: t('doctor.dashboard.stats.waiting'), value: s.waiting, caption: t('doctor.dashboard.stats.waitingCaption'), icon: 'pi pi-hourglass' },
    { key: 'checkedIn', label: t('doctor.dashboard.stats.checkedIn'), value: s.checked_in, caption: t('doctor.dashboard.stats.checkedInCaption'), icon: 'pi pi-check-circle' },
    { key: 'patients', label: t('nav.patients'), value: s.patients, caption: t('home.doctor.patientsCaption'), icon: 'pi pi-heart' }
  ]
})

function showDetails(visitor: Visitor) {
  toast.add({ severity: 'info', summary: visitor.name, detail: `${visitor.time} • ${t(`doctor.reasons.${visitor.reason}`)}`, life: 3000 })
}

/**
 * The hero's main button. Guests: the theme's dashboard (the guard asks them to sign in first).
 * Signed in: the first page their roles open, named after it, so a chat-only member is offered
 * "Open Chat" instead of a dashboard that would answer "Forbidden"
 */
const cta = computed(() => {
  const link = signedIn.value && user.tenantType && !user.mustVerifyEmail ? workspaceLinkFor(user.tenantType, access.can) : null
  return link
    ? { label: t('home.openPage', { page: t(link.label) }), icon: link.icon, to: link.to }
    : { label: content.value.ctaLabel, icon: domain.value.ctaIcon, to: domain.value.dashboardRoute }
})

function goDashboard() {
  void router.push(cta.value.to)
}
</script>

<template>
  <main class="page home">
    <BaseCard class="hero fade-in" padding="lg" accent>
      <div class="hero__inner">
        <div class="hero__left">
          <p class="eyebrow">{{ content.experience }}</p>
          <h1 class="hero__title">{{ content.heroTitle }}</h1>
          <p class="hero__sub">{{ content.heroSubtitle }}</p>
          <div class="hero__cta">
            <Button :label="cta.label" :icon="cta.icon" size="large" @click="goDashboard" />
          </div>
        </div>
        <div v-if="showAside" class="hero__right">
          <p class="hero__carousel-title">{{ isDoctor ? asideTitle : content.carouselTitle }}</p>
          <template v-if="isDoctor">
            <Skeleton v-if="!clinic.loaded.value" height="12rem" borderRadius="18px" class="hero__placeholder" />
            <BaseCard v-else-if="!clinic.visitors.value.length" padding="lg" class="hero__placeholder">
              <p class="muted">{{ clinic.mode.value === 'mine' ? t('doctor.myVisits.emptyUpcoming') : t('doctor.dashboard.emptyQueue') }}</p>
            </BaseCard>
            <Carousel
              v-else
              :key="clinic.mode.value"
              :value="clinic.visitors.value"
              :numVisible="1"
              :numScroll="1"
              :responsiveOptions="carouselResponsive"
              class="hero__carousel"
            >
              <template #item="{ data }">
                <div class="hero__slide">
                  <VisitorCard
                    :visitor="data"
                    :canCheckIn="data.canCheckIn"
                    :canUndo="data.canUndo"
                    :checkInDisabled="!data.isMine && !clinic.presence.online"
                    :checkInHint="t('presence.offlineBanner')"
                    :loading="clinic.busyId.value === data.id"
                    @check-in="clinic.checkIn"
                    @undo-check-in="clinic.undoCheckIn"
                    @details="showDetails"
                  />
                </div>
              </template>
            </Carousel>
          </template>
          <template v-else>
            <Skeleton v-if="!productsLoaded" height="18rem" borderRadius="18px" class="hero__placeholder" />
            <Carousel
              v-else
              :key="'products'"
              :value="products"
              :numVisible="1"
              :numScroll="1"
              :responsiveOptions="carouselResponsive"
              class="hero__carousel"
            >
              <template #item="{ data }">
                <div class="hero__slide">
                  <ProductCard :product="data" :inCart="cart.quantityOf(data.id)" :loading="cart.busyId === data.id" @add="addToCart" />
                </div>
              </template>
            </Carousel>
            <RouterLink to="/shop" class="hero__more">{{ t('shop.browseAll') }} <i class="pi pi-arrow-right" aria-hidden="true"></i></RouterLink>
          </template>
        </div>
      </div>
    </BaseCard>

    <section v-if="glance.length" class="fade-up">
      <div class="section-head">
        <h2>{{ t('home.sections.glance') }}</h2>
      </div>
      <div class="card-grid card-grid--stats">
        <StatCard
          v-for="metric in glance"
          :key="metric.key"
          :label="metric.label"
          :value="metric.value"
          :caption="metric.caption"
          :icon="metric.icon"
          :trend="metric.trend"
          :trendDirection="metric.trendDirection"
        />
      </div>
    </section>

    <section class="fade-up">
      <div class="section-head">
        <h2>{{ t('home.sections.features') }}</h2>
      </div>
      <div class="card-grid card-grid--stats">
        <FeatureCard
          v-for="feature in content.features"
          :key="feature.key"
          :title="feature.title"
          :body="feature.body"
          :icon="feature.icon"
        />
      </div>
    </section>
  </main>
</template>

<style scoped>
.hero {
  background: var(--hero-glow, none), linear-gradient(135deg, var(--surface) 0%, var(--surface-elevated) 100%);
}
.hero__inner {
  display: flex;
  gap: 2rem;
  align-items: center;
}
.hero__left,
.hero__right {
  flex: 1;
  min-width: 0;
}
.hero__left .eyebrow {
  margin-bottom: 0.5rem;
}
.hero__title {
  font-size: clamp(1.7rem, 3vw, 2.5rem);
  line-height: 1.15;
  letter-spacing: -0.02em;
  margin: 0 0 0.75rem;
}
.hero__sub {
  color: var(--muted);
  line-height: 1.65;
}
.hero__cta {
  margin-top: 1.4rem;
}
.hero__placeholder {
  margin: 0.5rem 0.4rem 0.9rem;
}
.hero__more {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  margin: 0.25rem 0 0 0.5rem;
  color: var(--primary);
  font-weight: 600;
  text-decoration: none;
}
.hero__more:hover {
  text-decoration: underline;
}
.hero__carousel-title {
  color: var(--muted);
  font-size: 0.8rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.12em;
  margin: 0 0 0.5rem 0.5rem;
}
/* Let carousel items shrink to their slot instead of overflowing it */
.hero__carousel :deep(.p-carousel-item) {
  min-width: 0;
}
/* Room for the card hover lift/shadow inside the carousel viewport */
.hero__slide {
  height: 100%;
  padding: 0.5rem 0.4rem 0.9rem;
}

/* Animations */
.fade-in { animation: fadeIn .6s ease both }
.fade-up { animation: slideUp .6s ease both }
@keyframes fadeIn { from{opacity:0} to{opacity:1} }
@keyframes slideUp { from{opacity:0; transform:translateY(8px)} to{opacity:1; transform:none} }

/* Responsive adjustments */
@media (max-width: 1024px) {
  .hero__inner { flex-direction: column; align-items: stretch; }
}
</style>
