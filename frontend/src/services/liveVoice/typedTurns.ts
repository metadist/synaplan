import { ref, type Ref } from 'vue'
import type { UploadedFile } from '@/components/chat/composerAttachment'
import type { Message, MessageFile, Part } from '@/stores/history'
import { createUuid } from '@/utils/uuid'
import { noteLiveTyped } from './answers'
import type { TypedComposer } from './control'

/** The limits the voice sidecar enforces; checked here first so the person hears why. */
export const TYPED_TEXT_MAX = 32_000
export const TYPED_FILES_MAX = 10

/** How long the sidecar may take to say whether it took the message. */
const ACCEPT_MS = 5_000

export type TypedRefusal = 'invalid' | 'too_long' | 'too_many_files' | 'busy' | 'failed'

export type LiveTypedFrame =
  | { type: 'text_result'; id: string; accepted: boolean; reason: TypedRefusal }
  | { type: 'text_stored'; id: string; messageId: number }
  | { type: 'text_done'; id: string }

const REFUSALS: readonly string[] = ['invalid', 'too_long', 'busy']

/** Reads the frames the sidecar sends about a typed message; anything else is null. */
export function readTypedFrame(message: Record<string, unknown>): LiveTypedFrame | null {
  const id = message.id
  if (typeof id !== 'string') return null
  if (message.type === 'text_result') {
    const reason = typeof message.reason === 'string' ? message.reason : ''
    return {
      type: 'text_result',
      id,
      accepted: message.accepted === true,
      reason: REFUSALS.includes(reason) ? (reason as TypedRefusal) : 'failed',
    }
  }
  if (message.type === 'text_stored') {
    const messageId = message.messageId
    if (typeof messageId !== 'number' || !Number.isInteger(messageId) || messageId <= 0) return null
    return { type: 'text_stored', id, messageId }
  }
  return message.type === 'text_done' ? { type: 'text_done', id } : null
}

/** The chips under the person's own bubble, from what the composer already knows. */
export function typedTurnFiles(files: readonly UploadedFile[]): MessageFile[] {
  return files.map((file) => ({
    id: file.file_id,
    filename: file.filename,
    fileType: file.file_type,
    filePath: '',
    fileMime: file.mime,
  }))
}

type TypedTool = { command: string; label: string; icon: string }

/** The tool badges a typed message can carry, as the chat draws them. */
const TOOLS: Record<string, Omit<TypedTool, 'command'>> = {
  search: { label: 'Web Search', icon: 'mdi:web' },
  pic: { label: 'Image Generation', icon: 'mdi:image' },
  vid: { label: 'Video Generation', icon: 'mdi:video' },
}

/** How the person's own bubble looks: the text without the tool's command, and the badge. */
export interface TypedBubble {
  text: string
  tool: TypedTool | null
  quote: { text: string; messageId?: number } | null
}

/**
 * Turns the composer's state into what goes to the call and what the bubble
 * shows. A tool travels as the command in front of the text, the way the
 * chat sends it; the quote and the knowledge folder travel beside it.
 */
export function composeTyped(
  query: string,
  tool: string | null,
  quote: { text: string; messageId?: number } | null | undefined,
  folder: string | null | undefined
): { text: string; composer: TypedComposer; bubble: TypedBubble } {
  const known = tool !== null && tool in TOOLS
  const quoted = quote?.text.trim()
    ? { text: quote.text.trim(), ...(quote.messageId ? { messageId: quote.messageId } : {}) }
    : null
  return {
    text: known ? `/${tool} ${query}`.trim() : query,
    composer: { ...(quoted ? { quote: quoted } : {}), ...(folder ? { folder } : {}) },
    bubble: { text: query, tool: known ? { command: tool, ...TOOLS[tool] } : null, quote: quoted },
  }
}

interface TypedHistory {
  messages: Message[]
  addMessage: (
    role: 'user' | 'assistant',
    parts: Part[],
    files?: MessageFile[],
    provider?: string,
    modelLabel?: string,
    againData?: undefined,
    backendMessageId?: number,
    originalMessageId?: number,
    webSearch?: { enabled?: boolean } | null,
    tool?: TypedTool | null,
    quotedText?: string | null,
    quotedMessageId?: number | null
  ) => void
}

/**
 * Draws the bubble of a typed message the sidecar took. A private call shows
 * no transcript, so it shows no typed bubble either.
 */
export function showTyped(
  history: TypedHistory,
  incognito: boolean,
  text: string,
  files: MessageFile[],
  callIds: Set<string>,
  bubble: TypedBubble = { text, tool: null, quote: null }
): string | null {
  if (incognito) return null
  history.addMessage(
    'user',
    bubble.text === '' ? [] : [{ type: 'text', content: bubble.text }],
    files.length > 0 ? files : undefined,
    undefined,
    undefined,
    undefined,
    undefined,
    undefined,
    bubble.tool?.command === 'search' ? { enabled: true } : null,
    bubble.tool,
    bubble.quote?.text ?? null,
    bubble.quote?.messageId ?? null
  )
  const id = history.messages[history.messages.length - 1]?.id ?? null
  if (id !== null) {
    callIds.add(id)
    noteLiveTyped(id)
  }
  return id
}

/** Gives the typed bubble the id of its chat row, which the buttons under it need. */
export function bindTyped(history: TypedHistory, localId: string, messageId: number): void {
  if (history.messages.some((message) => message.backendMessageId === messageId)) return
  const message = history.messages.find((item) => item.id === localId)
  if (message && message.backendMessageId === undefined) message.backendMessageId = messageId
}

export interface TypedTurnDeps {
  session: () => {
    sendText: (id: string, text: string, fileIds: number[], composer?: TypedComposer) => boolean
  } | null
  /** Draws the person's bubble and returns its local id, or null when nothing is drawn. */
  show: (text: string, files: MessageFile[], bubble?: TypedBubble) => string | null
  /** The bubble now has its chat row. */
  bind: (localId: string, messageId: number) => void
  refused: (reason: TypedRefusal) => void
}

/** Why a message cannot go out, checked before the sidecar is asked. */
function typedProblem(text: string, files: number): TypedRefusal | null {
  if (text === '' && files === 0) return 'invalid'
  if ([...text].length > TYPED_TEXT_MAX) return 'too_long'
  return files > TYPED_FILES_MAX ? 'too_many_files' : null
}

interface TypedTurns {
  typing: Ref<boolean>
  send: (
    text: string,
    files: readonly UploadedFile[],
    composer?: TypedComposer,
    bubble?: TypedBubble
  ) => Promise<boolean>
  onFrame: (frame: LiveTypedFrame) => void
  reset: () => void
}

/**
 * Messages typed into a running call. One is answered at a time: `typing`
 * stays true from the send until the sidecar says the answer is on its way.
 * `send` resolves true once the sidecar took the message, so the composer
 * is only cleared for a message that really went out.
 */
export function createTypedTurns(deps: TypedTurnDeps): TypedTurns {
  const typing = ref(false)
  let open: {
    id: string
    text: string
    files: MessageFile[]
    bubble?: TypedBubble
    localId: string | null
    settle: ((sent: boolean) => void) | null
  } | null = null
  let acceptTimer: ReturnType<typeof setTimeout> | undefined

  function settle(sent: boolean): void {
    clearTimeout(acceptTimer)
    const resolve = open?.settle
    if (open) open.settle = null
    resolve?.(sent)
  }

  function refuse(reason: TypedRefusal): void {
    settle(false)
    open = null
    typing.value = false
    deps.refused(reason)
  }

  function send(
    text: string,
    files: readonly UploadedFile[],
    composer: TypedComposer = {},
    bubble?: TypedBubble
  ): Promise<boolean> {
    if (typing.value) return Promise.resolve(false)
    const trimmed = text.trim()
    const ready = files.filter((file) => !file.processing)
    const problem = typedProblem(trimmed, ready.length)
    if (problem !== null) {
      if (problem !== 'invalid') deps.refused(problem)
      return Promise.resolve(false)
    }
    const id = createUuid()
    typing.value = true
    const sent = deps.session()?.sendText(
      id,
      trimmed,
      ready.map((file) => file.file_id),
      composer
    )
    if (sent !== true) {
      refuse('failed')
      return Promise.resolve(false)
    }
    return new Promise((resolve) => {
      open = {
        id,
        text: trimmed,
        files: typedTurnFiles(ready),
        bubble,
        localId: null,
        settle: resolve,
      }
      acceptTimer = setTimeout(() => refuse('failed'), ACCEPT_MS)
    })
  }

  function onFrame(frame: LiveTypedFrame): void {
    if (open === null || frame.id !== open.id) return
    if (frame.type === 'text_result') {
      if (open.settle === null) return
      if (!frame.accepted) {
        refuse(frame.reason)
        return
      }
      open.localId = deps.show(open.text, open.files, open.bubble)
      settle(true)
      return
    }
    if (frame.type === 'text_stored') {
      if (open.localId !== null) deps.bind(open.localId, frame.messageId)
      return
    }
    open = null
    typing.value = false
  }

  /** The call ended or is redialled: nothing is waited for any more. */
  function reset(): void {
    settle(false)
    open = null
    typing.value = false
  }

  return { typing, send, onFrame, reset }
}
