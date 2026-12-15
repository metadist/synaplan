/**
 * The click id of a partner referral link (Dub's `dub_id`), held in memory for
 * this visit only. Nothing is written to the browser here: the website keeps
 * the long-lived cookie, and only after the visitor opted in. The id leaves
 * the address bar at once, so a shared link does not carry someone's referral.
 */
const PARAM = 'dub_id'
const PATTERN = /^[A-Za-z0-9_-]{6,64}$/

let clickId: string | null = null

/** Reads `dub_id` from the address once, before the router starts. */
export function captureReferralClick(
  location: Pick<Location, 'href'> = window.location,
  history: Pick<History, 'replaceState' | 'state'> = window.history
): void {
  const url = new URL(location.href)
  const value = url.searchParams.get(PARAM)
  if (value === null) {
    return
  }
  if (PATTERN.test(value)) {
    clickId = value
  }
  url.searchParams.delete(PARAM)
  history.replaceState(history.state, '', `${url.pathname}${url.search}${url.hash}`)
}

/** The click id of this visit, or undefined so a JSON body leaves the field out. */
export function referralClickId(): string | undefined {
  return clickId ?? undefined
}

/** Adds the click id of this visit to a URL the browser opens, such as an OAuth start. */
export function withReferralClick(url: string): string {
  if (clickId === null) {
    return url
  }
  return `${url}${url.includes('?') ? '&' : '?'}referralClickId=${encodeURIComponent(clickId)}`
}

export function forgetReferralClick(): void {
  clickId = null
}
