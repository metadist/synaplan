import { beforeEach, describe, expect, it, vi } from 'vitest'

const { mockConfig } = vi.hoisted(() => ({
  mockConfig: vi.fn((): { features?: Record<string, unknown> } => ({ features: {} })),
}))

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: mockConfig,
}))

import { isMailFilesEnabled, withMailEndings } from '@/composables/useMailFilesFeature'

const BASE = '.pdf,.docx,.txt'

describe('G25 mails as files in the file pickers', () => {
  beforeEach(() => {
    mockConfig.mockReset()
  })

  it('leaves the accept list unchanged while the flag is off', () => {
    mockConfig.mockReturnValue({ features: { mailFilesEnabled: false } })

    expect(isMailFilesEnabled()).toBe(false)
    expect(withMailEndings(BASE)).toBe(BASE)
  })

  it('leaves it unchanged when the server does not report the flag', () => {
    mockConfig.mockReturnValue({})

    expect(withMailEndings(BASE)).toBe(BASE)
  })

  it('adds exactly .eml and .msg while the flag is on', () => {
    mockConfig.mockReturnValue({ features: { mailFilesEnabled: true } })

    expect(withMailEndings(BASE)).toBe(`${BASE},.eml,.msg`)
  })
})
