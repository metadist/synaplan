import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import UserLastActive from '@/components/people/UserLastActive.vue'

/**
 * The "Last active" cell of Admin → People → Users: how long ago, the exact
 * time on hover and the channel; "Never" for an account that was never
 * active; a dash when the server does not say.
 */
describe('UserLastActive', () => {
  const now = new Date('2026-12-14T16:00:00Z')

  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(now)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('shows how long ago, the exact time on hover and the channel', () => {
    const wrapper = mount(UserLastActive, {
      props: { at: now.getTime() / 1000 - 3 * 3600, via: 'api' },
    })

    const time = wrapper.get('time')
    expect(time.text()).toBe('3 hours ago')
    expect(time.attributes('datetime')).toBe('2026-12-14T13:00:00.000Z')
    expect(time.attributes('title')).toContain('2026')
    expect(wrapper.text()).toContain('API')
  })

  it('says just now for activity in the last minute', () => {
    const wrapper = mount(UserLastActive, {
      props: { at: now.getTime() / 1000 - 20, via: 'web' },
    })

    expect(wrapper.get('time').text()).toBe('Just now')
    expect(wrapper.text()).toContain('Web app')
  })

  it('says never, with the reason on hover, for an account that was never active', () => {
    const wrapper = mount(UserLastActive, { props: { at: null, via: null } })

    const never = wrapper.get('[data-testid="user-last-active-never"]')
    expect(never.text()).toBe('Never')
    expect(never.attributes('title')).toContain('No sign-in')
    expect(wrapper.find('time').exists()).toBe(false)
  })

  it('shows a dash when the server does not report activity', () => {
    const wrapper = mount(UserLastActive, { props: {} })

    expect(wrapper.text()).toBe('—')
  })

  it('leaves out the name of a channel this build does not know', () => {
    const wrapper = mount(UserLastActive, {
      props: { at: now.getTime() / 1000 - 120, via: 'carrier-pigeon' },
    })

    expect(wrapper.text()).toBe('2 minutes ago')
  })
})
