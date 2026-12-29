import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { uploadWidgetFile } from '@/services/api/widgetsApi'
import { endWidgetTest, widgetCredentials, widgetFetch } from '@/services/api/widgetTestMode'

const { refreshAccessToken } = vi.hoisted(() => ({ refreshAccessToken: vi.fn() }))

vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  refreshAccessToken,
}))

const TEST = { 'X-Widget-Test-Mode': 'true' }

const answers = (...statuses: number[]) => {
  const fetchMock = vi.fn<(url: string, init?: RequestInit) => Promise<Response>>(
    async () => new Response('{"success":true}', { status: statuses.shift() ?? 200 })
  )
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

describe('widget test mode', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    refreshAccessToken.mockReset().mockResolvedValue({ success: true })
  })
  afterEach(() => vi.unstubAllGlobals())

  it('sends a test request again after renewing a sign-in that ran out', async () => {
    const fetchMock = answers(401, 200)

    const response = await widgetFetch(TEST)('/x', { method: 'POST', body: '{}' })

    expect(response.status).toBe(200)
    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(refreshAccessToken).toHaveBeenCalledOnce()
  })

  it('uploads a file of a test with the session of the dashboard', async () => {
    const fetchMock = answers(401, 200)

    await uploadWidgetFile('wdg_1', 'sess_1', new File(['x'], 'x.txt'), { headers: TEST })

    expect(fetchMock).toHaveBeenCalledTimes(2)
    expect(fetchMock.mock.calls[1][1]?.credentials).toBe('include')
  })

  it('leaves a visitor of an embedded widget alone', async () => {
    const fetchMock = answers(401)

    const response = await widgetFetch(undefined)('/x', { method: 'POST' })

    expect(response.status).toBe(401)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(refreshAccessToken).not.toHaveBeenCalled()
    expect(widgetCredentials(undefined)).toBe('omit')
    expect(widgetCredentials(TEST)).toBe('include')
    expect(widgetCredentials({ 'X-Widget-Internal-Mode': 'true' })).toBe('include')
  })

  it('ends a test with a request that outlives the page', async () => {
    const fetchMock = answers(200)

    await endWidgetTest('wdg_1', 'sess_1')

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toMatch(/\/api\/v1\/widgets\/wdg_1\/test-sessions\/sess_1$/)
    expect(init).toMatchObject({ method: 'DELETE', keepalive: true, credentials: 'include' })
  })
})
