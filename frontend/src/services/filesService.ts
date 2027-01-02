import { z } from 'zod'
import { api } from './apiService'
import { httpClient, getApiBaseUrl, refreshAccessToken } from './api/httpClient'
import { parseResponse } from './api/parseResponse'
import { saveOrDownloadBlob } from './api/nativeDownload'
import { isNativeApp } from './api/nativeRuntime'
import { getNativeAccessToken } from './api/nativeAuth'
import { fileSourceSchema, type FileSource } from './fileSources'
import { forgetSearchRecent } from '@/composables/search/useSearchRecents'
import type { RefusedFile } from '@/composables/useFileRefusal'
import {
  FileEditSessionResponseSchema,
  GetApiFilesGroupsResponseSchema,
  type PostApiFilesCheckUploadResponseSchema,
  PostApiFilesDescribeResponseSchema,
  PostApiFilesIndexPromptResponseSchema,
  PostApiFilesProcessResponseSchema,
  PostApiFilesReVectorizeResponseSchema,
  type PostApiFilesUploadResponseSchema,
} from '@/generated/api-schemas'

export type UploadCheckResponse = z.infer<typeof PostApiFilesCheckUploadResponseSchema>

/**
 * Pre-flight check before uploading a file body. Sends only metadata so the
 * server can reject quota/size/extension/rate-limit violations in milliseconds.
 */
export async function checkUpload(
  filename: string,
  size: number,
  mime?: string
): Promise<UploadCheckResponse> {
  return httpClient<UploadCheckResponse>('/api/v1/files/check-upload', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ filename, size, mime }),
  })
}

export interface UploadFileOptions {
  files: File[]
  groupKey?: string
  processLevel?: 'store' | 'extract' | 'vectorize' | 'full'
  onProgress?: (progress: UploadProgress) => void
  /**
   * Phase transitions during a single batch transfer. Lets the UI show
   * actionable hints ("taking longer than usual…", "saving on server…")
   * instead of a frozen percentage. Optional — callers that don't care can
   * omit it.
   */
  onPhase?: (phase: UploadPhase) => void
  signal?: AbortSignal
  /**
   * Abort the transfer if NO upload-progress event fires for this many ms
   * while the request body is still being sent. This is the guard against
   * the "stuck at 89% forever" failure where a proxy / body-size / timeout
   * limit silently stops draining the body (the request never reaches PHP,
   * so no error ever comes back). A live connection always emits progress,
   * so a genuinely slow-but-working upload is never cut off. Default 45s.
   */
  stallTimeoutMs?: number
  /**
   * Emit a 'slow' phase (soft, non-fatal warning) if no upload progress
   * fires for this many ms — earlier than {@link stallTimeoutMs} — so the
   * UI can reassure the user before we give up. Default 10s.
   */
  slowWarningMs?: number
  /**
   * Abort if the server sends no response within this many ms AFTER the
   * body is fully uploaded. Defaults to disabled (undefined) because
   * synchronous `vectorize`/`full` uploads can legitimately take minutes.
   * Callers that only `store` (fast) should pass a tight value so a hung
   * backend surfaces an error instead of spinning forever.
   */
  serverTimeoutMs?: number
}

export type UploadPhase = 'uploading' | 'slow' | 'finishing'

export interface UploadProgress {
  loaded: number
  total: number
  percentage: number
}

/**
 * Why an upload failed, in machine-readable form, so the UI can show a
 * specific, localized, secret-free message + a remediation hint instead of
 * a raw status code or — worse — nothing at all.
 */
export type UploadFailureCode =
  | 'too_large' // 413 — file/body exceeds a server or proxy limit
  | 'forbidden' // 403 — blocked by an edge layer (WAF / firewall / proxy)
  | 'gateway' // 502 / 503 / 504 — LB or backend node unavailable
  | 'server_error' // other 5xx
  | 'network' // connection dropped / DNS / TLS (xhr error, status 0)
  | 'transfer_stalled' // body stopped draining mid-flight (the 89% case)
  | 'server_timeout' // body sent, backend never answered
  | 'invalid_response' // 2xx but body wasn't valid JSON
  | 'http_error' // any other non-2xx with a parseable message

/**
 * UploadFailedError — a transfer-level failure with a classified reason.
 * Carries the HTTP status (when there was one) and the percentage reached
 * so the UI can tell the user *where* it broke without leaking any payload.
 */
export class UploadFailedError extends Error {
  constructor(
    public readonly code: UploadFailureCode,
    message: string,
    public readonly status?: number,
    public readonly percentReached?: number
  ) {
    super(message)
    this.name = 'UploadFailedError'
  }
}

export interface UploadedFile {
  id: number
  filename: string
  size: number
  mime: string
  path: string
  group_key: string
  extracted_text_length?: number
  extraction_strategy?: string
  chunks_created?: number
  vectorized?: boolean
  /** `vectorizing` while a worker indexes the rest, `error` when it could not be read. */
  status?: string
  /** Why the stored file could not be read or indexed ({@link FileItem.failure}). */
  code?: string
  processing_time_ms: number
}

/**
 * A file that was not stored, with the code that says why: one the question
 * before the upload refused (nothing of it was sent), or one the server
 * refused when it arrived.
 */
export type UploadRefusedFile =
  NonNullable<z.infer<typeof PostApiFilesUploadResponseSchema>['errors']>[number] | RefusedFile

export interface UploadResponse {
  /** False as soon as one file was not stored. `files` still lists the stored ones. */
  success: boolean
  files: UploadedFile[]
  errors: UploadRefusedFile[]
  total_time_ms: number
  process_level: string
}

// Zod schemas are the single source of truth for the file API data shapes:
// each schema both validates the JSON at runtime (where we call `.parse()`)
// and produces the static TypeScript type via `z.infer` — so the types can
// never drift from the validation (AGENTS.md "Type Safety & Validation").
export { fileSourceSchema, type FileSource }

export const fileVectorStateSchema = z.enum([
  'none',
  'pending',
  'vectorized',
  'failed',
  'not_applicable',
  // Changed since it was read. It stays searchable with the text before.
  'stale',
])
export type FileVectorState = z.infer<typeof fileVectorStateSchema>

export const fileOriginKindSchema = z.enum([
  'image',
  'video',
  'audio',
  'calendar',
  'document',
  'artefact',
])
export type FileOriginKind = z.infer<typeof fileOriginKindSchema>

export const fileItemSchema = z.object({
  id: z.number(),
  filename: z.string(),
  /** Original (source) name when present, else the stored name (§4.4). */
  display_name: z.string().optional(),
  original_name: z.string().nullable().optional(),
  path: z.string(),
  file_type: z.string(),
  file_size: z.number(),
  mime: z.string(),
  status: z.string(),
  /** Provenance: where the file came from (§3.1, §4.4). */
  source: fileSourceSchema.optional(),
  origin_kind: fileOriginKindSchema.nullable().optional(),
  incoming: z.boolean().optional(),
  provider: z.string().nullable().optional(),
  generated: z.boolean().optional(),
  generated_model: z.string().nullable().optional(),
  credentials: z.string().nullable().optional(),
  thumb_url: z.string().nullable().optional(),
  text_preview: z.string(),
  /** Length of the stored extract; 0 on a failed row means nothing was readable. */
  extracted_text_length: z.number().optional(),
  /** Why a failed row is empty: `error` in English, `failure` as a code (`files.failure.*`). */
  error: z.string().nullable().optional(),
  failure: z.string().nullable().optional(),
  uploaded_at: z.number(),
  uploaded_date: z.string(),
  message_id: z.number().nullable(),
  /** Owning chat id (resolved from the originating message) for deep-linking. */
  chat_id: z.number().nullable().optional(),
  is_attached: z.boolean().optional(),
  group_key: z.string().nullable().optional(),
  /** What the folder is called; null when a machine key's owner is gone. */
  group_label: z.string().nullable().optional(),
  chunks: z.number().optional(),
  chunk_count: z.number().optional(),
  /** Authoritative vectorization state (§3.1, §4.2). */
  vector_state: fileVectorStateSchema.optional(),
  is_vectorized: z.boolean().optional(),
})
export type FileItem = z.infer<typeof fileItemSchema>

export const fileFacetsSchema = z.object({
  source: z.record(z.string(), z.number()),
  vector_state: z.record(z.string(), z.number()),
  incoming: z.number(),
  total: z.number(),
})
export type FileFacets = z.infer<typeof fileFacetsSchema>

export const fileListResponseSchema = z.object({
  success: z.boolean(),
  files: z.array(fileItemSchema),
  shared: z
    .object({
      resourceId: z.string(),
      canEdit: z.boolean(),
    })
    .nullable()
    .optional(),
  pagination: z.object({
    page: z.number(),
    limit: z.number(),
    total: z.number(),
    pages: z.number(),
  }),
})
export type FileListResponse = z.infer<typeof fileListResponseSchema>

// Fallback when the server pre-flight response doesn't include
// `max_files_per_request` (older deployments) — match PHP's historical
// default to stay on the safe side.
const DEFAULT_MAX_FILES_PER_REQUEST = 20

/**
 * Upload files with processing and progress tracking.
 *
 * Performs a metadata-only pre-flight check first (filename + size) so that
 * uploads which would be rejected for quota, size, extension, or rate-limit
 * reasons fail FAST and deterministically — preventing client/proxy timeouts
 * when streaming a large body that is going to be rejected anyway.
 *
 * A file the pre-flight refuses is not sent and comes back in `errors`, with
 * the code that says why; the files it allows are uploaded all the same, so
 * one refused file does not hold back the rest of a selection.
 *
 * Splits the file list into batches sized by the server's published
 * `max_files_per_request` (PHP `max_file_uploads`) so the user can drop 50+
 * files into the RAG manager without PHP silently truncating $_FILES at
 * the first 20. Batches run sequentially so per-file errors stay attributable
 * and the visible progress bar advances monotonically.
 *
 * Uses XMLHttpRequest for the actual transfer to support upload progress.
 *
 * @param options Upload options with files, processing level, and optional progress callback
 * @returns Aggregated upload response across all batches
 */
export const uploadFiles = async (options: UploadFileOptions): Promise<UploadResponse> => {
  // Pre-flight all files concurrently — N small HEAD-style metadata
  // requests in parallel beat N sequential round-trips when the user
  // drops a folder of files. Every rejection is reported, in the original
  // file order, so the user sees all of them at once.
  const checks = await Promise.all(
    options.files.map((file) => checkUpload(file.name, file.size, file.type))
  )
  const refused: UploadRefusedFile[] = []
  const allowed: File[] = []
  checks.forEach((check, i) => {
    const file = options.files[i]
    if (check.allowed) allowed.push(file)
    else {
      const { code, resetAt, max_file_size: maxSize } = check
      refused.push({ filename: file.name, code, resetAt, maxSize })
    }
  })

  const sent = await uploadAllowed({ ...options, files: allowed }, checks[0]?.max_files_per_request)
  return {
    ...sent,
    success: sent.success && refused.length === 0,
    errors: [...refused, ...sent.errors],
  }
}

/** Uploads the files the pre-flight allowed, in as many requests as the server takes. */
const uploadAllowed = async (
  options: UploadFileOptions,
  maxFilesPerRequest: unknown
): Promise<UploadResponse> => {
  if (options.files.length === 0) {
    const process_level = options.processLevel ?? 'vectorize'
    return { success: true, files: [], errors: [], total_time_ms: 0, process_level }
  }

  // Use the cap reported by the pre-flight (same value from every file —
  // all checks hit the same backend). Falls back to 20 if absent.
  const batchSize = Math.max(1, Number(maxFilesPerRequest) || DEFAULT_MAX_FILES_PER_REQUEST)

  // Total upload size in bytes — kept in real units across batches so the
  // UI's `formatFileSize(loaded)` / `formatFileSize(total)` render truthful
  // values. The first iteration used a synthetic `totalFiles * 1000` scale
  // which made the Files-page progress label read as e.g. "50 KB of 50 KB"
  // while uploading 50 files (flagged in PR #1013 review).
  const totalBytes = options.files.reduce((sum, file) => sum + file.size, 0)

  // Single-batch fast path: no chunking overhead when the selection already
  // fits in one request (covers the vast majority of widget uploads).
  if (options.files.length <= batchSize) {
    return uploadFilesBatch(options, options.files, 0, totalBytes)
  }

  const aggregated: UploadResponse = {
    success: true,
    files: [],
    errors: [],
    total_time_ms: 0,
    process_level: options.processLevel ?? 'vectorize',
  }

  let bytesUploaded = 0
  for (let offset = 0; offset < options.files.length; offset += batchSize) {
    const batch = options.files.slice(offset, offset + batchSize)

    const batchResult = await uploadFilesBatch(options, batch, bytesUploaded, totalBytes)

    bytesUploaded += batch.reduce((sum, file) => sum + file.size, 0)

    aggregated.files.push(...batchResult.files)
    aggregated.errors.push(...batchResult.errors)
    aggregated.total_time_ms += batchResult.total_time_ms ?? 0
    aggregated.process_level = batchResult.process_level ?? aggregated.process_level
    if (!batchResult.success) {
      aggregated.success = false
    }
  }

  return aggregated
}

/**
 * Classify a non-2xx XHR response into an {@link UploadFailedError} with a
 * machine-readable code, preferring the backend's JSON `error` message when
 * present (e.g. the max_file_uploads 413) and falling back to a clear,
 * status-derived message when a proxy returns non-JSON (e.g. an HTML 413/502).
 */
const buildHttpError = (xhr: XMLHttpRequest): UploadFailedError => {
  let serverMessage = ''
  try {
    const parsed = JSON.parse(xhr.responseText)
    if (parsed && typeof parsed.error === 'string') serverMessage = parsed.error
  } catch {
    // Non-JSON body (proxy/HTML error page) — fall back to status mapping.
  }

  const status = xhr.status
  if (status === 413) {
    return new UploadFailedError(
      'too_large',
      serverMessage || 'The server or a proxy rejected this upload as too large',
      status
    )
  }
  if (status === 403) {
    // The upload endpoint itself never returns 403 (it answers 401/400/413),
    // so a 403 here is an edge layer — WAF, firewall, or reverse proxy —
    // blocking the request body before it reaches the backend.
    return new UploadFailedError(
      'forbidden',
      serverMessage || 'Upload blocked by a security layer before reaching the server',
      status
    )
  }
  if (status === 502 || status === 503 || status === 504) {
    return new UploadFailedError(
      'gateway',
      serverMessage || `Server temporarily unavailable (${status})`,
      status
    )
  }
  if (status >= 500) {
    return new UploadFailedError(
      'server_error',
      serverMessage || `Server error (${status})`,
      status
    )
  }
  return new UploadFailedError(
    'http_error',
    serverMessage || `Upload failed: ${status} ${xhr.statusText}`,
    status
  )
}

/**
 * Upload a single batch of files (≤ server max_file_uploads).
 *
 * Reports progress in bytes within the parent call's `totalBytes` so the
 * caller sees a single, monotonically-increasing progress bar across all
 * batches AND can render `loaded`/`total` directly as file sizes.
 */
const uploadFilesBatch = async (
  options: UploadFileOptions,
  batch: File[],
  bytesAlreadyUploaded: number,
  totalBytes: number
): Promise<UploadResponse> => {
  const buildFormData = (): FormData => {
    const fd = new FormData()
    batch.forEach((file) => fd.append('files[]', file))
    if (options.groupKey) fd.append('group_key', options.groupKey)
    if (options.processLevel) fd.append('process_level', options.processLevel)
    // Explicit declared count lets the backend detect PHP's silent `max_file_uploads`
    // truncation and respond 413 instead of swallowing the missing files.
    fd.append('file_count', String(batch.length))
    return fd
  }

  // No progress callback → simple fetch path (no chunking visualisation needed).
  if (!options.onProgress) {
    return httpClient<UploadResponse>('/api/v1/files/upload', {
      method: 'POST',
      body: buildFormData(),
      signal: options.signal,
    })
  }

  // Translate per-batch xhr progress into a cumulative byte counter that
  // spans the entire user-visible upload, so the caller's progress bar
  // moves monotonically (0 → 100%) instead of jumping back to 0% on every
  // batch boundary. `loaded`/`total` are real bytes — `FilesView.vue`
  // formats them with `formatFileSize()` for the status text.
  const reportProgress = (batchLoaded: number) => {
    if (!options.onProgress) return
    const safeTotal = totalBytes > 0 ? totalBytes : 1
    const loaded = Math.min(safeTotal, bytesAlreadyUploaded + batchLoaded)
    options.onProgress({
      loaded,
      total: safeTotal,
      percentage: Math.min(100, Math.round((loaded / safeTotal) * 100)),
    })
  }

  const STALL_MS = options.stallTimeoutMs ?? 45_000
  const SLOW_MS = options.slowWarningMs ?? 10_000
  const SERVER_MS = options.serverTimeoutMs // undefined => no server-response deadline

  const totalForLog = totalBytes > 0 ? totalBytes : 1
  const startedAt = Date.now()
  // Diagnostics are intentionally payload-free: only filename, size, phase
  // and timing — never headers, body, or response text. Safe to leave on in
  // production so support can reconstruct a stuck upload from the console.
  const diag = (event: string, extra?: Record<string, unknown>) => {
    const names = batch.map((f) => f.name).join(', ')
    console.info(
      `[upload] ${event} — files="${names}" bytes=${totalForLog} +${Date.now() - startedAt}ms`,
      extra ?? ''
    )
  }

  const sendXhr = (isRetry = false): Promise<UploadResponse> =>
    new Promise<UploadResponse>((resolve, reject) => {
      const xhr = new XMLHttpRequest()
      const baseUrl = getApiBaseUrl()

      // Distinguish a watchdog-triggered abort from a user-triggered one so
      // the UI can tell "you cancelled" apart from "the connection died".
      let watchdogFailure: UploadFailedError | null = null
      let lastPercent = 0
      let stallTimer: ReturnType<typeof setTimeout> | null = null
      let slowTimer: ReturnType<typeof setTimeout> | null = null
      let serverTimer: ReturnType<typeof setTimeout> | null = null

      const clearTimers = () => {
        if (stallTimer) clearTimeout(stallTimer)
        if (slowTimer) clearTimeout(slowTimer)
        if (serverTimer) clearTimeout(serverTimer)
        stallTimer = slowTimer = serverTimer = null
      }

      const failViaWatchdog = (err: UploadFailedError) => {
        watchdogFailure = err
        diag('watchdog-abort', { code: err.code, percent: lastPercent })
        xhr.abort()
      }

      // (Re)arm the transfer-stall guard: fires only if NO progress arrives
      // for STALL_MS while the body is still being sent.
      const armTransferWatchdogs = () => {
        if (stallTimer) clearTimeout(stallTimer)
        if (slowTimer) clearTimeout(slowTimer)
        slowTimer = setTimeout(() => {
          options.onPhase?.('slow')
          diag('slow', { percent: lastPercent })
        }, SLOW_MS)
        stallTimer = setTimeout(() => {
          failViaWatchdog(
            new UploadFailedError(
              'transfer_stalled',
              `Upload stalled at ${lastPercent}% — the connection stopped sending data`,
              undefined,
              lastPercent
            )
          )
        }, STALL_MS)
      }

      const onAbort = () => xhr.abort()
      const cleanup = () => {
        clearTimers()
        if (options.signal) {
          options.signal.removeEventListener('abort', onAbort)
        }
      }

      if (options.signal) {
        if (options.signal.aborted) {
          reject(new DOMException('Upload cancelled', 'AbortError'))
          return
        }
        options.signal.addEventListener('abort', onAbort)
      }

      xhr.upload.addEventListener('progress', (event) => {
        if (event.lengthComputable) {
          lastPercent = Math.min(100, Math.round((event.loaded / (event.total || 1)) * 100))
          reportProgress(event.loaded)
          armTransferWatchdogs()
        }
      })

      // Body fully flushed to the OS socket. `load` fires only on a successful
      // upload (unlike `loadend`, which also fires on abort/error), so the
      // "finishing" phase and the server-response deadline are armed only when
      // the transfer actually completed. Abort/error are handled by their own
      // listeners below, which run cleanup().
      xhr.upload.addEventListener('load', () => {
        if (stallTimer) clearTimeout(stallTimer)
        if (slowTimer) clearTimeout(slowTimer)
        stallTimer = slowTimer = null
        options.onPhase?.('finishing')
        diag('body-sent')
        if (SERVER_MS !== undefined) {
          serverTimer = setTimeout(() => {
            failViaWatchdog(
              new UploadFailedError(
                'server_timeout',
                'File uploaded but the server did not respond in time',
                undefined,
                100
              )
            )
          }, SERVER_MS)
        }
      })

      xhr.addEventListener('load', async () => {
        cleanup()
        if (xhr.status >= 200 && xhr.status < 300) {
          diag('done', { status: xhr.status })
          try {
            const response = JSON.parse(xhr.responseText)
            resolve(response)
          } catch {
            reject(
              new UploadFailedError('invalid_response', 'Invalid response from server', xhr.status)
            )
          }
        } else if (xhr.status === 401 && !isRetry) {
          try {
            const refreshResult = await refreshAccessToken()
            if (refreshResult.success) {
              resolve(await sendXhr(true))
            } else if (refreshResult.transient) {
              reject(
                new UploadFailedError('gateway', 'Authentication temporarily unavailable', 503)
              )
            } else {
              window.location.href = '/login?reason=session_expired'
              reject(new Error('Session expired'))
            }
          } catch {
            reject(new UploadFailedError('network', 'Authentication temporarily unavailable', 0))
          }
        } else if (xhr.status === 401) {
          window.location.href = '/login?reason=session_expired'
          reject(new Error('Session expired'))
        } else {
          diag('http-error', { status: xhr.status })
          reject(buildHttpError(xhr))
        }
      })

      xhr.addEventListener('error', () => {
        cleanup()
        diag('network-error', { percent: lastPercent })
        reject(
          new UploadFailedError(
            'network',
            'Network error during upload — the connection was lost',
            undefined,
            lastPercent
          )
        )
      })

      xhr.addEventListener('abort', () => {
        cleanup()
        // A watchdog abort carries its own classified error; otherwise this
        // was the user (or unmount) cancelling, which stays an AbortError.
        if (watchdogFailure) {
          reject(watchdogFailure)
        } else {
          reject(new DOMException('Upload cancelled', 'AbortError'))
        }
      })

      xhr.open('POST', `${baseUrl}/api/v1/files/upload`)

      // Web authenticates via HttpOnly cookies (credentialed CORS). The native
      // shell is cross-origin against `Access-Control-Allow-Origin: *`, where
      // the browser REJECTS credentialed requests outright (the upload would
      // fail with a bare network error). So on native we omit credentials and
      // replay the Bearer access token instead — mirroring httpClient (Epic 3,
      // required by 7.1's cross-origin upload).
      if (isNativeApp()) {
        xhr.withCredentials = false
        const accessToken = getNativeAccessToken()
        if (accessToken) {
          xhr.setRequestHeader('Authorization', `Bearer ${accessToken}`)
        }
      } else {
        xhr.withCredentials = true
      }

      options.onPhase?.('uploading')
      diag('start')
      armTransferWatchdogs()
      xhr.send(buildFormData())
    })

  return sendXhr()
}

export type FileSortOrder =
  'date_desc' | 'date_asc' | 'name_asc' | 'name_desc' | 'size_asc' | 'size_desc'

export interface FileListOptions {
  groupKey?: string
  search?: string
  fileType?: string
  /** Comma-separated provenance source(s) to filter by (§5). */
  source?: string
  /** Comma-separated provenance source(s) to leave out. Omitted, nothing is excluded. */
  excludeSource?: string
  /** Comma-separated vector state(s) to filter by (§5). */
  vectorState?: string
  /** Comma-separated generated origin kind(s) to filter by (§5). */
  originKind?: string
  /** true = only Incoming inbox, false = exclude incoming, undefined = all (§5). */
  incoming?: boolean
  sort?: FileSortOrder
  dateFrom?: number
  dateTo?: number
  page?: number
  limit?: number
  /** Shared knowledge-folder id (`ownerId:groupKey`) to list instead of the caller's files. */
  sharedFolder?: string
}

function fileListParams(
  options: FileListOptions,
  paging: boolean
): Record<string, string | number> {
  const params: Record<string, string | number> = {}
  if (paging) {
    params.page = options.page ?? 1
    params.limit = options.limit ?? 50
  }
  if (options.groupKey) params.group_key = options.groupKey
  if (options.search) params.search = options.search
  if (options.fileType) params.file_type = options.fileType
  if (options.source) params.source = options.source
  if (options.excludeSource) params.exclude_source = options.excludeSource
  if (options.vectorState) params.vector_state = options.vectorState
  if (options.originKind) params.origin_kind = options.originKind
  if (options.incoming !== undefined) params.incoming = options.incoming ? 1 : 0
  if (options.sort) params.sort = options.sort
  if (options.dateFrom) params.date_from = options.dateFrom
  if (options.dateTo) params.date_to = options.dateTo
  if (options.sharedFolder) params.shared_folder = options.sharedFolder
  return params
}

export const listFiles = async (options: FileListOptions = {}): Promise<FileListResponse> => {
  const params = fileListParams(options, true)

  const response = await api.get('/api/v1/files', { params })
  return parseResponse(fileListResponseSchema, response.data, '/api/v1/files')
}

/**
 * Faceted counts for the filter bar + Incoming tab badge (§5).
 */
export const getFacets = async (): Promise<FileFacets> => {
  const response = await api.get<{ success: boolean; facets: unknown }>('/api/v1/files/facets')
  return fileFacetsSchema.parse(response.data.facets)
}

/**
 * Triage (keep) an incoming file: clear the incoming flag, optionally file it
 * in a knowledge group (§5, §3.3).
 */
export const acceptIncoming = async (
  fileId: number,
  groupKey?: string
): Promise<{ success: boolean; id: number; group_key: string | null }> => {
  const response = await api.post<{ success: boolean; id: number; group_key: string | null }>(
    `/api/v1/files/${fileId}/accept`,
    groupKey ? { group_key: groupKey } : {}
  )
  return response.data
}

/**
 * Triage (keep) multiple incoming files in one call (§5, §3.3).
 */
export const acceptIncomingBulk = async (
  fileIds: number[],
  groupKey?: string
): Promise<{ success: boolean; accepted: number; group_key: string | null }> => {
  const response = await api.post<{ success: boolean; accepted: number; group_key: string | null }>(
    '/api/v1/files/accept',
    groupKey ? { ids: fileIds, group_key: groupKey } : { ids: fileIds }
  )
  return response.data
}

/** Deletes a file and drops it from the search palette's recently opened list. */
export const deleteFile = async (
  fileId: number
): Promise<{ success: boolean; message: string }> => {
  const response = await api.delete<{ success: boolean; message: string }>(
    `/api/v1/files/${fileId}`
  )
  forgetSearchRecent(`file:${fileId}`)
  return response.data
}

/**
 * Delete multiple files
 *
 * @param fileIds Array of file IDs to delete
 * @returns Array of results
 */
export const deleteMultipleFiles = async (
  fileIds: number[]
): Promise<Array<{ fileId: number; success: boolean; error?: string }>> => {
  const results = await Promise.allSettled(fileIds.map((id) => deleteFile(id)))

  return results.map((result, index) => ({
    fileId: fileIds[index],
    success: result.status === 'fulfilled',
    error: result.status === 'rejected' ? String(result.reason) : undefined,
  }))
}

export const deleteFolderResponseSchema = z.object({
  success: z.boolean(),
  deleted_files: z.number(),
  deleted_chunks: z.number(),
})
export type DeleteFolderResponse = z.infer<typeof deleteFolderResponseSchema>

/**
 * Delete a knowledge folder: its files and any vector chunks still filed under
 * that name. Chunks can outlive the files, and the folder tile stays until
 * those chunks are removed.
 */
export const deleteFolder = async (groupKey: string): Promise<DeleteFolderResponse> => {
  const response = await api.delete(
    `/api/v1/files/groups?group_key=${encodeURIComponent(groupKey)}`
  )
  return deleteFolderResponseSchema.parse(response.data)
}

export type FileGroup = z.infer<typeof GetApiFilesGroupsResponseSchema>['groups'][number]

/**
 * The knowledge folders: each key (`name`, passed back as `group_key`), what it
 * is called (`label`) and how many files it holds.
 */
export const getFileGroups = async (
  options: Pick<
    FileListOptions,
    | 'search'
    | 'fileType'
    | 'source'
    | 'excludeSource'
    | 'vectorState'
    | 'originKind'
    | 'incoming'
    | 'dateFrom'
    | 'dateTo'
  > = {}
): Promise<FileGroup[]> => {
  const params = fileListParams(options, false)

  const response = await api.get('/api/v1/files/groups', { params })
  return parseResponse(GetApiFilesGroupsResponseSchema, response.data, '/api/v1/files/groups')
    .groups
}

/**
 * Get file content/text
 *
 * @param fileId File ID
 * @returns File content details
 */
export const getFileContent = async (
  fileId: number
): Promise<{
  id: number
  filename: string
  file_path: string
  file_type: string
  file_size?: number
  mime?: string
  extracted_text: string
  status: string
  uploaded_at: number
  uploaded_date: string
}> => {
  const response = await api.get<{
    id: number
    filename: string
    file_path: string
    file_type: string
    file_size?: number
    mime?: string
    extracted_text: string
    status: string
    uploaded_at: number
    uploaded_date: string
  }>(`/api/v1/files/${fileId}/content`)
  return response.data
}

/**
 * Download a file
 *
 * @param fileId File ID
 * @param filename Original filename for download
 */
export const exportUrl = (fileId: number, format = 'pdf', inline = false): string => {
  const params = new URLSearchParams({ format })
  if (inline) params.set('inline', '1')
  return `${getApiBaseUrl()}/api/v1/files/${fileId}/export?${params.toString()}`
}

export const exportFile = async (
  fileId: number,
  format: 'pdf',
  filename: string
): Promise<void> => {
  const blob = await httpClient<Blob>(`/api/v1/files/${fileId}/export`, {
    responseType: 'blob',
    params: { format },
  })
  await saveOrDownloadBlob(blob, filename)
}

export const exportGuestFile = async (
  sessionId: string,
  fileId: number,
  format: 'pdf',
  filename: string
): Promise<void> => {
  const blob = await httpClient<Blob>(
    `/api/v1/guest/files/${encodeURIComponent(sessionId)}/${fileId}/export`,
    {
      responseType: 'blob',
      params: { format },
    }
  )
  await saveOrDownloadBlob(blob, filename)
}

const CombineFilesResponseSchema = z.object({
  id: z.number(),
  filename: z.string(),
  file_type: z.string(),
  file_size: z.number(),
})

export const combineFiles = async (
  fileIds: number[],
  filename?: string,
  format: 'pdf' | 'docx' | 'xlsx' | 'pptx' = 'pdf'
): Promise<z.infer<typeof CombineFilesResponseSchema>> => {
  return httpClient('/api/v1/files/combine', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ fileIds, filename, format }),
    schema: CombineFilesResponseSchema,
  })
}

const FileRevisionsResponseSchema = z.object({
  revisions: z.array(
    z.object({
      version: z.number(),
      summary: z.string(),
      source: z.string(),
      created: z.number(),
    })
  ),
})

export type FileRevision = z.infer<typeof FileRevisionsResponseSchema>['revisions'][number]

export const listFileRevisions = async (
  fileId: number
): Promise<z.infer<typeof FileRevisionsResponseSchema>> => {
  return httpClient(`/api/v1/files/${fileId}/revisions`, {
    schema: FileRevisionsResponseSchema,
  })
}

export const restoreFileRevision = async (fileId: number, version: number): Promise<void> => {
  await httpClient(`/api/v1/files/${fileId}/revisions/${version}/restore`, {
    method: 'POST',
  })
}

export type EditSession = z.infer<typeof FileEditSessionResponseSchema>

/** Where the office editor opens the file, and an access for this one file that ends after an hour. */
export const openEditSession = async (fileId: number): Promise<EditSession> =>
  httpClient(`/api/v1/files/${fileId}/edit-session`, { schema: FileEditSessionResponseSchema })

export const downloadFile = async (fileId: number, filename: string): Promise<void> => {
  const blob = await httpClient<Blob>(`/api/v1/files/${fileId}/download`, {
    responseType: 'blob',
  })

  // Web → anchor download; Android → Documents; iOS → share sheet (Epic 7.1).
  await saveOrDownloadBlob(blob, filename)
}

/**
 * Download a file from a guest (anonymous trial) chat.
 *
 * Guests cannot use the authenticated download endpoint — this public
 * endpoint authorizes the download via the server-issued guest session ID.
 *
 * @param sessionId Server-issued guest session ID
 * @param fileId File ID
 * @param filename Original filename for download
 */
export const fetchGuestFileBlob = async (sessionId: string, fileId: number): Promise<Blob> => {
  return httpClient<Blob>(
    `/api/v1/guest/files/${encodeURIComponent(sessionId)}/${fileId}/download`,
    { responseType: 'blob' }
  )
}

export const downloadGuestFile = async (
  sessionId: string,
  fileId: number,
  filename: string
): Promise<void> => {
  const blob = await httpClient<Blob>(
    `/api/v1/guest/files/${encodeURIComponent(sessionId)}/${fileId}/download`,
    {
      responseType: 'blob',
    }
  )

  await saveOrDownloadBlob(blob, filename)
}

/**
 * Make file public and generate share link
 *
 * @param fileId File ID
 * @param expiryDays Days until expiry (default: 7, 0 = never)
 * @returns Share info
 */
export const shareFile = async (fileId: number, expiryDays: number = 7) => {
  // httpClient keeps the error code of a refusal (content_blocked).
  return httpClient<{
    success: boolean
    share_url: string
    share_token: string
    expires_at: number | null
    is_public: boolean
  }>(`/api/v1/files/${fileId}/public-link`, {
    method: 'POST',
    body: JSON.stringify({ expiry_days: expiryDays }),
  })
}

/**
 * Revoke public access to file
 *
 * @param fileId File ID
 */
export const unshareFile = async (
  fileId: number
): Promise<{ success: boolean; message: string }> => {
  const response = await api.delete<{ success: boolean; message: string }>(
    `/api/v1/files/${fileId}/public-link`
  )
  return response.data
}

/**
 * Get share info for file
 *
 * @param fileId File ID
 */
export const getShareInfo = async (
  fileId: number
): Promise<{
  is_public: boolean
  share_url: string | null
  share_token: string | null
  expires_at: number | null
  is_expired: boolean
  share_blocked?: boolean
}> => {
  const response = await api.get<{
    is_public: boolean
    share_url: string | null
    share_token: string | null
    expires_at: number | null
    is_expired: boolean
    share_blocked?: boolean
  }>(`/api/v1/files/${fileId}/public-link`)
  return response.data
}

export interface StorageStats {
  limit: number
  usage: number
  remaining: number
  percentage: number
  limit_formatted: string
  usage_formatted: string
  remaining_formatted: string
  max_file_size: number
  max_file_size_formatted: string
  unlimited?: boolean
}

export interface StorageStatsResponse {
  success: boolean
  user_level: string
  rate_limit_level?: string
  storage: StorageStats
}

/**
 * Get storage quota statistics
 */
export async function getStorageStats(): Promise<StorageStatsResponse> {
  return httpClient<StorageStatsResponse>('/api/v1/files/storage-stats')
}

/**
 * Get groupKey for a file
 */
export async function getFileGroupKey(fileId: number): Promise<{
  success: boolean
  groupKey: string | null
  isVectorized: boolean
  chunks: number
  status: string
  needsMigration: boolean
  mariadbChunks: number
  qdrantChunks: number
}> {
  const response = await httpClient<{
    success: boolean
    groupKey: string | null
    isVectorized: boolean
    chunks: number
    status: string
    needsMigration: boolean
    mariadbChunks: number
    qdrantChunks: number
  }>(`/api/v1/files/${fileId}/group-key`)
  return response
}

/**
 * Migrate file vectors from MariaDB to Qdrant
 */
export async function migrateFileToQdrant(fileId: number): Promise<{
  success: boolean
  migrated: number
  errors: number
}> {
  const response = await httpClient<{
    success: boolean
    migrated: number
    errors: number
  }>(`/api/v1/files/${fileId}/migrate`, {
    method: 'POST',
  })
  return response
}

/**
 * Update groupKey for a file
 */
export async function updateFileGroupKey(
  fileId: number,
  groupKey: string
): Promise<{
  success: boolean
  chunksUpdated: number
  message: string
}> {
  const response = await httpClient<{
    success: boolean
    chunksUpdated: number
    message: string
  }>(`/api/v1/files/${fileId}/group-key`, {
    method: 'PUT',
    body: JSON.stringify({ groupKey }),
  })
  return response
}

/**
 * Re-vectorize a file
 */
export async function reVectorizeFile(
  fileId: number,
  groupKey?: string
): Promise<z.infer<typeof PostApiFilesReVectorizeResponseSchema>> {
  return httpClient(`/api/v1/files/${fileId}/re-vectorize`, {
    method: 'POST',
    schema: PostApiFilesReVectorizeResponseSchema,
    body: JSON.stringify({ groupKey: groupKey || '' }),
  })
}

/**
 * Trigger extraction + vectorization for a stored file (fire-and-forget from UI)
 */
export async function processFile(
  fileId: number
): Promise<z.infer<typeof PostApiFilesProcessResponseSchema>> {
  return httpClient(`/api/v1/files/${fileId}/process`, { method: 'POST' })
}

/**
 * Describe, vectorize & sort a file — makes images/audio/video (and any stored
 * document) RAG-ready by generating a description, vectorizing it, and filing it
 * into an AI-chosen knowledge group.
 */
export async function describeVectorizeSortFile(
  fileId: number
): Promise<z.infer<typeof PostApiFilesDescribeResponseSchema>> {
  return httpClient(`/api/v1/files/${fileId}/describe`, {
    method: 'POST',
    schema: PostApiFilesDescribeResponseSchema,
  })
}

/**
 * Add an AI-generated file's generation prompt to the knowledge base on demand.
 * Pass a groupKey to file it into a specific knowledge group; without one the
 * backend lets the AI pick a suitable group.
 */
export async function indexPromptFile(
  fileId: number,
  groupKey?: string
): Promise<z.infer<typeof PostApiFilesIndexPromptResponseSchema>> {
  return httpClient(`/api/v1/files/${fileId}/index-prompt`, {
    method: 'POST',
    schema: PostApiFilesIndexPromptResponseSchema,
    ...(groupKey ? { body: JSON.stringify({ group_key: groupKey }) } : {}),
  })
}

/**
 * Remove a file from its knowledge group (folder) without deleting the file or
 * its vectors — the chunks move to the ungrouped DEFAULT bucket and stay
 * searchable by AI.
 */
export async function removeFileFromGroup(fileId: number): Promise<{
  success: boolean
  chunksUpdated: number
}> {
  return httpClient(`/api/v1/files/${fileId}/group-key`, { method: 'DELETE' })
}

export default {
  uploadFiles,
  checkUpload,
  listFiles,
  getFacets,
  acceptIncoming,
  acceptIncomingBulk,
  deleteFile,
  deleteMultipleFiles,
  deleteFolder,
  getFileGroups,
  getFileContent,
  downloadFile,
  downloadGuestFile,
  exportFile,
  exportGuestFile,
  exportUrl,
  combineFiles,
  listFileRevisions,
  restoreFileRevision,
  shareFile,
  unshareFile,
  getShareInfo,
  getStorageStats,
  getFileGroupKey,
  updateFileGroupKey,
  reVectorizeFile,
  migrateFileToQdrant,
  processFile,
  describeVectorizeSortFile,
  indexPromptFile,
  removeFileFromGroup,
}
