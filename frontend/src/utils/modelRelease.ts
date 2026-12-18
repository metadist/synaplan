const RELEASE_MONTH = /^(\d{4})-(0[1-9]|1[0-2])$/

/** "2026-09" as a short month and year in the reader's language, e.g. "Sep 2026". */
export function formatReleaseMonth(released: string | null | undefined, locale: string): string {
  const match = RELEASE_MONTH.exec(released ?? '')
  if (!match) return ''
  const date = new Date(Date.UTC(Number(match[1]), Number(match[2]) - 1, 1))
  return new Intl.DateTimeFormat(locale, {
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
  }).format(date)
}

/** A label with the release month after a middle dot: "Anthropic · Sep 2026". */
export function withReleaseMonth(
  label: string,
  released: string | null | undefined,
  locale: string
): string {
  const month = formatReleaseMonth(released, locale)
  return month ? `${label} · ${month}` : label
}
