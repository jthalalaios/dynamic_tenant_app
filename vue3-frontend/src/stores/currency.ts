import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { exchangeRatesApi, type CurrencyInfo } from '../api'
import { convertMinor, setCurrencyDecimals } from '../helpers/money'

/** Matches the API's config/currency.php; replaced by GET /app as soon as it answers */
const FALLBACK_CURRENCIES: CurrencyInfo[] = [
  { code: 'EUR', decimals: 2 },
  { code: 'USD', decimals: 2 },
  { code: 'GBP', decimals: 2 },
  { code: 'CHF', decimals: 2 },
  { code: 'CAD', decimals: 2 },
  { code: 'AUD', decimals: 2 },
  { code: 'SEK', decimals: 2 },
  { code: 'NOK', decimals: 2 },
  { code: 'DKK', decimals: 2 },
  { code: 'PLN', decimals: 2 },
  { code: 'CZK', decimals: 2 },
  { code: 'RON', decimals: 2 },
  { code: 'TRY', decimals: 2 },
  { code: 'JPY', decimals: 0 },
  { code: 'KRW', decimals: 0 },
  { code: 'KWD', decimals: 3 },
  { code: 'BHD', decimals: 3 }
]

const RATES_REFRESH_MS = 60 * 60 * 1000

/**
 * Supported currencies (with their decimals) and the latest exchange rates against the
 * base currency, for showing approximate amounts in the viewer's currency.
 */
export const useCurrencyStore = defineStore('currency', () => {
  const base = ref('EUR')
  const currencies = ref<CurrencyInfo[]>(FALLBACK_CURRENCIES)
  const rates = ref<Record<string, number>>({})
  const ratesAsOf = ref<string | null>(null)
  const stale = ref(true)
  let refreshTimer: ReturnType<typeof setInterval> | undefined

  setCurrencyDecimals(FALLBACK_CURRENCIES)

  const codes = computed(() => currencies.value.map((c) => c.code))
  // The API serves the last known rates when fetching fails; `stale` only says they are old
  const hasRates = computed(() => Object.keys(rates.value).length > 0)

  function isSupported(code: string | null | undefined): code is string {
    return !!code && codes.value.includes(code.toUpperCase())
  }

  /** Adopt the API's catalogue (GET /app) */
  function setCatalogue(config: { base: string; supported: CurrencyInfo[] }): void {
    if (!config?.supported?.length) return
    base.value = config.base
    currencies.value = config.supported
    setCurrencyDecimals(config.supported)
  }

  async function loadRates(): Promise<void> {
    try {
      const response = await exchangeRatesApi.latest()
      base.value = response.base
      rates.value = Object.fromEntries(Object.entries(response.rates).map(([code, rate]) => [code, Number(rate)]))
      ratesAsOf.value = response.as_of
      stale.value = response.stale
    } catch {
      // Conversions are informational: without rates amounts show in their own currency only
    }
  }

  /** Load once, then refresh hourly like the API does */
  function startAutoRefresh(): void {
    void loadRates()
    refreshTimer ??= setInterval(() => void loadRates(), RATES_REFRESH_MS)
  }

  function convert(minor: number, from: string, to: string): number | null {
    if (from === to) return minor
    if (!hasRates.value) return null
    return convertMinor(minor, from, to, rates.value, base.value)
  }

  return { base, currencies, codes, rates, ratesAsOf, stale, hasRates, isSupported, setCatalogue, loadRates, startAutoRefresh, convert }
})
