import { http } from '../http'
import type { Resource } from '../../types/api'
import type { Payment } from '../../types/models'

export interface CurrencyInfo {
  code: string
  /** Minor-unit digits: amounts are integers, 1250 EUR = 12.50 */
  decimals: number
}

export interface ExchangeRatesResponse {
  base: string
  /** Units of each currency per 1 base unit, as decimal strings */
  rates: Record<string, string>
  as_of: string | null
  fetched_at: string | null
  /** No rates, or older than the API accepts for conversions */
  stale: boolean
}

export const paymentsApi = {
  /** Poll after returning from the provider's checkout until the webhook settled it */
  show: (id: string) => http.get<Resource<Payment>>(`/payments/${encodeURIComponent(id)}`).then((r) => r.data)
}

export const exchangeRatesApi = {
  latest: () => http.get<ExchangeRatesResponse>('/exchange-rates')
}
