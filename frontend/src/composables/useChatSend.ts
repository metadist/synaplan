import { useI18n } from 'vue-i18n'
import { i18n } from '@/i18n'
import { httpClient } from '@/services/api/httpClient'
import { pluginCommands } from '@/stores/commands'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type MessageFile, type Part } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { useNotification } from '@/composables/useNotification'
import { claimOwnedChatForSend } from '@/utils/claimOwnedChatForSend'
import { fileOnlyTurnMessages } from '@/utils/fileOnlyTurn'
import { generatePartId } from '@/utils/mediaParts'
import { buildUploadUrl, isAudioFileType } from '@/utils/mediaTypes'
import { parseContentWithThinking } from '@/utils/messageMapper'
import { stripPastedBlocks } from '@/utils/pastedContent'
import { normalizeMediaUrl } from '@/utils/urlHelper'

export interface SendOptions {
  includeReasoning?: boolean
  reasoningEffort?: string
  webSearch?: boolean
  modelId?: number
  fileIds?: number[]
  voiceReply?: boolean
  asksAi?: boolean
  ragGroupKey?: string
  quotedText?: string
  quotedMessageId?: number
  language?: string
  /** Assistant captured before the optimistic user message is appended. */
  agentId?: number | null
}

export interface ChatSendOptions {
  /** No usable AI provider yet: sending can only fail. */
  blocked: () => boolean
  isGuest: () => boolean
  /** The assistant this turn goes to, read before the question is added. */
  captureAgentId: () => number | null
  /** The history load a new chat triggers must not replace the question. */
  holdHistoryLoad: (held: boolean) => void
  noteHistoryLoaded: (chatId: number) => void
  followNewTurn: () => void
  noteSent: () => void
  stream: (text: string, options: SendOptions) => Promise<void>
}

interface PluginChatRoute {
  pluginName: string
  endpoint: string
}

type ToolTag = { command: string; label: string; icon: string }

const TOOL_COMMANDS: Record<string, { label: string; icon: string }> = {
  search: { label: 'Web Search', icon: 'mdi:web' },
  pic: { label: 'Image Generation', icon: 'mdi:image' },
  vid: { label: 'Video Generation', icon: 'mdi:video' },
}

/**
 * Match a "/command …" message against the slash-commands contributed by
 * installed plugins (manifest `chatCommands`, surfaced via runtime config).
 */
export function pluginRouteFor(content: string): PluginChatRoute | null {
  const match = content.trim().match(/^\/([A-Za-z0-9_-]+)(?:\s|$)/)
  if (!match) return null
  const name = match[1].toLowerCase()
  const command = pluginCommands().find((c) => c.name.toLowerCase() === name)
  if (!command?.pluginName || !command.endpoint) return null
  return { pluginName: command.pluginName, endpoint: command.endpoint }
}

/**
 * A /search, /pic or /vid message shows without its command. /search sends
 * only the query (the webSearch flag carries the rest); /pic and /vid keep
 * the command, which the backend routes on.
 */
export function toolCommandOf(
  display: string,
  backend: string
): { tool: ToolTag | null; display: string; backend: string } {
  const match = display.startsWith('/') ? display.match(/^\/(\w+)\s+([\s\S]*)$/) : null
  const typed = match?.[1] ?? ''
  // The backend reads /search in any case, and here it leaves the text for the
  // web search. Any other spelling of /pic or /vid stays in the text for it.
  const command = typed.toLowerCase() === 'search' ? 'search' : typed
  // Not Object.hasOwn: the app runs on iOS 15.0 too, and Safari knows it from 15.4 on.
  const known = Object.prototype.hasOwnProperty.call(TOOL_COMMANDS, command)
    ? TOOL_COMMANDS[command]
    : undefined
  if (!match || !known) return { tool: null, display, backend }
  const args = (match[2] || '').trim()
  return {
    tool: { command, ...known },
    display: args,
    backend: command === 'search' ? args : backend,
  }
}

/** The attached files' details, fetched together; a file that fails is left out. */
async function loadFiles(fileIds: number[] | undefined): Promise<MessageFile[] | undefined> {
  if (!fileIds || fileIds.length === 0) return undefined
  const { default: filesService } = await import('@/services/filesService')
  const loaded = await Promise.all(
    fileIds.map(async (fileId): Promise<MessageFile | null> => {
      try {
        const response = await filesService.getFileContent(fileId)
        if (!response) return null
        return {
          id: response.id,
          filename: response.filename,
          fileType: response.file_type,
          filePath: response.file_path,
          fileSize: response.file_size,
          fileMime: response.mime,
        }
      } catch (error) {
        console.error('Failed to fetch file details:', fileId, error)
        return null
      }
    })
  )
  return loaded.filter((file): file is MessageFile => file !== null)
}

/**
 * What the question shows, what the AI gets, and whether it asks for the web.
 * A file-only send invents no instruction (see fileOnlyTurnMessages). Typed
 * out instead of picked, /search asks for the web all the same: the text goes
 * without it.
 */
function turnOf(
  content: string,
  files: MessageFile[] | undefined,
  sendOptions: SendOptions | undefined,
  voiceText: string
) {
  const hasFiles = Boolean(sendOptions?.fileIds?.length)
  const onlyAudio =
    hasFiles &&
    files !== undefined &&
    files.length > 0 &&
    files.every((file) => isAudioFileType(file.fileType, file.fileMime))
  const turn = fileOnlyTurnMessages(content, hasFiles, onlyAudio, voiceText)
  const command = toolCommandOf(turn.display, turn.backend)
  return {
    ...command,
    webSearch: Boolean(sendOptions?.webSearch) || command.tool?.command === 'search',
  }
}

/**
 * The question's bubble. An uploaded recording plays right away on it
 * (issue #955), next to its file chip.
 */
function questionParts(display: string, files: MessageFile[] | undefined): Part[] {
  const parts: Part[] = display.trim() ? parseContentWithThinking(display, 'user') : []
  for (const file of files ?? []) {
    if (!isAudioFileType(file.fileType, file.fileMime)) continue
    const audioUrl = buildUploadUrl(file.filePath)
    if (!audioUrl) continue
    parts.push({ partId: generatePartId(), type: 'audio', url: normalizeMediaUrl(audioUrl) })
  }
  return parts
}

/** The sidebar preview, as the backend writes it: 30 characters and an ellipsis. */
function sidebarPreview(display: string): string | undefined {
  const source = stripPastedBlocks(display).trim()
  return source.length > 30 ? source.slice(0, 30) + '…' : source || undefined
}

type HistoryStore = ReturnType<typeof useHistoryStore>

interface QuestionExtras {
  files?: MessageFile[]
  webSearch?: { enabled: boolean } | null
  tool?: ToolTag | null
  quotedText?: string
  quotedMessageId?: number
}

function addQuestion(
  history: HistoryStore,
  parts: Part[],
  agentId: number | null,
  extra: QuestionExtras = {}
): void {
  history.addMessage(
    'user',
    parts,
    extra.files,
    undefined,
    undefined,
    undefined,
    undefined,
    undefined,
    extra.webSearch ?? null,
    extra.tool ?? null,
    extra.quotedText ?? null,
    extra.quotedMessageId ?? null,
    agentId
  )
}

/**
 * A plugin slash-command posts to the plugin's own chat endpoint and shows
 * the reply here. It does not go through the AI pipeline.
 */
async function runPluginCommand(
  route: PluginChatRoute,
  text: string,
  agentId: number | null,
  emptyText: string,
  errorText: string
): Promise<void> {
  const history = useHistoryStore()
  addQuestion(history, [{ type: 'text' as const, content: text }], agentId)
  const userId = useAuthStore().user?.id
  const streamingId = history.addStreamingMessage('assistant')
  if (!userId) {
    history.finishStreamingMessage(streamingId, [{ type: 'text' as const, content: errorText }])
    return
  }
  try {
    const data = await httpClient<{ message?: string }>(
      `/api/v1/user/${userId}/plugins/${encodeURIComponent(route.pluginName)}${route.endpoint}`,
      {
        method: 'POST',
        body: JSON.stringify({ message: text, chatId: 'webchat', lang: i18n.global.locale.value }),
      }
    )
    history.finishStreamingMessage(streamingId, [
      { type: 'text' as const, content: data?.message || emptyText },
    ])
  } catch {
    history.finishStreamingMessage(streamingId, [{ type: 'text' as const, content: errorText }])
  }
}

/** Sending a question: plugin commands, opening a chat first, the question's bubble, the stream. */
export function useChatSend(options: ChatSendOptions) {
  const { t } = useI18n()
  const { error: showError } = useNotification()
  const chats = useChatsStore()
  const history = useHistoryStore()
  const incognito = useIncognitoStore()
  const taximeter = useUsageTaximeterStore()

  /**
   * A blank page has no chat yet: open one before the question appears. Its
   * history load finishes first, so it cannot replace the question. False
   * when no chat could be opened or the user moved on meanwhile.
   */
  async function ensureChat(): Promise<boolean> {
    if (incognito.active || options.isGuest()) return true
    const previousId = chats.activeChatId
    const chatId = await claimOwnedChatForSend({
      activeChatId: previousId,
      suppressHistoryLoad: () => options.holdHistoryLoad(true),
      releaseHistoryLoad: () => options.holdHistoryLoad(false),
      openOwnedChat: async () => {
        await chats.findOrCreateEmptyChat()
      },
      readActiveChatId: () => chats.activeChatId,
    })
    if (chatId == null) {
      showError(t('chat.sendNeedsChat'))
      return false
    }
    if (previousId == null) {
      await history.loadMessages(chatId)
      if (chats.activeChatId !== chatId) return false
      options.noteHistoryLoaded(chatId)
    }
    return true
  }

  async function send(content: string, sendOptions?: SendOptions): Promise<void> {
    if (options.blocked()) return
    const pluginRoute = pluginRouteFor(content)
    if (pluginRoute) {
      await runPluginCommand(
        pluginRoute,
        content.trim(),
        options.captureAgentId(),
        t('plugins.commandEmpty'),
        t('plugins.commandError')
      )
      return
    }
    if (!(await ensureChat())) return
    const chatId = chats.activeChatId
    const files = await loadFiles(sendOptions?.fileIds)
    // The stream goes to the active chat: a switch while the files loaded
    // would put this question into the other chat.
    if (chats.activeChatId !== chatId) return
    options.followNewTurn()
    if (taximeter.active) taximeter.registerPrompt()

    const { tool, display, backend, webSearch } = turnOf(
      content,
      files,
      sendOptions,
      t('chat.voiceMessageDefaultMessage')
    )

    // Read before the question is added: an unstamped question reads as
    // "not an assistant chat" and would drop the ?agentId= pin on the first send.
    const agentId = sendOptions?.agentId ?? options.captureAgentId()
    addQuestion(history, questionParts(display, files), agentId, {
      files,
      webSearch: webSearch ? { enabled: true } : null,
      tool,
      quotedText: sendOptions?.quotedText,
      quotedMessageId: sendOptions?.quotedMessageId,
    })

    // The chat moves to the top of the sidebar now, as it will after a reload.
    // Incognito turns belong to no chat.
    if (chats.activeChatId && !incognito.active) {
      chats.bumpChatActivity(chats.activeChatId, { firstMessagePreview: sidebarPreview(display) })
    }
    options.noteSent()
    // A tool is something only the AI can use, also where other people read along.
    await options.stream(backend, {
      ...sendOptions,
      ...(webSearch ? { webSearch: true } : {}),
      ...(tool ? { asksAi: true } : {}),
      agentId,
    })
  }

  return { send }
}
