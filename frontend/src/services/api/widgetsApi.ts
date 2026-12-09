import { z } from 'zod'
import { postJsonWithBusyRetry } from './busyRetry'
import { httpClient, getApiBaseUrl } from './httpClient'
import { visitorPayload, type WidgetVisitorIdentity } from './widgetVisitorApi'
import { useConfigStore } from '@/stores/config'
import { forgetSearchRecent } from '@/composables/search/useSearchRecents'
import type { RagSourceRef } from '@/stores/history'

export class WidgetUnavailableError extends Error {
  constructor(
    public readonly status: number,
    message?: string
  ) {
    super(message ?? (status === 404 ? 'Widget not found' : 'Widget unavailable'))
    this.name = 'WidgetUnavailableError'
  }
}

// Widget Interface
export interface Widget {
  id: number
  widgetId: string
  name: string
  taskPromptTopic: string
  agentId?: number | null
  status: 'active' | 'inactive'
  config: WidgetConfig
  isActive: boolean
  created: number
  updated: number
  stats?: {
    active_sessions: number
    total_messages: number
    ai_sessions: number
    human_sessions: number
    waiting_sessions: number
    internal_sessions: number
  }
  allowedDomains?: string[]
  access?: string
  shared?: boolean
  ownerId?: number
  ownerName?: string
  sharedVia?: { type: string; name: string } | null
}

export const CustomFieldDefSchema = z.discriminatedUnion('type', [
  z.object({
    id: z.string(),
    name: z.string(),
    type: z.literal('text'),
    options: z.undefined().optional(),
  }),
  z.object({
    id: z.string(),
    name: z.string(),
    type: z.literal('boolean'),
    options: z.undefined().optional(),
  }),
  z.object({
    id: z.string(),
    name: z.string(),
    type: z.literal('dropdown'),
    options: z.array(z.string()).min(1),
  }),
])

export type CustomFieldDef = z.infer<typeof CustomFieldDefSchema>

export interface WidgetConfig {
  position?: 'bottom-left' | 'bottom-right' | 'top-left' | 'top-right'
  primaryColor?: string
  iconColor?: string
  buttonIcon?: string
  buttonIconUrl?: string | null
  defaultTheme?: 'light' | 'dark'
  autoOpen?: boolean
  autoMessage?: string
  messageLimit?: number
  maxFileSize?: number
  allowedDomains?: string[]
  allowFileUpload?: boolean
  fileUploadLimit?: number
  customFields?: CustomFieldDef[]
  externalApiToken?: string
  externalApiUrl?: string
  sessionMode?: 'browser' | 'user'
  privacyPolicyUrl?: string
  disclosureCompany?: string
  dataProcessingAccepted?: boolean
  // Header subtitle. null = i18n default, '' = hide, string = verbatim.
  widgetSubtitle?: string | null
  // Operator-controlled display name for AI messages. null = i18n default
  // ("AI Assistant" / "KI-Assistent"); non-empty string = render verbatim.
  aiAssistantName?: string | null
  allowUnsignedVisitorId?: boolean // server-set: widget from before visitor-id signing
  // Human-handoff (Slack) configuration. Webhook URL stays on the server —
  // only `humanHandoffEnabled` (derived) leaks to the public widget config.
  slackWebhookUrl?: string
  humanHandoffTriggers?: string[]
  humanHandoffButtonEnabled?: boolean
}

export interface CreateWidgetRequest {
  name: string
  taskPromptTopic?: string
  agentId?: number | null
  websiteUrl?: string
  config?: WidgetConfig
}

export interface QuickCreateWidgetRequest {
  name: string
  websiteUrl: string
}

export interface UpdateWidgetRequest {
  name?: string
  config?: WidgetConfig
  status?: 'active' | 'inactive'
  agentId?: number | null
}

export interface EmbedCodeResponse {
  success: boolean
  embedCode: string
  legacyEmbedCode?: string
  wordpressShortcode: string
  widgetUrl: string
}

/**
 * List all widgets for current user
 */
export async function listWidgets(): Promise<Widget[]> {
  const data = await httpClient<{ success: boolean; widgets: Widget[] }>('/api/v1/widgets', {
    method: 'GET',
  })
  return data.widgets
}

/**
 * Create new widget
 */
export async function createWidget(request: CreateWidgetRequest): Promise<Widget> {
  const data = await httpClient<{ success: boolean; widget: Widget }>('/api/v1/widgets', {
    method: 'POST',
    body: JSON.stringify(request),
  })
  return data.widget
}

/**
 * Quick create widget with minimal setup (name + website only)
 * Uses default prompt and auto-adds website domain to allowed list
 */
export async function quickCreateWidget(request: QuickCreateWidgetRequest): Promise<Widget> {
  const data = await httpClient<{ success: boolean; widget: Widget }>('/api/v1/widgets', {
    method: 'POST',
    body: JSON.stringify({
      name: request.name,
      websiteUrl: request.websiteUrl,
    }),
  })
  return data.widget
}

/**
 * Get widget details
 */
export async function getWidget(widgetId: string): Promise<Widget> {
  const data = await httpClient<{ success: boolean; widget: Widget }>(
    `/api/v1/widgets/${widgetId}`,
    {
      method: 'GET',
    }
  )
  return data.widget
}

/**
 * Update widget
 */
export async function updateWidget(widgetId: string, request: UpdateWidgetRequest): Promise<void> {
  await httpClient<{ success: boolean }>(`/api/v1/widgets/${widgetId}`, {
    method: 'PUT',
    body: JSON.stringify(request),
  })
}

/** Deletes a widget and drops it from the search palette's recently opened list. */
export async function deleteWidget(widgetId: string): Promise<void> {
  await httpClient<{ success: boolean }>(`/api/v1/widgets/${widgetId}`, {
    method: 'DELETE',
  })
  forgetSearchRecent(`widget:${widgetId}`)
}

/**
 * Get embed code for widget
 */
export async function getEmbedCode(widgetId: string): Promise<EmbedCodeResponse> {
  return await httpClient<EmbedCodeResponse>(`/api/v1/widgets/${widgetId}/embed`, {
    method: 'GET',
  })
}

/**
 * Get widget statistics
 */
export async function getWidgetStats(widgetId: string): Promise<{
  active_sessions: number
  total_messages: number
}> {
  const data = await httpClient<{
    success: boolean
    stats: { active_sessions: number; total_messages: number }
  }>(`/api/v1/widgets/${widgetId}/stats`, {
    method: 'GET',
  })
  return data.stats
}

export type WidgetStreamStatusPayload = {
  status: string
  message?: string
  metadata?: Record<string, unknown>
}

export interface SendWidgetMessageOptions {
  chatId?: number
  fileIds?: number[]
  visitor?: WidgetVisitorIdentity
  apiUrl?: string
  headers?: Record<string, string>
  onChunk?: (chunk: string) => void | Promise<void>
  onStatus?: (payload: WidgetStreamStatusPayload) => void
}

export interface SendWidgetMessageResult {
  success: boolean
  messageId: number
  chatId: number
  metadata?: unknown
  remainingUploads?: number | null
  text: string
  ragSources?: RagSourceRef[]
}

/**
 * Send message to widget (public endpoint - no auth required, SSE streaming)
 */
export async function sendWidgetMessage(
  widgetId: string,
  text: string,
  sessionId: string,
  options: SendWidgetMessageOptions = {}
): Promise<SendWidgetMessageResult> {
  const { chatId, fileIds, visitor, apiUrl: apiUrlOverride, headers: extraHeaders } = options

  const config = useConfigStore()
  const apiUrl = apiUrlOverride ?? config.apiBaseUrl

  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    Accept: 'text/event-stream',
    'X-Widget-Session': sessionId,
    ...(typeof window !== 'undefined' && window.location?.host
      ? { 'X-Widget-Host': window.location.host }
      : {}),
    ...(extraHeaders ?? {}),
  }

  const payload: Record<string, unknown> = {
    sessionId,
    text,
  }

  if (typeof chatId === 'number') {
    payload.chatId = chatId
  }

  if (fileIds && fileIds.length > 0) {
    payload.files = fileIds
  }

  Object.assign(payload, visitorPayload(visitor))

  // Include credentials when in test/internal mode (dashboard context)
  const isDashboardMode =
    extraHeaders?.['X-Widget-Test-Mode'] === 'true' ||
    extraHeaders?.['X-Widget-Internal-Mode'] === 'true'
  const response = await postJsonWithBusyRetry(
    `${apiUrl}/api/v1/widget/${widgetId}/message`,
    headers,
    payload,
    isDashboardMode ? 'include' : 'omit',
    options.onStatus
  )
  if (!response.ok) {
    if (response.status === 404 || response.status === 503) {
      throw new WidgetUnavailableError(response.status)
    }
    const error = await response.json().catch(() => ({ error: 'Unknown error' }))
    throw new Error(error.error || `HTTP ${response.status}`)
  }

  return consumeWidgetStream(response, options, chatId)
}

/**
 * Read a widget SSE response to the end.
 *
 * Shared by the send path and the re-attach path so a turn picked back up
 * after a reload renders through exactly the same event handling as a live one.
 */
async function consumeWidgetStream(
  response: Response,
  options: SendWidgetMessageOptions,
  chatId?: number
): Promise<SendWidgetMessageResult> {
  const { onStatus } = options

  const decoder = new TextDecoder()
  let buffer = ''
  let messageId: number | null = null
  let finalChatId: number | null = null
  let metadata: unknown = null
  let remainingUploads: number | null = null
  let completed = false
  let aggregatedText = ''
  let ragSources: RagSourceRef[] | undefined

  const emitChunk = async (chunk: string) => {
    if (!chunk) {
      return
    }
    aggregatedText += chunk
    if (options.onChunk) {
      await options.onChunk(chunk)
    }
  }

  const processEvent = async (eventChunk: string) => {
    const lines = eventChunk.split('\n')
    const dataLines = lines
      .filter((line) => line.startsWith('data:'))
      .map((line) => line.slice(5).trim())
      .filter(Boolean)

    if (dataLines.length === 0) {
      return
    }

    const jsonStr = dataLines.join('')

    let data: Record<string, unknown>
    try {
      data = JSON.parse(jsonStr) as Record<string, unknown>
    } catch (error) {
      console.error('Failed to parse SSE data:', error, jsonStr)
      return
    }

    const status = (typeof data.status === 'string' ? data.status : null) ?? 'data'

    if (status === 'data' && typeof data.chunk === 'string') {
      await emitChunk(data.chunk)
    } else if (status === 'error') {
      const errMsg = typeof data.error === 'string' ? data.error : 'Streaming error'
      throw new Error(errMsg)
    } else if (status === 'complete') {
      messageId = typeof data.messageId === 'number' ? data.messageId : messageId
      finalChatId = typeof data.chatId === 'number' ? data.chatId : finalChatId
      metadata = data.metadata ?? metadata
      if (typeof data.remainingUploads === 'number') {
        remainingUploads = data.remainingUploads
      }
      if (Array.isArray(data.ragSources)) {
        ragSources = data.ragSources as RagSourceRef[]
      }
      if (onStatus) {
        onStatus(data as WidgetStreamStatusPayload)
      }
      completed = true
    } else {
      if (onStatus) {
        onStatus(data as WidgetStreamStatusPayload)
      }
    }
  }

  const handleBufferedEvents = async (eventText: string) => {
    const events = eventText.split('\n\n')
    for (const eventChunk of events) {
      if (!eventChunk.trim()) continue
      await processEvent(eventChunk)
      if (completed) {
        break
      }
    }
  }

  const reader =
    response.body && typeof response.body.getReader === 'function'
      ? response.body.getReader()
      : null

  if (reader) {
    try {
      while (true) {
        const { done, value } = await reader.read()
        if (done) {
          break
        }

        buffer += decoder.decode(value, { stream: true })
        const events = buffer.split('\n\n')
        buffer = events.pop() ?? ''

        for (const eventChunk of events) {
          await processEvent(eventChunk)
          if (completed) {
            break
          }
        }

        if (completed) {
          break
        }
      }

      if (!completed && buffer.trim() !== '') {
        await processEvent(buffer)
      }
    } finally {
      try {
        await reader.cancel()
      } catch {
        // ignore cancellation errors
      }
    }
  } else {
    const text = await response.text()
    await handleBufferedEvents(text)
  }

  if (messageId === null) {
    console.warn('[widgetsApi] Stream finished without messageId')
    messageId = -1
  }

  if (finalChatId === null) {
    finalChatId = typeof chatId === 'number' ? chatId : -1
  }

  return {
    success: true,
    messageId,
    chatId: finalChatId,
    metadata,
    remainingUploads,
    text: aggregatedText,
    ragSources,
  }
}

/**
 * Re-attach to a widget turn that is still generating on the server.
 *
 * A visitor who reloads the host page mid-answer would otherwise lose it: the
 * backend keeps the turn alive across the disconnect and buffers its events, so
 * this replays what was missed and then follows the live tail. `runId` comes
 * from `activeRun` in the session history response.
 */
export async function attachWidgetStream(
  widgetId: string,
  sessionId: string,
  runId: string,
  options: SendWidgetMessageOptions = {}
): Promise<SendWidgetMessageResult> {
  const config = useConfigStore()
  const apiUrl = options.apiUrl ?? config.apiBaseUrl

  const headers: Record<string, string> = {
    Accept: 'text/event-stream',
    'X-Widget-Id': widgetId,
    'X-Widget-Session': sessionId,
    ...(options.headers ?? {}),
  }

  const isDashboardMode =
    options.headers?.['X-Widget-Test-Mode'] === 'true' ||
    options.headers?.['X-Widget-Internal-Mode'] === 'true'

  const params = new URLSearchParams({ runId, from: '0' })
  const response = await fetch(`${apiUrl}/api/v1/messages/stream/attach?${params.toString()}`, {
    method: 'GET',
    headers,
    credentials: isDashboardMode ? 'include' : 'omit',
  })

  if (!response.ok) {
    if (response.status === 404 || response.status === 503) {
      throw new WidgetUnavailableError(response.status)
    }
    throw new Error(`Re-attach failed with status ${response.status}`)
  }

  return consumeWidgetStream(response, options, options.chatId)
}

/**
 * Upload file to widget (public endpoint - no auth required)
 */
export async function uploadWidgetFile(
  widgetId: string,
  sessionId: string,
  file: File,
  options?: { apiUrl?: string; headers?: Record<string, string> }
): Promise<{
  success: boolean
  file: {
    id: number
    filename: string
    size: number
    extracted_text_length: number
  }
  remainingUploads?: number
}> {
  const config = useConfigStore()
  const baseUrl = options?.apiUrl ?? config.apiBaseUrl

  const formData = new FormData()
  formData.append('file', file)

  const headers: Record<string, string> = {
    'X-Widget-Session': sessionId,
    ...(options?.headers ?? {}),
  }

  if (typeof window !== 'undefined' && window.location?.host) {
    headers['X-Widget-Host'] = window.location.host
  }

  // Include credentials when in test/internal mode (dashboard context)
  const isDashboardMode =
    options?.headers?.['X-Widget-Test-Mode'] === 'true' ||
    options?.headers?.['X-Widget-Internal-Mode'] === 'true'

  const response = await fetch(`${baseUrl}/api/v1/widget/${widgetId}/upload`, {
    method: 'POST',
    headers,
    body: formData,
    credentials: isDashboardMode ? 'include' : 'omit',
  })

  if (!response.ok) {
    if (response.status === 404 || response.status === 503) {
      throw new WidgetUnavailableError(response.status)
    }
    const error = await response.json().catch(() => ({ error: 'Upload failed' }))
    throw new Error(error.error || `HTTP ${response.status}: ${response.statusText}`)
  }

  return await response.json()
}

export interface SetupMessage {
  role: 'user' | 'assistant'
  content: string
}

/**
 * Send a message in the widget setup interview
 * Note: Conversation is NOT stored in database - history is passed from frontend
 */
export async function sendSetupMessage(
  widgetId: string,
  text: string,
  history: SetupMessage[],
  language?: string,
  mode?: 'interview' | 'flow-builder',
  currentFlow?: {
    triggers: Array<{ id: string; label: string; type?: string }>
    responses: Array<{ id: string; label: string; type?: string; meta?: Record<string, string> }>
    connections: Array<{ from: string; to: string }>
  }
): Promise<{
  success: boolean
  text: string
  progress: number
}> {
  const data = await httpClient<{
    success: boolean
    text: string
    progress: number
  }>(`/api/v1/widgets/${widgetId}/setup-chat`, {
    method: 'POST',
    body: JSON.stringify({ text, history, language, mode, currentFlow }),
  })
  return data
}

/**
 * Generate and save a custom prompt from the setup interview
 */
export async function generateWidgetPrompt(
  widgetId: string,
  generatedPrompt: string,
  history: SetupMessage[]
): Promise<{
  success: boolean
  promptTopic: string
  promptId: number
}> {
  const data = await httpClient<{
    success: boolean
    promptTopic: string
    promptId: number
  }>(`/api/v1/widgets/${widgetId}/generate-prompt`, {
    method: 'POST',
    body: JSON.stringify({ generatedPrompt, history }),
  })
  return data
}

/**
 * Upload widget button icon
 */
export async function uploadWidgetIcon(
  widgetId: string,
  file: File
): Promise<{
  success: boolean
  iconUrl: string
  filename: string
}> {
  const config = useConfigStore()
  const apiUrl = config.apiBaseUrl

  const formData = new FormData()
  formData.append('icon', file)

  const response = await fetch(`${apiUrl}/api/v1/widgets/${widgetId}/upload-icon`, {
    method: 'POST',
    credentials: 'include', // Use cookies for auth
    body: formData,
  })

  if (!response.ok) {
    const error = await response.json().catch(() => ({ error: 'Upload failed' }))
    throw new Error(error.error || `HTTP ${response.status}`)
  }

  return await response.json()
}

/**
 * Get the summary analysis prompt for a widget (custom or default).
 */
export async function getSummaryPrompt(
  widgetId: string
): Promise<{ prompt: string; isDefault: boolean; modelId: number }> {
  return await httpClient<{
    success: boolean
    prompt: string
    isDefault: boolean
    modelId: number
  }>(`/api/v1/widgets/${widgetId}/summaries/prompt`, { method: 'GET' })
}

/**
 * Create or update a custom summary prompt for a widget.
 */
export async function updateSummaryPrompt(
  widgetId: string,
  prompt: string,
  modelId: number = -1
): Promise<{ success: boolean }> {
  return await httpClient<{ success: boolean }>(`/api/v1/widgets/${widgetId}/summaries/prompt`, {
    method: 'PUT',
    body: JSON.stringify({ prompt, modelId }),
  })
}

/**
 * Reset the summary prompt to the system default.
 */
export async function resetSummaryPrompt(widgetId: string): Promise<{ success: boolean }> {
  return await httpClient<{ success: boolean }>(`/api/v1/widgets/${widgetId}/summaries/prompt`, {
    method: 'DELETE',
  })
}

/**
 * Get the AI setup interview prompt for a widget (custom or default).
 */
export async function getSetupPrompt(
  widgetId: string
): Promise<{ prompt: string; isDefault: boolean; modelId: number }> {
  return await httpClient<{
    success: boolean
    prompt: string
    isDefault: boolean
    modelId: number
  }>(`/api/v1/widgets/${widgetId}/setup/prompt`, { method: 'GET' })
}

/**
 * Create or update a custom setup interview prompt for a widget.
 */
export async function updateSetupPrompt(
  widgetId: string,
  prompt: string,
  modelId: number = -1
): Promise<{ success: boolean }> {
  return await httpClient<{ success: boolean }>(`/api/v1/widgets/${widgetId}/setup/prompt`, {
    method: 'PUT',
    body: JSON.stringify({ prompt, modelId }),
  })
}

/**
 * Reset the setup interview prompt to the system default.
 */
export async function resetSetupPrompt(widgetId: string): Promise<{ success: boolean }> {
  return await httpClient<{ success: boolean }>(`/api/v1/widgets/${widgetId}/setup/prompt`, {
    method: 'DELETE',
  })
}

export interface MemorySuggestion {
  id: number
  category: string
  key: string
  value: string
  widgetField: string
  responseType: 'text' | 'link' | 'list' | 'api' | 'custom'
  meta: Record<string, string>
}

export async function suggestMemories(widgetId: string): Promise<MemorySuggestion[]> {
  const res = await httpClient<{ suggestions: MemorySuggestion[] }>(
    `/api/v1/widgets/${widgetId}/suggest-memories`,
    { method: 'POST' }
  )
  return res.suggestions
}

/**
 * Trigger crawling of all link-type response URLs for a widget.
 * The backend fetches each URL, extracts text, chunks and vectorizes it for RAG.
 */
export async function triggerCrawl(
  widgetId: string
): Promise<{ success: boolean; urls_queued: number }> {
  return await httpClient<{ success: boolean; urls_queued: number }>(
    `/api/v1/widgets/${widgetId}/crawl`,
    { method: 'POST' }
  )
}

export interface TestApiResult {
  success: boolean
  reachable: boolean
  resolvedUrl?: string
  responsePreview?: string
  error?: string
  retryAfter?: number
}

/**
 * Send a one-off test message to the configured Slack webhook so the operator
 * can verify the integration before relying on it for live escalations.
 *
 * Server runs the actual POST so the webhook URL never has to be exposed to
 * the dashboard origin (CORS) or sit in browser network logs.
 */
export async function testHandoffWebhook(widgetId: string, webhookUrl: string): Promise<boolean> {
  try {
    const data = await httpClient<{ success: boolean }>(
      `/api/v1/widgets/${widgetId}/handoff/test`,
      {
        method: 'POST',
        body: JSON.stringify({ webhookUrl }),
      }
    )
    return Boolean(data.success)
  } catch (err) {
    console.debug('[widgetsApi] handoff webhook test failed', err)
    return false
  }
}

export async function testExternalApi(
  widgetId: string,
  testUserId: string,
  apiUrl?: string,
  apiToken?: string
): Promise<TestApiResult> {
  const body: Record<string, string> = { testUserId }
  if (apiUrl) body.apiUrl = apiUrl
  if (apiToken) body.apiToken = apiToken

  const response = await fetch(`${getApiBaseUrl()}/api/v1/widgets/${widgetId}/test-api`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    credentials: 'include',
    body: JSON.stringify(body),
  })

  const data: TestApiResult = await response.json()

  if (!response.ok) {
    return {
      success: false,
      reachable: false,
      error: data.error ?? `HTTP ${response.status}`,
      retryAfter: data.retryAfter,
    }
  }

  return data
}
