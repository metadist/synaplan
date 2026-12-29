/**
 * The currencies a person can pick for the costs of a project, the most
 * used ones first. The server knows every ISO 4217 code
 * (`ProjectCurrencyCode::CODES`); a project whose currency is not in this
 * list keeps it, and the select shows it as one more choice.
 */
export const PROJECT_CURRENCIES = [
  'EUR',
  'USD',
  'GBP',
  'CHF',
  'TRY',
  'AED',
  'AUD',
  'BRL',
  'CAD',
  'CNY',
  'CZK',
  'DKK',
  'HKD',
  'HUF',
  'ILS',
  'INR',
  'JPY',
  'KRW',
  'MXN',
  'NOK',
  'NZD',
  'PLN',
  'RON',
  'SAR',
  'SEK',
  'SGD',
  'THB',
  'UAH',
  'ZAR',
] as const

export interface CurrencyOption {
  code: string
  /** The code and, where the browser knows it, the name in the person's language. */
  label: string
}

/** The choices of the select: the list above, and the project's own currency when it is another one. */
export function currencyOptions(
  current: string | null | undefined,
  locale: string
): CurrencyOption[] {
  const codes: string[] = [...PROJECT_CURRENCIES]
  if (current && !codes.includes(current)) codes.push(current)
  return codes.map((code) => {
    const name = currencyName(code, locale)
    return { code, label: name ? `${code} – ${name}` : code }
  })
}

function currencyName(code: string, locale: string): string {
  try {
    const name = new Intl.DisplayNames([locale], { type: 'currency' }).of(code)
    return name && name !== code ? name : ''
  } catch {
    // Not a code or a language this browser knows: the code alone is still right.
    return ''
  }
}
