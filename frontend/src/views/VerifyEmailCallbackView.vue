<template>
  <div
    class="app-screen bg-light-bg dark:bg-dark-bg flex items-start justify-center px-4 py-12"
    data-testid="page-verify-email-callback"
  >
    <div class="w-full max-w-md my-auto">
      <div class="text-center mb-8">
        <img :src="logoSrc" :alt="config.branding.name" class="h-12 mx-auto mb-6" />
      </div>

      <div class="surface-card p-8 text-center" data-testid="section-verify-card">
        <div v-if="loading" data-testid="state-loading">
          <div
            class="w-16 h-16 mx-auto rounded-full bg-blue-500/10 flex items-center justify-center mb-6"
          >
            <svg
              class="animate-spin h-8 w-8 text-blue-500"
              xmlns="http://www.w3.org/2000/svg"
              fill="none"
              viewBox="0 0 24 24"
            >
              <circle
                class="opacity-25"
                cx="12"
                cy="12"
                r="10"
                stroke="currentColor"
                stroke-width="4"
              ></circle>
              <path
                class="opacity-75"
                fill="currentColor"
                d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
              ></path>
            </svg>
          </div>
          <h2 class="text-2xl font-bold txt-primary mb-2">{{ $t('auth.verifyEmailWorking') }}</h2>
          <p class="txt-secondary">{{ $t('auth.verifyEmailWorkingDesc') }}</p>
        </div>

        <div v-else-if="verified" data-testid="state-success">
          <div
            class="w-16 h-16 mx-auto rounded-full bg-green-500/10 flex items-center justify-center mb-6"
          >
            <svg
              class="w-8 h-8 text-green-500"
              fill="none"
              stroke="currentColor"
              viewBox="0 0 24 24"
            >
              <path
                stroke-linecap="round"
                stroke-linejoin="round"
                stroke-width="2"
                d="M5 13l4 4L19 7"
              ></path>
            </svg>
          </div>
          <h2 class="text-2xl font-bold txt-primary mb-2">{{ $t('auth.emailVerified') }}</h2>
          <p class="txt-secondary mb-6">{{ $t('auth.emailVerifiedDesc') }}</p>
          <router-link
            to="/login"
            class="btn-primary px-6 py-3 rounded-xl inline-block"
            data-testid="link-success-login"
          >
            {{ $t('auth.continueToApp') }}
          </router-link>
        </div>

        <div v-else data-testid="state-error">
          <div
            class="w-16 h-16 mx-auto rounded-full bg-red-500/10 flex items-center justify-center mb-6"
          >
            <svg class="w-8 h-8 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path
                stroke-linecap="round"
                stroke-linejoin="round"
                stroke-width="2"
                d="M6 18L18 6M6 6l12 12"
              ></path>
            </svg>
          </div>
          <h2 class="text-2xl font-bold txt-primary mb-2">
            {{ $t(linkDead ? 'auth.verifyEmailLinkInvalidTitle' : 'auth.verifyEmailFailed') }}
          </h2>
          <p class="txt-secondary mb-6">
            {{ $t(linkDead ? 'auth.verifyEmailLinkInvalid' : 'auth.emailChangeFailed') }}
          </p>
          <router-link
            to="/login"
            class="btn-secondary px-6 py-3 rounded-xl inline-block"
            data-testid="link-error-login"
          >
            {{ $t('auth.backToLogin') }}
          </router-link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { useTheme } from '../composables/useTheme'
import { useBrandLogo } from '@/composables/useBrandLogo'
import { useConfigStore } from '@/stores/config'
import { authApi } from '@/services/api'
import { ApiError } from '@/services/api/httpClient'

const route = useRoute()
const themeStore = useTheme()
const config = useConfigStore()
const { logoSrc } = useBrandLogo(themeStore.isDark)

const loading = ref(true)
const verified = ref(false)
// A dead link says nothing about the address: a second click on a used link
// comes from a person whose address is confirmed.
const linkDead = ref(true)

onMounted(async () => {
  const token = route.query.token as string

  if (!token) {
    loading.value = false
    return
  }

  try {
    await authApi.verifyEmail(token)
    verified.value = true
  } catch (err: unknown) {
    console.error('Email verification failed:', err)
    // Only a 400 is about the link. An outage leaves it usable.
    linkDead.value = err instanceof ApiError && err.status === 400
    verified.value = false
  } finally {
    loading.value = false
  }
})
</script>
