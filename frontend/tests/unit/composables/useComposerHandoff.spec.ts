import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, reactive, ref } from 'vue'
import {
  useComposerQueryHandoff,
  useSearchAskHandoff,
  type HandoffComposer,
} from '@/composables/useComposerHandoff'

const route = reactive({ path: '/', query: {} as Record<string, unknown> })
const router = {
  replace: vi.fn(async (to: { query: Record<string, unknown> }) => {
    route.query = to.query
  }),
}
const search = reactive({
  pendingAsk: null as string | null,
  takePendingAsk: vi.fn(() => {
    const text = search.pendingAsk
    search.pendingAsk = null
    return text
  }),
})
const warning = vi.fn()

vi.mock('vue-router', () => ({ useRoute: () => route, useRouter: () => router }))
vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ warning }) }))
vi.mock('@/stores/smartSearch', () => ({ useSmartSearchStore: () => search }))

function composerStub(sent = true): HandoffComposer {
  return {
    armSummarize: vi.fn(),
    setInputText: vi.fn(),
    submitText: vi.fn(async () => sent),
  }
}

function host(setup: () => void) {
  return mount(defineComponent({ setup: () => (setup(), () => null) }))
}

/** Mounts with no composer yet, then lets it appear, as the view does. */
async function withComposer(input: HandoffComposer) {
  const composer = ref<HandoffComposer | null>(null)
  host(() => useComposerQueryHandoff(composer))
  composer.value = input
  await flushPromises()
}

describe('useComposerQueryHandoff', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    route.query = {}
  })

  it('puts ?prefill= into the composer as a draft and never sends it', async () => {
    route.query = { prefill: '/image a cat', send: '1', keep: 'x' }
    const input = composerStub()
    await withComposer(input)
    expect(input.setInputText).toHaveBeenCalledWith('/image a cat')
    expect(input.submitText).not.toHaveBeenCalled()
    expect(route.query).toEqual({ keep: 'x' })
  })

  it.each([
    ['/search our prices', 'our prices'],
    ['/search ', '/search '],
    ['<pasted-content>x</pasted-content>/search our prices', 'x/search our prices'],
    ['/docs \0/search our prices', 'our prices'],
    ['Is /search a command?', 'Is /search a command?'],
  ])('takes no web search from the words of a link: %j', async (prefill, draft) => {
    route.query = { prefill }
    const input = composerStub()
    await withComposer(input)
    expect(input.setInputText).toHaveBeenCalledWith(draft)
  })

  it('waits for the composer before using the prefill', async () => {
    route.query = { prefill: 'hello' }
    const composer = ref<HandoffComposer | null>(null)
    host(() => useComposerQueryHandoff(composer))
    await flushPromises()
    expect(router.replace).not.toHaveBeenCalled()
    const input = composerStub()
    composer.value = input
    await flushPromises()
    expect(input.setInputText).toHaveBeenCalledWith('hello')
  })

  it('arms the summary tool for ?tool=summarize and drops the parameter', async () => {
    route.query = { tool: ['other', 'summarize'] }
    const input = composerStub()
    await withComposer(input)
    expect(input.armSummarize).toHaveBeenCalledTimes(1)
    expect(route.query).toEqual({})
  })
})

describe('useSearchAskHandoff', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    search.pendingAsk = null
  })

  it('opens the thread and sends the question', async () => {
    const input = composerStub()
    const openThread = vi.fn(async () => true)
    host(() => useSearchAskHandoff(ref(input), openThread))
    search.pendingAsk = 'What is new?'
    await flushPromises()
    expect(openThread).toHaveBeenCalled()
    expect(input.submitText).toHaveBeenCalledWith('What is new?')
    expect(warning).not.toHaveBeenCalled()
  })

  it('keeps a slash command as a draft', async () => {
    const input = composerStub()
    const openThread = vi.fn(async () => true)
    host(() => useSearchAskHandoff(ref(input), openThread))
    search.pendingAsk = '/image a cat'
    await flushPromises()
    expect(input.setInputText).toHaveBeenCalledWith('/image a cat')
    expect(input.submitText).not.toHaveBeenCalled()
    expect(openThread).not.toHaveBeenCalled()
    expect(warning).toHaveBeenCalledWith('search.palette.ask.commandDraft')
  })

  it('keeps the question as a draft when no thread opens', async () => {
    const input = composerStub()
    host(() => useSearchAskHandoff(ref(input), async () => false))
    search.pendingAsk = 'Hi'
    await flushPromises()
    expect(input.setInputText).toHaveBeenCalledWith('Hi')
    expect(input.submitText).not.toHaveBeenCalled()
    expect(warning).toHaveBeenCalledWith('search.palette.ask.notSent')
  })

  it('waits for the composer before sending the question', async () => {
    const composer = ref<HandoffComposer | null>(null)
    host(() => useSearchAskHandoff(composer, async () => true))
    search.pendingAsk = 'Later'
    await flushPromises()
    expect(search.takePendingAsk).not.toHaveBeenCalled()
    const input = composerStub()
    composer.value = input
    await flushPromises()
    expect(input.submitText).toHaveBeenCalledWith('Later')
  })

  it('sends a question that arrives while the previous one is still on its way', async () => {
    const input = composerStub()
    let releaseThread: (opened: boolean) => void = () => {}
    const openThread = vi
      .fn<() => Promise<boolean>>()
      .mockImplementationOnce(() => new Promise((resolve) => (releaseThread = resolve)))
      .mockResolvedValue(true)
    host(() => useSearchAskHandoff(ref(input), openThread))
    search.pendingAsk = 'First'
    await flushPromises()
    search.pendingAsk = 'Second'
    await flushPromises()
    releaseThread(true)
    await flushPromises()
    expect(input.submitText).toHaveBeenNthCalledWith(1, 'First')
    expect(input.submitText).toHaveBeenNthCalledWith(2, 'Second')
  })

  it('says so when the composer refuses to send', async () => {
    const input = composerStub(false)
    host(() => useSearchAskHandoff(ref(input), async () => true))
    search.pendingAsk = 'Hi'
    await flushPromises()
    expect(warning).toHaveBeenCalledWith('search.palette.ask.notSent')
  })
})
