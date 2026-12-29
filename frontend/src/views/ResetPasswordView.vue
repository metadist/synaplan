<template>
  <div
    class="app-screen bg-light-bg dark:bg-dark-bg flex items-start justify-center px-4 py-12"
    data-testid="page-reset-password"
  >
    <div class="w-full max-w-md my-auto">
      <div class="text-center mb-8">
        <img :src="logoSrc" :alt="config.branding.name" class="h-12 mx-auto mb-6" />
        <h1 class="text-3xl font-bold txt-primary mb-2">{{ $t('pageTitles.resetPassword') }}</h1>
        <p v-if="!success" class="txt-secondary">
          {{ $t('forcedPasswordChange.newPasswordPlaceholder') }}
        </p>
      </div>

      <div class="surface-card p-8" data-testid="section-reset-card">
        <div v-if="!success" data-testid="section-reset-form">
          <form class="space-y-5" data-testid="form-reset-password" @submit.prevent="handleReset">
            <div data-testid="field-new-password">
              <label for="password" class="block text-sm font-medium txt-primary mb-2">
                {{ $t('forcedPasswordChange.newPassword') }}
              </label>
              <input
                id="password"
                v-model="password"
                type="password"
                name="new-password"
                autocomplete="new-password"
                required
                class="w-full px-4 py-3 rounded-xl surface-chip txt-primary placeholder:txt-secondary focus:outline-none focus:ring-2 focus:ring-[var(--brand)] transition-colors border-0"
                :class="{ 'ring-2 ring-red-500': passwordErrors.length > 0 }"
                :placeholder="$t('forcedPasswordChange.newPasswordPlaceholder')"
                data-testid="input-new-password"
              />
              <div v-if="passwordErrors.length > 0" class="mt-2 space-y-1">
                <p
                  v-for="err in passwordErrors"
                  :key="err"
                  class="text-xs text-red-600 dark:text-red-400"
                >
                  • {{ $t(err) }}
                </p>
              </div>
            </div>

            <div data-testid="field-confirm-password">
              <label for="confirmPassword" class="block text-sm font-medium txt-primary mb-2">
                {{ $t('forcedPasswordChange.confirmPassword') }}
              </label>
              <input
                id="confirmPassword"
                v-model="confirmPassword"
                type="password"
                name="confirm-password"
                autocomplete="new-password"
                required
                class="w-full px-4 py-3 rounded-xl surface-chip txt-primary placeholder:txt-secondary focus:outline-none focus:ring-2 focus:ring-[var(--brand)] transition-colors border-0"
                :placeholder="$t('forcedPasswordChange.confirmPasswordPlaceholder')"
                data-testid="input-confirm-password"
              />
              <p
                v-if="password && confirmPassword && password !== confirmPassword"
                class="text-sm text-[var(--status-warning-text)] mt-1"
                data-testid="text-password-mismatch"
              >
                {{ $t('auth.passwordMismatch') }}
              </p>
            </div>

            <div v-if="errorKey" class="alert-error" data-testid="alert-reset-error">
              <p class="text-sm alert-error-text">{{ $t(errorKey) }}</p>
            </div>

            <Button
              type="submit"
              class="w-full btn-primary py-3 rounded-xl font-medium"
              :disabled="loading || password !== confirmPassword"
              data-testid="btn-reset-password"
            >
              <span v-if="loading">{{ $t('forcedPasswordChange.saving') }}</span>
              <span v-else>{{ $t('forcedPasswordChange.submit') }}</span>
            </Button>
          </form>

          <div class="mt-6 text-center">
            <router-link
              to="/login"
              class="text-sm txt-secondary hover:txt-primary transition-colors inline-flex items-center gap-2"
              data-testid="link-back"
            >
              <ArrowLeftIcon class="w-4 h-4" />
              {{ $t('auth.backToLogin') }}
            </router-link>
          </div>
        </div>

        <div v-else class="text-center py-8" data-testid="section-reset-success">
          <div
            class="w-16 h-16 bg-green-100 dark:bg-green-900/20 rounded-full flex items-center justify-center mx-auto mb-4"
          >
            <svg
              class="w-8 h-8 text-green-600 dark:text-green-400"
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
          <h2 class="text-2xl font-bold txt-primary mb-2">{{ $t('auth.passwordResetDone') }}</h2>
          <p class="txt-secondary mb-6">{{ $t('auth.passwordResetDoneDesc') }}</p>
          <router-link
            to="/login"
            class="btn-primary px-6 py-3 rounded-xl inline-block"
            data-testid="link-reset-login"
          >
            {{ $t('auth.continueToApp') }}
          </router-link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { ArrowLeftIcon } from '@heroicons/vue/24/outline'
import { useTheme } from '../composables/useTheme'
import { useBrandLogo } from '@/composables/useBrandLogo'
import { useConfigStore } from '@/stores/config'
import { usePasswordValidation } from '../composables/usePasswordValidation'
import { authApi } from '@/services/api'
import { ApiError } from '@/services/api/httpClient'
import { signupBlockedI18nKey } from '@/utils/signupBlockedMessage'
import Button from '../components/Button.vue'

const router = useRouter()
const route = useRoute()
const themeStore = useTheme()
const config = useConfigStore()
const { logoSrc } = useBrandLogo(themeStore.isDark)

const password = ref('')
const confirmPassword = ref('')
const loading = ref(false)
const errorKey = ref('')
const success = ref(false)
const passwordErrors = ref<string[]>([])
const token = ref('')
let left = false

onMounted(() => {
  token.value = (route.query.token as string) || ''
  if (!token.value) {
    errorKey.value = 'auth.passwordResetLinkInvalid'
  }
})

onUnmounted(() => {
  left = true
})

/** The server answers in English, so the page picks its own sentence. */
const failureKey = (err: unknown): string => {
  if (err instanceof ApiError && err.status === 400) return 'auth.passwordResetLinkInvalid'
  const code = err instanceof ApiError ? err.code : null
  return signupBlockedI18nKey(code) ?? 'auth.passwordResetFailed'
}

const handleReset = async () => {
  errorKey.value = ''
  passwordErrors.value = []

  const validation = usePasswordValidation(password.value)
  if (!validation.isValid) {
    passwordErrors.value = validation.errors
    return
  }

  if (password.value !== confirmPassword.value) {
    return
  }

  loading.value = true

  try {
    await authApi.resetPassword(token.value, password.value)
    success.value = true
    setTimeout(() => {
      // Whoever already went somewhere else stays there.
      if (!left) void router.push('/login')
    }, 3000)
  } catch (err: unknown) {
    errorKey.value = failureKey(err)
  } finally {
    loading.value = false
  }
}
</script>
