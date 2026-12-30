<template>
  <SharedConversationBanner
    v-if="locked && access"
    class="mx-4 mb-3"
    :owner-name="ownerName"
    :shared-via="chatsStore.conversationSource?.sharedVia ?? null"
    :access="access"
    :can-continue="chatsStore.conversationAccess === 'use'"
    :busy="continuing"
    @continue="continueAsCopy"
  />
  <!-- Read-only viewers of a shared chat get no composer, but still see
       the chat's files (open only, no attach or delete). -->
  <div
    v-if="!needsProviderSetup && !canCompose && !incognitoStore.active && chatFiles.length > 0"
    class="flex max-w-[70rem] mx-auto w-full px-4 mb-3"
    data-testid="section-conversation-files-readonly"
  >
    <ConversationFilesBar
      :files="chatFiles"
      :can-attach="false"
      :can-delete="false"
      @preview="previewConversationFile"
    />
  </div>
  <ChatFilePreview
    :open="conversationPreview !== null"
    :file="conversationPreview"
    :guest-session-id="isGuest ? guestStore.sessionId : null"
    :can-reattach="canReattachPreview"
    @close="closePreview"
    @download="downloadConversationPreview"
    @reattach="attachOpenPreview"
  />
  <ChatAccessErrorBanner
    v-if="!needsProviderSetup && !canCompose && (chatsStore.conversationAccessFailed || retrying)"
    class="max-w-[70rem] mx-auto w-full px-4 mb-3"
    :retrying="retrying"
    @retry="retry"
  />
  <FreeApiStartBanner
    v-if="freeApiStartsOnSend && canCompose && !isGuest"
    class="max-w-[70rem] mx-auto w-full px-4 mb-2"
    :error-key="freeApiStart.startErrorKey.value"
  />
  <FreeApiChatBanner
    v-else-if="!needsProviderSetup && canCompose && !isGuest"
    class="max-w-[70rem] mx-auto w-full px-4 mb-2"
    :streaming="streaming"
  />
  <div v-if="!needsProviderSetup && canCompose" class="relative">
    <ScrollToBottomButton :visible="jumpVisible" @jump="emit('jump')" />
    <TogetherLine />
    <ChatInput
      ref="input"
      :is-streaming="(streaming || runWorking) && !newChatOpening"
      :stopping="runStopping"
      :send-locked="!threadReady || newChatOpening || freeApiStore.busy"
      :chat-handover="!threadReady || newChatOpening"
      :is-guest-mode="isGuest"
      :banner-visible="
        showPendingPurchaseBanner || (isGuest && guestStore.shouldShowBanner) || Boolean(agentId)
      "
      :quote="pendingQuote"
      :before-send="freeApiStartsOnSend ? freeApiStart.readyForSend : undefined"
      @budget-blocked="gates.showLimitOrPaywall"
      @send="(content, options) => emit('send', content, options)"
      @stop="emit('stop')"
      @guest-feature-gate="gates.openFeatureGate"
      @clear-quote="clearPendingQuote"
    >
      <!-- In incognito the shared chat stays selected: its files stay out of reach.
           So do the files of the chat that New Chat is replacing. -->
      <template #beside-plus>
        <ConversationFilesBar
          v-if="!incognitoStore.active && !newChatOpening"
          :files="chatFiles"
          :can-attach="canCompose"
          :can-delete="canCompose && !isGuest"
          :sent-by-reader="sentByReader"
          :owner="chatsStore.conversationAccess !== 'edit'"
          @attach="attachConversationFile"
          @preview="previewConversationFile"
          @remove="removeConversationFile"
        />
      </template>
      <template #beside-model>
        <ChatProjectPicker
          ref="projectPicker"
          :enabled="projectPickerEnabled"
          :locked="newChatOpening"
        />
      </template>
      <template #plus-extra="{ anchor, close }">
        <ChatProjectPlusRow
          :enabled="projectPickerEnabled && !newChatOpening"
          @pick="(close(), projectPicker?.openAt(anchor()))"
        />
      </template>
      <template #banner>
        <ChatComposerBanner
          :show-pending-purchase="showPendingPurchaseBanner"
          :is-guest-mode="isGuest"
          :pinned-assistant-name="agentId ? assistantName || null : null"
          @dismiss-pending-purchase="pendingPurchaseBannerDismissed = true"
          @stop-pinned-assistant="stopAssistant"
        />
      </template>
    </ChatInput>
  </div>
</template>

<script setup lang="ts">
import { computed, defineAsyncComponent, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ChatInput from '@/components/ChatInput.vue'
import ChatAccessErrorBanner from '@/components/ChatAccessErrorBanner.vue'
import ChatComposerBanner from '@/components/chat/ChatComposerBanner.vue'
import ConversationFilesBar from '@/components/chat/ConversationFilesBar.vue'
import TogetherLine from '@/components/chat/together/TogetherLine.vue'
import ScrollToBottomButton from '@/components/chat/ScrollToBottomButton.vue'
import FreeApiChatBanner from '@/components/freeapi/FreeApiChatBanner.vue'
import FreeApiStartBanner from '@/components/freeapi/FreeApiStartBanner.vue'
import SharedConversationBanner from '@/components/iam/SharedConversationBanner.vue'
import ChatProjectPicker from '@/components/projects/ChatProjectPicker.vue'
import ChatProjectPlusRow from '@/components/projects/ChatProjectPlusRow.vue'
import type { ComposerHandle } from '@/components/chat/composerHandle'
import type { ConversationFileRow } from '@/composables/useConversationFiles'
import type { ChatGates } from '@/composables/useChatGates'
import type { useChatFiles } from '@/composables/useChatFiles'
import type { useChatLanding } from '@/composables/useChatLanding'
import type { SendOptions } from '@/composables/useChatSend'
import type { useMessageQuoting } from '@/composables/useMessageQuoting'
import { newChatOpening } from '@/composables/useNewChatOpening'
import type { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import type { useSharedConversation } from '@/composables/useSharedConversation'
import { hasPendingIapRedemption } from '@/services/nativeIap'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import { useSharedChatStore } from '@/stores/sharedChat'
import { isOwnTurn } from '@/utils/messagePeople'
import { quoteOfAnswer } from '@/utils/quoteOfAnswer'

/**
 * The bottom of a chat: the shared-chat banner, the chat's files, the
 * banners above the composer, and the composer itself. The state objects
 * are created once by the chat and never replaced, so their refs are taken
 * out here for the template.
 */
const props = defineProps<{
  files: ReturnType<typeof useChatFiles>
  shared: ReturnType<typeof useSharedConversation>
  landing: ReturnType<typeof useChatLanding>
  quoting: ReturnType<typeof useMessageQuoting>
  pinned: ReturnType<typeof usePinnedAssistantThread>
  gates: ChatGates
  isGuest: boolean
  streaming: boolean
  runWorking: boolean
  runStopping: boolean
  jumpVisible: boolean
}>()
const emit = defineEmits<{
  send: [content: string, options?: SendOptions]
  stop: []
  jump: []
}>()

const ChatFilePreview = defineAsyncComponent(() => import('@/components/chat/ChatFilePreview.vue'))

const { t } = useI18n()
const chatsStore = useChatsStore()
const authStore = useAuthStore()
const guestStore = useGuestStore()
const incognitoStore = useIncognitoStore()
const historyStore = useHistoryStore()
const together = useSharedChatStore()

const { locked, access, ownerName, canCompose, retrying, retry, continuing, continueAsCopy } =
  props.shared
const {
  files: chatFiles,
  remove: removeConversationFile,
  conversationPreview,
  previewConversationFile,
  downloadConversationPreview,
  attachConversationFile,
  attachOpenPreview,
} = props.files
const { needsProviderSetup, freeApiStore, freeApiStart, freeApiStartsOnSend } = props.landing
const { pendingQuote, clearPendingQuote } = props.quoting
const { agentId, name: assistantName, threadReady, stop: stopAssistant } = props.pinned

const input = ref<InstanceType<typeof ChatInput> | null>(null)
const projectPicker = ref<InstanceType<typeof ChatProjectPicker> | null>(null)
/** Own chats of a signed-in person, outside incognito; the server checks ownership again. */
const projectPickerEnabled = computed(
  () =>
    authStore.isAuthenticated &&
    !incognitoStore.active &&
    canCompose.value &&
    chatsStore.conversationAccess !== 'edit'
)

// MOBILE-APP SEAM (native onboarding): remind a signed-out user that
// their store purchase is still waiting for an account. Read once at setup —
// the flag only changes through a sign-in (which flips isAuthenticated and
// hides the banner anyway) or a new purchase (full navigation in between).
const pendingPurchaseAtSetup = hasPendingIapRedemption()
const pendingPurchaseBannerDismissed = ref(false)
const showPendingPurchaseBanner = computed(
  () =>
    pendingPurchaseAtSetup && !pendingPurchaseBannerDismissed.value && !authStore.isAuthenticated
)

/**
 * In a chat several people write in, a file can only be used again by the
 * person who sent it. What the agent made belongs to the owner of the chat.
 */
function sentByReader(file: ConversationFileRow): boolean {
  if (!together.active) return true
  if (file.mine !== undefined) return file.mine
  return historyStore.messages.some(
    (message) =>
      isOwnTurn(message, together.readerId) &&
      (message.role === 'user' || chatsStore.conversationAccess === 'owner') &&
      message.files?.some((one) => one.id === file.id)
  )
}

/** The open preview offers no more than the row it was opened from. */
const canReattachPreview = computed(() => {
  const open = conversationPreview.value
  const row = open && chatFiles.value.find((file) => file.id === open.id)
  return canCompose.value && !props.isGuest && Boolean(row && sentByReader(row))
})

function closePreview(): void {
  conversationPreview.value = null
}

/** The live composer, or null while a read-only viewer has none. */
const composer = computed<ComposerHandle | null>(() => input.value)

/** The next message is about this answer. */
function replyTo(message: Message): void {
  pendingQuote.value = quoteOfAnswer(message, t('chat.together.anAnswer'))
  input.value?.textareaRef?.focus()
}

defineExpose({ input: composer, replyTo })
</script>
