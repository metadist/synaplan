<template>
  <!-- A guest session that could not start: disabled, expired, rate limited
       or failed. Offers a retry where one can succeed, and a way in. -->
  <div class="flex items-center justify-center h-full px-6" data-testid="state-guest-error">
    <div class="text-center max-w-md">
      <div
        class="w-12 h-12 mx-auto mb-4 rounded-full bg-[var(--status-error-muted)] flex items-center justify-center"
      >
        <Icon
          icon="heroicons:exclamation-triangle"
          class="w-6 h-6 text-danger"
          aria-hidden="true"
        />
      </div>
      <h2 class="text-xl font-semibold txt-primary mb-2">{{ $t(copy.title) }}</h2>
      <p class="txt-secondary mb-4">{{ $t(copy.description) }}</p>
      <div class="flex gap-3 justify-center">
        <!-- Retrying a disabled trial can never succeed. -->
        <button
          v-if="!guestStore.guestChatDisabled"
          type="button"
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
import { Icon } from '@iconify/vue'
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
