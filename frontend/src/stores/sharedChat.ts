import { defineStore } from 'pinia'
import { computed, ref, shallowRef } from 'vue'
import type { AnswerInTheMaking } from '@/services/api/sharedChatApi'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import type { Part } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { sharedChatPeople } from '@/stores/sharedChatPeople'
import { ownPeople, type MessagePeople } from '@/utils/messagePeople'

/** The answer another person is getting, as far as this page shows it. */
export interface FollowedAnswer extends Pick<
  AnswerInTheMaking,
  'turn' | 'questionId' | 'messageId' | 'replyTo' | 'paused'
> {
  parts: Part[]
  startedAt: Date
}

/** A question asked again, or edited, whose new answer still has to be recorded as a version. */
export interface LaterVersion {
  kind: 'again' | 'edit'
  previousId: number
  /** The answer comes from a worker: nothing on this page records it when it is done. */
  waits: boolean
}

/**
 * The open chat when several people write in it: who they are, and the answer
 * one of the others is getting right now. For every other chat, and while the
 * feature is off, this holds nothing and nothing here runs.
 */
export const useSharedChatStore = defineStore('sharedChat', () => {
  const chatId = ref<number | null>(null)
  const people = sharedChatPeople(chatId)
  const answer = shallowRef<FollowedAnswer | null>(null)
  /** What the messages on the page stand for; the server's differs once there is something new. */
  const mark = ref<string | null>(null)
  /** Counts the reads of its messages that came through. */
  const reads = ref(0)
  /** Counts what the realtime channel reported about the open chat. */
  const pokes = ref(0)
  /** By the turn that writes the new answer. */
  const versions = ref(new Map<number, LaterVersion>())

  const chats = useChatsStore()
  const auth = useAuthStore()
  const incognito = useIncognitoStore()

  /** The chat on screen is one several people write in. */
  const active = computed(
    () => chatId.value !== null && chatId.value === chats.activeChatId && !incognito.active
  )
  const readerId = computed(() => auth.user?.id ?? null)

  function clear(): void {
    chatId.value = null
    people.forgetMembers()
    answer.value = null
    mark.value = null
    versions.value.clear()
  }

  /** Whether the messages on the page are those of this chat, read as one several people write in. */
  function isOpen(id: number): boolean {
    return chatId.value === id
  }

  /** The messages of a chat were read. Without a mark one person writes in it. */
  function opened(id: number, liveMark: string | null): void {
    if (liveMark === null) {
      if (chatId.value === id || chatId.value !== chats.activeChatId) clear()
      return
    }
    if (chatId.value === id) {
      reads.value++
      mark.value = liveMark
      return
    }
    clear()
    mark.value = liveMark
    chatId.value = id
    void people.loadMembers()
  }

  /** The people of a turn this reader starts now; undefined in any other chat. */
  function peopleOfNewTurn(role: 'user' | 'assistant', trackId: number): MessagePeople | undefined {
    return active.value && readerId.value !== null
      ? ownPeople(role, readerId.value, trackId)
      : undefined
  }

  /** The page looks for what is new without waiting for its next turn. */
  function lookNow(): void {
    pokes.value++
  }

  /** Something happened in a chat. True when it is this one, whose page then looks itself. */
  function poke(id: number): boolean {
    if (!active.value || chatId.value !== id) return false
    lookNow()
    return true
  }

  return {
    chatId,
    members: people.members,
    membersLoaded: people.membersLoaded,
    answer,
    mark,
    reads,
    pokes,
    versions,
    active,
    readerId,
    isOpen,
    opened,
    clear,
    loadMembers: people.loadMembers,
    loadUnknown: people.loadUnknown,
    member: people.member,
    peopleOfNewTurn,
    lookNow,
    poke,
  }
})
