import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ChatMember } from '@/services/api/sharedChatApi'
import { useSharedChatStore } from '@/stores/sharedChat'
import { AI_HANDLES, isAiHandle, mayNameAi, openMention } from '@/utils/mention'

/** Somebody a message can be for: a person of the chat, or the AI when `person` is null. */
export interface MentionTarget {
  key: string
  handle: string
  person: ChatMember | null
}

/**
 * Whom an "@" can call. Only in a chat other people may write in: anywhere
 * else every message is for the AI, and "@" finds files alone.
 */
export function useMentionTargets() {
  const { t } = useI18n()
  const shared = useSharedChatStore()

  /** The handle of the AI in the reader's language. */
  const aiHandle = computed(() => t('chat.together.aiHandle'))

  /** An "@" can call somebody here, not only find a file. */
  const callsPeople = computed(() => shared.others.length > 0)

  function targetsFor(query: string): MentionTarget[] {
    if (!callsPeople.value) return []
    const wanted = query.toLocaleLowerCase()
    const ai: MentionTarget = { key: 'ai', handle: aiHandle.value, person: null }
    return [
      ...(AI_HANDLES.some((handle) => handle.startsWith(wanted)) ? [ai] : []),
      ...shared.others
        .filter((person) => person.name.toLocaleLowerCase().includes(wanted))
        .map((person) => ({ key: String(person.userId), handle: person.name, person })),
    ]
  }

  /** What to look for while an "@" is typed; null when there is nothing to pick. */
  function mentionQuery(text: string): string | null {
    const query = openMention(text)
    if (query === null || !callsPeople.value || !isAiHandle(query)) return query
    // "@Ki" can also be the beginning of "@Ki Nguyen".
    const isFirstName = shared.others.some((person) =>
      person.name.toLocaleLowerCase().startsWith(`${query.toLocaleLowerCase()} `)
    )
    return isFirstName ? query : null
  }

  const names = () => shared.others.map((person) => person.name)

  /** A text that is written for the AI, like a saved prompt: with its handle where it would not answer without. */
  function askingAi(text: string): string {
    return callsPeople.value && !text.startsWith('/') && !mayNameAi(text, names())
      ? `@${aiHandle.value} ${text}`
      : text
  }

  return { aiHandle, callsPeople, targetsFor, mentionQuery, askingAi }
}
