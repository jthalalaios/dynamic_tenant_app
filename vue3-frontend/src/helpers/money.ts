/**
 * Money helpers. Amounts are integers in minor units (the API's `*_cents` fields): 12.50 EUR is
 * 1250, 1500 JPY is 1500, 1.250 KWD is 1250. How many decimals a currency has comes from the
 * API (`GET /app` → currency.supported) so the UI and the API always agree; until that loads,
 * Intl's own knowledge of the currency is used.
 */

const decimalsByCode = new Map<string, number>()

/** Register the API's currency catalogue (code → minor-unit digits) */
export function setCurrencyDecimals(currencies: { code: string; decimals: number }[]): void {
  decimalsByCode.clear()
  for (const c of currencies) decimalsByCode.set(c.code.toUpperCase(), c.decimals)
}

export function currencyDecimals(currency: string): number {
  const code = currency.toUpperCase()
  const known = decimalsByCode.get(code)
  if (known !== undefined) return known
  try {
    return new Intl.NumberFormat('en', { style: 'currency', currency: code }).resolvedOptions().maximumFractionDigits ?? 2
  } catch {
    return 2
  }
}

/** Minor units → major amount as a number (for inputs), e.g. 1250 EUR → 12.5 */
export function fromMinor(minor: number, currency: string): number {
  return minor / 10 ** currencyDecimals(currency)
}

/**
 * Major amount → integer minor units without float drift ("12.345" EUR → 1235).
 * Shifting the decimal point through the exponent avoids 1.005 * 100 = 100.49999.
 */
export function toMinor(amount: number | null | undefined, currency: string): number {
  if (amount === null || amount === undefined || !Number.isFinite(amount)) return 0
  const decimals = currencyDecimals(currency)
  return Math.round(Number(`${amount}e${decimals}`))
}

/**
 * Format minor units with exactly the currency's decimals, amount first and symbol last in
 * every language: 12.50 €, 1,500 ¥, 1.250 KWD, 215.34 $ (Greek: 12,50 €). A non-breaking
 * space keeps the symbol on the amount's line.
 */
export function formatMoney(minor: number, currency: string, locale: string): string {
  const decimals = currencyDecimals(currency)
  const amount = new Intl.NumberFormat(locale, {
    minimumFractionDigits: decimals,
    maximumFractionDigits: decimals
  }).format(minor / 10 ** decimals)
  return `${amount}\u00a0${currencySymbol(currency)}`
}

/** Localised currency name for pickers ("US Dollar", "Δολάριο ΗΠΑ") */
export function currencyName(currency: string, locale: string): string {
  try {
    return new Intl.DisplayNames([locale], { type: 'currency' }).of(currency) ?? currency
  } catch {
    return currency
  }
}

/**
 * One symbol per currency, the same in every language (Intl alone varies: "US$" / "$",
 * "JP¥" / "¥"). The US dollar is plain "$"; other dollars keep CA$ / A$ and the krones keep
 * their codes (all three are "kr"), so a price is never ambiguous.
 */
const SYMBOL_OVERRIDES: Record<string, string> = {
  USD: '$',
  JPY: '¥',
  TRY: '₺',
  PLN: 'zł',
  CZK: 'Kč',
  RON: 'lei'
}

/** Currency symbol for amounts and compact labels ("€", "$", "£", "¥", "CHF") */
export function currencySymbol(currency: string): string {
  const code = currency.toUpperCase()
  const override = SYMBOL_OVERRIDES[code]
  if (override) return override
  try {
    return (
      new Intl.NumberFormat('en', { style: 'currency', currency: code, currencyDisplay: 'symbol' })
        .formatToParts(0)
        .find((p) => p.type === 'currency')?.value ?? code
    )
  } catch {
    return code
  }
}

/**
 * Convert minor units between currencies with rates quoted against one base
 * (rates[X] = units of X per 1 base). Display only: charges are converted by the API.
 * Returns null when a rate is missing.
 */
export function convertMinor(
  minor: number,
  from: string,
  to: string,
  rates: Record<string, number>,
  base: string
): number | null {
  if (from === to) return minor
  const fromRate = from === base ? 1 : rates[from]
  const toRate = to === base ? 1 : rates[to]
  if (!fromRate || !toRate) return null
  const major = (minor / 10 ** currencyDecimals(from)) * (toRate / fromRate)
  return Math.round(major * 10 ** currencyDecimals(to))
}
