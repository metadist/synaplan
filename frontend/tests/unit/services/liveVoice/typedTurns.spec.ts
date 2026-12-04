import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import {
  bindTyped,
  composeTyped,
  createTypedTurns,
  readTypedFrame,
  showTyped,
  TYPED_FILES_MAX,
  TYPED_TEXT_MAX,
  type TypedRefusal,
} from '@/services/liveVoice/typedTurns'
import { liveVoiceControls } from '@/services/liveVoice/control'
import type { UploadedFile } from '@/components/chat/composerAttachment'
import type { Message, MessageFile, Part } from '@/stores/history'

const file = (id: number, processing = false): UploadedFile => ({
  file_id: id,
  filename: `file-${id}.pdf`,
  file_type: 'pdf',
  processing,
  mime: 'application/pdf',
})

function setup(open = true) {
  const sent: { id: string; text: string; fileIds: number[] }[] = []
  const shown: { text: string; files: MessageFile[] }[] = []
  const bound: [string, number][] = []
  const refused: TypedRefusal[] = []
  const turns = createTypedTurns({
    session: () => ({
      sendText: (id, text, fileIds) => {
        sent.push({ id, text, fileIds })
        return open
      },
    }),
    show: (text, files) => {
      shown.push({ text, files })
      return 'local-1'
    },
    bind: (localId, messageId) => bound.push([localId, messageId]),
    refused: (reason) => refused.push(reason),
  })
  return { turns, sent, shown, bound, refused }
}

describe('messages typed into a live call', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('sends the text with the ids of the ready files and draws the bubble once it is taken', async () => {
    const { turns, sent, shown, bound } = setup()
    const result = turns.send('  What is in this file?  ', [file(12), file(13, true)])

    expect(turns.typing.value).toBe(true)
    expect(sent).toHaveLength(1)
    expect(sent[0]?.text).toBe('What is in this file?')
    expect(sent[0]?.fileIds).toEqual([12])
    expect(shown).toEqual([])

    const id = sent[0]?.id ?? ''
    turns.onFrame({ type: 'text_result', id, accepted: true, reason: 'failed' })
    await expect(result).resolves.toBe(true)
    expect(shown).toHaveLength(1)
    expect(shown[0]?.files.map((item) => item.id)).toEqual([12])
    expect(turns.typing.value).toBe(true)

    turns.onFrame({ type: 'text_stored', id, messageId: 41 })
    expect(bound).toEqual([['local-1', 41]])

    turns.onFrame({ type: 'text_done', id })
    expect(turns.typing.value).toBe(false)
  })

  it('draws nothing and says why when the call refuses the message', async () => {
    const { turns, sent, shown, refused } = setup()
    const result = turns.send('Hello', [])
    turns.onFrame({ type: 'text_result', id: sent[0]?.id ?? '', accepted: false, reason: 'busy' })

    await expect(result).resolves.toBe(false)
    expect(shown).toEqual([])
    expect(refused).toEqual(['busy'])
    expect(turns.typing.value).toBe(false)
  })

  it('ignores a frame that is about another message', async () => {
    const { turns, shown } = setup()
    const result = turns.send('Hello', [])
    turns.onFrame({ type: 'text_result', id: 'somebody-else', accepted: true, reason: 'failed' })
    expect(shown).toEqual([])

    vi.advanceTimersByTime(5_000)
    await expect(result).resolves.toBe(false)
  })

  it('gives up when the call does not answer or the socket is closed', async () => {
    const quiet = setup()
    const waiting = quiet.turns.send('Hello', [])
    vi.advanceTimersByTime(5_000)
    await expect(waiting).resolves.toBe(false)
    expect(quiet.refused).toEqual(['failed'])
    expect(quiet.turns.typing.value).toBe(false)

    const closed = setup(false)
    await expect(closed.turns.send('Hello', [])).resolves.toBe(false)
    expect(closed.refused).toEqual(['failed'])
  })

  it('checks the limits before anything leaves the browser', async () => {
    const { turns, sent, refused } = setup()

    await expect(turns.send('   ', [])).resolves.toBe(false)
    await expect(turns.send('a'.repeat(TYPED_TEXT_MAX + 1), [])).resolves.toBe(false)
    const many = Array.from({ length: TYPED_FILES_MAX + 1 }, (_, index) => file(index + 1))
    await expect(turns.send('Hi', many)).resolves.toBe(false)

    expect(sent).toEqual([])
    expect(refused).toEqual(['too_long', 'too_many_files'])
  })

  it('takes one message at a time and lets go of it when the call ends', async () => {
    const { turns, sent } = setup()
    const first = turns.send('First', [])
    await expect(turns.send('Second', [])).resolves.toBe(false)
    expect(sent).toHaveLength(1)

    turns.reset()
    await expect(first).resolves.toBe(false)
    expect(turns.typing.value).toBe(false)
  })
})

describe('typed message frames', () => {
  it('reads what the sidecar says and nothing else', () => {
    expect(readTypedFrame({ type: 'text_result', id: 'a', accepted: true })).toEqual({
      type: 'text_result',
      id: 'a',
      accepted: true,
      reason: 'failed',
    })
    expect(
      readTypedFrame({ type: 'text_result', id: 'a', accepted: false, reason: 'busy' })
    ).toMatchObject({
      accepted: false,
      reason: 'busy',
    })
    expect(
      readTypedFrame({ type: 'text_result', id: 'a', accepted: false, reason: '<b>x</b>' })
    ).toMatchObject({ reason: 'failed' })
    expect(readTypedFrame({ type: 'text_stored', id: 'a', messageId: 41 })).toEqual({
      type: 'text_stored',
      id: 'a',
      messageId: 41,
    })
    expect(readTypedFrame({ type: 'text_stored', id: 'a', messageId: '41' })).toBeNull()
    expect(readTypedFrame({ type: 'text_done', id: 'a' })).toEqual({ type: 'text_done', id: 'a' })
    expect(readTypedFrame({ type: 'text_done' })).toBeNull()
    expect(readTypedFrame({ type: 'transcript', id: 'a' })).toBeNull()
  })

  it('puts the message on the socket only while it is open', () => {
    const socket: { readyState: number; send: ReturnType<typeof vi.fn> } = {
      readyState: WebSocket.OPEN,
      send: vi.fn(),
    }
    const controls = liveVoiceControls(socket as unknown as WebSocket)

    expect(controls.sendText('a-1', 'Hello', [12])).toBe(true)
    expect(JSON.parse(socket.send.mock.calls[0]?.[0] as string)).toEqual({
      type: 'text',
      id: 'a-1',
      text: 'Hello',
      fileIds: [12],
    })

    socket.readyState = WebSocket.CLOSED
    expect(controls.sendText('a-2', 'Hello', [])).toBe(false)
    expect(socket.send).toHaveBeenCalledTimes(1)
  })

  it('puts the quote and the knowledge folder beside the text', () => {
    const socket = { readyState: WebSocket.OPEN, send: vi.fn() }
    const controls = liveVoiceControls(socket as unknown as WebSocket)
    const quote = { text: 'the passage', messageId: 41 }

    controls.sendText('a-1', 'Hello', [], { quote, folder: 'Contracts' })

    expect(JSON.parse(socket.send.mock.calls[0]?.[0] as string)).toEqual({
      type: 'text',
      id: 'a-1',
      text: 'Hello',
      fileIds: [],
      quote,
      folder: 'Contracts',
    })
  })
})

describe('what the composer adds to a typed message', () => {
  it('sends a tool as the command in front of the text and shows it as a badge', () => {
    const typed = composeTyped('a fox in the snow', 'pic', null, null)

    expect(typed.text).toBe('/pic a fox in the snow')
    expect(typed.composer).toEqual({})
    expect(typed.bubble).toEqual({
      text: 'a fox in the snow',
      tool: { command: 'pic', label: 'Image Generation', icon: 'mdi:image' },
      quote: null,
    })
    expect(composeTyped('weather in Berlin', 'search', null, null).text).toBe(
      '/search weather in Berlin'
    )
  })

  it('carries the quote and the folder, and nothing for an empty choice', () => {
    const typed = composeTyped('What does this mean?', null, { text: ' the passage ' }, 'Contracts')

    expect(typed.text).toBe('What does this mean?')
    expect(typed.composer).toEqual({ quote: { text: 'the passage' }, folder: 'Contracts' })
    expect(composeTyped('Hi', null, { text: '  ' }, '').composer).toEqual({})
    expect(composeTyped('Hi', 'unknown', undefined, undefined).text).toBe('Hi')
  })

  it('hands both to the socket and to the bubble', async () => {
    const sent: unknown[] = []
    const shown: unknown[] = []
    const turns = createTypedTurns({
      session: () => ({
        sendText: (id, text, _fileIds, composer) => {
          sent.push({ id, text, composer })
          return true
        },
      }),
      show: (_text, _files, bubble) => {
        shown.push(bubble)
        return 'local-1'
      },
      bind: () => {},
      refused: () => {},
    })
    const typed = composeTyped('a fox', 'pic', { text: 'the passage', messageId: 41 }, null)
    const result = turns.send(typed.text, [], typed.composer, typed.bubble)
    const id = (sent[0] as { id: string }).id
    turns.onFrame({ type: 'text_result', id, accepted: true, reason: 'failed' })

    expect(await result).toBe(true)
    expect(sent[0]).toMatchObject({ text: '/pic a fox', composer: typed.composer })
    expect(shown).toEqual([typed.bubble])
  })
})

describe('the bubble of a typed message', () => {
  const history = () => {
    const messages: Message[] = []
    return {
      messages,
      addMessage: (role: 'user' | 'assistant', parts: Part[], files?: MessageFile[]) => {
        messages.push({ id: `m-${messages.length + 1}`, role, parts, files, timestamp: new Date() })
      },
    }
  }
  const chip: MessageFile = { id: 12, filename: 'a.pdf', fileType: 'pdf', filePath: '' }

  it('is drawn with its files and counted to the call', () => {
    const store = history()
    const callIds = new Set<string>()

    expect(showTyped(store, false, 'Hello', [chip], callIds)).toBe('m-1')
    expect(store.messages[0]?.files).toEqual([chip])
    expect(callIds.has('m-1')).toBe(true)
  })

  it('is not drawn in a private call', () => {
    const store = history()
    expect(showTyped(store, true, 'Hello', [], new Set())).toBeNull()
    expect(store.messages).toEqual([])
  })

  it('takes the id of its chat row once', () => {
    const store = history()
    showTyped(store, false, 'Hello', [], new Set())
    showTyped(store, false, 'Again', [], new Set())

    bindTyped(store, 'm-1', 41)
    bindTyped(store, 'm-2', 41)
    expect(store.messages[0]?.backendMessageId).toBe(41)
    expect(store.messages[1]?.backendMessageId).toBeUndefined()
  })
})
