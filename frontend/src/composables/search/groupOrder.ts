import { normalizeTerm } from './localIndex'
import type { SearchKind, SearchResult } from './types'

/** Fixed order of the result groups; an exact match may lead (see below). */
export const GROUP_ORDER: SearchKind[] = [
  'command',
  'page',
  'setting',
  'chat',
  'file',
  'memory',
  'widget',
  'assistant',
  'task',
  'ask',
]

const words = (text: string) =>
  normalizeTerm(text)
    .split(/[^\p{L}\p{N}]+/u)
    .filter(Boolean)

/** The query names this result: its title, or a setting key typed out or as words. */
export function isExactMatch(result: SearchResult, text: string): boolean {
  const typed = words(text).join(' ')
  if (typed === '') return false
  if (words(result.title).join(' ') === typed) return true
  const key = result.setting?.key
  return key !== undefined && words(key.replace(/_/g, ' ')).join(' ') === typed
}

/**
 * Stable re-order that lifts recently opened items to the top of their
 * group, most recent first; everything else keeps its ranked order. An
 * exact match of the query stays above them all.
 */
export function boostRecent(items: SearchResult[], recentIds: string[], text = ''): SearchResult[] {
  const rank = new Map(recentIds.map((id, index) => [id, index]))
  const exact = (item: SearchResult) => (isExactMatch(item, text) ? 0 : 1)
  return items
    .map((item, index) => ({ item, index, recent: rank.get(item.id) ?? Number.MAX_SAFE_INTEGER }))
    .sort((a, b) => exact(a.item) - exact(b.item) || a.recent - b.recent || a.index - b.index)
    .map((entry) => entry.item)
}

/**
 * Group order for a query. Groups keep the fixed order, except that groups
 * whose top hit is an exact match move to the front, so typing
 * FEATURE_IAM_GROUPS_ENABLED shows that setting above loosely related
 * commands and pages. Pass groups already sorted by `boostRecent`, or use
 * `rankGroups`.
 */
export function orderKinds(byKind: Map<SearchKind, SearchResult[]>, text: string): SearchKind[] {
  const present = GROUP_ORDER.filter((kind) => byKind.has(kind))
  const exact = present.filter((kind) => {
    const top = byKind.get(kind)?.[0]
    return kind !== 'ask' && top !== undefined && isExactMatch(top, text)
  })
  return [...exact, ...present.filter((kind) => !exact.includes(kind))]
}

/**
 * Sorts every group (exact match first, then recents), and only then orders
 * the groups by their top hit. An exact match the ranking put second still
 * leads its group, so it lifts the group as well.
 */
export function rankGroups(
  byKind: Map<SearchKind, SearchResult[]>,
  recentIds: string[],
  text: string
): Array<{ kind: SearchKind; items: SearchResult[] }> {
  const sorted = new Map<SearchKind, SearchResult[]>()
  for (const [kind, items] of byKind) sorted.set(kind, boostRecent(items, recentIds, text))
  return orderKinds(sorted, text).map((kind) => ({ kind, items: sorted.get(kind) ?? [] }))
}
