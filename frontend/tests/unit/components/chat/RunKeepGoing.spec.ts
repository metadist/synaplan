import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import RunKeepGoing from '@/components/chat/run/RunKeepGoing.vue'
import chat from '@/i18n/locales/en/chat.json'
import { ApiError } from '@/services/api/httpClient'
import { emptyRunCard, type RunCardState } from '@/services/chat/run/runCard'
import { useChatRunsStore } from '@/stores/chatRuns'

const api = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(async () => []),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  fetchChatRunSteps: vi.fn(),
  stopChatRun: vi.fn(),
  continueChatRun: vi.fn(),
  answerChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => api)

const history = vi.hoisted(() => ({ messages: [{ id: 'local-0' }, { id: 'local-1' }] }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))

const notify = vi.hoisted(() => ({ error: vi.fn() }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const BUTTON = '[data-testid="btn-run-keep-going"]'

function mountButton(over: Partial<RunCardState> = {}, busy = false) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const runs = useChatRunsStore()
  runs.cards[RUN] = {
    ...emptyRunCard(RUN, 1_800_000_000_000),
    chatId: 7,
    messageId: 42,
    status: 'stopped',
    continuable: true,
    ...over,
  }
  const wrapper = mount(RunKeepGoing, {
    props: { messageId: 'local-1', storedMessageId: 42, busy },
    global: {
      plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
    },
  })
  return { wrapper, runs }
}

beforeEach(() => {
  for (const mock of Object.values(api)) mock.mockReset()
  notify.error.mockReset()
  history.messages = [{ id: 'local-0' }, { id: 'local-1' }]
})

describe('RunKeepGoing', () => {
  it('offers Keep going under the last answer of a run that can go on', () => {
    const { wrapper } = mountButton()
    expect(wrapper.find(BUTTON).text()).toBe('Keep going')
  })

  it.each([
    ['the run cannot go on', { continuable: false }, false],
    ['the run still works', { status: 'running' as const }, false],
    ['the chat writes an answer', {}, true],
  ])('offers nothing when %s', (_, over, busy) => {
    const { wrapper } = mountButton(over, busy)
    expect(wrapper.find(BUTTON).exists()).toBe(false)
  })

  it('offers nothing under an answer that is not the last message', () => {
    history.messages = [{ id: 'local-1' }, { id: 'local-2' }]
    const { wrapper } = mountButton()
    expect(wrapper.find(BUTTON).exists()).toBe(false)
  })

  it('asks the server about a run it only saw end over the stream', async () => {
    const { wrapper, runs } = mountButton({ continuable: null })
    const settle = vi.spyOn(runs, 'settle')
    expect(wrapper.find(BUTTON).exists()).toBe(false)
    api.fetchChatRun.mockResolvedValue({
      id: RUN,
      chatId: 7,
      messageId: 42,
      status: 'stopped',
      waitReason: null,
      reason: 'stopped_by_user',
      steps: 2,
      startedAt: 1_800_000_000,
      finishedAt: 1_800_000_060,
      continuable: true,
      stopping: false,
    })
    await runs.settle(RUN)
    await flushPromises()
    expect(settle).toHaveBeenCalledWith(RUN)
    expect(wrapper.find(BUTTON).exists()).toBe(true)
  })

  it('starts the next run once, however often it is pressed', async () => {
    const { wrapper, runs } = mountButton()
    let done: () => void = () => undefined
    const keepGoing = vi.spyOn(runs, 'keepGoing').mockReturnValue(
      new Promise<void>((resolve) => {
        done = resolve
      })
    )
    await wrapper.find(BUTTON).trigger('click')
    expect(wrapper.find(BUTTON).attributes('disabled')).toBeDefined()
    await wrapper.find(BUTTON).trigger('click')
    done()
    await flushPromises()
    expect(keepGoing).toHaveBeenCalledTimes(1)
    expect(keepGoing).toHaveBeenCalledWith(RUN)
    expect(notify.error).not.toHaveBeenCalled()
  })

  it('says so when the answer cannot be continued any more', async () => {
    const { wrapper, runs } = mountButton()
    vi.spyOn(runs, 'keepGoing').mockRejectedValue(new ApiError(409, 'gone'))
    await wrapper.find(BUTTON).trigger('click')
    await flushPromises()
    expect(notify.error).toHaveBeenCalledWith(chat.chat.run.keepGoingGone)
  })

  it('asks to try again when the request failed', async () => {
    const { wrapper, runs } = mountButton()
    vi.spyOn(runs, 'keepGoing').mockRejectedValue(new Error('offline'))
    await wrapper.find(BUTTON).trigger('click')
    await flushPromises()
    expect(notify.error).toHaveBeenCalledWith(chat.chat.run.keepGoingFailed)
    expect(wrapper.find(BUTTON).exists()).toBe(true)
  })
})
