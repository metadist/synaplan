<template>
  <!-- A guest session that could not start: disabled, expired, rate limited
       or failed. Offers a retry where one can succeed, and a way in. -->
  <div class="flex items-center justify-center h-full px-6" data-testid="state-guest-error">
    <div class="text-center max-w-md">
      <div
        class="w-12 h-12 mx-auto mb-4 rounded-full bg-red-100 dark:bg-red-900/30 flex items-center justify-center"
      >
        <svg class="w-6 h-6 text-red-500" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            stroke-width="2"
            d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4.5c-.77-.833-2.694-.833-3.464 0L3.34 16.5c-.77.833.192 2.5 1.732 2.5z"
          />
        </svg>
      </div>
      <h2 class="text-xl font-semibold txt-primary mb-2">{{ $t(copy.title) }}</h2>
      <p class="txt-secondary mb-4">{{ $t(copy.description) }}</p>
      <div class="flex gap-3 justify-center">
        <!-- Retrying a disabled trial can never succeed. -->
        <button
          v-if="!guestStore.guestChatDisabled"
          class="btn-primary px-4 py-2.5 text-sm font-medium"
          @click="guestStore.retryInit()"
        >
          {{ $t('guest.retry') }}
        </button>
        <!-- Sign-in when a stranger cannot create an account. -->
        <router-link
          :to="{ name: signupOpen ? 'register' : 'login' }"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
        >
          {{ signupOpen ? $t('guest.createAccount') : $t('auth.signIn') }}
        </router-link>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useConfigStore } from '@/stores/config'
import { useGuestStore } from '@/stores/guest'
import { isSelfSignupOpen } from '@/utils/selfSignup'

const guestStore = useGuestStore()
const configStore = useConfigStore()

// Full keys stay literal so the locale checks can find them.
const copy = computed(() => {
  if (guestStore.guestChatDisabled) {
    return { title: 'guest.disabledTitle', description: 'guest.disabledDescription' }
  }
  if (guestStore.sessionExpired) {
    return { title: 'guest.expiredTitle', description: 'guest.expiredDescription' }
  }
  if (guestStore.rateLimited) {
    return { title: 'guest.rateLimitedTitle', description: 'guest.rateLimitedDescription' }
  }
  return { title: 'guest.errorTitle', description: 'guest.errorDescription' }
})

const signupOpen = computed(() => isSelfSignupOpen(configStore.auth))
</script>
