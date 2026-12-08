import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { detectLocale, intlLocale, isSupportedLocale, loadLocale, type LocaleCode } from '../helpers/language'
import { detectTimezone, isValidTimezone } from '../helpers/timezone'
import { storage } from '../helpers/storage'
import { invalidateListStores } from './lists/defineListStore'

const TZ_KEY = 'timezone'
const CURRENCY_KEY = 'currency'
/** Display currency until the user (or the API) picks one; the API's base currency */
const DEFAULT_CURRENCY = 'EUR'
const CURRENCY_PATTERN = /^[A-Z]{3}$/

/**
 * Locale + timezone the UI renders with and sends to the API on every request, and the
 * currency amounts are displayed in (approximate conversions next to the real amount).
 * Persisted locally for guests; for signed-in users the server-side preference wins.
 */
export const usePreferencesStore = defineStore('preferences', () => {
  const storedTz = storage.get(TZ_KEY)

  const locale = ref<LocaleCode>(detectLocale())
  const timezone = ref<string>(isValidTimezone(storedTz) ? storedTz : detectTimezone())
  const storedCurrency = storage.get(CURRENCY_KEY)
  const currency = ref<string>(storedCurrency && CURRENCY_PATTERN.test(storedCurrency) ? storedCurrency : DEFAULT_CURRENCY)

  /** BCP-47 tag for Intl formatters */
  const intl = computed(() => intlLocale(locale.value))
  /** Ready-made options for helpers/timezone formatters */
  const formatOptions = computed(() => ({ timezone: timezone.value, locale: intl.value }))

  async function setLocale(code: LocaleCode): Promise<void> {
    await loadLocale(code)
    locale.value = code
  }

  function setTimezone(tz: string): void {
    if (!isValidTimezone(tz)) return
    // The API renders wall times in this zone: cached tables must be refetched
    if (tz !== timezone.value) invalidateListStores()
    timezone.value = tz
    storage.set(TZ_KEY, tz)
  }

  function setCurrency(code: string): void {
    const upper = code.toUpperCase()
    if (!CURRENCY_PATTERN.test(upper)) return
    currency.value = upper
    storage.set(CURRENCY_KEY, upper)
  }

  /** Adopt the preferences the API resolved for the session */
  async function applyServer(prefs: { timezone: string; locale: string; currency?: string }): Promise<void> {
    setTimezone(prefs.timezone)
    if (prefs.currency) setCurrency(prefs.currency)
    if (isSupportedLocale(prefs.locale) && prefs.locale !== locale.value) {
      await setLocale(prefs.locale)
    }
  }

  return { locale, timezone, currency, intl, formatOptions, setLocale, setTimezone, setCurrency, applyServer }
})
