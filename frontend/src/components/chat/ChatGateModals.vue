<template>
  <!-- Limit Reached Modal -->
  <LimitReachedModal
    :is-open="showLimitModal"
    :limit-type="limitData?.limitType || 'lifetime'"
    :action-type="limitData?.actionType || 'MESSAGES'"
    :used="limitData?.used || 0"
    :current-limit="limitData?.limit || 0"
    :reset-time="limitData?.resetTime"
    :user-level="limitData?.userLevel || 'NEW'"
    :phone-verified="limitData?.phoneVerified || false"
    :topup-available="limitData?.topupAvailable || false"
    @close="closeLimitModal"
    @upgrade="closeLimitModal"
    @verify-phone="closeLimitModal"
  />

  <!-- Guest Signup Modal (fallback when there is no purchase channel) -->
  <GuestSignupModal :is-open="guestSignupOpen" @close="closeGuestSignup" />

  <!-- Upgrade paywall (trial spent, monthly allowance spent, daily reminder) -->
  <SubscriptionPaywallModal
    :is-open="isPaywallOpen"
    :reason="paywallReason"
    @close="closePaywall"
    @unavailable="fallBackFromPaywall"
  />

  <!-- Guest hint popover (shown when a guest taps a restricted feature) -->
  <GuestHintPopover
    :is-open="featureGateOpen"
    :feature-key="featureGateKey"
    @close="closeFeatureGate"
  />
</template>

<script setup lang="ts">
import LimitReachedModal from '@/components/common/LimitReachedModal.vue'
import GuestSignupModal from '@/components/guest/GuestSignupModal.vue'
import GuestHintPopover from '@/components/guest/GuestHintPopover.vue'
import SubscriptionPaywallModal from '@/components/subscription/SubscriptionPaywallModal.vue'
import type { ChatGates } from '@/composables/useChatGates'

const props = defineProps<{ gates: ChatGates }>()

// The gates object is created once by the view and never replaced, so its
// refs are taken out here for the template to unwrap.
const {
  showLimitModal,
  limitData,
  closeLimitModal,
  isPaywallOpen,
  paywallReason,
  closePaywall,
  guestSignupOpen,
  featureGateOpen,
  featureGateKey,
  fallBackFromPaywall,
  closeGuestSignup,
  closeFeatureGate,
} = props.gates
</script>
