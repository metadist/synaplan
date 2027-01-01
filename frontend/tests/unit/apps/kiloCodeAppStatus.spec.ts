import { beforeEach, describe, expect, it, vi } from 'vitest'
import { loadConnectedAppIds } from '@/apps/status'
import { findApp } from '@/apps/catalog'

const { listApiKeys } = vi.hoisted(() => ({ listApiKeys: vi.fn() }))

vi.mock('@/services/api/apiKeysApi', () => ({ listApiKeys }))

const apps = ['kilo-code', 'api'].map((id) => findApp(id)!)
const key = (name: string, scopes: string[], status = 'active') => ({ name, scopes, status })

describe('Kilo Code app tile status', () => {
  beforeEach(() => {
    listApiKeys.mockReset()
  })

  it('counts a key that a terminal signed in with, and asks for the list once', async () => {
    listApiKeys.mockResolvedValue({ api_keys: [key('My laptop, renamed', ['models'])] })

    expect(await loadConnectedAppIds(apps)).toEqual(new Set(['kilo-code', 'api']))
    expect(listApiKeys).toHaveBeenCalledTimes(1)
  })

  it.each([
    ['another key', key('Kilo Code / OpenCode', ['api'])],
    [
      'a key that was switched off',
      key('Kilo Code / OpenCode, 2026-12-31 12:00', ['models'], 'inactive'),
    ],
  ])('does not count %s', async (_label, row) => {
    listApiKeys.mockResolvedValue({ api_keys: [row] })

    expect(await loadConnectedAppIds(apps)).toEqual(new Set(['api']))
  })
})
