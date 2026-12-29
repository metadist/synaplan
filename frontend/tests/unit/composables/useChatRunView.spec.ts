import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useChatRunView } from '@/composables/useChatRunView'
import { emptyRunCard, type RunStatus } from '@/services/chat/run/runCard'
import { useChatRunsStore } from '@/stores/chatRuns'
import type { Message, Part } from '@/stores/history'

const api = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  fetchChatRunSteps: vi.fn(),
  stopChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => api)

const chats = vi.hoisted(() => ({ activeChatId: 7 as number | null }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))

const showError = vi.hoisted(() => vi.fn())
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: showError }),
}))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'

function answer(content: string): Message {
  return {
    id: 'local-1',
    role: 'assistant',
    backendMessageId: 42,
    parts: [
      { type: 'text', content, partId: 'p1' },
      { type: 'code', content: 'echo 1' },
    ],
  } as Message
}

function run(status: RunStatus = 'completed') {
  const runs = useChatRunsStore()
  runs.cards[RUN] = { ...emptyRunCard(RUN, 0), chatId: 7, messageId: 42, status }
  return runs.cards[RUN]
}

beforeEach(() => {
  for (const mock of Object.values(api)) mock.mockReset()
  showError.mockClear()
  chats.activeChatId = 7
  setActivePinia(createPinia())
})

describe('the answer the chat shows for a run', () => {
  it('leaves an answer without a run, or without interim sentences, as it is', () => {
    const { answerParts } = useChatRunView()
    const message = answer('PHP 8.6 is current.')

    expect(answerParts(message)).toBe(message.parts)
    run()
    expect(answerParts(message)).toBe(message.parts)
    expect(answerParts({ ...message, role: 'user' })).toBe(message.parts)
  })

  it('takes what the run said between its steps off the answer', () => {
    run().trail = [{ kind: 'said', seq: 2, text: 'I will look that up.' }]
    const { answerParts } = useChatRunView()
    const message = answer('I will look that up.\n\nPHP 8.6 is current.')

    const parts = answerParts(message)

    expect(parts[0]).toEqual({ type: 'text', content: 'PHP 8.6 is current.', partId: 'p1' })
    expect(parts[1]).toBe(message.parts[1])
    expect(message.parts[0].content).toBe('I will look that up.\n\nPHP 8.6 is current.')
    expect(answerParts(message)).toBe(parts)
  })

  it('drops the text part when the run has only said that sentence so far', () => {
    run('running').trail = [{ kind: 'said', seq: 2, text: 'I will look that up.' }]
    const { answerParts } = useChatRunView()

    expect(answerParts(answer('I will look that up.'))).toEqual([
      { type: 'code', content: 'echo 1' },
    ])
  })
})

describe('an answer whose thoughts stand before its words', () => {
  it('takes the interim sentence off behind the thoughts, and shows no bubble while the run waits', () => {
    run('waiting_for_you').trail = [{ kind: 'said', seq: 2, text: 'I need two things from you.' }]
    const view = useChatRunView()
    const thought: Part = { type: 'thinking', content: 'They did not name a budget.' }
    const message = {
      ...answer(''),
      parts: [thought, { type: 'text', content: 'I need two things from you.' }],
    } as Message

    expect(view.answerParts(message)).toEqual([thought])
    expect(view.stepsOnly(message)).toBe(true)
  })
})

describe('the first thought of a run', () => {
  const thought: Part = { type: 'thinking', content: 'They did not name a budget.' }
  const message = (): Message =>
    ({ ...answer(''), parts: [thought, { type: 'text', content: 'Two offers fit.' }] }) as Message
  const firstThought = { kind: 'thought' as const, seq: 2, step: 1, ms: 4000, text: 'No budget.' }

  it('stands in the step list only, once the run lists it', () => {
    run('running').trail = [firstThought]
    const { answerParts } = useChatRunView()
    const shown = message()

    const parts = answerParts(shown)

    expect(parts).toEqual([{ type: 'text', content: 'Two offers fit.' }])
    expect(answerParts(shown)).toBe(parts)
  })

  it.each([
    ['only a plan', { kind: 'plan' as const, seq: 2, items: [] }],
    ['only a later thought', { ...firstThought, step: 2 }],
    ['the first thought without its words', { ...firstThought, text: '' }],
  ])('stays above the answer while the list has %s', (_name, step) => {
    run('running').trail = [step]
    const shown = message()

    expect(useChatRunView().answerParts(shown)).toBe(shown.parts)
  })

  it('is no field of its own when it has no word: its clock runs on through the run', () => {
    run('running')
    const shown = message()
    shown.parts[0] = { ...thought, content: '' }

    expect(useChatRunView().answerParts(shown)).toEqual([
      { type: 'text', content: 'Two offers fit.' },
    ])
  })

  it('leaves with the steps of its run when another run goes on', () => {
    run('running').tookOver = true

    expect(useChatRunView().answerParts(message())).toEqual([
      { type: 'text', content: 'Two offers fit.' },
    ])
  })

  it('shows a part that joins the answer later', () => {
    run('running').trail = [firstThought]
    const { answerParts } = useChatRunView()
    const shown = message()
    answerParts(shown)

    shown.parts.push({ type: 'code', content: 'echo 1' })

    expect(answerParts(shown)).toHaveLength(2)
  })
})

describe('a run its person stopped', () => {
  it('shows no bubble when it had not answered yet', () => {
    run('stopped')

    expect(useChatRunView().stepsOnly({ ...answer(''), parts: [] } as Message)).toBe(true)
    expect(
      useChatRunView().stepsOnly({
        ...answer(''),
        parts: [{ type: 'text', content: '' }],
      } as Message)
    ).toBe(true)
  })

  it('keeps the bubble for what it had written', () => {
    run('stopped')

    expect(useChatRunView().stepsOnly(answer('Half an answer'))).toBe(false)
  })

  it.each(['running', 'waiting_for_you', 'queued'] as const)(
    'shows no bubble while a %s run has no word of its answer yet',
    (status) => {
      run(status)

      expect(useChatRunView().stepsOnly({ ...answer(''), parts: [] } as Message)).toBe(true)
      expect(
        useChatRunView().stepsOnly({ ...answer(''), parts: [], isStreaming: true } as Message)
      ).toBe(true)
      expect(useChatRunView().stepsOnly(answer('The first words'))).toBe(false)
    }
  )

  it('keeps the bubble of an answer that failed', () => {
    run('running')

    expect(
      useChatRunView().stepsOnly({ ...answer(''), parts: [], errorReason: 'failed' } as Message)
    ).toBe(false)
  })

  it('keeps the bubble of every other answer', () => {
    expect(useChatRunView().stepsOnly({ ...answer(''), parts: [] } as Message)).toBe(false)
    run('completed')
    expect(useChatRunView().stepsOnly({ ...answer(''), parts: [] } as Message)).toBe(false)
  })
})

describe('Stop in the composer for a run without a stream', () => {
  it('stops the run that works in the open chat', async () => {
    run('running')
    api.stopChatRun.mockResolvedValueOnce({ status: 'running', stopping: true })
    const { working, stop } = useChatRunView()

    expect(working.value).toBe(true)
    await stop()

    expect(api.stopChatRun).toHaveBeenCalledWith(RUN)
  })

  it('has nothing to stop when no run works there', async () => {
    run('completed')
    const { working, stop } = useChatRunView()

    expect(working.value).toBe(false)
    await stop()

    expect(api.stopChatRun).not.toHaveBeenCalled()
  })

  it('says so when Stop did not reach the server', async () => {
    run('running')
    api.stopChatRun.mockRejectedValueOnce(new Error('offline'))
    const { stop } = useChatRunView()

    await stop()

    expect(showError).toHaveBeenCalledWith('chat.run.stopFailed')
  })
})
