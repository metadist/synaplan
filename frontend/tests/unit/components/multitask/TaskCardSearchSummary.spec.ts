import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { Icon } from '@iconify/vue'
import TaskCard from '@/components/multitask/TaskCard.vue'
import type { TaskCard as TaskCardModel } from '@/stores/taskCard'

function mountSearchCard(capability: string) {
  setActivePinia(createPinia())
  const card: TaskCardModel = {
    nodeId: 'n1',
    capability,
    kind: 'search',
    state: 'done',
    query: 'invoice',
    resultsCount: 3,
  }
  return mount(TaskCard, {
    props: { card },
    global: { stubs: { MessageText: true, TaskCardMedia: true } },
  })
}

describe('TaskCard search summary', () => {
  it('names a mailbox search as one, with a mail icon', () => {
    const wrapper = mountSearchCard('email_search')

    expect(wrapper.get('[data-testid="task-card-search-summary"]').text()).toBe(
      'Searched your mailbox · 3 emails'
    )
    expect(wrapper.text()).not.toContain('web')
    expect(wrapper.findAllComponents(Icon)[0]?.props('icon')).toBe('heroicons:envelope')
  })

  it('keeps the web wording and globe for a web search', () => {
    const wrapper = mountSearchCard('web_search')

    expect(wrapper.get('[data-testid="task-card-search-summary"]').text()).toBe(
      'Searched the web · 3 sources'
    )
    expect(wrapper.findAllComponents(Icon)[0]?.props('icon')).toBe('mdi:web')
  })
})
