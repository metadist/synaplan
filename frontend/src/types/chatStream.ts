/**
 * SSE / streaming payloads for chat API (narrowed fields used by ChatView and widgets).
 */
import type { RagSourceRef } from '@/stores/history'
export interface StreamLinkItem {
  title?: string
  url: string
  description?: string
}

export interface StreamGeneratedFile {
  id: number
  filename: string
  path: string
  size: number
  type: string
  mime: string
}

export interface StreamSearchResult {
  query?: string
  title?: string
  url?: string
  description?: string
  published?: string
  source?: string
  thumbnail?: string
  /** True when the page body was read for the answer (deep research). */
  fetched?: boolean
  /** Where the URL actually resolved to (redirects / shortlinks), if different. */
  final_url?: string | null
  [key: string]: unknown
}

export interface StreamSuggestedModels {
  quick?: string[]
  medium?: string[]
  large?: string[]
}

export interface StreamMemoryRow {
  id: number
  category?: string
  key?: string
  value?: string
  source?: string
  messageId?: number | null
  created?: number
  updated?: number
}

export interface StreamFeedbackRow {
  id: number
  type?: string
  value?: string
}

export interface StreamDocRef {
  slug: string
  title: string
  url: string
}

/** A task node as announced in the `plan` event (multitask routing). */
export interface StreamTaskNode {
  node_id: string
  capability: string
  kind: string
}

export interface StreamEventMetadata {
  id?: number
  category?: string
  key?: string
  value?: string
  source?: string
  messageId?: number | null
  created?: number
  updated?: number
  action?: string
  /** Model routing during classify / generate */
  provider?: string
  model_name?: string
  language?: string
  memories?: StreamMemoryRow[]
  feedbacks?: StreamFeedbackRow[]
  /** Platform documentation cited for this turn (`docs_loaded`). */
  docs?: StreamDocRef[]
  /** Multitask routing (status === 'plan'): the visible task list + reply node. */
  plan?: StreamTaskNode[]
  reply_node?: string
  /** Multitask per-task events (task_update / task_chunk / task_file). */
  node_id?: string
  state?: string
  kind?: string
  chunk?: string
  capability?: string
  /** Live media progress (status === 'task_progress'). */
  provider_status?: string
  elapsed_seconds?: number
  percent?: number | null
  attempt?: number | null
  max_attempts?: number | null
  /** True on a task_update for a step that was cancelled by the user. */
  cancelled?: boolean
  /** Failure details on task_update (failed/skipped): error text + retry payload. */
  error?: string
  prompt?: string
  media_type?: string
  /** Sanitized step trace (task_update). */
  step_input?: string
  step_output?: string
  step_output_truncated?: boolean
  duration_ms?: number
  /** Web search (status === 'search_complete'): early sources + query. */
  results_count?: number
  query?: string
  results?: StreamSearchResult[]
  /** Deep research (status === 'reading_pages' / 'pages_read'): result pages read. */
  pages_total?: number
  pages_read?: number
  pages_attempted?: number
  /** Linked pages (status === 'fetching_urls' / 'urls_fetched'). */
  urls_total?: number
  urls_read?: number
  [key: string]: unknown
}

/** Per-request performance breakdown emitted by the backend just before `complete`. */
export interface StreamPerfPayload {
  phases?: Record<string, number>
  marks?: Record<string, number>
  total_ms?: number
}

/** Normalized chat stream event from /api/v1/messages/stream */
export interface StreamUpdatePayload {
  status?: string
  chunk?: string
  /**
   * On the first `data` of a continued answer: the last word the answer gives
   * up, because it may be unfinished and the rest writes it again, and the
   * white space the answer ends in without it.
   */
  seam?: { dropped: string; space: string }
  /**
   * Id of the resumable run backing this turn, sent once as `run_started`.
   * Lets the client re-attach to the still-generating turn after a reload or
   * a trip to another view (`chatApi.attachStream`).
   */
  runId?: string
  error?: string
  message?: string
  messageId?: number
  chatId?: number
  content?: string
  url?: string
  type?: string
  truncated?: boolean
  /** Measured reasoning seconds, sent with `complete`. Absent when the turn stored none. */
  thinking_seconds?: number | null
  metadata?: StreamEventMetadata
  links?: StreamLinkItem[]
  generatedFile?: StreamGeneratedFile
  documentChanges?: Array<{
    labelKey: string
    labelParams?: Record<string, unknown>
    ok: boolean
  }>
  documentVersion?: number
  documentFidelityLossy?: boolean
  /** Voice-reply failure reason when TTS was requested but no audio was stored (#2282). */
  voiceReplyFailed?: 'provider_error' | 'empty_text' | 'rate_limited' | null
  searchResults?: StreamSearchResult[]
  ragSources?: RagSourceRef[] | null
  memoryIds?: number[]
  feedbackIds?: number[]
  docs?: StreamDocRef[]
  provider?: string
  model?: string
  model_id?: number | null
  topic?: string
  effort?: string | null
  effortNotice?: string | null
  researchRunId?: string | null
  originalTopic?: string | null
  originalMediaType?: string | null
  errorReason?: string | null
  canRetryModel?: boolean
  errorDebug?: string | null
  /**
   * Title the server generated for this chat, sent only on the turn that
   * named it (#1500).
   */
  chatTitle?: string
  limit_type?: string
  action_type?: string
  used?: number
  limit?: number
  remaining?: number
  reset_at?: number | null
  user_level?: string
  phone_verified?: boolean
  install_command?: string
  suggested_models?: StreamSuggestedModels
  /** Phase 0 instrumentation payload (only present on `status === 'perf'`). */
  phases?: Record<string, number>
  marks?: Record<string, number>
  total_ms?: number
  /** Voice-reply failure reason on `status === 'voice_reply_failed'` (#2282). */
  reason?: string
  [key: string]: unknown
}
