import { describe, it, expect, afterEach, beforeEach, vi } from 'vitest'
import { computed } from 'vue'
import { flushPromises } from '@vue/test-utils'

const runtime = vi.hoisted(() => ({ native: false, baseUrl: 'https://web.synaplan.com' }))
const auth = vi.hoisted(() => ({ token: null as string | null }))
const refreshAccessToken = vi.hoisted(() => vi.fn(async () => ({ success: true })))
const saveOrDownloadBlob = vi.hoisted(() => vi.fn(async () => undefined))

/** Stand-in for httpClient's ApiError; mediaAuth branches on `instanceof`. */
const ApiError = vi.hoisted(
  () =>
    class ApiError extends Error {
      constructor(public readonly status: number) {
        super(`HTTP ${status}`)
      }
    }
)

const httpClientMock = vi.hoisted(() => vi.fn(async () => ({ token: 'mtok', expiresIn: 1800 })))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => runtime.native,
  getNativeApiBaseUrl: () => runtime.baseUrl,
}))

vi.mock('@/services/api/nativeAuth', () => ({ getNativeAccessToken: () => auth.token }))

vi.mock('@/services/api/httpClient', () => ({
  refreshAccessToken,
  httpClient: httpClientMock,
  ApiError,
}))
vi.mock('@/services/api/nativeDownload', () => ({ saveOrDownloadBlob }))

import {
  __resetMediaCredentialCache,
  authenticatedMediaSrc,
  downloadMediaUrl,
  fetchMediaBlob,
  needsAuthenticatedMediaFetch,
  isExternalMediaUrl,
  ensureMediaCredential,
  resolveMediaUrl,
  useMediaSrc,
} from '@/services/api/mediaAuth'

const UPLOAD_PATH = '/api/v1/files/uploads/13/000/cat.png'

/**
 * Mirror `TokenService::encodeToken`: `base64(jsonPayload).hmacSignature`.
 * mediaAuth reads the `exp` claim to refresh before a URL goes stale.
 */
const signedToken = (secondsUntilExpiry: number): string =>
  `${btoa(JSON.stringify({ user_id: 1, exp: Math.floor(Date.now() / 1000) + secondsUntilExpiry }))}.sig`

/** A minimal Response stand-in; only the fields mediaAuth reads. */
const mediaResponse = (status: number): Response =>
  ({
    ok: status >= 200 && status < 300,
    status,
    statusText: `status ${status}`,
    blob: () => Promise.resolve(new Blob(['bytes'])),
  }) as unknown as Response

describe('mediaAuth', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
    runtime.native = false
    runtime.baseUrl = 'https://web.synaplan.com'
    auth.token = null
    refreshAccessToken.mockClear()
    refreshAccessToken.mockResolvedValue({ success: true })
    saveOrDownloadBlob.mockClear()
    httpClientMock.mockClear()
    httpClientMock.mockResolvedValue({ token: 'mtok', expiresIn: 1800 })
    __resetMediaCredentialCache()
  })

  // Stubs have to be undone even when an assertion throws mid-test, otherwise
  // every later test in the file inherits a frozen clock or someone else's
  // fetch.
  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  describe('after the app changed accounts', () => {
    const tokenOf = (id: number): string =>
      `${btoa(JSON.stringify({ user_id: id, exp: Math.floor(Date.now() / 1000) + 300 }))}.sig`

    it('does not use the media token of the account before', async () => {
      runtime.native = true
      auth.token = tokenOf(1)
      await ensureMediaCredential()
      expect(authenticatedMediaSrc(UPLOAD_PATH)).toContain('media_token=mtok')

      auth.token = tokenOf(7)
      expect(authenticatedMediaSrc(UPLOAD_PATH)).not.toContain('media_token')

      httpClientMock.mockResolvedValue({ token: 'other', expiresIn: 1800 })
      await ensureMediaCredential()
      expect(authenticatedMediaSrc(UPLOAD_PATH)).toContain('media_token=other')
    })

    it('asks again when the account changed while a token was on its way', async () => {
      runtime.native = true
      auth.token = tokenOf(1)
      let answer: (value: { token: string; expiresIn: number }) => void = () => {}
      httpClientMock.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
      const first = ensureMediaCredential()
      await flushPromises()

      auth.token = tokenOf(7)
      const second = ensureMediaCredential()
      await flushPromises()
      httpClientMock.mockResolvedValue({ token: 'other', expiresIn: 1800 })
      answer({ token: 'mtok', expiresIn: 1800 })
      await Promise.all([first, second])

      expect(authenticatedMediaSrc(UPLOAD_PATH)).toContain('media_token=other')
    })
  })

  describe('resolveMediaUrl', () => {
    it('leaves a root-relative path untouched on web (same origin)', () => {
      expect(resolveMediaUrl(UPLOAD_PATH)).toBe(UPLOAD_PATH)
    })

    it('prefixes the configured server on native, where the origin is the app bundle', () => {
      runtime.native = true
      expect(resolveMediaUrl(UPLOAD_PATH)).toBe(`https://web.synaplan.com${UPLOAD_PATH}`)
    })

    it('honours a server override', () => {
      runtime.native = true
      runtime.baseUrl = 'https://staging.example.com'
      expect(resolveMediaUrl(UPLOAD_PATH)).toBe(`https://staging.example.com${UPLOAD_PATH}`)
    })

    it('passes absolute, data and blob URLs through unchanged', () => {
      runtime.native = true
      expect(resolveMediaUrl('https://cdn.example.com/a.png')).toBe('https://cdn.example.com/a.png')
      expect(resolveMediaUrl('data:image/png;base64,AAA')).toBe('data:image/png;base64,AAA')
      expect(resolveMediaUrl('blob:capacitor://localhost/x')).toBe('blob:capacitor://localhost/x')
    })

    it('returns an empty string for missing input', () => {
      expect(resolveMediaUrl(null)).toBe('')
      expect(resolveMediaUrl(undefined)).toBe('')
    })

    it('rewrites the legacy /up/ route to the token-aware uploads route when signed in', () => {
      runtime.native = true
      auth.token = 'tok'
      expect(resolveMediaUrl('/up/13/000/cat.png')).toBe(
        'https://web.synaplan.com/api/v1/files/uploads/13/000/cat.png'
      )
    })

    it('keeps /up/ for an anonymous native viewer, whose share link still works there', () => {
      runtime.native = true
      expect(resolveMediaUrl('/up/13/000/cat.png')).toBe(
        'https://web.synaplan.com/up/13/000/cat.png'
      )
    })

    it('never rewrites /up/ on web', () => {
      auth.token = 'tok'
      expect(resolveMediaUrl('/up/13/000/cat.png')).toBe('/up/13/000/cat.png')
    })
  })

  describe('isExternalMediaUrl', () => {
    it('treats a Notion https link as external and a Synaplan path as local', () => {
      expect(
        isExternalMediaUrl('https://prod-files-secure.s3.us-west-2.amazonaws.com/shot.png')
      ).toBe(true)
      expect(isExternalMediaUrl(UPLOAD_PATH)).toBe(false)
      expect(isExternalMediaUrl('data:image/png;base64,AAA')).toBe(false)
    })

    it('keeps the native API host local', () => {
      runtime.native = true
      expect(isExternalMediaUrl(UPLOAD_PATH)).toBe(false)
      expect(isExternalMediaUrl('https://cdn.example.com/a.png')).toBe(true)
    })
  })

  describe('authenticatedMediaSrc', () => {
    it('is a no-op on web', () => {
      auth.token = 'tok'
      expect(authenticatedMediaSrc(UPLOAD_PATH)).toBe(UPLOAD_PATH)
    })

    it('does not put the session token in the URL before the media-token probe', () => {
      runtime.native = true
      auth.token = 'tok en/+'
      expect(authenticatedMediaSrc(UPLOAD_PATH)).toBe(`https://web.synaplan.com${UPLOAD_PATH}`)
      expect(authenticatedMediaSrc(UPLOAD_PATH)).not.toContain('token=')
    })

    it('never leaks a credential to an external host', () => {
      runtime.native = true
      auth.token = 'tok'
      expect(authenticatedMediaSrc('https://cdn.example.com/a.png')).toBe(
        'https://cdn.example.com/a.png'
      )
    })

    it('returns the plain URL when no token is stored', () => {
      runtime.native = true
      expect(authenticatedMediaSrc(UPLOAD_PATH)).toBe(`https://web.synaplan.com${UPLOAD_PATH}`)
    })
  })

  describe('needsAuthenticatedMediaFetch', () => {
    it('is false on web', () => {
      expect(needsAuthenticatedMediaFetch(UPLOAD_PATH)).toBe(false)
    })

    it('is true for backend URLs on native, false for external ones', () => {
      runtime.native = true
      expect(needsAuthenticatedMediaFetch(UPLOAD_PATH)).toBe(true)
      expect(needsAuthenticatedMediaFetch(`https://web.synaplan.com${UPLOAD_PATH}`)).toBe(true)
      expect(needsAuthenticatedMediaFetch('https://cdn.example.com/a.png')).toBe(false)
    })
  })

  describe('fetchMediaBlob', () => {
    it('sends cookies on web and no Authorization header', async () => {
      const fetchMock = vi.fn(async () => mediaResponse(200))
      vi.stubGlobal('fetch', fetchMock)

      await fetchMediaBlob(UPLOAD_PATH)

      expect(fetchMock).toHaveBeenCalledWith(
        UPLOAD_PATH,
        expect.objectContaining({ credentials: 'include', headers: {} })
      )
    })

    it('sends the Bearer token and omits cookies on native', async () => {
      runtime.native = true
      auth.token = 'tok'
      const fetchMock = vi.fn(async () => mediaResponse(200))
      vi.stubGlobal('fetch', fetchMock)

      await fetchMediaBlob(UPLOAD_PATH)

      expect(fetchMock).toHaveBeenCalledWith(
        `https://web.synaplan.com${UPLOAD_PATH}`,
        expect.objectContaining({
          credentials: 'omit',
          headers: { Authorization: 'Bearer tok' },
        })
      )
    })

    it('refreshes the credential before the request when its exp claim is near', async () => {
      runtime.native = true
      auth.token = signedToken(5)
      vi.stubGlobal(
        'fetch',
        vi.fn(async () => mediaResponse(200))
      )

      await fetchMediaBlob(UPLOAD_PATH)

      expect(refreshAccessToken).toHaveBeenCalledTimes(1)
    })

    it('leaves a token with plenty of life alone', async () => {
      runtime.native = true
      auth.token = signedToken(600)
      vi.stubGlobal(
        'fetch',
        vi.fn(async () => mediaResponse(200))
      )

      await fetchMediaBlob(UPLOAD_PATH)

      expect(refreshAccessToken).not.toHaveBeenCalled()
    })

    it('refreshes and retries once on 401 — the access token outlives no idle chat', async () => {
      vi.useFakeTimers()
      const fetchMock = vi
        .fn()
        .mockResolvedValueOnce(mediaResponse(401))
        .mockResolvedValueOnce(mediaResponse(200))
      vi.stubGlobal('fetch', fetchMock)

      const pending = fetchMediaBlob(UPLOAD_PATH)
      await vi.runAllTimersAsync()
      await expect(pending).resolves.toBeInstanceOf(Blob)

      expect(refreshAccessToken).toHaveBeenCalledTimes(1)
      expect(fetchMock).toHaveBeenCalledTimes(2)
    })

    it('does not retry a 404 — a missing file is not an auth problem', async () => {
      const fetchMock = vi.fn(async () => mediaResponse(404))
      vi.stubGlobal('fetch', fetchMock)

      await expect(fetchMediaBlob(UPLOAD_PATH)).rejects.toThrow('HTTP 404')
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(refreshAccessToken).not.toHaveBeenCalled()
    })

    it('does not retry a 403 — permission denied is not an expired credential', async () => {
      const fetchMock = vi.fn(async () => mediaResponse(403))
      vi.stubGlobal('fetch', fetchMock)

      await expect(fetchMediaBlob(UPLOAD_PATH)).rejects.toThrow('HTTP 403')
      expect(fetchMock).toHaveBeenCalledTimes(1)
      expect(refreshAccessToken).not.toHaveBeenCalled()
    })

    it('throws when the retry is rejected too', async () => {
      vi.useFakeTimers()
      vi.stubGlobal(
        'fetch',
        vi.fn(async () => mediaResponse(401))
      )

      const pending = fetchMediaBlob(UPLOAD_PATH)
      const assertion = expect(pending).rejects.toThrow('HTTP 401')
      await vi.runAllTimersAsync()
      await assertion
    })
  })

  describe('downloadMediaUrl', () => {
    it('hands the authenticated blob to the platform saver', async () => {
      vi.stubGlobal(
        'fetch',
        vi.fn(async () => mediaResponse(200))
      )

      await downloadMediaUrl(UPLOAD_PATH, 'cat.png')

      expect(saveOrDownloadBlob).toHaveBeenCalledWith(expect.any(Blob), 'cat.png')
    })
  })

  describe('useMediaSrc', () => {
    it('emits no src until the media token is minted, so the session token never lands in the URL', async () => {
      runtime.native = true
      auth.token = 'session-tok'
      const { mediaSrc } = useMediaSrc()
      const src = computed(() => mediaSrc(UPLOAD_PATH))

      expect(src.value).toBe('')

      await flushPromises()

      expect(httpClientMock).toHaveBeenCalledWith(
        '/api/v1/files/media-token',
        expect.objectContaining({ schema: expect.anything() })
      )
      expect(src.value).toContain('media_token=mtok')
      expect(src.value).not.toContain('session-tok')
    })

    it('uses & when the URL already carries a query', async () => {
      runtime.native = true
      auth.token = 'tok'
      const { mediaSrc } = useMediaSrc()
      await flushPromises()

      expect(mediaSrc(`${UPLOAD_PATH}?v=2`)).toContain('?v=2&media_token=mtok')
    })

    it('puts the purpose-scoped media token in the URL, never the session token', async () => {
      runtime.native = true
      auth.token = 'session-tok'
      const { mediaSrc } = useMediaSrc()
      const src = computed(() => mediaSrc(UPLOAD_PATH))
      await flushPromises()

      expect(src.value).toContain('media_token=mtok')
      expect(src.value).not.toContain('session-tok')
    })

    it('falls back to the session token on a server without the media-token endpoint', async () => {
      runtime.native = true
      auth.token = 'session-tok'
      httpClientMock.mockRejectedValue(new ApiError(404))

      const { mediaSrc } = useMediaSrc()
      const src = computed(() => mediaSrc(UPLOAD_PATH))
      await flushPromises()

      expect(src.value).toContain('token=session-tok')
    })

    it('probes an old server only once, not on every media element', async () => {
      runtime.native = true
      auth.token = 'session-tok'
      httpClientMock.mockRejectedValue(new ApiError(404))

      useMediaSrc()
      await flushPromises()
      useMediaSrc()
      await flushPromises()

      expect(httpClientMock).toHaveBeenCalledTimes(1)
    })

    it('is a no-op on web, where the session cookie authenticates media', async () => {
      auth.token = 'session-tok'
      const { mediaSrc } = useMediaSrc()
      const src = computed(() => mediaSrc(UPLOAD_PATH))
      await flushPromises()

      expect(httpClientMock).not.toHaveBeenCalled()
      expect(src.value).toBe(UPLOAD_PATH)
    })

    it('does not rebuild the URL when the session token rotates, which would restart playback', async () => {
      runtime.native = true
      auth.token = 'tok'
      const { mediaSrc } = useMediaSrc()
      const src = computed(() => mediaSrc(UPLOAD_PATH))
      await flushPromises()

      const first = src.value
      auth.token = 'rotated'

      expect(src.value).toBe(first)
    })

    it('mints a fresh credential and busts the cache on reload', async () => {
      runtime.native = true
      auth.token = 'tok'
      const { mediaSrc, reloadMedia } = useMediaSrc()
      const src = computed(() => mediaSrc(UPLOAD_PATH))
      await flushPromises()
      expect(src.value).not.toContain('_retry=')

      httpClientMock.mockResolvedValue({ token: 'mtok2', expiresIn: 1800 })
      await reloadMedia()

      expect(refreshAccessToken).toHaveBeenCalledTimes(1)
      expect(src.value).toContain('media_token=mtok2')
      expect(src.value).toContain('_retry=')
    })

    it('refreshes an expiring session token before minting, so the mint itself succeeds', async () => {
      runtime.native = true
      auth.token = signedToken(5)

      useMediaSrc()
      await flushPromises()

      expect(refreshAccessToken).toHaveBeenCalledTimes(1)
      expect(httpClientMock).toHaveBeenCalledTimes(1)
    })
  })
})
