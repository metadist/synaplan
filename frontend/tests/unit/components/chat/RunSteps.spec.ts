import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import RunSteps from '@/components/chat/run/RunSteps.vue'
import chat from '@/i18n/locales/en/chat.json'
import { emptyRunCard, type RunCardState } from '@/services/chat/run/runCard'
import type { RunStep } from '@/services/chat/run/runSteps'
import { useChatRunsStore } from '@/stores/chatRuns'

const api = vi.hoisted(() => ({
  fetchChatRuns: vi.fn(async () => []),
  fetchChatRun: vi.fn(),
  fetchChatRunEvents: vi.fn(),
  fetchChatRunMarks: vi.fn(),
  fetchChatRunSteps: vi.fn(),
  stopChatRun: vi.fn(),
}))
vi.mock('@/services/api/chatRunApi', () => api)

const RUN = '01M9CQHZ8TTZT4GDPKQEQMQR78'
const STARTED = 1_800_000_000_000

const search: RunStep = {
  kind: 'tool',
  seq: 4,
  tool: 'web_search',
  title: null,
  source: null,
  args: '{\n    "query": "current php version"\n}',
  result: 'Found 5 results',
  truncated: true,
  failed: false,
  unknown: false,
  declined: false,
  note: '',
  ms: 1200,
  chars: 9000,
}
const fetched: RunStep = {
  ...search,
  seq: 5,
  tool: 'web_fetch',
  args: '{"url": "https://php.net"}',
}
const app: RunStep = {
  ...search,
  seq: 9,
  tool: 'mcp__notion__fetch',
  title: 'notion-fetch',
  truncated: false,
  failed: true,
}
const TRAIL: RunStep[] = [
  { kind: 'thought', seq: 2, step: 1, ms: 4000, text: 'The person wants the newest version.' },
  { kind: 'said', seq: 3, text: 'I will look that up.' },
  search,
  fetched,
  { kind: 'plan', seq: 6, items: [{ text: 'Read the page', state: 'done' }] },
  { kind: 'summarized', seq: 7 },
  app,
]

function mountSteps(over: Partial<RunCardState> = {}, streaming = false) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const runs = useChatRunsStore()
  runs.cards[RUN] = { ...emptyRunCard(RUN, STARTED), chatId: 7, messageId: 42, ...over }
  const follow = vi.spyOn(runs, 'follow').mockImplementation(() => undefined)
  const unfollow = vi.spyOn(runs, 'unfollow').mockImplementation(() => undefined)
  vi.spyOn(runs, 'catchUp').mockResolvedValue(undefined)

  const wrapper = mount(RunSteps, {
    props: { messageId: 'local-1', storedMessageId: 42, chatId: null, streaming },
    global: {
      plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
      stubs: { RouterLink: RouterLinkStub },
    },
  })
  return { wrapper, runs, follow, unfollow }
}

/** The text as a person reads it: HTML shows any run of whitespace as one space. */
const words = (text: string): string => text.replace(/\s+/g, ' ')

const done = (over: Partial<RunCardState> = {}): Partial<RunCardState> => ({
  status: 'completed',
  finishedAt: STARTED + 66_000,
  steps: 4,
  trail: TRAIL,
  trailComplete: true,
  ...over,
})

beforeEach(() => {
  for (const mock of Object.values(api)) mock.mockClear()
})

describe('RunSteps', () => {
  it('renders nothing for an answer without a run', () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper = mount(RunSteps, {
      props: { messageId: 'local-1', storedMessageId: 5, chatId: null, streaming: false },
      global: {
        plugins: [pinia, createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
      },
    })
    expect(wrapper.find('[data-testid="run-steps"]').exists()).toBe(false)
  })

  it('says which questions were answered on the card and which with a message', async () => {
    const asked = (seq: number, byMessage: boolean, answer: string | null): RunStep => ({
      kind: 'asked',
      seq,
      byMessage,
      answers: [{ question: 'What is your budget?', answer }],
    })
    const { wrapper } = mountSteps(
      done({ trail: [asked(2, false, 'up to 500'), asked(3, false, null), asked(4, true, null)] })
    )
    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')

    const rows = wrapper.findAll('[data-testid="run-step-asked"]').map((row) => words(row.text()))
    expect(rows).toEqual([
      'What is your budget? up to 500',
      'What is your budget? Left to the AI',
      'What is your budget? Answered with a message',
    ])
  })

  it('keeps one folded line once the run is done and opens to its steps', async () => {
    const { wrapper } = mountSteps(done())

    const line = wrapper.get('[data-testid="btn-run-steps"]')
    expect(line.text()).toBe('Worked 1 min 6 s')
    expect(line.attributes('aria-expanded')).toBe('false')
    expect(wrapper.find('[data-testid="run-step-list"]').exists()).toBe(false)

    await line.trigger('click')

    expect(line.attributes('aria-expanded')).toBe('true')
    expect(wrapper.get('[data-testid="run-step-thought"]').text()).toBe('Thought 4 s')
    expect(wrapper.get('[data-testid="run-step-said"]').text()).toBe('I will look that up.')
    expect(words(wrapper.get('[data-testid="btn-run-group"]').text())).toBe(
      'Explored 1 search, 1 page'
    )
    expect(wrapper.get('[data-testid="run-step-plan"]').text()).toBe('Plan')
    expect(wrapper.get('[data-testid="run-step-summarized"]').text()).toBe(
      'Conversation summarized'
    )
    expect(words(wrapper.get('[data-testid="btn-run-tool"]').text())).toBe(
      'Ran notion-fetch failed'
    )

    await line.trigger('click')
    expect(wrapper.find('[data-testid="run-step-list"]').exists()).toBe(false)
  })

  it('says of a declined call that it did not happen, not that it was done or failed', async () => {
    const mail: RunStep = { ...search, seq: 5, tool: 'send_mail', args: '{}', declined: true }
    const between: RunStep = { kind: 'said', seq: 6, text: 'I changed the mail.' }
    const sent: RunStep = { ...mail, seq: 7, declined: false }
    const { wrapper } = mountSteps(done({ trail: [mail, between, sent] }))
    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')

    const rows = wrapper.findAll('[data-testid="btn-run-tool"]')
    expect(rows.map((row) => words(row.text()))).toEqual([
      'Mail not sent · not approved',
      'Sent a mail',
    ])
    expect(rows[0].html()).not.toContain('text-red-600')
  })

  it('says of a call that broke off that nobody knows, not that it failed', async () => {
    const mail: RunStep = { ...search, tool: 'send_mail', args: '{}', failed: true, unknown: true }
    const shown = async (trail: RunStep[], button: string): Promise<string> => {
      const { wrapper } = mountSteps(done({ trail }))
      await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
      return words(wrapper.get(`[data-testid="${button}"]`).text())
    }

    expect(await shown([mail], 'btn-run-tool')).toBe('Sent a mail · unclear whether it worked')
    expect(await shown([mail, { ...app, seq: 5 }], 'btn-run-group')).toBe(
      'Worked on 2 tools · 1 failed · 1 unclear'
    )
  })

  it('opens a declined call on a sentence and the note, not on a result', async () => {
    const mail: RunStep = { ...search, tool: 'send_mail', result: '', truncated: false }
    const opened = async (note: string) => {
      const { wrapper } = mountSteps(done({ trail: [{ ...mail, declined: true, note }] }))
      await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
      await wrapper.get('[data-testid="btn-run-tool"]').trigger('click')
      return wrapper
    }

    const noted = await opened('<b>Tomorrow</b>, please.')
    expect(noted.get('[data-testid="run-tool-declined"]').text()).toBe(chat.chat.run.notApproved)
    expect(words(noted.get('[data-testid="run-tool-note"]').text())).toBe(
      'Your note: <b>Tomorrow</b>, please.'
    )
    expect(noted.find('[data-testid="run-tool-result"]').exists()).toBe(false)
    expect(noted.text()).not.toContain(chat.chat.run.noResult)

    expect((await opened('')).find('[data-testid="run-tool-note"]').exists()).toBe(false)
  })

  it('counts declined calls of a group apart from what it did', async () => {
    const mail: RunStep = { ...search, seq: 5, tool: 'send_mail', args: '{}', declined: true }
    const group = async (trail: RunStep[]): Promise<string> => {
      const { wrapper } = mountSteps(done({ trail }))
      await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
      return words(wrapper.get('[data-testid="btn-run-group"]').text())
    }

    expect(await group([search, mail])).toBe('Explored 1 search · 1 not approved')
    expect(await group([mail, { ...mail, seq: 6 }])).toBe('2 not approved')
    expect(await group([search, mail, { ...app, seq: 6 }])).toBe(
      'Worked on 1 search, 1 tool · 1 failed · 1 not approved'
    )
  })

  it('opens a thought, the plan and a group of tool calls', async () => {
    const { wrapper } = mountSteps(done())
    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')

    await wrapper.get('[data-testid="run-step-thought"] button').trigger('click')
    expect(wrapper.get('[data-testid="run-step-thought-text"]').text()).toBe(
      'The person wants the newest version.'
    )

    await wrapper.get('[data-testid="run-step-plan"] button').trigger('click')
    expect(wrapper.get('[data-testid="run-plan"]').text()).toContain('Read the page')

    await wrapper.get('[data-testid="btn-run-group"]').trigger('click')
    const tools = wrapper.findAll('[data-testid="run-step-group"] [data-testid="btn-run-tool"]')
    expect(tools.map((tool) => words(tool.text()))).toEqual([
      'Searched the web current php version',
      'Read page https://php.net',
    ])
  })

  it('shows what went into a tool call and what came back, as plain text', async () => {
    const { wrapper } = mountSteps(
      done({ trail: [{ ...search, result: '<img src=x onerror=alert(1)>' }] })
    )
    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    expect(wrapper.find('[data-testid="run-tool-detail"]').exists()).toBe(false)

    await wrapper.get('[data-testid="btn-run-tool"]').trigger('click')

    expect(wrapper.get('[data-testid="run-tool-input"]').text()).toContain('current php version')
    expect(wrapper.get('[data-testid="run-tool-result"]').text()).toBe(
      '<img src=x onerror=alert(1)>'
    )
    expect(wrapper.find('[data-testid="run-tool-result"] img').exists()).toBe(false)
    expect(wrapper.get('[data-testid="run-tool-truncated"]').text()).toBe(
      'Shortened: only the start is shown.'
    )
  })

  it('shows the link of a refusal as a link, not as brackets and a path', async () => {
    const result =
      'I cannot do that. The tool "notion-fetch" is blocked in the permissions of this connection. [Change permission](/apps/notion?tab=permissions)'
    const { wrapper } = mountSteps(done({ trail: [{ ...app, result }] }))
    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    await wrapper.get('[data-testid="btn-run-tool"]').trigger('click')

    expect(wrapper.get('[data-testid="run-tool-result"]').text()).toBe(
      'I cannot do that. The tool "notion-fetch" is blocked in the permissions of this connection.'
    )
    const link = wrapper.getComponent(RouterLinkStub)
    expect(link.text()).toBe('Change permission')
    expect(link.props('to')).toBe('/apps/notion?tab=permissions')
  })

  it('is open and says Working while the run works, without a Stop of its own', async () => {
    const { wrapper } = mountSteps({ trail: [search] }, true)

    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Working')
    expect(wrapper.get('[data-testid="run-step-list"]').text()).toContain('Searched the web')
    expect(wrapper.find('[data-testid="btn-run-stop"]').exists()).toBe(false)

    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    expect(wrapper.find('[data-testid="run-step-list"]').exists()).toBe(false)
  })

  it('says what the tool that runs now does', () => {
    const { wrapper } = mountSteps({ calling: ['send_mail', 'web_search'] }, true)
    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Sending…')
    const waits = mountSteps({ calling: ['wait_for_media'] }, true).wrapper
    expect(waits.get('[data-testid="text-run-summary"]').text()).toBe(
      'Making pictures, films or speech'
    )
  })

  it('shows the bird at work below the steps, acting out the tool and filling with the plan', () => {
    const { wrapper } = mountSteps(
      {
        trail: [search],
        calling: ['web_fetch'],
        plan: [
          { text: 'Find the page', state: 'done' },
          { text: 'Read it', state: 'in_progress' },
          { text: 'Answer', state: 'pending' },
        ],
      },
      true
    )

    const strip = wrapper.get('[data-testid="run-working"]')
    expect(strip.attributes('data-scene')).toBe('read')
    const progress = strip.get('[data-testid="run-working-progress"]')
    expect(progress.attributes('role')).toBe('progressbar')
    expect(progress.attributes('aria-valuenow')).toBe('1')
    expect(progress.attributes('aria-valuemax')).toBe('3')
    expect(progress.attributes('aria-valuetext')).toBe('1 of 3 done')
    expect(progress.get('.rw-fill').attributes('style')).toContain('width: 50%')
  })

  it('lets the bird glide while the run keeps no plan, and think while it calls nothing', () => {
    const { wrapper } = mountSteps({}, true)
    const strip = wrapper.get('[data-testid="run-working"]')
    expect(strip.attributes('data-scene')).toBe('think')
    expect(strip.find('[data-testid="run-working-progress"]').exists()).toBe(false)
    expect(strip.find('.rw-glide').exists()).toBe(true)
  })

  it('counts the time the run has worked', async () => {
    vi.useFakeTimers({ now: STARTED + 42_000 })
    try {
      const { wrapper } = mountSteps({}, true)
      expect(wrapper.get('[data-testid="text-run-clock"]').text()).toBe('0:42')
      await vi.advanceTimersByTimeAsync(1000)
      expect(wrapper.get('[data-testid="text-run-clock"]').text()).toBe('0:43')
    } finally {
      vi.useRealTimers()
    }
  })

  it('has no bird at work while the run waits for its person or once it ended', () => {
    expect(
      mountSteps({ status: 'waiting_for_you', waitReason: 'question' })
        .wrapper.find('[data-testid="run-working"]')
        .exists()
    ).toBe(false)
    expect(
      mountSteps({ status: 'waiting_for_you', waitReason: 'media' })
        .wrapper.get('[data-testid="run-working"]')
        .attributes('data-scene')
    ).toBe('media')
    expect(mountSteps(done()).wrapper.find('[data-testid="run-working"]').exists()).toBe(false)
  })

  it('holds the bird still once Stop was asked for', () => {
    const { wrapper } = mountSteps({ calling: ['web_search'], stopping: true }, true)
    expect(wrapper.get('[data-testid="run-working"]').attributes('data-stopping')).toBe('')
  })

  it('says it waits for the person', () => {
    const { wrapper } = mountSteps({ status: 'waiting_for_you' })
    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Waiting for you')
  })

  it('says it makes media while it waits for its pictures, films or speech', () => {
    const { wrapper } = mountSteps({ status: 'waiting_for_you', waitReason: 'media' })
    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe(
      'Making pictures, films or speech'
    )
  })

  it('says it stops from the Stop until the run ended, whatever it was doing', () => {
    const making = mountSteps({ status: 'waiting_for_you', waitReason: 'media', stopping: true })
    expect(making.wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Stopping…')
    const calling = mountSteps({ calling: ['create_image'], stopping: true }, true)
    expect(calling.wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Stopping…')

    const ended = mountSteps(
      done({ status: 'stopped', finishedAt: STARTED + 3000, stopping: true })
    )
    expect(ended.wrapper.get('[data-testid="btn-run-steps"]').text()).toContain('Stopped after 3 s')
  })

  it('is a plain line when the run has no steps to show', () => {
    const { wrapper } = mountSteps(done({ steps: 0, trail: [], finishedAt: STARTED + 3000 }))

    const line = wrapper.get('[data-testid="btn-run-steps"]')
    expect(line.element.tagName).toBe('DIV')
    expect(line.text()).toBe('Worked 3 s')
    expect(api.fetchChatRunSteps).not.toHaveBeenCalled()
  })

  it('says how a run ended that did not complete', () => {
    expect(
      mountSteps(done({ status: 'stopped', finishedAt: STARTED + 31_000 }))
        .wrapper.get('[data-testid="text-run-summary"]')
        .text()
    ).toBe('Stopped after 31 s')
    expect(
      mountSteps(done({ status: 'interrupted', finishedAt: STARTED + 120_000 }))
        .wrapper.get('[data-testid="text-run-summary"]')
        .text()
    ).toBe('Ended early after 2 min')
  })

  it('reads the kept steps of a finished run that called tools', async () => {
    api.fetchChatRunSteps.mockResolvedValueOnce({
      status: 'completed',
      steps: [
        {
          seq: 4,
          event: 'tool.result',
          data: { tool: 'web_search', args: '{}', result: 'ok' },
          at: 1,
        },
      ],
    })
    const { wrapper } = mountSteps(done({ trail: [], trailComplete: false }))
    await flushPromises()

    expect(api.fetchChatRunSteps).toHaveBeenCalledWith(RUN)
    await wrapper.get('[data-testid="btn-run-steps"]').trigger('click')
    expect(wrapper.get('[data-testid="btn-run-tool"]').text()).toBe('Searched the web')
  })

  it('reads the steps of a run that was stopped after its first one', async () => {
    api.fetchChatRunSteps.mockResolvedValueOnce({
      status: 'stopped',
      steps: [{ seq: 2, event: 'thought', data: { step: 1, ms: 4000, text: 'Look.' }, at: 1 }],
    })
    const { wrapper } = mountSteps(
      done({ status: 'stopped', steps: 1, trail: [], trailComplete: false })
    )
    await flushPromises()

    expect(wrapper.get('[data-testid="btn-run-steps"]').element.tagName).toBe('BUTTON')
  })

  it('keeps its line when the steps cannot be read', async () => {
    api.fetchChatRunSteps.mockRejectedValueOnce(new Error('offline'))
    const { wrapper } = mountSteps(done({ trail: [], trailComplete: false }))
    await flushPromises()

    expect(wrapper.get('[data-testid="text-run-summary"]').text()).toBe('Worked 1 min 6 s')
  })

  it('leaves the run to the stream while it streams and follows it afterwards', async () => {
    const { wrapper, follow, unfollow } = mountSteps({}, true)
    expect(follow).not.toHaveBeenCalled()

    await wrapper.setProps({ streaming: false })
    expect(follow).toHaveBeenCalledWith(RUN)

    wrapper.unmount()
    expect(unfollow).toHaveBeenCalledWith(RUN)
  })
})
