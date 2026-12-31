import { afterEach, describe, expect, it, vi } from 'vitest'
import { chatApi } from '@/services/api/chatApi'

vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  getApiBaseUrl: () => 'http://backend.test',
}))

/** What a guest's question tells the backend besides its text. */
describe('chatApi.streamGuestMessage', () => {
  afterEach(() => {
    vi.unstubAllGlobals()
  })

  const bodyOf = (webSearch?: boolean): unknown => {
    const fetchMock = vi.fn<(url: string, init?: RequestInit) => Promise<Response>>(
      async () => new Response(null, { status: 200 })
    )
    vi.stubGlobal('fetch', fetchMock)
    chatApi.streamGuestMessage({
      guestSessionId: 'guest-session',
      message: 'tide tables',
      chatId: 99,
      webSearch,
      onUpdate: () => {},
    })

    return JSON.parse(String(fetchMock.mock.calls[0][1]?.body))
  }

  it('says that the guest asked for the web', () => {
    expect(bodyOf(true)).toEqual({
      message: 'tide tables',
      chatId: '99',
      guestSession: 'guest-session',
      webSearch: '1',
    })
  })

  it('says nothing about the web when the guest did not ask', () => {
    expect(bodyOf()).toEqual({
      message: 'tide tables',
      chatId: '99',
      guestSession: 'guest-session',
    })
    expect(bodyOf(false)).not.toHaveProperty('webSearch')
  })
})
