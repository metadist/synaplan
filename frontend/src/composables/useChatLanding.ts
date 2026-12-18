import { computed } from 'vue'

import { useFreeApiStartOnSend } from '@/composables/useFreeApiStartOnSend'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { useFreeApiStore } from '@/stores/freeApi'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { shouldShowSelfAwareEmptyHint } from '@/utils/emptyLandingActions'

export interface ChatLandingOptions {
  hasPinnedAssistant: () => boolean
  starterPromptCount: () => number
  canCompose: () => boolean
  setInputText: (text: string) => void
}

/**
 * What the chat page shows before the first message: the empty landing,
 * the provider setup in place of the composer, the free API start, and the
 * one suggested question on the empty start page.
 */
export function useChatLanding(options: ChatLandingOptions) {
  const authStore = useAuthStore()
  const configStore = useConfigStore()
  const guestStore = useGuestStore()
  const historyStore = useHistoryStore()
  const incognitoStore = useIncognitoStore()

  // Empty landing: no messages, not loading, and not the guest-error state.
  // Keeps the welcome content vertically centered while the composer remains
  // docked at the bottom, leaving enough room for its upward-opening menus.
  const isEmptyLanding = computed(
    () =>
      !(guestStore.initFailed && !authStore.isAuthenticated) &&
      historyStore.messages.length === 0 &&
      !historyStore.isLoadingMessages
  )

  // Runtime-config first-run signal: the default chat model has no usable
  // provider. Replace the composer with a tombstone so a fresh install cannot
  // produce the cryptic HTTP 500 the old banner still allowed — unless the
  // Synaplan Demo starts with the admin's first message.
  const chatHasNoProvider = computed(
    () => authStore.isAuthenticated && configStore.setup.chatReady === false
  )
  const freeApiStore = useFreeApiStore()
  const freeApiStart = useFreeApiStartOnSend(chatHasNoProvider, options.setInputText)
  const freeApiStartsOnSend = freeApiStart.startsOnSend
  const needsProviderSetup = computed(() => chatHasNoProvider.value && !freeApiStartsOnSend.value)

  // Empty start page: the self-aware question is the one suggested action in
  // the first week after the account was created. A pinned assistant with its
  // own starters replaces it. It only shows when the composer can submit.
  const showSelfAwareEmptyHint = computed(() =>
    shouldShowSelfAwareEmptyHint({
      incognito: incognitoStore.active,
      hasPinnedAssistant: options.hasPinnedAssistant(),
      starterPromptCount: options.starterPromptCount(),
      canCompose: options.canCompose(),
      needsProviderSetup: needsProviderSetup.value,
      hasAccount: authStore.isAuthenticated,
      accountCreatedAt: authStore.user?.created ?? null,
      nowMs: Date.now(),
    })
  )

  return {
    isEmptyLanding,
    needsProviderSetup,
    freeApiStore,
    freeApiStart,
    freeApiStartsOnSend,
    showSelfAwareEmptyHint,
  }
}
