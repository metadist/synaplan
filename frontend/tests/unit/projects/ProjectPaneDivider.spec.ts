import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ProjectPaneDivider from '@/components/projects/ProjectPaneDivider.vue'
import { CHAT_WIDTH_MAX } from '@/composables/useProjectLayout'
import { englishI18n } from './fixtures'

function mountDivider() {
  return mount(ProjectPaneDivider, {
    props: { percent: 40, min: 30 },
    global: { plugins: [englishI18n()] },
  })
}

describe('ProjectPaneDivider', () => {
  it('says what it is and where it stands', () => {
    const divider = mountDivider().get('[data-testid="divider-project-panes"]')
    expect(divider.attributes('role')).toBe('separator')
    expect(divider.attributes('aria-orientation')).toBe('vertical')
    expect(divider.attributes('aria-label')).toBe('Width of the chat')
    expect(divider.attributes('aria-valuenow')).toBe('40')
    expect(divider.attributes('aria-valuemin')).toBe('30')
    expect(divider.attributes('aria-valuemax')).toBe(String(CHAT_WIDTH_MAX))
    expect(divider.attributes('tabindex')).toBe('0')
  })

  it('moves with the arrow keys and jumps with Home and End', async () => {
    const wrapper = mountDivider()
    const divider = wrapper.get('[data-testid="divider-project-panes"]')
    await divider.trigger('keydown', { key: 'ArrowLeft' })
    await divider.trigger('keydown', { key: 'ArrowRight' })
    await divider.trigger('keydown', { key: 'Home' })
    await divider.trigger('keydown', { key: 'End' })
    await divider.trigger('keydown', { key: 'a' })
    expect(wrapper.emitted('step')).toEqual([[-1], [1]])
    expect(wrapper.emitted('edge')).toEqual([['min'], ['max']])
  })

  it('follows the pointer only while it is held down', async () => {
    const wrapper = mountDivider()
    const divider = wrapper.get('[data-testid="divider-project-panes"]')
    await divider.trigger('pointermove', { clientX: 300 })
    expect(wrapper.emitted('move')).toBeUndefined()
    await divider.trigger('pointerdown', { button: 0, pointerId: 1 })
    await divider.trigger('pointermove', { clientX: 320 })
    await divider.trigger('pointerup', { pointerId: 1 })
    await divider.trigger('pointermove', { clientX: 400 })
    expect(wrapper.emitted('move')).toEqual([[320]])
  })

  it('leaves the other mouse buttons alone', async () => {
    const wrapper = mountDivider()
    const divider = wrapper.get('[data-testid="divider-project-panes"]')
    await divider.trigger('pointerdown', { button: 2, pointerId: 1 })
    await divider.trigger('pointermove', { clientX: 320 })
    expect(wrapper.emitted('move')).toBeUndefined()
  })
})
