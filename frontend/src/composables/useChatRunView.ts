import { computed, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { isLive, type RunCardState } from '@/services/chat/run/runCard'
import { guestSession } from '@/services/chat/run/runSource'
import { answerWithoutSaid } from '@/services/chat/run/runSteps'
import { hasAnswerContent } from '@/services/chat/stoppedAnswer'
import { useChatRunsStore } from '@/stores/chatRuns'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useIncognitoStore } from '@/stores/incognito'
import type { Message, Part } from '@/stores/history'

interface Shown {
  content: string | undefined
  key: string
  parts: Part[]
}

/**
 * Whether the step list stands for this thought, which arrived with the
 * stream before the run began. One without a word is only a clock, and that
 * clock runs on through the run.
 */
function isListed(thought: Part, card: RunCardState): boolean {
  return (
    card.tookOver === true ||
    !thought.content?.trim() ||
    card.trail.some((step) => step.kind === 'thought' && step.step === 1 && step.text !== '')
  )
}

/**
 * What the chat view needs from the runs of its chat: the answer without its
 * first thought and the sentences its run wrote between steps (the step list
 * above the answer shows those), and Stop for a run that works. Stopping the run itself, with or
 * without a stream, keeps its answer the one answer of the turn. A stopped run
 * adds no sentence of its own: one that had not answered yet shows no bubble,
 * and neither does a run that has not written a word of its answer yet.
 */
export function useChatRunView(): {
  working: ComputedRef<boolean>
  stopping: ComputedRef<boolean>
  stop: () => Promise<void>
  answerParts: (message: Message) => Part[]
  stepsOnly: (message: Message) => boolean
  owns: (message: Message) => boolean
} {
  const { t } = useI18n()
  const runs = useChatRunsStore()
  const chats = useChatsStore()
  const { error: showError } = useNotification()
  const shown = new WeakMap<Part[], Shown>()

  const incognito = useIncognitoStore()
  const guest = useGuestStore()
  // A guest has the one chat of its session.
  const chatId = computed(() => (guestSession() !== null ? guest.chatId : chats.activeChatId))
  const run = computed(() =>
    incognito.active ? runs.workingIn(null, true) : runs.workingIn(chatId.value)
  )
  const working = computed(() => run.value !== null)
  /** Stop was asked for and the run has not ended yet: its step that is underway still finishes. */
  const stopping = computed(() => run.value?.stopping === true)

  async function stop(): Promise<void> {
    if (run.value === null) return
    try {
      await runs.stop(run.value.id)
    } catch {
      showError(t('chat.run.stopFailed'))
    }
  }

  function answerParts(message: Message): Part[] {
    if (message.role !== 'assistant') return message.parts
    const card = runs.forMessage(message.id, message.backendMessageId)
    if (card === null) return message.parts
    const own = message.parts.filter((part) => !(part.type === 'thinking' && isListed(part, card)))
    // The thoughts of the model stand before its first words.
    const first = message.parts.find((part) => part.type !== 'thinking')
    const said = first?.type === 'text' ? card.trail.filter((step) => step.kind === 'said') : []
    if (own.length === message.parts.length && said.length === 0) return message.parts

    const key = JSON.stringify([own.length, message.parts.length, said.map((step) => step.text)])
    const known = shown.get(message.parts)
    if (known !== undefined && known.content === first?.content && known.key === key) {
      return known.parts
    }
    const rest = answerWithoutSaid(first?.content ?? '', said)
    const parts = own.flatMap((part) => {
      if (part !== first || said.length === 0 || rest === first.content) return [part]
      return rest === '' ? [] : [{ ...first, content: rest }]
    })
    const changed = parts.some((part, index) => part !== message.parts[index])
    const result = changed || parts.length !== message.parts.length ? parts : message.parts
    shown.set(message.parts, { content: first?.content, key, parts: result })
    return result
  }

  /**
   * An answer that has no word yet shows no bubble, only the line of its
   * steps: while its run works or waits for its person, and for good once
   * the person stopped it before it answered.
   */
  function stepsOnly(message: Message): boolean {
    if (message.role !== 'assistant') return false
    if (message.errorReason || (message.files?.length ?? 0) > 0) return false
    const card = runs.forMessage(message.id, message.backendMessageId)
    if (card === null || hasAnswerContent(answerParts(message))) return false
    return isLive(card.status) || (card.status === 'stopped' && message.isStreaming !== true)
  }

  // A run shows its own steps; the pipeline's steps before the hand-off would say the turn twice.
  function owns(message: Message): boolean {
    return (
      message.role === 'assistant' && runs.forMessage(message.id, message.backendMessageId) !== null
    )
  }

  return { working, stopping, stop, answerParts, stepsOnly, owns }
}
