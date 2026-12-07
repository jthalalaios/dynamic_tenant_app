import { storeToRefs } from 'pinia'
import { usePreferencesStore } from '../stores/preferences'
import { useCurrencyStore } from '../stores/currency'
import { formatDate, formatDateTime, formatTime } from '../helpers/timezone'
import { formatMoney } from '../helpers/money'

/** Locale-, timezone- and currency-aware formatters bound to the user's preferences */
export function useFormatters() {
  const prefs = usePreferencesStore()
  const currencies = useCurrencyStore()
  const { formatOptions, intl } = storeToRefs(prefs)

  const money = (minor: number, currency: string) => formatMoney(minor, currency, intl.value)

  /**
   * The amount in the viewer's display currency ("≈ $54.11"), or null when it already is
   * in that currency or no rates are available. Informational only.
   */
  const approx = (minor: number, currency: string): string | null => {
    const target = prefs.currency
    if (!target || target === currency) return null
    const converted = currencies.convert(minor, currency, target)
    return converted === null ? null : `≈ ${formatMoney(converted, target, intl.value)}`
  }

  return {
    dateTime: (value: string | null | undefined) => formatDateTime(value, formatOptions.value),
    date: (value: string | null | undefined) => formatDate(value, formatOptions.value),
    time: (value: string | null | undefined) => formatTime(value, formatOptions.value),
    money,
    approx,
    number: (value: number) => new Intl.NumberFormat(intl.value).format(value)
  }
}
