import { beforeEach, describe, expect, it, vi } from 'vitest'

const driveSpy = vi.fn()
const destroySpy = vi.fn()
let lastConfig: {
  steps: Array<{ element?: Element }>
  onDestroyStarted?: () => void
  onPopoverRender?: (popover: { footerButtons: HTMLElement }) => void
} | null = null
vi.mock('driver.js', () => ({
  driver: (config: typeof lastConfig) => {
    lastConfig = config
    return { drive: driveSpy, destroy: destroySpy }
  },
}))
vi.mock('driver.js/dist/driver.css', () => ({}))

let authenticated = false
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    get isAuthenticated() {
      return authenticated
    },
    get user() {
      return authenticated ? { id: 7 } : null
    },
  }),
}))

const httpClient = vi.fn()
vi.mock('@/services/api/httpClient', () => ({
  httpClient: (...args: unknown[]) => httpClient(...args),
}))

vi.mock('@/tours', () => ({
  getTour: (id: string) =>
    id === 'demo'
      ? {
          id: 'demo',
          steps: [{ target: 'missing', stepKey: 'missing' }, { stepKey: 'intro' }],
        }
      : undefined,
}))

import { useTour } from '@/composables/useTour'

describe('useTour', () => {
  beforeEach(() => {
    localStorage.clear()
    driveSpy.mockReset()
    destroySpy.mockReset()
    httpClient.mockReset()
    lastConfig = null
    authenticated = false
    // happy-dom reports webdriver=true, which is exactly the switch that
    // keeps Playwright from ever meeting an automatic tour.
    Object.defineProperty(window.navigator, 'webdriver', { value: false, configurable: true })
    useTour().resetTourCache()
  })

  it('starts a known tour and skips steps whose target is absent', () => {
    expect(useTour().startTour('demo')).toBe(true)
    expect(driveSpy).toHaveBeenCalledOnce()
    expect(lastConfig?.steps).toHaveLength(1)
    lastConfig?.onDestroyStarted?.()
  })

  it('puts End tour on the popover so a step can be left without finishing', () => {
    useTour().startTour('demo')
    const footerButtons = document.createElement('div')
    lastConfig?.onPopoverRender?.({ footerButtons })
    const end = footerButtons.querySelector('[data-testid="btn-tour-end"]') as HTMLButtonElement
    expect(end).toBeTruthy()
    end.click()
    expect(destroySpy).toHaveBeenCalledOnce()
    expect(JSON.parse(localStorage.getItem('synaplan.toursSeen') ?? '[]')).toEqual(['demo'])
  })

  it('marks the tour seen and frees the slot however it is closed', async () => {
    useTour().startTour('demo')
    expect(useTour().activeTour.value).toBe('demo')

    lastConfig?.onDestroyStarted?.()

    expect(destroySpy).toHaveBeenCalledOnce()
    expect(useTour().activeTour.value).toBeNull()
    expect(JSON.parse(localStorage.getItem('synaplan.toursSeen') ?? '[]')).toEqual(['demo'])
    expect(useTour().startTour('demo')).toBe(true)
    lastConfig?.onDestroyStarted?.()
  })

  it('ends the running tour as the close button does, so another can start', () => {
    useTour().startTour('demo')

    useTour().endActiveTour()

    expect(destroySpy).toHaveBeenCalledOnce()
    expect(useTour().activeTour.value).toBeNull()
    expect(JSON.parse(localStorage.getItem('synaplan.toursSeen') ?? '[]')).toEqual(['demo'])
    expect(useTour().startTour('demo')).toBe(true)
    lastConfig?.onDestroyStarted?.()
  })

  it('does nothing when asked to end a tour that is not running', () => {
    useTour().endActiveTour()

    expect(destroySpy).not.toHaveBeenCalled()
    expect(localStorage.getItem('synaplan.toursSeen')).toBeNull()
  })

  it('refuses an unknown tour', () => {
    expect(useTour().startTour('nope')).toBe(false)
    expect(useTour().hasTour('nope')).toBe(false)
  })

  it('stores a finished tour locally for guests', async () => {
    await useTour().markSeen('demo')
    expect(JSON.parse(localStorage.getItem('synaplan.toursSeen') ?? '[]')).toEqual(['demo'])
    expect(httpClient).not.toHaveBeenCalled()
  })

  it('loads and saves the tour state on the account when signed in', async () => {
    authenticated = true
    httpClient.mockResolvedValueOnce({ profile: { toursSeen: ['library'] } })
    httpClient.mockResolvedValueOnce({ success: true })

    await useTour().markSeen('demo')

    expect(httpClient).toHaveBeenLastCalledWith('/api/v1/profile', {
      method: 'PUT',
      body: JSON.stringify({ toursSeen: ['library', 'demo'] }),
    })
    expect(useTour().seen.value).toEqual(['library', 'demo'])
  })

  it('does not auto-start a tour the account has already seen', async () => {
    authenticated = true
    httpClient.mockResolvedValueOnce({ profile: { toursSeen: ['demo'] } })
    await useTour().maybeAutoStart('demo')
    expect(driveSpy).not.toHaveBeenCalled()
  })

  it('does not auto-start a tour this browser already closed when the account list is empty', async () => {
    authenticated = true
    localStorage.setItem('synaplan.toursSeen', JSON.stringify(['demo']))
    httpClient.mockResolvedValue({ profile: { toursSeen: [] }, success: true })

    await useTour().maybeAutoStart('demo')

    expect(driveSpy).not.toHaveBeenCalled()
    await vi.waitFor(() =>
      expect(httpClient).toHaveBeenCalledWith('/api/v1/profile', {
        method: 'PUT',
        body: JSON.stringify({ toursSeen: ['demo'] }),
      })
    )
  })
})
