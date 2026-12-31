import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { setApiBaseUrl } from '@/services/api/httpClient'
import { saveCustomFieldValues, uploadOperatorFile } from '@/services/api/widgetSessionsApi'

vi.mock('@/services/api/nativeRuntime', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => true,
}))

vi.mock('@/services/api/nativeAuth', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeAuth')>()),
  getNativeAccessToken: () => 'app-token',
}))

/** The app serves the page itself: a relative address or a cookie reaches nothing. */
describe('widget sessions in the mobile app', () => {
  const fetchMock = vi.fn<(url: string, init?: RequestInit) => Promise<Response>>()

  beforeEach(() => {
    setActivePinia(createPinia())
    setApiBaseUrl('https://api.example')
    fetchMock.mockReset().mockImplementation(async () => new Response('{"success":true}'))
    vi.stubGlobal('fetch', fetchMock)
  })
  afterEach(() => vi.unstubAllGlobals())

  const sent = () => {
    const [url, init] = fetchMock.mock.calls[0]
    return { url, init, headers: new Headers(init?.headers) }
  }

  it('uploads a file of the internal chat to the server with the token', async () => {
    await uploadOperatorFile('wdg_1', 'sess_1', new File(['x'], 'x.txt'))

    const { url, init, headers } = sent()
    expect(url).toBe('https://api.example/api/v1/widgets/wdg_1/sessions/sess_1/upload')
    expect(headers.get('Authorization')).toBe('Bearer app-token')
    // The browser sets the multipart boundary itself.
    expect(headers.has('Content-Type')).toBe(false)
    expect(init).toMatchObject({ method: 'POST', credentials: 'omit' })
    expect((init?.body as FormData).get('file')).toBeInstanceOf(File)
  })

  it('shows the reason the server gives when it refuses a file', async () => {
    fetchMock.mockResolvedValue(new Response('{"error":"File too large"}', { status: 400 }))

    await expect(uploadOperatorFile('wdg_1', 'sess_1', new File(['x'], 'x.txt'))).rejects.toThrow(
      'File too large'
    )
  })

  it('saves custom fields with a request that outlives the page', async () => {
    await saveCustomFieldValues('wdg_1', 'sess_1', { plan: 'pro' }, true)

    const { url, init, headers } = sent()
    expect(url).toBe('https://api.example/api/v1/widgets/wdg_1/sessions/sess_1/custom-fields')
    expect(headers.get('Authorization')).toBe('Bearer app-token')
    expect(init).toMatchObject({ method: 'PUT', credentials: 'omit', keepalive: true })
    expect(init?.body).toBe('{"values":{"plan":"pro"}}')
  })
})
