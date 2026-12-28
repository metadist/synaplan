import type { ChatFilesComposer } from '@/composables/useChatFiles'
import type { HandoffComposer } from '@/composables/useComposerHandoff'
import type { ShortcutComposer } from '@/composables/useNativeShortcuts'
import type { LiveVoiceStageState } from '@/services/liveVoice/orb'

/**
 * What a chat reaches on its composer through the dock. Named on its own so
 * the dock's exposed type does not carry the composer's private prop types.
 */
export interface ComposerHandle extends ChatFilesComposer, HandoffComposer, ShortcutComposer {
  uploadFiles: (files: File[]) => Promise<unknown>
  liveStage: LiveVoiceStageState | null
}
