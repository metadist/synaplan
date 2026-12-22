import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import SkillsOverview from '@/components/config/SkillsOverview.vue'
import type { SkillOverview } from '@/services/api/skillsApi'

const { mockList, mockChoose, mockSuccess, mockError } = vi.hoisted(() => ({
  mockList: vi.fn(),
  mockChoose: vi.fn(),
  mockSuccess: vi.fn(),
  mockError: vi.fn(),
}))

vi.mock('@/services/api/skillsApi', () => ({
  skillsApi: { list: mockList, choose: mockChoose },
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: mockSuccess, error: mockError }),
}))

const overview = (calendar: SkillOverview['skills'][number]['choice'] = 'ask'): SkillOverview => ({
  success: true,
  approvalsEnabled: true,
  skills: [
    { skill: 'web_search', choice: null, choices: [], lockedBy: null },
    {
      skill: 'calendar_event',
      choice: calendar,
      choices: ['ask', 'always', 'off'],
      lockedBy: null,
    },
    { skill: 'save_to_folder', choice: 'off', choices: [], lockedBy: 'administrator' },
  ],
})

const mountPage = async () => {
  const wrapper = mount(SkillsOverview, { global: { stubs: { Icon: true } } })
  await flushPromises()
  return wrapper
}

describe('SkillsOverview', () => {
  beforeEach(() => {
    mockList.mockReset()
    mockChoose.mockReset()
    mockSuccess.mockReset()
    mockError.mockReset()
    mockList.mockResolvedValue(overview())
  })

  it('lists the skills that send or save with their choice, and the others without one', async () => {
    const wrapper = await mountPage()

    const deciding = wrapper.get('[data-testid="section-skills-deciding"]')
    expect(deciding.find('[data-testid="skill-row-calendar_event"]').exists()).toBe(true)
    expect(deciding.find('[data-testid="skill-row-web_search"]').exists()).toBe(false)
    expect(
      wrapper.get('[data-testid="btn-skill-calendar_event-ask"]').attributes('aria-pressed')
    ).toBe('true')
    expect(
      wrapper.get('[data-testid="btn-skill-calendar_event-always"]').attributes('aria-pressed')
    ).toBe('false')

    const others = wrapper.get('[data-testid="section-skills-others"]')
    expect(others.find('[data-testid="skill-row-web_search"]').exists()).toBe(true)
    expect(others.findAll('button')).toHaveLength(0)
  })

  it('saves a choice and shows what holds afterwards', async () => {
    mockChoose.mockResolvedValue(overview('always'))
    const wrapper = await mountPage()

    await wrapper.get('[data-testid="btn-skill-calendar_event-always"]').trigger('click')
    await flushPromises()

    expect(mockChoose).toHaveBeenCalledWith('calendar_event', 'always')
    expect(
      wrapper.get('[data-testid="btn-skill-calendar_event-always"]').attributes('aria-pressed')
    ).toBe('true')
    expect(mockSuccess).toHaveBeenCalledTimes(1)
  })

  it('does not save the choice that already holds', async () => {
    const wrapper = await mountPage()

    await wrapper.get('[data-testid="btn-skill-calendar_event-ask"]').trigger('click')

    expect(mockChoose).not.toHaveBeenCalled()
  })

  it('keeps the choice and says so when saving fails', async () => {
    mockChoose.mockRejectedValue(new Error('offline'))
    const wrapper = await mountPage()

    await wrapper.get('[data-testid="btn-skill-calendar_event-off"]').trigger('click')
    await flushPromises()

    expect(mockError).toHaveBeenCalledTimes(1)
    expect(
      wrapper.get('[data-testid="btn-skill-calendar_event-ask"]').attributes('aria-pressed')
    ).toBe('true')
  })

  it('offers no buttons for a skill someone else decided', async () => {
    const wrapper = await mountPage()

    const row = wrapper.get('[data-testid="skill-row-save_to_folder"]')
    expect(row.findAll('button')).toHaveLength(0)
    expect(wrapper.get('[data-testid="skill-state-save_to_folder"]').text()).not.toBe('')
  })

  it('says that nothing can ask while approvals are off', async () => {
    mockList.mockResolvedValue({ ...overview(), approvalsEnabled: false })
    const wrapper = await mountPage()

    expect(wrapper.find('[data-testid="skills-approvals-off"]').exists()).toBe(true)
  })

  it('offers a retry when the skills cannot be loaded', async () => {
    mockList.mockRejectedValueOnce(new Error('offline'))
    const wrapper = await mountPage()

    expect(wrapper.find('[data-testid="skills-failed"]').exists()).toBe(true)
    await wrapper.get('[data-testid="btn-skills-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="section-skills-deciding"]').exists()).toBe(true)
  })

  it('links to the desktop app on GitHub', async () => {
    const wrapper = await mountPage()

    const link = wrapper.get('[data-testid="link-skills-desktop-repo"]')
    expect(link.attributes('href')).toBe('https://github.com/metadist/synaplan-desktop')
    expect(link.attributes('rel')).toContain('noopener')
  })
})
