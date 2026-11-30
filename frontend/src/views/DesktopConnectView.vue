<template>
  <div
    class="app-screen bg-light-bg dark:bg-dark-bg flex items-start justify-center px-4 py-12 relative"
    data-testid="page-desktop-connect"
  >
    <div class="absolute inset-0 overflow-hidden pointer-events-none">
      <div
        class="absolute -top-24 left-1/4 w-[28rem] h-[28rem] bg-brand/6 dark:bg-brand/12 rounded-full blur-3xl animate-float"
      ></div>
      <div
        class="absolute -bottom-24 right-1/4 w-[28rem] h-[28rem] bg-brand/4 dark:bg-brand/8 rounded-full blur-3xl animate-float-delayed"
      ></div>
    </div>

    <div class="absolute top-6 right-6" data-testid="section-controls">
      <button
        type="button"
        class="h-9 px-3 rounded-xl icon-ghost text-xs font-medium"
        @click="cycleLanguage"
      >
        {{ locale.toUpperCase() }}
      </button>
    </div>

    <div class="w-full max-w-sm my-auto relative z-10" data-testid="section-card">
      <div
        class="backdrop-blur-xl rounded-[1.25rem] shadow-xl p-8 bg-[var(--bg-card)] ring-1 ring-black/[0.05] shadow-black/[0.04] dark:ring-white/[0.04] dark:shadow-black/30"
      >
        <div class="text-center mb-6" data-testid="section-header">
          <div class="w-10 h-[3px] bg-brand rounded-full mx-auto mb-5"></div>
          <h1 class="text-2xl font-bold txt-primary">{{ $t('config.desktop.connect.title') }}</h1>
          <p class="text-sm txt-secondary mt-2">{{ $t('config.desktop.connect.subtitle') }}</p>
        </div>

        <div
          v-if="viewState === 'loading' || viewState === 'busy'"
          class="text-center py-6"
          :data-testid="`section-${viewState}`"
        >
          <div class="relative mx-auto w-10 h-10 mb-4">
            <div class="absolute inset-0 rounded-full border-2 border-brand/20"></div>
            <div
              class="absolute inset-0 rounded-full border-2 border-transparent border-t-brand animate-spin"
            ></div>
          </div>
          <p class="txt-secondary text-sm">
            {{ $t(`config.desktop.connect.${viewState === 'busy' ? 'handingOver' : 'loading'}`) }}
          </p>
        </div>

        <div v-else-if="viewState === 'signedOut'" data-testid="section-signed-out">
          <p class="txt-primary text-sm text-center mb-5">
            {{ $t('config.desktop.connect.signedOut') }}
          </p>
          <button
            type="button"
            class="w-full btn-primary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-sign-in"
            @click="toAuth('/login')"
          >
            {{ $t('config.desktop.connect.signIn') }}
          </button>
          <button
            v-if="signupOpen"
            type="button"
            class="w-full btn-secondary px-4 py-2.5 text-sm font-medium mt-3"
            data-testid="btn-create-account"
            @click="toAuth('/register')"
          >
            {{ $t('config.desktop.connect.createAccount') }}
          </button>
        </div>

        <div v-else-if="viewState === 'blocked'" data-testid="section-blocked">
          <div class="alert-warning mb-4" :data-testid="`notice-${blocker}`">
            <p class="alert-warning-text text-sm mb-1">
              {{ $t(`config.desktop.connect.${blocker}Title`) }}
            </p>
            <p class="alert-warning-text text-xs font-normal">
              {{ $t(`config.desktop.connect.${blocker}Body`, { email: userEmail }) }}
            </p>
          </div>
          <a
            v-if="blocker === 'plan'"
            :href="plansHref"
            target="_blank"
            rel="noopener"
            class="block w-full text-center btn-primary px-4 py-2.5 text-sm font-medium mb-3"
            data-testid="link-see-plans"
          >
            {{ $t('config.desktop.connect.seePlans') }}
          </a>
          <button
            type="button"
            class="w-full btn-secondary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-check-again"
            :disabled="checking"
            @click="checkAgain"
          >
            {{ $t('config.desktop.connect.checkAgain') }}
          </button>
        </div>

        <div v-else-if="viewState === 'ready'" data-testid="section-ready">
          <div class="surface-chip rounded-xl p-3 flex items-center gap-3 mb-4">
            <ComputerDesktopIcon class="w-6 h-6 txt-secondary shrink-0" />
            <div class="min-w-0">
              <p class="txt-primary text-sm font-medium truncate" data-testid="text-computer">
                {{ request?.name || $t('config.desktop.connect.thisComputer') }}
              </p>
              <p class="txt-secondary text-xs truncate" data-testid="text-account">
                {{ userEmail }}
              </p>
            </div>
          </div>
          <p class="txt-secondary text-xs mb-4">{{ $t('config.desktop.connect.onlyFromApp') }}</p>
          <button
            type="button"
            class="w-full btn-primary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-connect"
            @click="connect"
          >
            {{ $t('config.desktop.connect.connectButton') }}
          </button>
          <p class="text-xs txt-secondary text-center mt-4">
            {{ $t('config.desktop.connect.scopeNote') }}
          </p>
        </div>

        <div v-else data-testid="section-error">
          <div class="alert-error mb-4" data-testid="error-message">
            <p class="alert-error-text text-sm mb-1">
              {{ $t('config.desktop.connect.errorTitle') }}
            </p>
            <p class="alert-error-text text-xs font-normal">
              {{ $t(`config.desktop.connect.${errorKey}`) }}
            </p>
          </div>
          <button
            v-if="canRetry"
            type="button"
            class="w-full btn-primary px-4 py-2.5 text-sm font-medium"
            data-testid="btn-retry"
            @click="evaluate"
          >
            {{ $t('config.desktop.connect.retry') }}
          </button>
        </div>

        <button
          v-if="viewState === 'ready' || viewState === 'blocked'"
          type="button"
          class="block mx-auto mt-3 h-9 px-3 rounded-xl icon-ghost text-xs font-medium"
          data-testid="btn-not-you"
          @click="useAnotherAccount"
        >
          {{ $t('config.desktop.connect.notYou') }}
        </button>

        <div class="mt-6 pt-4 border-t border-light-border/30 dark:border-dark-border/20">
          <p class="text-xs txt-secondary text-center">
            {{ $t('config.desktop.connect.helpLine') }}
          </p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { ComputerDesktopIcon } from '@heroicons/vue/24/outline'
import { cycleLocale } from '@/i18n'
import { useDesktopConnect } from '@/desktop-connect/useDesktopConnect'

/**
 * /connect/desktop — Synaplan Desktop opens this page to connect a computer.
 *
 * The person signs in here (or signs up, confirms their address and chooses a
 * plan), presses the button, and the browser carries a one-time pairing code
 * to the app on the same computer (see `desktop-connect/handoff.ts`). The app
 * turns that code into its key; the key never comes near this page.
 */
const { locale } = useI18n()
const {
  viewState,
  errorKey,
  canRetry,
  checking,
  request,
  userEmail,
  signupOpen,
  plansHref,
  blocker,
  evaluate,
  toAuth,
  useAnotherAccount,
  checkAgain,
  connect,
} = useDesktopConnect()

function cycleLanguage(): void {
  void cycleLocale()
}
</script>
