import { describe, it, expect, beforeEach, vi } from 'vitest'

type Hint = typeof import('@/services/sessionHint')

/** A page load: the module starts with nothing in memory, storage is what it was. */
async function loadPage(): Promise<Hint> {
  vi.resetModules()
  return import('@/services/sessionHint')
}

describe('sessionHint', () => {
  beforeEach(() => {
    localStorage.clear()
    vi.restoreAllMocks()
  })

  it('knows nothing on a fresh browser profile: no session seen, none ruled out', async () => {
    const hint = await loadPage()

    expect(hint.hasSessionHint()).toBe(false)
    expect(hint.sessionRuledOut()).toBe(false)
  })

  it('setSessionHint persists the flag and hasSessionHint then returns true', async () => {
    const hint = await loadPage()

    hint.setSessionHint()

    expect(hint.hasSessionHint()).toBe(true)
    expect(hint.sessionRuledOut()).toBe(false)
    expect((await loadPage()).hasSessionHint()).toBe(true)
  })

  it('clearSessionHint writes down that nobody is signed in', async () => {
    const hint = await loadPage()
    hint.setSessionHint()

    hint.clearSessionHint()

    expect(hint.hasSessionHint()).toBe(false)
    expect(hint.sessionRuledOut()).toBe(true)
    expect(localStorage.getItem('sh')).toBe('0')
  })

  it('still knows after a page load that nobody is signed in', async () => {
    ;(await loadPage()).clearSessionHint()

    const next = await loadPage()

    expect(next.hasSessionHint()).toBe(false)
    expect(next.sessionRuledOut()).toBe(true)
  })

  it('a sign-in replaces "nobody is signed in"', async () => {
    const hint = await loadPage()
    hint.clearSessionHint()

    hint.setSessionHint()

    expect(hint.hasSessionHint()).toBe(true)
    expect(hint.sessionRuledOut()).toBe(false)
    expect(localStorage.getItem('sh')).toBe('1')
  })

  it('keeps the hint of a page that has seen its session when the browser empties storage', async () => {
    // Safari drops script-writable storage after seven days without a visit;
    // "clear site data" does it under an open tab. The refresh cookie stays.
    const hint = await loadPage()
    hint.setSessionHint()

    localStorage.clear()

    expect(hint.hasSessionHint()).toBe(true)
    expect(hint.sessionRuledOut()).toBe(false)
  })

  it('is unknown again on the next page load after the browser emptied storage', async () => {
    ;(await loadPage()).setSessionHint()
    localStorage.clear()

    const next = await loadPage()

    expect(next.hasSessionHint()).toBe(false)
    expect(next.sessionRuledOut()).toBe(false)
  })

  it('forgets a seen session once it ends, emptied storage or not', async () => {
    const hint = await loadPage()
    hint.setSessionHint()
    localStorage.clear()

    hint.clearSessionHint()

    expect(hint.hasSessionHint()).toBe(false)
    expect(hint.sessionRuledOut()).toBe(true)
  })

  it('a sign-out in another tab ends the hint of a tab that has seen its session', async () => {
    const hint = await loadPage()
    hint.setSessionHint()

    // The other tab shares storage, not memory.
    localStorage.setItem('sh', '0')

    expect(hint.hasSessionHint()).toBe(false)
    expect(hint.sessionRuledOut()).toBe(true)
  })

  it('a sign-in in another tab is seen by a tab that had ruled a session out', async () => {
    const hint = await loadPage()
    hint.clearSessionHint()

    localStorage.setItem('sh', '1')

    expect(hint.hasSessionHint()).toBe(true)
    expect(hint.sessionRuledOut()).toBe(false)
  })

  it('treats other values stored under the key as unknown', async () => {
    localStorage.setItem('sh', 'maybe')
    const hint = await loadPage()

    expect(hint.hasSessionHint()).toBe(false)
    expect(hint.sessionRuledOut()).toBe(false)
  })

  it('hasSessionHint falls back to true when localStorage throws', async () => {
    // Simulate sandboxed / quota-exceeded localStorage: we MUST NOT lock a
    // working session out just because storage is unavailable.
    const hint = await loadPage()
    vi.spyOn(globalThis.localStorage, 'getItem').mockImplementation(() => {
      throw new Error('localStorage unavailable')
    })

    expect(hint.hasSessionHint()).toBe(true)
    expect(hint.sessionRuledOut()).toBe(false)
  })

  it('remembers for this page load what storage refuses to keep', async () => {
    const hint = await loadPage()
    vi.spyOn(globalThis.localStorage, 'setItem').mockImplementation(() => {
      throw new Error('QuotaExceededError')
    })

    expect(() => hint.setSessionHint()).not.toThrow()
    expect(hint.hasSessionHint()).toBe(true)

    expect(() => hint.clearSessionHint()).not.toThrow()
    expect(hint.hasSessionHint()).toBe(false)
    expect(hint.sessionRuledOut()).toBe(true)
  })
})
