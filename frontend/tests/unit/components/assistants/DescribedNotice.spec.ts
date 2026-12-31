import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import DescribedNotice from '@/components/assistants/DescribedNotice.vue'
import { useAgentBuilder, type OpenPoint } from '@/composables/useAgentBuilder'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import { emptyAgentDraft, type Agent } from '@/services/api/agentsApi'
import { inboundEmailHandlersApi } from '@/services/api/inboundEmailHandlersApi'
import { useAgentsStore } from '@/stores/agents'

const push = vi.fn()
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/services/api/inboundEmailHandlersApi', () => ({
  inboundEmailHandlersApi: { list: vi.fn() },
}))

const NOTICE = '[data-testid="notice-described-agent"]'

function mountNotice(openPoints: OpenPoint[], agent: Partial<Agent> = {}) {
  const store = useAgentsStore()
  store.current = {
    id: 12,
    slug: 'news',
    name: 'News',
    description: null,
    icon: '',
    status: 'draft',
    promptId: 9,
    parentId: null,
    source: 'manual',
    routable: false,
    publishedVersionId: null,
    draft: emptyAgentDraft(),
    createdAt: 1,
    updatedAt: 1,
    ...agent,
  }
  useAgentBuilder().setDescribed({ success: true, agentId: 12, openPoints, mail: null })
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema(loadAllMessages('en')) },
  })
  return { store, wrapper: mount(DescribedNotice, { global: { plugins: [i18n] } }) }
}

describe('DescribedNotice', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    push.mockReset()
    vi.mocked(inboundEmailHandlersApi.list).mockResolvedValue([])
  })

  afterEach(() => useAgentBuilder().setDescribed(null))

  it('says what to do next until the agent is in use', async () => {
    const { store, wrapper } = mountNotice([])
    expect(wrapper.get(NOTICE).text()).toContain('try it, then activate it')

    store.current = { ...store.current!, status: 'published' }
    await wrapper.vm.$nextTick()
    expect(wrapper.find(NOTICE).exists()).toBe(false)
  })

  it('stays away from every other agent', () => {
    expect(mountNotice([], { id: 13 }).wrapper.find(NOTICE).exists()).toBe(false)
  })

  it.each([
    ['as_typed', 'as you wrote it'],
    ['allowance_used', 'no messages or budget left'],
    ['closest_times', 'The closest ones are set'],
    ['no_schedules', 'cannot work on their own'],
    ['connect_mailbox', 'none is connected yet'],
    ['choose_mailbox', 'which mailbox to watch'],
    ['add_sender', 'Add the address under “From”'],
    ['result_in_chat', 'not sent by mail'],
  ] as const)('says what is open: %s', (point, text) => {
    const { wrapper } = mountNotice([point])
    expect(wrapper.get(`[data-testid="text-open-point-${point}"]`).text()).toContain(text)
  })

  it.each([
    ['active', 'choose_mailbox'],
    ['inactive', 'connect_mailbox'],
  ])('asks what is left once a mailbox is there and %s', async (status, point) => {
    vi.mocked(inboundEmailHandlersApi.list).mockResolvedValue([{ id: '7', status }] as never)
    const { wrapper } = mountNotice(['connect_mailbox', 'add_sender'])
    await flushPromises()
    expect(useAgentBuilder().described.value?.openPoints).toEqual([point, 'add_sender'])
    expect(wrapper.find(`[data-testid="text-open-point-${point}"]`).exists()).toBe(true)
  })

  it('leads to the mailboxes and to the form that chooses one', async () => {
    const { wrapper } = mountNotice(['connect_mailbox'])
    await wrapper.get('[data-testid="btn-described-connect-mailbox"]').trigger('click')
    expect(push).toHaveBeenCalledWith('/apps/mailbox')

    const { mailFormRequests } = useAgentBuilder()
    const before = mailFormRequests.value
    await wrapper.get('[data-testid="btn-described-choose-mailbox"]').trigger('click')
    expect(mailFormRequests.value).toBe(before + 1)
  })
})
