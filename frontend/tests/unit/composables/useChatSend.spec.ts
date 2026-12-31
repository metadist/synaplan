import { beforeEach, describe, expect, it, vi } from 'vitest'
import { reactive } from 'vue'
import { wrapPastedBlocks } from '@/utils/pastedContent'

const auth = reactive({ user: { id: 2 } as { id: number } | null })
const chats = reactive({
  activeChatId: 4 as number | null,
  findOrCreateEmptyChat: vi.fn(async () => {
    chats.activeChatId = 9
  }),
  bumpChatActivity: vi.fn(),
})
const history = reactive({
  addMessage: vi.fn(),
  addStreamingMessage: vi.fn(() => 'streaming-1'),
  finishStreamingMessage: vi.fn(),
  loadMessages: vi.fn(async () => {}),
})
const incognito = reactive({ active: false })
const taximeter = reactive({ active: false, registerPrompt: vi.fn() })
const showError = vi.fn()
const http = vi.fn()
const commands = vi.fn(() => [{ name: 'fastbill', pluginName: 'fastbill', endpoint: '/chat' }])
const getFileContent = vi.fn()

vi.mock('vue-i18n', () => ({ useI18n: () => ({ t: (key: string) => key }) }))
vi.mock('@/i18n', () => ({ i18n: { global: { locale: { value: 'en' } } } }))
vi.mock('@/services/api/httpClient', () => ({ httpClient: (...args: unknown[]) => http(...args) }))
vi.mock('@/stores/commands', () => ({ pluginCommands: () => commands() }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => auth }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => chats }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/stores/usageTaximeter', () => ({ useUsageTaximeterStore: () => taximeter }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error: showError }) }))
vi.mock('@/services/filesService', () => ({ default: { getFileContent } }))

const { useChatSend, toolCommandOf, pluginRouteFor } = await import('@/composables/useChatSend')

function setup(over: { blocked?: boolean; guest?: boolean; agent?: number | null } = {}) {
  const options = {
    blocked: () => over.blocked ?? false,
    isGuest: () => over.guest ?? false,
    captureAgentId: vi.fn(() => over.agent ?? null),
    holdHistoryLoad: vi.fn(),
    noteHistoryLoaded: vi.fn(),
    followNewTurn: vi.fn(),
    noteSent: vi.fn(),
    stream: vi.fn(async () => {}),
  }
  return { send: useChatSend(options).send, options }
}

const question = () => history.addMessage.mock.calls.at(-1) as unknown[]

beforeEach(() => {
  vi.clearAllMocks()
  auth.user = { id: 2 }
  chats.activeChatId = 4
  incognito.active = false
  taximeter.active = false
})

describe('toolCommandOf', () => {
  it('shows /search without its command and sends only the query', () => {
    expect(toolCommandOf('/search cats', '/search cats')).toEqual({
      tool: { command: 'search', label: 'Web Search', icon: 'mdi:web' },
      display: 'cats',
      backend: 'cats',
    })
  })

  it('reads /search in any case, as the backend does', () => {
    expect(toolCommandOf('/SEARCH cats', '/SEARCH cats')).toEqual({
      tool: { command: 'search', label: 'Web Search', icon: 'mdi:web' },
      display: 'cats',
      backend: 'cats',
    })
  })

  it('leaves another spelling of /pic in the question, which is sent again as it shows', () => {
    expect(toolCommandOf('/Pic a cat', '/Pic a cat')).toEqual({
      tool: null,
      display: '/Pic a cat',
      backend: '/Pic a cat',
    })
  })

  it('keeps /pic for the backend and leaves unknown commands alone', () => {
    expect(toolCommandOf('/pic a cat', '/pic a cat').backend).toBe('/pic a cat')
    expect(toolCommandOf('/pic a cat', '/pic a cat').display).toBe('a cat')
    expect(toolCommandOf('/foo bar', '/foo bar')).toEqual({
      tool: null,
      display: '/foo bar',
      backend: '/foo bar',
    })
    expect(toolCommandOf('/constructor x', '/constructor x').tool).toBeNull()
    expect(toolCommandOf('/search', '/search').tool).toBeNull()
  })

  it('needs no Object.hasOwn, which iOS 15.0 to 15.3 does not have', () => {
    const missing = vi.spyOn(Object, 'hasOwn').mockImplementation(() => {
      throw new TypeError('Object.hasOwn is not a function')
    })
    let commands: (string | undefined)[]
    try {
      commands = ['Hello', '/search cats'].map((text) => toolCommandOf(text, text).tool?.command)
    } finally {
      missing.mockRestore()
    }
    expect(commands).toEqual([undefined, 'search'])
  })
})

describe('pluginRouteFor', () => {
  it('matches an installed plugin command, any casing, nothing else', () => {
    expect(pluginRouteFor(' /FastBill show overdue')).toEqual({
      pluginName: 'fastbill',
      endpoint: '/chat',
    })
    expect(pluginRouteFor('/fastbill')).not.toBeNull()
    expect(pluginRouteFor('/fastbillx')).toBeNull()
    expect(pluginRouteFor('fastbill now')).toBeNull()
  })
})

describe('useChatSend', () => {
  it('adds the question, lifts the chat in the sidebar, and streams it', async () => {
    const { send, options } = setup({ agent: 7 })
    await send('Hello there', { modelId: 3 })
    expect(options.followNewTurn).toHaveBeenCalled()
    expect(question()[0]).toBe('user')
    expect(question()[12]).toBe(7)
    expect(chats.bumpChatActivity).toHaveBeenCalledWith(4, { firstMessagePreview: 'Hello there' })
    expect(options.noteSent).toHaveBeenCalled()
    expect(options.stream).toHaveBeenCalledWith('Hello there', { modelId: 3, agentId: 7 })
  })

  it('keeps an assistant the composer already captured', async () => {
    const { send, options } = setup({ agent: 7 })
    await send('Hi', { agentId: 11 })
    expect(options.captureAgentId).not.toHaveBeenCalled()
    expect(options.stream).toHaveBeenCalledWith('Hi', { agentId: 11 })
  })

  it('sends nothing while no provider is set up', async () => {
    const { send, options } = setup({ blocked: true })
    await send('Hello')
    expect(history.addMessage).not.toHaveBeenCalled()
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('opens a chat on a blank page first and holds its history load', async () => {
    chats.activeChatId = null
    const { send, options } = setup()
    await send('First')
    expect(chats.findOrCreateEmptyChat).toHaveBeenCalled()
    expect(options.holdHistoryLoad).toHaveBeenCalledWith(true)
    expect(history.loadMessages).toHaveBeenCalledWith(9)
    expect(options.noteHistoryLoaded).toHaveBeenCalledWith(9)
    expect(options.stream).toHaveBeenCalled()
  })

  it('says so and stops when no chat could be opened', async () => {
    chats.activeChatId = null
    chats.findOrCreateEmptyChat.mockImplementationOnce(async () => {})
    const { send, options } = setup()
    await send('First')
    expect(showError).toHaveBeenCalledWith('chat.sendNeedsChat')
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('opens no chat for a guest or in incognito, and leaves the sidebar alone there', async () => {
    chats.activeChatId = null
    await setup({ guest: true }).send('Hi')
    incognito.active = true
    chats.activeChatId = 4
    await setup().send('Hi')
    expect(chats.findOrCreateEmptyChat).not.toHaveBeenCalled()
    expect(chats.bumpChatActivity).not.toHaveBeenCalled()
  })

  it('counts the prompt on the taximeter when it runs', async () => {
    taximeter.active = true
    await setup().send('Hi')
    expect(taximeter.registerPrompt).toHaveBeenCalled()
  })

  it('shows a tool command without it and tags the question', async () => {
    const { send, options } = setup()
    await send('/search weather Hamburg', { webSearch: true })
    expect(question()[8]).toEqual({ enabled: true })
    expect(question()[9]).toMatchObject({ command: 'search' })
    expect(options.stream).toHaveBeenCalledWith('weather Hamburg', {
      webSearch: true,
      asksAi: true,
      agentId: null,
    })
  })

  // Typed to the end instead of picked from the menu, the composer sends no web flag with it.
  it('searches the web for a /search that was typed out', async () => {
    const { send, options } = setup()
    await send('/search weather Hamburg', { webSearch: false })
    expect(question()[8]).toEqual({ enabled: true })
    expect(options.stream).toHaveBeenCalledWith('weather Hamburg', {
      webSearch: true,
      asksAi: true,
      agentId: null,
    })
  })

  it('asks for the web with a typed /search beside a pasted block, and not with one inside it', async () => {
    const { send, options } = setup()
    const paste = [{ id: '1', content: '/search what the mail says' }]
    const block = '<pasted-content>\n/search what the mail says\n</pasted-content>'

    await send(wrapPastedBlocks('/search best price', paste), { webSearch: false })
    expect(options.stream).toHaveBeenLastCalledWith(
      `${block}\n\nbest price`,
      expect.objectContaining({ webSearch: true })
    )

    await send(wrapPastedBlocks('Is this right?', paste), { webSearch: false })
    expect(options.stream).toHaveBeenLastCalledWith(
      `${block}\n\nIs this right?`,
      expect.objectContaining({ webSearch: false })
    )
  })

  it('puts a player on the question for an uploaded recording and skips a missing file', async () => {
    getFileContent
      .mockResolvedValueOnce({
        id: 5,
        filename: 'note.mp3',
        file_type: 'mp3',
        file_path: 'up/note.mp3',
        file_size: 10,
        mime: 'audio/mpeg',
      })
      .mockRejectedValueOnce(new Error('gone'))
    vi.spyOn(console, 'error').mockImplementation(() => {})
    const { send, options } = setup()
    await send('', { fileIds: [5, 6] })
    const parts = question()[1] as Array<{ type: string }>
    // A voice note keeps a short placeholder so the row is not blank.
    expect(parts.map((part) => part.type)).toEqual(['text', 'audio'])
    expect((question()[2] as unknown[]).length).toBe(1)
    expect(options.stream).toHaveBeenCalledWith('', { fileIds: [5, 6], agentId: null })
  })

  it('runs a plugin command on its own endpoint and shows the reply', async () => {
    http.mockResolvedValueOnce({ message: 'Two invoices overdue' })
    const { send, options } = setup()
    await send('/fastbill show overdue')
    expect(http).toHaveBeenCalledWith('/api/v1/user/2/plugins/fastbill/chat', {
      method: 'POST',
      body: JSON.stringify({ message: '/fastbill show overdue', chatId: 'webchat', lang: 'en' }),
    })
    expect(history.finishStreamingMessage).toHaveBeenCalledWith('streaming-1', [
      { type: 'text', content: 'Two invoices overdue' },
    ])
    expect(options.stream).not.toHaveBeenCalled()
  })

  it('shows a plugin failure', async () => {
    http.mockRejectedValueOnce(new Error('down'))
    await setup().send('/fastbill x')
    expect(history.finishStreamingMessage).toHaveBeenCalledWith('streaming-1', [
      { type: 'text', content: 'plugins.commandError' },
    ])
  })

  it('answers a signed-out plugin command with the error instead of silence', async () => {
    auth.user = null
    await setup().send('/fastbill x')
    expect(http).not.toHaveBeenCalled()
    expect(history.finishStreamingMessage).toHaveBeenCalledWith('streaming-1', [
      { type: 'text', content: 'plugins.commandError' },
    ])
  })

  it('drops the question when the chat changes while its files load', async () => {
    getFileContent.mockImplementationOnce(async () => {
      chats.activeChatId = 8
      return null
    })
    const { send, options } = setup()
    await send('About this file', { fileIds: [5] })
    expect(history.addMessage).not.toHaveBeenCalled()
    expect(options.followNewTurn).not.toHaveBeenCalled()
    expect(options.stream).not.toHaveBeenCalled()
  })
})
