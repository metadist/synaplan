import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useChatsStore } from '@/stores/chats'
import { useIncognitoStore } from '@/stores/incognito'
import { iamApi } from '@/services/api/iamApi'
import { isIamSharingEnabled } from '@/composables/useIamFeature'
import { useNotification } from '@/composables/useNotification'
import { canComposeChat, isSharedConversationLocked } from '@/utils/sharedConversationLock'
import { chatGoneStatus, continueOutcomeAfterRecheck } from '@/utils/chatAccessError'

/**
 * Who may do what in the open chat: the owner, or someone it was shared with
 * to read or to use. Loads the access on every chat switch, retries a failed
 * lookup, and continues a shared chat as an own copy.
 */
export function useSharedConversation(isGuest: () => boolean) {
  const { t } = useI18n()
  const chats = useChatsStore()
  const incognito = useIncognitoStore()
  const { error: showError } = useNotification()

  const locked = computed(() =>
    isSharedConversationLocked(chats.conversationAccess, incognito.active)
  )
  const access = computed(() =>
    chats.conversationAccess === 'read' || chats.conversationAccess === 'use'
      ? chats.conversationAccess
      : null
  )
  /** Somebody else's chat, also one the reader writes in. */
  const foreign = computed(() => access.value !== null || chats.conversationAccess === 'edit')
  const ownerName = computed(() => chats.conversationSource?.owner?.name?.trim() || null)
  /**
   * The composer and the owner-only writes (Again, Retry, Stop, plan
   * controls). An access still loading or failed is not the owner's.
   */
  const canCompose = computed(() =>
    canComposeChat({
      guest: isGuest(),
      incognito: incognito.active,
      access: chats.conversationAccess,
      sharingEnabled: isIamSharingEnabled(),
      chatOpen: chats.activeChatId != null,
    })
  )

  const retrying = ref(false)
  async function retry(): Promise<void> {
    if (retrying.value) return
    retrying.value = true
    try {
      await chats.retryConversationAccess()
    } finally {
      retrying.value = false
    }
  }

  const continuing = ref(false)
  /**
   * A shared chat with use access continues as the person's own copy. One
   * request at a time: a second click must not make a second copy.
   */
  async function continueAsCopy(): Promise<void> {
    const id = chats.activeChatId
    if (!id || continuing.value) return
    continuing.value = true
    try {
      const copy = await iamApi.continueChat(id)
      chats.setActiveChat(copy.id)
      await chats.loadChats()
      await chats.loadConversationAccess(copy.id)
    } catch (error) {
      if (chatGoneStatus(error)) {
        await chats.loadConversationAccess(id)
        // Who may write here by now is in the chat already; the text is wrong for them.
        if (chats.conversationAccess === 'edit') return
        const outcome = continueOutcomeAfterRecheck(
          chats.activeChatId === id,
          chats.conversationAccess
        )
        if (outcome === 'released') return
        if (outcome === 'read-only') {
          showError(t('iam.continueNeedsUse'))
          return
        }
      }
      showError(t('iam.continueFailed'))
    } finally {
      continuing.value = false
    }
  }

  watch(
    () => chats.activeChatId,
    (chatId) => {
      if (chatId) void chats.loadConversationAccess(chatId)
      else chats.resolveConversationAccessAsOwn()
    },
    { immediate: true }
  )

  return {
    locked,
    access,
    foreign,
    ownerName,
    canCompose,
    retrying,
    retry,
    continuing,
    continueAsCopy,
  }
}
