import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import ApiDocumentation from '@/components/config/ApiDocumentation.vue'
import PhoneVerification from '@/components/config/PhoneVerification.vue'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import { downloadAiLiteracyCsv } from '@/services/api/aiLiteracyApi'
import { setApiBaseUrl } from '@/services/api/httpClient'
import { testExternalApi, uploadWidgetIcon } from '@/services/api/widgetsApi'
import { AudioStreamer } from '@/utils/AudioStreamer'

const app = vi.hoisted(() => ({ native: true }))
const saveBlob = vi.hoisted(() => vi.fn<(blob: Blob, filename: string) => Promise<void>>())
const confirmDialog = vi.hoisted(() => vi.fn(async () => true))

vi.mock('@/services/api/nativeRuntime', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeRuntime')>()),
  isNativeApp: () => app.native,
}))

vi.mock('@/services/api/nativeAuth', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/nativeAuth')>()),
  getNativeAccessToken: () => 'app-token',
}))

vi.mock('@/services/api/nativeDownload', () => ({ saveOrDownloadBlob: saveBlob }))

vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: confirmDialog }) }))

const fetchMock = vi.fn<(url: string, init?: RequestInit) => Promise<Response>>()

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })

const sent = (call = 0) => {
  const [url, init] = fetchMock.mock.calls[call]
  return { url, init, headers: new Headers(init?.headers) }
}

const expectAppSession = (call: number, url: string) => {
  const request = sent(call)
  expect(request.url).toBe(url)
  expect(request.headers.get('Authorization')).toBe('Bearer app-token')
  expect(request.init?.credentials).toBe('omit')
  return request
}

const mountInApp = (component: typeof PhoneVerification | typeof ApiDocumentation) =>
  mount(component, {
    global: {
      plugins: [
        createI18n({
          legacy: false,
          locale: 'en',
          messages: { en: asI18nSchema(loadAllMessages('en')) },
        }),
      ],
    },
  })

beforeEach(() => {
  app.native = true
  setActivePinia(createPinia())
  setApiBaseUrl('https://api.example')
  saveBlob.mockReset()
  fetchMock.mockReset().mockImplementation(async () => json({ success: true }))
  vi.stubGlobal('fetch', fetchMock)
})
afterEach(() => vi.unstubAllGlobals())

/** The app serves the page itself: a relative address or a cookie reaches nothing. */
describe('requests of a signed-in person in the mobile app', () => {
  it('uploads the widget icon', async () => {
    fetchMock.mockResolvedValue(json({ success: true, iconUrl: '/i.png', filename: 'i.png' }))

    const result = await uploadWidgetIcon('wdg_1', new File(['x'], 'i.png'))

    const { init, headers } = expectAppSession(
      0,
      'https://api.example/api/v1/widgets/wdg_1/upload-icon'
    )
    expect(init?.method).toBe('POST')
    // The browser sets the multipart boundary itself.
    expect(headers.has('Content-Type')).toBe(false)
    expect((init?.body as FormData).get('icon')).toBeInstanceOf(File)
    expect(result.iconUrl).toBe('/i.png')
  })

  it('shows the reason the server gives when it refuses an icon', async () => {
    fetchMock.mockResolvedValue(json({ error: 'File too large' }, 400))

    await expect(uploadWidgetIcon('wdg_1', new File(['x'], 'i.png'))).rejects.toThrow(
      'File too large'
    )
  })

  it('tests the external API of a widget', async () => {
    fetchMock.mockResolvedValue(json({ success: true, reachable: true }))

    const result = await testExternalApi('wdg_1', 'user-1', 'https://crm.example', 'fake-token')

    const { init } = expectAppSession(0, 'https://api.example/api/v1/widgets/wdg_1/test-api')
    expect(JSON.parse(String(init?.body))).toEqual({
      testUserId: 'user-1',
      apiUrl: 'https://crm.example',
      apiToken: 'fake-token',
    })
    expect(result).toEqual({ success: true, reachable: true })
  })

  it('exports the AI literacy list through the app download', async () => {
    fetchMock.mockResolvedValue(new Response('email\n'))

    await downloadAiLiteracyCsv()

    expectAppSession(0, 'https://api.example/api/v1/admin/ai-literacy/export')
    expect(saveBlob).toHaveBeenCalledWith(expect.anything(), 'ai-literacy.csv')
  })

  it('reads an answer aloud', async () => {
    fetchMock.mockResolvedValue(new Response(null, { status: 502 }))
    const onFailure = vi.fn()
    const streamer = new AudioStreamer()
    streamer.setOnFailure(onFailure)

    streamer.streamText('Hello.', undefined, 'en')
    await flushPromises()

    expectAppSession(0, 'https://api.example/api/v1/tts/stream?text=Hello.&language=en')
    expect(onFailure).toHaveBeenCalledWith('provider_error')
  })

  it('loads the API documentation from the server', async () => {
    fetchMock.mockResolvedValue(json({ openapi: '3.0.0', info: { title: 'API' }, paths: {} }))

    mountInApp(ApiDocumentation)
    await flushPromises()

    expectAppSession(0, 'https://api.example/api/doc.json')
  })
})

describe('testExternalApi when the server refuses', () => {
  it('returns the wait time of the rate limit', async () => {
    fetchMock.mockResolvedValue(
      json({ success: false, reachable: false, error: 'Rate limit exceeded', retryAfter: 42 }, 429)
    )

    expect(await testExternalApi('wdg_1', 'user-1')).toEqual({
      success: false,
      reachable: false,
      error: 'Rate limit exceeded',
      retryAfter: 42,
    })
  })

  it('leaves a lost connection to the caller', async () => {
    fetchMock.mockRejectedValue(new TypeError('Failed to fetch'))

    await expect(testExternalApi('wdg_1', 'user-1')).rejects.toThrow('Failed to fetch')
  })
})

describe('phone verification', () => {
  const base = 'https://api.example/api/v1/user/verify-phone'

  async function askForCode(answer: Response) {
    fetchMock.mockResolvedValueOnce(json({ verified: false })).mockResolvedValueOnce(answer)
    const wrapper = mountInApp(PhoneVerification)
    await flushPromises()
    await wrapper.get('[data-testid="input-phone"]').setValue('+491701234567')
    await wrapper.get('[data-testid="btn-send"]').trigger('click')
    await flushPromises()
    return wrapper
  }

  it('loads the status and gets a code in the app', async () => {
    const wrapper = await askForCode(
      json({
        success: true,
        verification_code: 'S4C21',
        expires_at: Math.floor(Date.now() / 1000) + 300,
        phone_number: '+491701234567',
      })
    )

    expectAppSession(0, `${base}/status`)
    const { init } = expectAppSession(1, `${base}/request`)
    expect(init).toMatchObject({ method: 'POST', body: '{"phone_number":"+491701234567"}' })
    expect(wrapper.get('[data-testid="section-code-display"]').text()).toContain('S4C21')
    wrapper.unmount()
  })

  it.each([
    [{ cooldown_remaining: 90 }, 'Please wait 1m 30s'],
    [{ retry_after: 12 }, 'Please wait 12 seconds'],
  ])('says how long to wait after %o', async (limit, text) => {
    const wrapper = await askForCode(json({ success: false, error: 'Too many', ...limit }, 429))

    expect(wrapper.get('[data-testid="alert-error"]').text()).toContain(text)
    wrapper.unmount()
  })

  it('shows the reason the server gives', async () => {
    const wrapper = await askForCode(
      json({ success: false, error: 'WhatsApp service is not available' }, 503)
    )

    expect(wrapper.get('[data-testid="alert-error"]').text()).toBe(
      'WhatsApp service is not available'
    )
    wrapper.unmount()
  })

  it('removes a verified number and reads the status again', async () => {
    fetchMock
      .mockResolvedValueOnce(json({ verified: true, phone_number: '+491701234567' }))
      .mockResolvedValueOnce(json({ success: true }))
      .mockResolvedValueOnce(json({ verified: false }))
    const wrapper = mountInApp(PhoneVerification)
    await flushPromises()

    await wrapper.get('[data-testid="btn-remove"]').trigger('click')
    await flushPromises()

    expect(expectAppSession(1, base).init?.method).toBe('DELETE')
    expectAppSession(2, `${base}/status`)
    expect(wrapper.find('[data-testid="section-not-verified"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps using the cookie on the web', async () => {
    app.native = false
    const wrapper = mountInApp(PhoneVerification)
    await flushPromises()

    expect(sent().init?.credentials).toBe('include')
    expect(sent().headers.has('Authorization')).toBe(false)
    wrapper.unmount()
  })
})
