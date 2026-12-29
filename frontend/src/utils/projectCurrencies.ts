/**
 * The currencies a person can pick for the costs of a project: every ISO
 * 4217 code the server takes (`ProjectCurrencyCode::CODES`), the most used
 * ones first. `tests/project-currency-codes.test.mjs` holds the two lists
 * here against the server's, so a currency a project got from a cost can
 * always be picked again.
 */
// prettier-ignore
export const PROJECT_CURRENCIES = [
  'EUR', 'USD', 'GBP', 'CHF', 'TRY', 'AED', 'AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK',
  'HKD', 'HUF', 'ILS', 'INR', 'JPY', 'KRW', 'MXN', 'NOK', 'NZD', 'PLN', 'RON', 'SAR',
  'SEK', 'SGD', 'THB', 'UAH', 'ZAR',
] as const

/** Every other code the server takes, by code. */
// prettier-ignore
export const OTHER_CURRENCIES = [
  'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN',
  'BHD', 'BIF', 'BMD', 'BND', 'BOB', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CDF', 'CLP',
  'COP', 'CRC', 'CUP', 'CVE', 'DJF', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'FJD', 'FKP',
  'GEL', 'GHS', 'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HNL', 'HTG', 'IDR', 'IQD', 'IRR',
  'ISK', 'JMD', 'JOD', 'KES', 'KGS', 'KHR', 'KMF', 'KPW', 'KWD', 'KYD', 'KZT', 'LAK',
  'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP',
  'MRU', 'MUR', 'MVR', 'MWK', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NPR', 'OMR', 'PAB',
  'PEN', 'PGK', 'PHP', 'PKR', 'PYG', 'QAR', 'RSD', 'RUB', 'RWF', 'SBD', 'SCR', 'SDG',
  'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SYP', 'SZL', 'TJS', 'TMT', 'TND', 'TOP',
  'TTD', 'TWD', 'TZS', 'UGX', 'UYU', 'UZS', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD',
  'XCG', 'XOF', 'XPF', 'YER', 'ZMW', 'ZWG',
] as const

export interface CurrencyOption {
  code: string
  /** The code and, where the browser knows it, the name in the person's language. */
  label: string
}

export interface CurrencyOptions {
  common: CurrencyOption[]
  others: CurrencyOption[]
}

/**
 * The choices of the select, in its two groups. A currency of the project
 * that neither list knows (a server newer than this app) is one more choice.
 */
export function currencyOptions(
  current: string | null | undefined,
  locale: string
): CurrencyOptions {
  const others: string[] = [...OTHER_CURRENCIES]
  if (current && !others.includes(current) && !PROJECT_CURRENCIES.some((code) => code === current))
    others.push(current)
  const option = (code: string): CurrencyOption => {
    const name = currencyName(code, locale)
    return { code, label: name ? `${code} – ${name}` : code }
  }
  return { common: PROJECT_CURRENCIES.map(option), others: others.map(option) }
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
