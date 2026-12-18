/**
 * The newest Synaplan release, as a person finds it on GitHub: the published
 * releases of metadist/synaplan, read from GitHub's own API without a key.
 * GitHub allows 60 such calls an hour from one address; a check makes one.
 */
import { LiveStop } from './results'

const RELEASES_URL = 'https://api.github.com/repos/metadist/synaplan/releases?per_page=10'
/** GitHub that accepts the connection but says nothing counts as down. */
const ANSWER_WITHIN_MS = 15_000
/**
 * For this long after a release, a web search may still find only the page
 * of the release before it.
 */
export const SEARCH_INDEX_LAG_MS = 48 * 60 * 60 * 1000

const PLAIN_VERSION = /^\d+\.\d+\.\d+$/

export interface Release {
  /** `6.3.0`, without the tag's `v`. */
  version: string
  publishedAt: Date
}

function parts(version: string): number[] {
  return version.split('.').map(Number)
}

/** Below zero when `left` is the higher version. */
function newerFirst(left: Release, right: Release): number {
  const [a, b] = [parts(left.version), parts(right.version)]
  return b[0] - a[0] || b[1] - a[1] || b[2] - a[2]
}

/**
 * The published releases of an API answer, the highest version first, as
 * the installation picks its own version from the tags. Drafts, pre-releases
 * and tags that are no plain version are left out.
 */
export function publishedReleases(list: unknown): Release[] {
  if (!Array.isArray(list)) return []
  const found: Release[] = []
  for (const entry of list as Record<string, unknown>[]) {
    if (entry?.draft === true || entry?.prerelease === true) continue
    const version = typeof entry?.tag_name === 'string' ? entry.tag_name.replace(/^v/, '') : ''
    const publishedAt = new Date(typeof entry?.published_at === 'string' ? entry.published_at : '')
    if (!PLAIN_VERSION.test(version) || Number.isNaN(publishedAt.getTime())) continue
    found.push({ version, publishedAt })
  }
  return found.sort(newerFirst)
}

/** The highest release published by then, or null. */
function newestAt(found: Release[], at: number): Release | null {
  return found.find((release) => release.publishedAt.getTime() <= at) ?? null
}

/**
 * Every version a right answer may name: the newest release; every release
 * that was the newest at some time in the last two days, which search
 * engines may still show; and the version the installation reports when it
 * is not older than the newest release (a tag of `main` without a published
 * release yet). An installation that lags behind does not make an older
 * release right.
 */
export function acceptedVersions(found: Release[], reported: string | null, now: Date): string[] {
  const sorted = [...found].sort(newerFirst)
  const since = now.getTime() - SEARCH_INDEX_LAG_MS
  const accepted = new Set<string>()
  for (const at of [now.getTime(), since, ...sorted.map((r) => r.publishedAt.getTime())]) {
    if (at < since || at > now.getTime()) continue
    const newest = newestAt(sorted, at)
    if (newest) accepted.add(newest.version)
  }
  const newest = sorted[0]
  if (
    reported &&
    PLAIN_VERSION.test(reported) &&
    newest &&
    newerFirst({ version: reported, publishedAt: now }, newest) <= 0
  ) {
    accepted.add(reported)
  }
  return [...accepted]
}

/**
 * True when the text names one of the versions whole: `6.3.0`, `v6.3.0` or
 * `V6.3.0`, also at the end of a sentence, but not `16.3.0`, `6.3.01` or
 * `6.3`.
 */
export function namesVersion(text: string, versions: string[]): boolean {
  const named = [...text.matchAll(/(?<![\w.])v?(\d+\.\d+\.\d+)(?!\d|\.\d)/gi)]
  return named.some((match) => versions.includes(match[1]))
}

/**
 * The published releases, the highest version first. GitHub down, refusing
 * or listing none blocks the check: there is nothing to compare the answer
 * with, and a check that compares nothing must not pass.
 */
export async function releases(): Promise<Release[]> {
  let response: Response
  try {
    response = await fetch(RELEASES_URL, {
      headers: { Accept: 'application/vnd.github+json', 'User-Agent': 'qa-live-suite' },
      signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
    })
  } catch {
    throw new LiveStop('blocked', 'target_down', 'GitHub does not answer')
  }
  if (!response.ok) {
    throw new LiveStop('blocked', 'target_down', `GitHub releases answered ${response.status}`)
  }
  const found = publishedReleases(await response.json())
  if (found.length === 0) {
    throw new LiveStop('blocked', 'target_down', 'GitHub lists no published release')
  }
  return found
}
