/** How much of an uploaded document could be read, as the upload answer reports it. */
export interface PartialReadCoverage {
  unit: 'page' | 'slide'
  total: number | null
  unread: number | null
}

export interface PartialReadNotice {
  key: string
  params: Record<string, string | number>
}

/**
 * The message that tells a person their upload was read only in part, before
 * they ask a question about it. The counts are named when the server knows
 * them and something was read; otherwise the message stays general.
 */
export function partialReadNotice(
  filename: string,
  coverage?: PartialReadCoverage | null
): PartialReadNotice {
  const total = coverage?.total ?? null
  const unread = coverage?.unread ?? null

  if (total === null || unread === null || unread < 1 || unread >= total) {
    return { key: 'chatInput.documentPartiallyRead.unknown', params: { filename } }
  }

  return {
    key:
      coverage?.unit === 'slide'
        ? 'chatInput.documentPartiallyRead.slides'
        : 'chatInput.documentPartiallyRead.pages',
    params: { filename, read: total - unread, total },
  }
}
