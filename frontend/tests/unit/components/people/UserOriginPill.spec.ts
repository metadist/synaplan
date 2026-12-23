import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import UserOriginPill from '@/components/people/UserOriginPill.vue'

/**
 * The "Origin" cell of Admin → People → Users: a pill for the kind of door,
 * and below it, as visible text, the door itself and the sign-in provider
 * the column showed before.
 */
describe('UserOriginPill', () => {
  function cell(props: Record<string, string | null | undefined>) {
    return mount(UserOriginPill, { props }).get('[data-testid="user-origin"]')
  }

  function door(props: Record<string, string | null | undefined>): string | null {
    const found = cell(props).find('[data-testid="user-origin-door"]')
    return found.exists() ? found.text() : null
  }

  it('names a sign-up door and the sign-in provider', () => {
    const origin = cell({ origin: 'signup', originRef: 'google', providerId: 'google' })

    expect(origin.find('.pill').text()).toBe('Sign-up')
    expect(origin.get('[data-testid="user-origin-door"]').text()).toBe('Google')
    expect(origin.get('[data-testid="user-origin-sign-in"]').text()).toBe('Sign-in: google')
  })

  it('shows an issuer, a partner slug or an unknown integration as it is', () => {
    expect(door({ origin: 'oidc', originRef: 'https://idp.example/realms/school' })).toBe(
      'https://idp.example/realms/school'
    )
    expect(door({ origin: 'partner', originRef: 'acme' })).toBe('acme')
    expect(door({ origin: 'provisioned', originRef: 'nextcloud' })).toBe('Nextcloud')
    expect(door({ origin: 'provisioned', originRef: 'moodle' })).toBe('moodle')
  })

  it('reads the same reference by its kind', () => {
    expect(door({ origin: 'signup', originRef: 'email' })).toBe('Email form')
    expect(door({ origin: 'channel', originRef: 'email' })).toBe('Email')
  })

  it('names the administrator who added the account', () => {
    expect(door({ origin: 'admin', originRef: '7' })).toBe('Added by admin #7')
  })

  it('marks an origin the server estimated for an older account', () => {
    const origin = cell({ origin: 'signup', originRef: 'backfill', providerId: 'local' })

    expect(origin.find('.pill').text()).toBe('Sign-up')
    expect(origin.get('[data-testid="user-origin-door"]').text()).toBe('estimated')
    expect(door({ origin: 'setup', originRef: 'backfill' })).toBe('estimated')
  })

  it('shows an integration named backfill as it is, not as estimated', () => {
    expect(door({ origin: 'provisioned', originRef: 'backfill' })).toBe('backfill')
  })

  it('reads an origin this build does not know, or none, as unknown', () => {
    const future = cell({ origin: 'tenant-import', originRef: null, providerId: 'local' })

    expect(future.attributes('data-origin')).toBe('unknown')
    expect(future.find('.pill').text()).toBe('Unknown')
    expect(future.get('[data-testid="user-origin-door"]').text()).toBe(
      'Created before origins were recorded'
    )
    expect(cell({}).find('.pill').text()).toBe('Unknown')
  })

  it('shows the detail as text everyone can read, not only on hover', () => {
    const origin = cell({ origin: 'admin', originRef: '7', providerId: 'local' })

    expect(origin.attributes('title')).toBeUndefined()
    expect(origin.get('[data-testid="user-origin-detail"]').isVisible()).toBe(true)
    expect(origin.text()).toContain('Added by admin #7')
    expect(origin.text()).toContain('Sign-in: local')
  })

  it('shows no detail when there is nothing to say', () => {
    expect(cell({ origin: 'signup' }).find('[data-testid="user-origin-detail"]').exists()).toBe(
      false
    )
  })
})
