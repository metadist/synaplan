import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import RunCard from '@/components/chat/run/RunCard.vue'
import chat from '@/i18n/locales/en/chat.json'
import { emptyRunCard, type RunCardState } from '@/services/chat/run/runCard'
import { useChatRunsStore } from '@/stores/chatRuns'

const api = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(async () => []),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  stopChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => api)

const showError = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: showError }),
}))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const STARTED = Date.now() - 125_000

function mountCard(over: Partial<RunCardState> = {}, streaming = true) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const runs = useChatRunsStore()
  runs.cards[RUN] = { ...emptyRunCard(RUN, STARTED), chatId: 7, messageId: 42, ...over }
  const follow = vi.spyOn(runs, 'follow').mockImplementation(() => undefined)
  const unfollow = vi.spyOn(runs, 'unfollow').mockImplementation(() => undefined)

  const wrapper = mount(RunCard, {
    props: { messageId: 'local-1', storedMessageId: 42, chatId: null, streaming },
    global: {
      plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
    },
  })
  return { wrapper, runs, follow, unfollow }
}

beforeEach(() => {
  for (const mock of Object.values(api)) mock.mockClear()
  showError.mockClear()
})

describe('RunCard', () => {
  it('renders nothing for an answer without a run', () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper = mount(RunCard, {
      props: { messageId: 'local-1', storedMessageId: 5, chatId: null, streaming: false },
      global: {
        plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
      },
    })
    expect(wrapper.find('[data-testid="run-card"]').exists()).toBe(false)
  })

  it('shows the plan, the current step, the clock and Stop while the run works', () => {
    const { wrapper } = mountCard({
      plan: [
        { text: 'Read the two offers', state: 'done' },
        { text: 'Compare prices', state: 'in_progress' },
        { text: 'Write the comparison', state: 'pending' },
      ],
      activity: { kind: 'tool', tool: 'web_search' },
    })

    expect(wrapper.get('[data-testid="text-run-headline"]').text()).toBe('Working')
    expect(wrapper.get('[data-testid="text-run-elapsed"]').text()).toMatch(/^2:0\d$/)
    const items = wrapper.findAll('[data-testid="run-plan-item"]')
    expect(items.map((item) => item.attributes('data-state'))).toEqual([
      'done',
      'in_progress',
      'pending',
    ])
    expect(items[1].text()).toContain('Compare prices')
    expect(wrapper.get('[data-testid="text-run-activity"]').text()).toBe('Searching the web')
    expect(wrapper.find('[data-testid="text-run-summarized"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="btn-run-stop"]').text()).toBe('Stop')
  })

  it('shows the summarized line once the run folded its notes', () => {
    const { wrapper } = mountCard({ summarized: true })
    expect(wrapper.get('[data-testid="text-run-summarized"]').text()).toBe(
      'Conversation summarized'
    )
  })

  it('says it waits for the person instead of what it does', () => {
    const { wrapper } = mountCard({
      status: 'waiting_for_you',
      activity: { kind: 'tool', tool: 'web_search' },
    })
    expect(wrapper.get('[data-testid="text-run-headline"]').text()).toBe('Waiting for you')
    expect(wrapper.find('[data-testid="text-run-activity"]').exists()).toBe(false)
  })

  it('leaves the run to the stream while it streams and follows it afterwards', async () => {
    const { wrapper, follow, unfollow } = mountCard({}, true)
    expect(follow).not.toHaveBeenCalled()

    await wrapper.setProps({ streaming: false })
    expect(follow).toHaveBeenCalledWith(RUN)

    wrapper.unmount()
    expect(unfollow).toHaveBeenCalledWith(RUN)
  })

  it('asks the run to stop and disables the button meanwhile', async () => {
    api.stopChatRun.mockResolvedValueOnce({ status: 'running', stopping: true })
    const { wrapper } = mountCard()

    await wrapper.get('[data-testid="btn-run-stop"]').trigger('click')
    await flushPromises()

    expect(api.stopChatRun).toHaveBeenCalledWith(RUN)
    const button = wrapper.get('[data-testid="btn-run-stop"]')
    expect(button.attributes('disabled')).toBeDefined()
    expect(button.text()).toBe('Stopping…')
  })

  it('says so when Stop did not reach the server', async () => {
    api.stopChatRun.mockRejectedValueOnce(new Error('offline'))
    const { wrapper } = mountCard()

    await wrapper.get('[data-testid="btn-run-stop"]').trigger('click')
    await flushPromises()

    expect(showError).toHaveBeenCalledWith('The run could not be stopped. Try again.')
    expect(wrapper.get('[data-testid="btn-run-stop"]').attributes('disabled')).toBeUndefined()
  })

  it('folds to one line when the run is done and opens to its plan', async () => {
    const { wrapper } = mountCard(
      {
        status: 'completed',
        steps: 31,
        finishedAt: STARTED + 24 * 60_000,
        activity: null,
        cursor: 9,
        plan: [{ text: 'Write the comparison', state: 'done' }],
      },
      false
    )

    expect(wrapper.find('[data-testid="btn-run-stop"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Worked 24 min · Steps: 31')
    expect(wrapper.find('[data-testid="run-plan"]').exists()).toBe(false)

    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    expect(wrapper.get('[data-testid="run-plan"]').text()).toContain('Write the comparison')
  })

  it('reads the plan of a finished run when its line is opened', async () => {
    api.fetchChatRunEvents.mockResolvedValueOnce({
      status: 'stopped',
      events: [
        { seq: 1, event: 'plan.updated', data: { items: [{ text: 'Search', state: 'done' }] } },
        { seq: 2, event: 'run.ended', data: { status: 'stopped' } },
      ],
    })
    api.fetchChatRun.mockResolvedValueOnce({
      id: RUN,
      chatId: 7,
      messageId: 42,
      status: 'stopped',
      waitReason: null,
      reason: 'stopped_by_user',
      steps: 2,
      startedAt: Math.floor(STARTED / 1000),
      finishedAt: Math.floor(STARTED / 1000) + 31,
    })
    const { wrapper } = mountCard(
      { status: 'stopped', steps: 2, finishedAt: STARTED + 31_000, activity: null },
      false
    )
    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe(
      'Stopped after 31 s · Steps: 2'
    )

    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    await flushPromises()

    expect(api.fetchChatRunEvents).toHaveBeenCalledWith(RUN, 0)
    expect(wrapper.get('[data-testid="run-plan"]').text()).toContain('Search')
  })

  it('says so when a run has no plan to show', async () => {
    api.fetchChatRunEvents.mockResolvedValueOnce({ status: 'failed', events: [] })
    api.fetchChatRun.mockRejectedValueOnce(new Error('gone'))
    const { wrapper } = mountCard(
      { status: 'failed', finishedAt: STARTED + 5000, activity: null },
      false
    )
    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Ended early after 5 s')

    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-testid="text-run-no-plan"]').text()).toBe(
      'There is no plan to show for this run.'
    )
  })
})
