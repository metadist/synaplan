import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ChatMember } from '@/services/api/sharedChatApi'
import { useSharedChatStore } from '@/stores/sharedChat'

/** Names the people of a chat several people write in. */
export function useMessagePeople() {
  const { t } = useI18n()
  const shared = useSharedChatStore()

  const member = (userId: number | null): ChatMember | null => shared.member(userId)

  /** '' until the people were read; somebody who is not among them has no account any more. */
  function nameOf(userId: number | null): string {
    const name = member(userId)?.name
    if (name) return name
    return shared.membersLoaded ? t('chat.together.formerMember') : ''
  }

  const readerId = computed(() => shared.readerId)

  return { member, nameOf, readerId }
}
