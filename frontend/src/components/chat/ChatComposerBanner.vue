<template>
  <PendingPurchaseBanner
    v-if="showPendingPurchase"
    :visible="showPendingPurchase"
    @dismiss="emit('dismiss-pending-purchase')"
  />
  <GuestBanner
    v-else-if="isGuestMode"
    :visible="guestStore.shouldShowBanner"
    :remaining="guestStore.remainingMessages"
    :max-messages="guestStore.maxMessages"
    @dismiss="guestStore.dismissBanner()"
  />
  <div
    v-else-if="incognitoStore.active"
    class="mb-2 rounded-lg surface-chip px-4 py-2.5 text-xs txt-secondary"
    data-testid="banner-incognito"
  >
    <div class="flex items-start gap-2">
      <Icon icon="mdi:incognito" class="mt-0.5 w-4 h-4 shrink-0 txt-brand" />
      <p>
        <strong class="txt-primary">{{ $t('incognito.bannerTitle') }}</strong>
        — {{ $t('incognito.bannerText') }}
      </p>
    </div>
    <label v-if="!incognitoHasMessages" class="mt-2 flex cursor-pointer items-start gap-2">
      <input
        type="checkbox"
        class="mt-0.5 h-4 w-4 shrink-0 accent-[var(--brand)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
        :checked="incognitoStore.useSavedContext"
        data-testid="check-incognito-saved-context"
        @change="onIncognitoSavedContext"
      />
      <span>
        <span class="font-medium txt-primary">{{ $t('incognito.useSaved') }}</span>
        <span class="mt-0.5 block">
          {{
            incognitoStore.useSavedContext
              ? $t('incognito.useSavedOn')
              : $t('incognito.useSavedOff')
          }}
        </span>
      </span>
    </label>
    <p v-else class="mt-2" data-testid="text-incognito-saved-context">
      {{ incognitoStore.useSavedContext ? $t('incognito.lockedOn') : $t('incognito.lockedOff') }}
    </p>
  </div>
  <div
    v-else-if="pinnedAssistantName"
    class="flex items-center justify-center gap-2 px-4 py-2 mb-2 rounded-lg surface-chip text-xs txt-secondary"
    data-testid="banner-pinned-assistant"
  >
    <Icon icon="mdi:robot-outline" class="w-4 h-4 txt-brand flex-shrink-0" />
    <span class="txt-primary">
      {{ $t('assistants.talkingTo', { name: pinnedAssistantName }) }}
    </span>
    <button
      type="button"
      class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
      data-testid="btn-pinned-assistant-stop"
      @click="emit('stop-pinned-assistant')"
    >
      <XMarkIcon class="h-5 w-5" aria-hidden="true" />
      {{ $t('assistants.useDefaultModel') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { Icon } from '@iconify/vue'
import GuestBanner from '@/components/guest/GuestBanner.vue'
import PendingPurchaseBanner from '@/components/guest/PendingPurchaseBanner.vue'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

defineProps<{
  showPendingPurchase: boolean
  isGuestMode: boolean
  /** Name of the assistant this chat is pinned to; null when none is pinned. */
  pinnedAssistantName: string | null
}>()

const emit = defineEmits<{
  'dismiss-pending-purchase': []
  'stop-pinned-assistant': []
}>()

// Banner order: a signed-out store purchase waiting to be linked to an
// account (native onboarding) outranks the guest quota, then incognito,
// then the pinned assistant. At most one shows.
const guestStore = useGuestStore()
const incognitoStore = useIncognitoStore()
const historyStore = useHistoryStore()

// The saved-context choice is fixed once the incognito chat has a message.
const incognitoHasMessages = computed(() => historyStore.messages.length > 0)

function onIncognitoSavedContext(event: Event) {
  const input = event.target
  if (!(input instanceof HTMLInputElement)) return
  incognitoStore.setUseSavedContext(input.checked)
}
</script>
