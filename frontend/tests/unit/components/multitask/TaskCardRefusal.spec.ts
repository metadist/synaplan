import { describe, expect, it } from 'vitest'
import { mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import TaskCard from '@/components/multitask/TaskCard.vue'
import type { TaskCard as TaskCardModel } from '@/stores/taskCard'

const REFUSAL = 'I cannot do that. You switched this skill off. [Open Skills](/skills)'
const SENTENCE = 'I cannot do that. You switched this skill off.'

function mountCard(overrides: Partial<TaskCardModel>) {
  setActivePinia(createPinia())
  const card: TaskCardModel = {
    nodeId: 'n1',
    capability: 'email_me',
    kind: 'email',
    state: 'failed',
    ...overrides,
  }
  return mount(TaskCard, {
    props: { card },
    global: { stubs: { MessageText: true, TaskCardMedia: true, RouterLink: RouterLinkStub } },
  })
}

describe('TaskCard of a refused step', () => {
  it.each([
    ['failed', 'task-card-error'],
    ['skipped', 'task-card-skipped'],
  ] as const)('shows the sentence of a %s step and the link it ends with', (state, line) => {
    const wrapper = mountCard({ state, error: REFUSAL })

    expect(wrapper.get(`[data-testid="${line}"]`).text()).toBe(SENTENCE)
    const link = wrapper.getComponent(RouterLinkStub)
    expect(link.text()).toBe('Open Skills')
    expect(link.props('to')).toBe('/skills')
    expect(wrapper.text()).not.toContain('[')
  })

  it('keeps a link to another address as the text the step sent', () => {
    const error = 'Upload failed. [Fix it](https://example.com/skills)'
    const wrapper = mountCard({ error })

    expect(wrapper.get('[data-testid="task-card-error"]').text()).toBe(error)
    expect(wrapper.findComponent(RouterLinkStub).exists()).toBe(false)
  })

  it('shows the refusal in the details without brackets', async () => {
    const wrapper = mountCard({ error: REFUSAL, stepOutput: REFUSAL })
    await wrapper.get('[data-testid="task-card-details-toggle"]').trigger('click')

    const details = wrapper.get('[data-testid="task-card-details"]')
    expect(details.get('pre').text()).toBe(SENTENCE)
    expect(details.getComponent(RouterLinkStub).props('to')).toBe('/skills')
  })

  it('leaves the output of a step that worked alone', async () => {
    const wrapper = mountCard({ state: 'done', stepOutput: REFUSAL })
    await wrapper.get('[data-testid="task-card-details-toggle"]').trigger('click')

    expect(wrapper.get('[data-testid="task-card-details"] pre').text()).toBe(REFUSAL)
    expect(wrapper.findComponent(RouterLinkStub).exists()).toBe(false)
  })
})
