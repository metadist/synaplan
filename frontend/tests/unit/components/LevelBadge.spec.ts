import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import LevelBadge from '@/components/LevelBadge.vue'

/**
 * The badge shows the name of a level in the colour of that level. i18n is
 * the real plugin, registered for every spec in `tests/unit/setup.ts`.
 */
describe('LevelBadge', () => {
  it.each([
    ['EDU', 'EDU', 'badge-edu'],
    ['CORE', 'CORE', 'badge-core'],
    ['PRO', 'PRO', 'badge-pro'],
    ['LPRO', 'Legacy Pro', 'badge-lpro'],
    ['TEAM', 'Team', 'badge-team'],
    ['BUSINESS', 'Business', 'badge-business'],
  ])('shows %s as "%s" with the class %s', (level, name, badge) => {
    const wrapper = mount(LevelBadge, { props: { level } })

    expect(wrapper.text()).toBe(name)
    expect(wrapper.classes()).toEqual(['badge-level', badge])
  })

  it('shows a code it has no name for as it is, in the badge of the free level', () => {
    const wrapper = mount(LevelBadge, { props: { level: 'GOLD' } })

    expect(wrapper.text()).toBe('GOLD')
    expect(wrapper.classes()).toEqual(['badge-level', 'badge-new'])
  })

  it('keeps the test id the page gives it', () => {
    const wrapper = mount(LevelBadge, {
      props: { level: 'LPRO' },
      attrs: { 'data-testid': 'badge-current-level' },
    })

    expect(wrapper.attributes('data-testid')).toBe('badge-current-level')
  })
})
