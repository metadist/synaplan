import type { ChatFilesComposer } from '@/composables/useChatFiles'
import type { HandoffComposer } from '@/composables/useComposerHandoff'
import type { ShortcutComposer } from '@/composables/useNativeShortcuts'
import type { LiveVoiceStageState } from '@/services/liveVoice/orb'

/**
 * What the composer keeps from one message to the next: the model, how much it
 * thinks, and the knowledge folder. A tool, files, a quote and a spoken reply
 * belong to the one message they were picked for and are not part of it.
 */
export interface StandingChoice {
  includeReasoning?: boolean
  reasoningEffort?: string
  modelId?: number
  ragGroupKey?: string
}

/**
 * What a chat reaches on its composer through the dock. Named on its own so
 * the dock's exposed type does not carry the composer's private prop types.
 */
export interface ComposerHandle extends ChatFilesComposer, HandoffComposer, ShortcutComposer {
  uploadFiles: (files: File[]) => Promise<unknown>
  draftText: () => string
  sendAlone: (text: string) => boolean
  liveStage: LiveVoiceStageState | null
  standingChoice: () => StandingChoice
}
