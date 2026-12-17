import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import UserOriginPill from '@/components/people/UserOriginPill.vue'

/**
 * The "Origin" cell of Admin → People → Users: a pill for the kind of door,
 * and on hover the door itself and the sign-in provider the column showed
 * before.
 */
describe('UserOriginPill', () => {
  function pill(props: Record<string, string | null | undefined>) {
    return mount(UserOriginPill, { props }).get('[data-testid="user-origin"]')
  }

  it('names a sign-up door and the sign-in provider', () => {
    const cell = pill({ origin: 'signup', originRef: 'google', providerId: 'google' })

    expect(cell.find('.pill').text()).toBe('Sign-up')
    expect(cell.attributes('title')).toBe('Google · Sign-in: google')
  })

  it('shows an issuer, a partner slug or an unknown integration as it is', () => {
    expect(
      pill({
        origin: 'oidc',
        originRef: 'https://idp.example/realms/school',
        providerId: 'keycloak',
      }).attributes('title')
    ).toBe('https://idp.example/realms/school · Sign-in: keycloak')
    expect(pill({ origin: 'partner', originRef: 'acme' }).attributes('title')).toBe('acme')
    expect(pill({ origin: 'provisioned', originRef: 'nextcloud' }).attributes('title')).toBe(
      'Nextcloud'
    )
    expect(pill({ origin: 'provisioned', originRef: 'moodle' }).attributes('title')).toBe('moodle')
  })

  it('reads the same reference by its kind', () => {
    expect(pill({ origin: 'signup', originRef: 'email' }).attributes('title')).toBe('Email form')
    expect(pill({ origin: 'channel', originRef: 'email' }).attributes('title')).toBe('Email')
  })

  it('marks an origin the server estimated for an older account', () => {
    const cell = pill({ origin: 'signup', originRef: 'backfill', providerId: 'local' })

    expect(cell.find('.pill').text()).toBe('Sign-up')
    expect(cell.attributes('title')).toBe('estimated · Sign-in: local')
  })

  it('reads an origin this build does not know, or none, as unknown', () => {
    const future = pill({ origin: 'tenant-import', originRef: null, providerId: 'local' })
    expect(future.attributes('data-origin')).toBe('unknown')
    expect(future.find('.pill').text()).toBe('Unknown')
    expect(future.attributes('title')).toBe('Created before origins were recorded · Sign-in: local')

    expect(pill({}).find('.pill').text()).toBe('Unknown')
  })

  it('gives a screen reader the same detail as the hover', () => {
    const cell = pill({ origin: 'admin', originRef: '7', providerId: 'local' })

    expect(cell.find('.sr-only').text()).toBe('Added by admin #7 · Sign-in: local')
  })
})
