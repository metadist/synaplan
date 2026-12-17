import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import RunQuestions from '@/components/chat/run/RunQuestions.vue'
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

const history = vi.hoisted(() => ({ messages: [{ id: 'local-1' }] }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))

const notify = vi.hoisted(() => ({ error: vi.fn() }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const KEY = `synaplan.runAnswers.${RUN}`
const SUBMIT = '[data-testid="btn-ask-user-submit"]'
const SKIP = '[data-testid="btn-ask-user-skip"]'
const OPTION = '[data-testid="input-ask-user-option-0"]'
const TEXT = '[data-testid="input-ask-user"]'
const POSITION = '[data-testid="text-run-question-position"]'
const BACK = '[data-testid="btn-run-question-previous"]'
const FORWARD = '[data-testid="btn-run-question-forward"]'

const QUESTIONS = [
  {
    id: 'budget',
    text: 'What is your budget?',
    options: ['up to 500', '500 to 1,000'],
    recommended: 1,
    allowText: true,
  },
  {
    id: 'width',
    text: 'How wide is the cut-out?',
    options: [],
    recommended: null,
    allowText: true,
  },
]

function mountQuestions(over: Partial<RunCardState> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const runs = useChatRunsStore()
  runs.cards[RUN] = {
    ...emptyRunCard(RUN, 1_800_000_000_000),
    chatId: 7,
    messageId: 42,
    status: 'waiting_for_you',
    questions: QUESTIONS,
    ...over,
  }
  const wrapper = mount(RunQuestions, {
    props: { run: runs.cards[RUN] },
    global: {
      plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
    },
  })
  return { wrapper, runs }
}

beforeEach(() => {
  for (const mock of Object.values(api)) mock.mockReset()
  notify.error.mockReset()
  sessionStorage.clear()
})

describe('RunQuestions', () => {
  it('walks the questions one at a time and sends the answers together', async () => {
    api.answerChatRun.mockResolvedValue({
      id: RUN,
      chatId: 7,
      messageId: 42,
      status: 'running',
      waitReason: null,
      reason: null,
      steps: 2,
      startedAt: 1_800_000_000,
      finishedAt: null,
      continuable: false,
      stopping: false,
      questions: null,
    })
    const { wrapper, runs } = mountQuestions()

    expect(wrapper.find(POSITION).text()).toBe('1 of 2')
    expect(wrapper.find(BACK).attributes('disabled')).toBeDefined()
    expect(wrapper.text()).toContain('What is your budget?')
    expect(wrapper.find(SUBMIT).text()).toBe('Next')
    expect(wrapper.find(SKIP).exists()).toBe(false)

    await wrapper.find('[data-testid="input-ask-user-option-1"]').setValue(true)
    await wrapper.find('form').trigger('submit')
    expect(api.answerChatRun).not.toHaveBeenCalled()

    expect(wrapper.find(POSITION).text()).toBe('2 of 2')
    expect(wrapper.find(FORWARD).attributes('disabled')).toBeDefined()
    expect(wrapper.find(SUBMIT).text()).toBe('Submit')
    await wrapper.find(TEXT).setValue('78 cm')
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(api.answerChatRun).toHaveBeenCalledWith(RUN, [
      { id: 'budget', option: 1, text: null, skipped: false },
      { id: 'width', option: null, text: '78 cm', skipped: false },
    ])
    expect(runs.cards[RUN].questions).toBeNull()
    expect(runs.cards[RUN].status).toBe('running')
    expect(sessionStorage.getItem(KEY)).toBeNull()
  })

  it('sends the answers once while they travel', async () => {
    api.answerChatRun.mockReturnValue(new Promise(() => undefined))
    const { wrapper } = mountQuestions({ questions: [QUESTIONS[0]] })

    expect(wrapper.find(POSITION).exists()).toBe(false)
    await wrapper.find(OPTION).setValue(true)
    await wrapper.find('form').trigger('submit')

    expect(api.answerChatRun).toHaveBeenCalledWith(RUN, [
      { id: 'budget', option: 0, text: null, skipped: false },
    ])
    // While the answers travel, a second press sends nothing.
    expect(wrapper.find(SUBMIT).attributes('disabled')).toBeDefined()
    await wrapper.find('form').trigger('submit')
    expect(api.answerChatRun).toHaveBeenCalledTimes(1)
  })

  it('goes on at the second question after a reload', async () => {
    const first = mountQuestions()
    await first.wrapper.find(OPTION).setValue(true)
    await first.wrapper.find('form').trigger('submit')
    first.wrapper.unmount()

    const { wrapper } = mountQuestions()

    expect(wrapper.find(POSITION).text()).toBe('2 of 2')
  })

  it('forgets answers kept for other questions', () => {
    sessionStorage.setItem(
      KEY,
      JSON.stringify({ at: 1, drafts: { colour: { option: 0, text: null } } })
    )

    const { wrapper } = mountQuestions()

    expect(wrapper.find(POSITION).text()).toBe('1 of 2')
  })

  it('goes back to an answer and shows it as it was picked', async () => {
    const { wrapper } = mountQuestions()

    await wrapper.find('[data-testid="input-ask-user-option-1"]').setValue(true)
    await wrapper.find(FORWARD).trigger('click')
    expect(wrapper.find(POSITION).text()).toBe('2 of 2')
    await wrapper.find(BACK).trigger('click')

    expect(wrapper.find(POSITION).text()).toBe('1 of 2')
    const picked = wrapper.find('[data-testid="input-ask-user-option-1"]').element
    expect((picked as HTMLInputElement).checked).toBe(true)
  })

  it('leaves a question passed without an answer to the run', async () => {
    api.answerChatRun.mockReturnValue(new Promise(() => undefined))
    const { wrapper } = mountQuestions()

    await wrapper.find('form').trigger('submit')
    expect(wrapper.find(POSITION).text()).toBe('2 of 2')
    await wrapper.find(TEXT).setValue('78 cm')
    await wrapper.find('form').trigger('submit')

    expect(api.answerChatRun).toHaveBeenCalledWith(RUN, [
      { id: 'budget', option: null, text: null, skipped: true },
      { id: 'width', option: null, text: '78 cm', skipped: false },
    ])
  })

  it('asks for an answer when none was given to any question', async () => {
    const { wrapper } = mountQuestions()

    await wrapper.find(FORWARD).trigger('click')
    await wrapper.find('form').trigger('submit')

    expect(api.answerChatRun).not.toHaveBeenCalled()
    expect(wrapper.find('[role="alert"]').exists()).toBe(true)
  })

  it('keeps the question and says so when the answers could not be sent', async () => {
    api.answerChatRun.mockRejectedValue(new ApiError(500, 'down'))
    const { wrapper, runs } = mountQuestions({ questions: [QUESTIONS[0]] })

    await wrapper.find(OPTION).setValue(true)
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(notify.error).toHaveBeenCalledWith('Your answers could not be sent. Try again.')
    expect(runs.cards[RUN].questions).not.toBeNull()
    expect(wrapper.find(SUBMIT).attributes('disabled')).toBeUndefined()
  })

  it('lets the questions leave when the run asks nothing any more', async () => {
    api.answerChatRun.mockRejectedValue(new ApiError(409, 'gone'))
    const { wrapper, runs } = mountQuestions({ questions: [QUESTIONS[0]] })

    await wrapper.find(OPTION).setValue(true)
    await wrapper.find('form').trigger('submit')
    await flushPromises()

    expect(notify.error).toHaveBeenCalledWith('This question is no longer open.')
    expect(runs.cards[RUN].questions).toBeNull()
  })
})
