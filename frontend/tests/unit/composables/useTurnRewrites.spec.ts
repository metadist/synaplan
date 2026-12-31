import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import type { StandingChoice } from '@/components/chat/composerHandle'
import type { Message } from '@/stores/history'

const auth = reactive({ isAuthenticated: true })
const chats = reactive({ activeChatId: 4 as number | null })
const incognito = reactive({ active: false })
const history = reactive({
  messages: [] as Message[],
  loadMessages: vi.fn(async () => {}),
  markSuperseded: vi.fn(),
  clearMessageError: vi.fn(),
  applySavedEdit: vi.fn(),
})
const api = {
  linkTurn: vi.fn(async () => {}),
  selectVersion: vi.fn(async () => {}),
  answerAskUser: vi.fn(async () => {}),
}
const push = vi.fn(async () => {})
const showError = vi.fn()

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ error: showError }),
}))
vi.mock('@/services/api', () => ({ chatApi: api }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))

const { useTurnRewrites, useVersionLinks } = await import('@/composables/useTurnRewrites')

function question(id: string, text: string, files: number[] = []): Message {
  return {
    id,
    role: 'user',
    parts: [{ type: 'text', content: text }],
    files: files.map((fileId) => ({ id: fileId })),
  } as unknown as Message
}

function answer(id: string, backendMessageId?: number, over: Partial<Message> = {}): Message {
  return { id, role: 'assistant', parts: [], backendMessageId, ...over } as Message
}

function setup(over: { canRewrite?: boolean; guest?: boolean; choice?: StandingChoice } = {}) {
  const options = {
    canRewrite: () => over.canRewrite ?? true,
    isGuest: () => over.guest ?? false,
    standingChoice: () => over.choice ?? {},
    stream: vi.fn(async () => {}),
    stopAudio: vi.fn(),
  }
  return { rewrites: useTurnRewrites(options), options }
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

beforeEach(() => {
  vi.clearAllMocks()
  auth.isAuthenticated = true
  chats.activeChatId = 4
  incognito.active = false
  history.messages = [question('q1', 'First', [3, 0]), answer('a1', 11)]
})

const PASTED = '<pasted-content>\n/search our prices\n</pasted-content>'

/** A question about a pasted mail; without a text it is the mail alone. */
function pastedQuestion(id: string, text = ''): Message {
  const typed = question(id, text, [3])
  return {
    ...typed,
    parts: [
      { type: 'pastedText', content: '/search our prices' },
      ...(text === '' ? [] : typed.parts),
    ],
  }
}

describe('useTurnRewrites', () => {
  it('asks again with the picked model, the question files, and a version link', async () => {
    const { rewrites, options } = setup()
    await rewrites.again(11, 9)
    expect(options.stopAudio).toHaveBeenCalled()
    expect(history.markSuperseded).toHaveBeenCalledWith('a1')
    expect(options.stream).toHaveBeenCalledWith('First', {
      modelId: 9,
      isAgain: true,
      fileIds: [3],
      linkVersion: { kind: 'again', previousId: 11 },
    })
  })

  it('asks again without a model so the backend classifies the turn again', async () => {
    const { rewrites, options } = setup()
    await rewrites.again(11)
    expect(options.stream).toHaveBeenCalledWith('First', {
      fileIds: [3],
      linkVersion: { kind: 'again', previousId: 11 },
    })
  })

  it('asks again with the web search the question was asked with', async () => {
    history.messages = [
      { ...question('q1', 'Transfer tax in Brandenburg'), webSearch: { enabled: true } },
      answer('a1', 11),
    ]
    const { rewrites, options } = setup()
    await rewrites.again(11)
    expect(options.stream).toHaveBeenCalledWith('Transfer tax in Brandenburg', {
      webSearch: true,
      fileIds: [],
      linkVersion: { kind: 'again', previousId: 11 },
    })

    options.stream.mockClear()
    await rewrites.regenerate(history.messages[1], { id: 2 } as never)
    expect(options.stream).toHaveBeenCalledWith('Transfer tax in Brandenburg', {
      modelId: 2,
      isAgain: true,
      webSearch: true,
    })
  })

  it('asks again without the web when the question had only search results', async () => {
    history.messages = [
      { ...question('q1', 'First'), webSearch: { query: 'first', resultsCount: 3 } },
      answer('a1', 11),
    ]
    const { rewrites, options } = setup()
    await rewrites.again(11)
    expect(options.stream).toHaveBeenCalledWith('First', {
      fileIds: [],
      linkVersion: { kind: 'again', previousId: 11 },
    })
  })

  it('finds the failed answer without a saved id', async () => {
    history.messages = [question('q1', 'First'), answer('a1', undefined, { errorReason: 'x' })]
    const { rewrites, options } = setup()
    await rewrites.again(0)
    expect(history.markSuperseded).toHaveBeenCalledWith('a1')
    expect(options.stream).toHaveBeenCalledWith('First', { fileIds: [], linkVersion: undefined })
  })

  it('sends a signed-out user to the login page instead', async () => {
    auth.isAuthenticated = false
    const { rewrites, options } = setup()
    await rewrites.again(11)
    expect(showError).toHaveBeenCalledWith('auth.sessionExpired')
    expect(push).toHaveBeenCalledWith({ name: 'login', query: { reason: 'session_expired' } })
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('does nothing while the transcript is read-only', async () => {
    const { rewrites, options } = setup({ canRewrite: false })
    await rewrites.again(11)
    await rewrites.regenerate(history.messages[1], { id: 2 } as never)
    await rewrites.retry(history.messages[0])
    await rewrites.followUpStep('More')
    await rewrites.retryStep({ prompt: 'p', modelId: 2 })
    await rewrites.editQuestion(
      { ...question('q1', 'First'), backendMessageId: 10 } as Message,
      'B'
    )
    await rewrites.selectVersion(11, 'answer')
    await rewrites.answerAskUser(history.messages[1], { nodeId: 'n1', answer: 'Y', skip: false })
    expect(options.stream).not.toHaveBeenCalled()
    expect(history.applySavedEdit).not.toHaveBeenCalled()
    expect(api.selectVersion).not.toHaveBeenCalled()
    expect(api.answerAskUser).not.toHaveBeenCalled()
  })

  it('does nothing for an answer without a question', async () => {
    history.messages = [answer('a1', 11)]
    const { rewrites, options } = setup()
    await rewrites.again(11)
    await rewrites.regenerate(history.messages[0], { id: 2 } as never)
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('regenerates with a model and retries without adding a question', async () => {
    const { rewrites, options } = setup()
    await rewrites.regenerate(history.messages[1], { id: 2 } as never)
    expect(options.stream).toHaveBeenCalledWith('First', { modelId: 2, isAgain: true })
    await rewrites.retry(history.messages[0])
    expect(history.clearMessageError).toHaveBeenCalledWith('q1')
    expect(options.stream).toHaveBeenLastCalledWith('First', { fileIds: [3], asksAi: true })
  })

  it.each([
    ['', PASTED],
    ['Is this right?', `${PASTED}\n\nIs this right?`],
  ])('asks a pasted question again as it was sent: %j', async (text, sent) => {
    const asked = pastedQuestion('q1', text)
    history.messages = [asked, answer('a1', 11)]
    const { rewrites, options } = setup()

    await rewrites.again(11)
    expect(options.stream).toHaveBeenLastCalledWith(sent, expect.objectContaining({ fileIds: [3] }))
    await rewrites.regenerate(history.messages[1], { id: 2 } as never)
    expect(options.stream).toHaveBeenLastCalledWith(sent, { modelId: 2, isAgain: true })
    await rewrites.retry(asked)
    expect(options.stream).toHaveBeenLastCalledWith(sent, { fileIds: [3], asksAi: true })
    expect(options.stream).toHaveBeenCalledTimes(3)
  })

  it('keeps what was pasted with a question whose text is edited', async () => {
    const { rewrites, options } = setup()
    await rewrites.editQuestion(pastedQuestion('q1', 'Is this right?'), 'Is this wrong?')
    expect(history.applySavedEdit).toHaveBeenCalledWith('q1', 'Is this wrong?')
    expect(options.stream).toHaveBeenCalledWith(
      `${PASTED}\n\nIs this wrong?`,
      expect.objectContaining({ fileIds: [3] })
    )
  })

  it('does not retry a question without words', async () => {
    const { rewrites, options } = setup()
    await rewrites.retry({ ...question('q1', '', [3]) })
    expect(history.clearMessageError).not.toHaveBeenCalled()
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('retries after a limit with the files and what the composer shows', async () => {
    const { rewrites, options } = setup({ choice: { modelId: 7, includeReasoning: true } })
    await rewrites.retry(history.messages[0])
    expect(options.stream).toHaveBeenCalledWith('First', {
      modelId: 7,
      includeReasoning: true,
      fileIds: [3],
      asksAi: true,
    })
  })

  it('retries and edits with the web search the question was asked with', async () => {
    const asked = { ...question('q1', 'First'), webSearch: { enabled: true } } as Message
    history.messages = [asked]
    const { rewrites, options } = setup()
    await rewrites.retry(asked)
    expect(options.stream).toHaveBeenLastCalledWith('First', {
      webSearch: true,
      fileIds: [],
      asksAi: true,
    })
    await rewrites.editQuestion(asked, 'Better')
    expect(options.stream).toHaveBeenLastCalledWith('Better', {
      webSearch: true,
      linkVersion: undefined,
    })
  })

  it('retries with the files of the question itself, not of one asked before it', async () => {
    const { rewrites, options } = setup()
    history.messages = [
      question('q1', 'Earlier', [8]),
      answer('a1', 11),
      question('q2', 'Now', [3]),
    ]
    await rewrites.retry(history.messages[2])
    expect(options.stream).toHaveBeenLastCalledWith('Now', { fileIds: [3], asksAi: true })
    history.messages = [question('q1', 'Earlier', [8]), answer('a1', 11), question('q2', 'Now')]
    await rewrites.retry(history.messages[2])
    expect(options.stream).toHaveBeenLastCalledWith('Now', { fileIds: [], asksAi: true })
  })

  it('sends a plan step follow-up with the plan question files, never for a guest', async () => {
    history.messages = [question('q1', 'Plan', [5]), answer('a1', 11, { taskPlan: {} as never })]
    const { rewrites, options } = setup()
    await rewrites.followUpStep('  Next  ')
    expect(options.stream).toHaveBeenCalledWith('Next', { fileIds: [5], asksAi: true })
    await rewrites.followUpStep('/search Next')
    expect(options.stream).toHaveBeenLastCalledWith('Next', { fileIds: [5], asksAi: true })
    const guest = setup({ guest: true })
    await guest.rewrites.followUpStep('Next')
    await guest.rewrites.retryStep({ prompt: 'p', modelId: 2 })
    expect(guest.options.stream).not.toHaveBeenCalled()
  })

  it('retries one plan step with another model', async () => {
    const { rewrites, options } = setup()
    await rewrites.retryStep({ prompt: 'Draw', modelId: 7 })
    expect(options.stopAudio).toHaveBeenCalled()
    expect(options.stream).toHaveBeenCalledWith('Draw', { modelId: 7, isAgain: true })
    await rewrites.retryStep({ prompt: '/search Draw', modelId: 7 })
    expect(options.stream).toHaveBeenLastCalledWith('Draw', { modelId: 7, isAgain: true })
  })

  it('edits a question as a new version of it', async () => {
    const edited = { ...question('q1', 'First'), backendMessageId: 10 } as Message
    const { rewrites, options } = setup()
    await rewrites.editQuestion(edited, 'Better')
    expect(history.applySavedEdit).toHaveBeenCalledWith('q1', 'Better')
    expect(options.stream).toHaveBeenCalledWith('Better', {
      linkVersion: { kind: 'edit', previousId: 10 },
    })
  })

  it('asks an edited question with the model, thinking and folder the composer shows', async () => {
    const choice = {
      includeReasoning: true,
      reasoningEffort: 'high',
      modelId: 7,
      ragGroupKey: 'Contracts',
    }
    const { rewrites, options } = setup({ choice })
    await rewrites.editQuestion(question('q1', 'First', [3]), 'Better')
    expect(options.stream).toHaveBeenCalledWith('Better', {
      ...choice,
      fileIds: [3],
      linkVersion: undefined,
    })
  })

  it('does not edit without a chat outside guest and incognito', async () => {
    chats.activeChatId = null
    const { rewrites, options } = setup()
    await rewrites.editQuestion(question('q1', 'First'), 'Better')
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('picks a version and reloads the chat', async () => {
    await setup().rewrites.selectVersion(11, 'answer')
    expect(api.selectVersion).toHaveBeenCalledWith(11, 'answer')
    expect(history.loadMessages).toHaveBeenCalledWith(4)
  })

  it('says so when a version cannot be picked, and ignores a second click meanwhile', async () => {
    const { rewrites } = setup()
    let fail: (err: Error) => void = () => {}
    api.selectVersion.mockImplementationOnce(
      () => new Promise<void>((_, reject) => (fail = reject))
    )
    const first = rewrites.selectVersion(11, 'answer')
    await rewrites.selectVersion(12, 'answer')
    expect(api.selectVersion).toHaveBeenCalledTimes(1)
    fail(new Error('Gone'))
    await first
    expect(showError).toHaveBeenCalledWith('chat.versionSelectFailed')
    expect(history.loadMessages).not.toHaveBeenCalled()
    await rewrites.selectVersion(12, 'answer')
    expect(api.selectVersion).toHaveBeenLastCalledWith(12, 'answer')
  })

  it('answers a question the answer asked back, and shows a failure', async () => {
    const { rewrites } = setup()
    const payload = { nodeId: 'n1', answer: 'Yes', skip: false }
    await rewrites.answerAskUser(history.messages[1], payload)
    expect(api.answerAskUser).toHaveBeenCalledWith(11, 'n1', 'Yes', false)
    expect(history.loadMessages).toHaveBeenCalledWith(4)
    api.answerAskUser.mockRejectedValueOnce(new Error('Gone'))
    await rewrites.answerAskUser(history.messages[1], payload)
    expect(showError).toHaveBeenCalledWith('Gone')
    await rewrites.answerAskUser(answer('a2'), payload)
    expect(api.answerAskUser).toHaveBeenCalledTimes(2)
  })
})

describe('useVersionLinks', () => {
  it('links an again answer without reloading', async () => {
    useVersionLinks().recordVersionLink({ kind: 'again', previousId: 11 }, 12, 4)
    await flush()
    expect(api.linkTurn).toHaveBeenCalledWith(12, 'again', 11)
    expect(history.loadMessages).not.toHaveBeenCalled()
  })

  it('links an edit and reloads the chat it belongs to', async () => {
    useVersionLinks().recordVersionLink({ kind: 'edit', previousId: 10 }, 13, 4)
    await flush()
    expect(api.linkTurn).toHaveBeenCalledWith(13, 'edit', 10)
    expect(history.loadMessages).toHaveBeenCalledWith(4)
  })

  it('ignores a missing link or an answer that is its own version', async () => {
    const links = useVersionLinks()
    links.recordVersionLink(undefined, 12, 4)
    links.recordVersionLink({ kind: 'again', previousId: 12 }, 12, 4)
    links.recordVersionLink({ kind: 'again', previousId: 12 }, undefined, 4)
    await flush()
    expect(api.linkTurn).not.toHaveBeenCalled()
  })

  it('reloads after a failed edit link and says so', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    api.linkTurn.mockRejectedValueOnce(new Error('No'))
    useVersionLinks().recordVersionLink({ kind: 'edit', previousId: 10 }, 13, 4)
    await flush()
    expect(showError).toHaveBeenCalledWith('chat.versionLinkFailed')
    expect(history.loadMessages).toHaveBeenCalledWith(4)
  })

  it('does not reload another chat, nor in incognito', async () => {
    const links = useVersionLinks()
    await links.reloadEditedTranscript(5)
    incognito.active = true
    await links.reloadEditedTranscript(4)
    await links.reloadEditedTranscript(undefined)
    expect(history.loadMessages).not.toHaveBeenCalled()
  })
})
