import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ReasoningLevelIcon from '@/components/icons/ReasoningLevelIcon.vue'

const LEVELS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max']

const clipTop = (level: string): number => {
  const fill = mount(ReasoningLevelIcon, { props: { level } }).find(
    '[data-testid="reasoning-level-fill"]'
  )
  if (!fill.exists()) return 100
  const match = /inset\(([\d.]+)%/.exec(fill.attributes('style') ?? '')
  return match ? Number(match[1]) : Number.NaN
}

describe('ReasoningLevelIcon', () => {
  it('fills the brain further for every higher level', () => {
    const tops = LEVELS.map(clipTop)

    for (let i = 1; i < tops.length; i++) {
      expect(tops[i]).toBeLessThan(tops[i - 1] as number)
    }
  })

  it('draws an empty brain when reasoning is off and a full one at maximum', () => {
    const off = mount(ReasoningLevelIcon, { props: { level: 'none' } })
    expect(off.attributes('data-fill')).toBe('0.00')
    expect(off.find('[data-testid="reasoning-level-fill"]').exists()).toBe(false)
    expect(off.find('svg.lucide-brain').exists()).toBe(true)

    expect(clipTop('max')).toBe(0)
  })

  it('fills a third at medium and two thirds at high', () => {
    expect(mount(ReasoningLevelIcon, { props: { level: 'medium' } }).attributes('data-fill')).toBe(
      '0.33'
    )
    expect(mount(ReasoningLevelIcon, { props: { level: 'high' } }).attributes('data-fill')).toBe(
      '0.67'
    )
  })

  it('is hidden from screen readers, which hear the level in the label', () => {
    expect(mount(ReasoningLevelIcon, { props: { level: 'low' } }).attributes('aria-hidden')).toBe(
      'true'
    )
  })

  it('draws nothing for a level it does not know', () => {
    expect(mount(ReasoningLevelIcon, { props: { level: 'turbo' } }).html()).toBe('<!--v-if-->')
  })
})
