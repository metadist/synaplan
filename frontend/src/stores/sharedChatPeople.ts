import { computed, ref, type Ref } from 'vue'
import { fetchChatMembers, type ChatMember } from '@/services/api/sharedChatApi'

/** The people of the open chat, as the server names them. Part of the shared chat store. */
export function sharedChatPeople(chatId: Ref<number | null>) {
  const members = ref<ChatMember[]>([])
  const membersLoaded = ref(false)
  const askedFor = new Set<number>()
  const byId = computed(() => new Map(members.value.map((member) => [member.userId, member])))

  function forgetMembers(): void {
    askedFor.clear()
    members.value = []
    membersLoaded.value = false
  }

  async function loadMembers(): Promise<void> {
    const id = chatId.value
    if (id === null) return
    try {
      const loaded = await fetchChatMembers(id)
      if (chatId.value !== id) return
      members.value = loaded
      membersLoaded.value = true
    } catch {
      // Names are missing until the next look at the chat; the messages stand without them.
    }
  }

  /** Somebody new wrote: their name is read, once for an account that has none. */
  function loadUnknown(userIds: Array<number | null>): void {
    const unknown = userIds.filter(
      (id): id is number => id !== null && !byId.value.has(id) && !askedFor.has(id)
    )
    if (unknown.length === 0) return
    unknown.forEach((id) => askedFor.add(id))
    void loadMembers()
  }

  /** Null for an account that is gone, and until the people were read. */
  function member(userId: number | null | undefined): ChatMember | null {
    return userId == null ? null : (byId.value.get(userId) ?? null)
  }

  /** Who may write in the chat now, without the reader. */
  function writersBut(readerId: number | null): ChatMember[] {
    return members.value.filter((one) => one.role !== 'former' && one.userId !== readerId)
  }

  return { members, membersLoaded, forgetMembers, loadMembers, loadUnknown, member, writersBut }
}
