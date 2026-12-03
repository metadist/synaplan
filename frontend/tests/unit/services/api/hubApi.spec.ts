import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { hubApi } from '@/services/api/hubApi'

const answer = (body: unknown) =>
  ({
    ok: true,
    status: 200,
    statusText: 'OK',
    headers: {
      get: (name: string) => (name.toLowerCase() === 'content-type' ? 'application/json' : null),
    },
    json: async () => body,
    text: async () => JSON.stringify(body),
  }) as unknown as Response

const jira = {
  kind: 'mcp',
  id: 96,
  name: 'Jira',
  enabled: true,
  shareable: true,
  level: 'read',
  tools: 12,
  note: null,
}

describe('hubApi', () => {
  let originalFetch: typeof fetch

  beforeEach(() => {
    originalFetch = globalThis.fetch
    localStorage.clear()
  })

  afterEach(() => {
    globalThis.fetch = originalFetch
    vi.restoreAllMocks()
  })

  it('reads what the person shares', async () => {
    globalThis.fetch = vi.fn().mockResolvedValue(answer({ success: true, services: [jira] }))

    await expect(hubApi.sharing()).resolves.toEqual([jira])
    expect(String(vi.mocked(globalThis.fetch).mock.calls[0]?.[0])).toContain('/api/v1/hub/sharing')
  })

  it('sends one service with its new level', async () => {
    globalThis.fetch = vi
      .fn()
      .mockResolvedValue(answer({ success: true, service: { ...jira, level: 'all' } }))

    await expect(hubApi.share('mcp', 96, 'all')).resolves.toMatchObject({ level: 'all' })
    const [url, init] = vi.mocked(globalThis.fetch).mock.calls[0] ?? []
    expect(String(url)).toContain('/api/v1/hub/sharing/mcp/96')
    expect(init?.method).toBe('PUT')
    expect(init?.body).toBe('{"level":"all"}')
  })

  it('lists the tools a client reaches', async () => {
    const tool = {
      name: 'mcp__96__search',
      title: 'Jira · search',
      description: '',
      inputSchema: { type: 'object' },
      sideEffect: 'read',
      permission: 'auto',
      service: { kind: 'mcp', id: 96, name: 'Jira' },
      annotations: {},
    }
    globalThis.fetch = vi.fn().mockResolvedValue(answer({ success: true, tools: [tool] }))

    await expect(hubApi.tools()).resolves.toEqual([tool])
  })
})
