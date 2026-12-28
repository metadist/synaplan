/**
 * AI Model Types
 */

export type Capability =
  | 'SORT'
  | 'CHAT'
  /** Phase 2d: dedicated memory-extraction model. Routes through Groq by default for low-latency post-stream processing. */
  | 'MEM'
  | 'VECTORIZE'
  | 'PIC2TEXT'
  | 'TEXT2PIC'
  | 'PIC2PIC'
  | 'TEXT2VID'
  /** Image-to-video: animate an attached image. Shares the text2vid BTAG; surfaced as its own default slot (mirrors PIC2PIC over text2pic). */
  | 'IMG2VID'
  | 'SOUND2TEXT'
  | 'TEXT2SOUND'
  | 'ANALYZE'

/**
 * Why a model cannot be used on this installation:
 * - provider_unavailable: the provider has no API key / base URL configured
 * - not_pulled: the Ollama model is not pulled on the local server
 */
export type ModelUnavailableReason = 'provider_unavailable' | 'not_pulled'

export interface AIModel {
  id: number
  service: string
  name: string
  tag: string
  providerId: string
  quality: number
  rating: number
  priceIn: number
  priceOut: number
  /** False when the model was imported without a published price. Absent means the price is known (including a real zero). */
  priceKnown?: boolean
  /**
   * The price the cost label compares, in USD per `unit`. Only rows with the
   * same unit compare. Null when the model costs nothing or its price is not
   * known. Absent from a server older than the field.
   */
  comparablePrice?: { amount: number; unit: string } | null
  /**
   * Per-image price an image dropdown badges. TEXT2PIC is medium quality at
   * the default size; PIC2PIC is high, which is what an edit is billed.
   * Absent on chat rows.
   */
  capabilityPrices?: { TEXT2PIC?: number; PIC2PIC?: number }
  selectable?: boolean // Not returned by backend getModels
  description: string | null
  /** Month the maker first released the model, YYYY-MM. Null or absent when it is not known. */
  released?: string | null
  isSystemModel: boolean
  features: string[]
  /** Discrete reasoning levels, cheapest first. Absent when the model keeps the on/off Thinking control. */
  reasoningLevels?: string[]
  /** Level used until the person picks another one. Present only with reasoningLevels. */
  reasoningEffortDefault?: string | null
  /** Only false in admin views requested with includeUnavailable; regular responses contain available models only. */
  available?: boolean
  unavailableReason?: ModelUnavailableReason | null
  /** OpenAI-compatible endpoint that serves the model. Absent for every other provider. */
  endpoint?: string
}

/** Per-provider availability of this installation, from /config/models. */
export interface ProviderAvailability {
  name: string
  displayName: string
  available: boolean
  /** True for cloud providers configured via a platform API key; false for URL/local providers (Ollama, custom endpoints). */
  requiresKey: boolean
}

export interface AgainData {
  eligible: AIModel[]
  predictedNext: AIModel | null
  tag: string
  current_model_id?: number | null
  currentModelId?: number | null
}

export interface MessageResponse {
  success: boolean
  message: {
    id: number
    text: string
    hasFile: boolean
    filePath: string
    fileType: string
    provider: string
    timestamp: number
    trackId: number
    topic: string
  }
}
