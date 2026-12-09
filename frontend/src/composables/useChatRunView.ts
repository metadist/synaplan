import { computed, type ComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { answerWithoutSaid } from '@/services/chat/run/runSteps'
import { useChatRunsStore } from '@/stores/chatRuns'
import { useChatsStore } from '@/stores/chats'
import type { Message, Part } from '@/stores/history'

interface Shown {
  content: string | undefined
  said: string
  parts: Part[]
}

/**
 * What the chat view needs from the runs of its chat: the answer without the
 * sentences its run wrote between steps (the step list above the answer shows
 * those), and Stop for a run that works. Stopping the run itself, with or
 * without a stream, keeps its answer the one answer of the turn.
 */
export function useChatRunView(): {
  working: ComputedRef<boolean>
  stop: () => Promise<void>
  answerParts: (message: Message) => Part[]
} {
  const { t } = useI18n()
  const runs = useChatRunsStore()
  const chats = useChatsStore()
  const { error: showError } = useNotification()
  const shown = new WeakMap<Part[], Shown>()

  const run = computed(() => runs.workingIn(chats.activeChatId))
  const working = computed(() => run.value !== null)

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
    const first = message.parts[0]
    const card = runs.forMessage(message.id, message.backendMessageId)
    if (card === null || first === undefined || first.type !== 'text') return message.parts
    const said = card.trail.filter((step) => step.kind === 'said')
    if (said.length === 0) return message.parts

    const key = said.map((step) => step.text).join('\n')
    const known = shown.get(message.parts)
    if (known !== undefined && known.content === first.content && known.said === key) {
      return known.parts
    }
    const rest = answerWithoutSaid(first.content ?? '', said)
    const parts =
      rest === first.content
        ? message.parts
        : rest === ''
          ? message.parts.slice(1)
          : [{ ...first, content: rest }, ...message.parts.slice(1)]
    shown.set(message.parts, { content: first.content, said: key, parts })
    return parts
  }

  return { working, stop, answerParts }
}
