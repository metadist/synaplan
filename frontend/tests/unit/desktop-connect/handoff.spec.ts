import { describe, expect, it } from 'vitest'
import { desktopCallbackUrl, parseDesktopConnectRequest } from '@/desktop-connect/handoff'

const STATE = 'a'.repeat(64)

describe('parseDesktopConnectRequest', () => {
  it('reads the port, the state and the computer name the app sent', () => {
    expect(
      parseDesktopConnectRequest({ port: '50123', state: STATE, name: " Jan's laptop " })
    ).toEqual({ port: 50123, state: STATE, name: "Jan's laptop" })
  })

  it('works without a name and shortens a long one', () => {
    expect(parseDesktopConnectRequest({ port: '50123', state: STATE })?.name).toBe('')
    expect(
      parseDesktopConnectRequest({ port: '50123', state: STATE, name: 'x'.repeat(500) })?.name
    ).toHaveLength(100)
  })

  it.each([
    ['no port', { state: STATE }],
    ['an empty port', { port: '', state: STATE }],
    ['a system port', { port: '80', state: STATE }],
    ['a port below the range', { port: '1023', state: STATE }],
    ['a port above the range', { port: '65536', state: STATE }],
    ['a port with a host in it', { port: '8080@evil.example', state: STATE }],
    ['a port with a path in it', { port: '8080/evil', state: STATE }],
    ['a port with a sign', { port: '-8080', state: STATE }],
    ['a port in another notation', { port: '0x1F90', state: STATE }],
    ['a port sent twice', { port: ['50123', '50124'], state: STATE }],
    ['no state', { port: '50123' }],
    ['a short state', { port: '50123', state: 'a'.repeat(31) }],
    ['a state with other characters', { port: '50123', state: `${'a'.repeat(40)}&code=x` }],
    ['a state sent twice', { port: '50123', state: [STATE, STATE] }],
  ])('refuses %s', (_label, query) => {
    expect(parseDesktopConnectRequest(query)).toBeNull()
  })
})

describe('desktopCallbackUrl', () => {
  it('goes to the loopback address on the port the app waits on, and nowhere else', () => {
    const url = new URL(
      desktopCallbackUrl({ port: 50123, state: STATE, name: 'evil.example' }, 'AB3K7Q2M')
    )

    expect(url.protocol).toBe('http:')
    expect(url.hostname).toBe('127.0.0.1')
    expect(url.port).toBe('50123')
    expect(url.pathname).toBe('/callback')
    expect(Object.fromEntries(url.searchParams)).toEqual({ code: 'AB3K7Q2M', state: STATE })
  })

  it('encodes the code instead of letting it add parameters', () => {
    const url = new URL(desktopCallbackUrl({ port: 50123, state: STATE, name: '' }, 'A&state=x'))

    expect(url.searchParams.get('code')).toBe('A&state=x')
    expect(url.searchParams.getAll('state')).toEqual([STATE])
  })
})
