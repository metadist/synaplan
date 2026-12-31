import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { attachWidgetStream, sendWidgetMessage, uploadWidgetFile } from '@/services/api/widgetsApi'
import { endWidgetTest, widgetCredentials, widgetFetch } from '@/services/api/widgetTestMode'

const { refreshAccessToken, native } = vi.hoisted(() => ({
  refreshAccessToken: vi.fn(),
  native: { active: false },
}))

vi.mock('@/services/api/nativeRuntime', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => native.active,
}))

vi.mock('@/services/api/nativeAuth', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeAuth')>()),
  getNativeAccessToken: () => 'app-token',
}))

vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  refreshAccessToken,
}))

const TEST = { 'X-Widget-Test-Mode': 'true' }
const INTERNAL = { 'X-Widget-Internal-Mode': 'true' }
const MODES = [
  ['test', TEST],
  ['internal chat', INTERNAL],
] as const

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
    native.active = false
    refreshAccessToken.mockReset().mockResolvedValue({ success: true })
  })
  afterEach(() => vi.unstubAllGlobals())

  it.each(MODES)('renews a sign-in that ran out and sends the %s again', async (_mode, headers) => {
    const fetchMock = answers(401, 200)

    const response = await widgetFetch(headers)('/x', { method: 'POST', body: '{}' })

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

  // The app is cross-origin: cookies are refused there, the token signs in.
  it.each(MODES)('signs every request of the %s with the token in the app', async (_mode, mode) => {
    native.active = true
    const fetchMock = answers()
    const options = { headers: { ...mode } }

    await sendWidgetMessage('wdg_1', 'Hi', 'sess_1', options).catch(() => undefined)
    await attachWidgetStream('wdg_1', 'sess_1', 'run_1', options).catch(() => undefined)
    await uploadWidgetFile('wdg_1', 'sess_1', new File(['x'], 'x.txt'), options)

    expect(fetchMock).toHaveBeenCalledTimes(3)
    for (const [, init] of fetchMock.mock.calls) {
      const sent = new Headers(init?.headers)
      expect(sent.get('Authorization')).toBe('Bearer app-token')
      expect(sent.get(Object.keys(mode)[0])).toBe('true')
      expect(init?.credentials).toBe('omit')
    }
  })

  it('never signs a request of an embedded widget', async () => {
    native.active = true
    const fetchMock = answers()

    await attachWidgetStream('wdg_1', 'sess_1', 'run_1').catch(() => undefined)

    const init = fetchMock.mock.calls[0][1]
    expect(new Headers(init?.headers).has('Authorization')).toBe(false)
    expect(init?.credentials).toBe('omit')
  })

  it('leaves a visitor of an embedded widget alone', async () => {
    const fetchMock = answers(401)

    const response = await widgetFetch(undefined)('/x', { method: 'POST' })

    expect(response.status).toBe(401)
    expect(fetchMock).toHaveBeenCalledOnce()
    expect(refreshAccessToken).not.toHaveBeenCalled()
    expect(widgetCredentials(undefined)).toBe('omit')
    expect(widgetCredentials(TEST)).toBe('include')
    expect(widgetCredentials(INTERNAL)).toBe('include')
  })

  it('ends a test with a request that outlives the page', async () => {
    const fetchMock = answers(200)

    await endWidgetTest('wdg_1', 'sess_1')

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toMatch(/\/api\/v1\/widgets\/wdg_1\/test-sessions\/sess_1$/)
    expect(init).toMatchObject({ method: 'DELETE', keepalive: true, credentials: 'include' })
  })
})
