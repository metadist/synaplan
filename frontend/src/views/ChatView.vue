<template>
  <MainLayout>
    <ChatArea
      ref="chatArea"
      data-testid="page-chat"
      :loads="historyLoads"
      :pinned="pinnedAssistant"
      @sent="promoTips.onMessageSent()"
    >
      <!-- Incognito toggle + collapsed speed config (desktop): there is no
           chat header, so the buttons float over the top-right of the message
           area. The mobile instances live in MainLayout (fixed top-right,
           mirroring the menu button). The mix button hides itself while the
           expanded card is showing in the empty state below. -->
      <template #chrome="{ blocked }">
        <div
          v-if="authStore.isAuthenticated && !blocked"
          class="v2-desktop-chrome edge-offset-right items-center gap-2 absolute top-3 right-3 z-30"
          data-testid="section-incognito-toggle-desktop"
        >
          <ServiceReadinessPill />
          <ModelMixControl />
          <IncognitoToggle />
        </div>
      </template>

      <template #above-composer="{ blocked }">
        <!-- Usage taximeter: desktop rail + mobile ring. Gated by the admin
             master switch and authenticated (non-guest/widget) web usage; the
             two share one store and differ only by CSS breakpoint. -->
        <!-- A shared conversation must not show the viewer's own day spend as if
             it were the cost of this chat (#2062). -->
        <template
          v-if="usageTaximeterStore.active && !blocked && chatsStore.conversationAccess === 'owner'"
        >
          <ConsumptionBar />
          <ConsumptionRing />
        </template>

        <!-- Contextual Promo Tips -->
        <PromoTipBanner
          v-if="!blocked"
          :tip="promoTips.currentTip.value"
          :expanded="promoTips.isExpanded.value"
          @toggle="promoTips.toggleExpand()"
          @dismiss="promoTips.dismissTip(false)"
          @dismiss-permanent="promoTips.dismissTip(true)"
          @action="handlePromoAction"
        />
      </template>
    </ChatArea>
  </MainLayout>
</template>

<script setup lang="ts">
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { useRouter } from 'vue-router'
import MainLayout from '@/components/MainLayout.vue'
import ChatArea from '@/components/chat/ChatArea.vue'
import ConsumptionBar from '@/components/usage/ConsumptionBar.vue'
import ConsumptionRing from '@/components/usage/ConsumptionRing.vue'
import PromoTipBanner from '@/components/PromoTipBanner.vue'
import IncognitoToggle from '@/components/IncognitoToggle.vue'
import ModelMixControl from '@/components/chat/ModelMixControl.vue'
import ServiceReadinessPill from '@/components/chat/ServiceReadinessPill.vue'
import { useFirstRunSetup } from '@/composables/useFirstRunSetup'
import { useIncognitoTab } from '@/composables/useIncognitoTab'
import { usePinnedAssistantThread } from '@/composables/usePinnedAssistantThread'
import { useChatBoot } from '@/composables/useChatBoot'
import { createChatHistoryLoads } from '@/composables/useChatHistoryLoads'
import { useChatQueryLinks } from '@/composables/useChatSwitch'
import { useChatWindowEvents } from '@/composables/useChatWindowEvents'
import { useKeepUnsentText } from '@/composables/useKeepUnsentText'
import { useNativeShortcuts } from '@/composables/useNativeShortcuts'
import { useComposerQueryHandoff, useSearchAskHandoff } from '@/composables/useComposerHandoff'
import { useSearchAskThread } from '@/composables/useSearchAskThread'
import { usePromoTips } from '@/composables/usePromoTips'
import type { OpenMessageTarget } from '@/composables/useScrollToMessage'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'

// The chat page: the layout, the page start, links into a chat, the app's
// events and the page's own chrome around the embedded chat.
const router = useRouter()
const authStore = useAuthStore()
const chatsStore = useChatsStore()
const guestStore = useGuestStore()
const usageTaximeterStore = useUsageTaximeterStore()
const { goToProviderSetup } = useFirstRunSetup()
const incognitoTab = useIncognitoTab()
const promoTips = usePromoTips()

const chatArea = ref<InstanceType<typeof ChatArea> | null>(null)
const chatInputRef = computed(() => chatArea.value?.input ?? null)
const isGuestMode = computed(() => !authStore.isAuthenticated && guestStore.isGuestMode)
const openFeatureGate = (key: string) => chatArea.value?.openFeatureGate(key)
const focusMessage = async (target: OpenMessageTarget) => chatArea.value?.focusMessage(target)

const historyLoads = createChatHistoryLoads()
const pinnedAssistant = usePinnedAssistantThread(historyLoads.skip)

// MOBILE-APP SEAM: iOS App Shortcuts land here after the native bootstrap
// pulls (cold start) or pushes (warm start) the pending action. `open` is a
// no-op — the app is already visible. Photos are attached, never auto-sent.
useNativeShortcuts(chatInputRef, {
  active: () => isGuestMode.value,
  gate: openFeatureGate,
})
useComposerQueryHandoff(chatInputRef)
useKeepUnsentText()
useSearchAskHandoff(chatInputRef, useSearchAskThread(historyLoads.skip))
useChatQueryLinks({ isBootstrapped: pinnedAssistant.isBootstrapped, focus: focusMessage })

const handlePromoAction = (route: string) => {
  promoTips.dismissTip(false)
  if (route) router.push(route)
}

let isViewUnmounted = false

const windowEvents = useChatWindowEvents({
  onOpenMemory: (event) => chatArea.value?.onOpenMemory(event),
  onMessageReference: (event) => chatArea.value?.onMessageReference(event),
  openProviderSetup: () => void goToProviderSetup(),
  retryConversationAccess: () => void chatArea.value?.retryConversationAccess(),
})

const chatBoot = useChatBoot({
  isUnmounted: () => isViewUnmounted,
  resumeRun: () => chatArea.value?.resumeRun(),
  scrollToBottom: (instant) => chatArea.value?.scrollToBottom(instant),
  openFeatureGate,
  remindAboutUpgrade: () => chatArea.value?.remindAboutUpgrade(),
  restoreIncognitoTab: incognitoTab.restore,
  focusMessage,
  watcherLoad: historyLoads.watcherLoad,
  loadedChat: historyLoads.loadedChat,
  pinnedAssistant: {
    openFreshThreadIfNeeded: pinnedAssistant.openFreshThreadIfNeeded,
    markBootstrapped: pinnedAssistant.markBootstrapped,
  },
  onSettled: historyLoads.settleBoot,
})

onMounted(() => {
  // Not behind the boot: a failed chat list must not leave the badges dead.
  windowEvents.listen(authStore.isAuthenticated)
  return chatBoot.start()
})

onBeforeUnmount(() => {
  isViewUnmounted = true
  windowEvents.stop()
})
</script>
