<template>
  <ConnectCard
    :title="text('title')"
    :subtitle="text('subtitle')"
    :help-line="text('helpLine')"
    data-testid="page-coding-connect"
  >
    <div
      v-if="waitingFor"
      class="text-center py-6"
      role="status"
      :data-testid="`section-${viewState}`"
    >
      <div class="relative mx-auto w-10 h-10 mb-4">
        <div class="absolute inset-0 rounded-full border-2 border-brand/20"></div>
        <div
          class="absolute inset-0 rounded-full border-2 border-transparent border-t-brand animate-spin"
        ></div>
      </div>
      <p class="txt-secondary text-sm">{{ waitingFor }}</p>
    </div>

    <div v-else-if="viewState === 'signedOut'" data-testid="section-signed-out">
      <p class="txt-primary text-sm text-center mb-5">{{ text('signedOut') }}</p>
      <button
        type="button"
        class="w-full btn-primary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-sign-in"
        @click="toAuth('/login')"
      >
        {{ text('signIn') }}
      </button>
      <button
        v-if="signupOpen"
        type="button"
        class="w-full btn-secondary px-4 py-2.5 text-sm font-medium mt-3"
        data-testid="btn-create-account"
        @click="toAuth('/register')"
      >
        {{ text('createAccount') }}
      </button>
    </div>

    <div v-else-if="viewState === 'blocked'" data-testid="section-blocked">
      <div class="alert-warning mb-4" :data-testid="`notice-${blocker}`">
        <p class="alert-warning-text text-sm mb-1">{{ text(`${blocker}Title`) }}</p>
        <p class="alert-warning-text text-xs font-normal">
          {{ text(`${blocker}Body`, { email: userEmail }) }}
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
        {{ text('seePlans') }}
      </a>
      <button
        type="button"
        class="w-full btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-check-again"
        :disabled="busy"
        @click="checkAgain"
      >
        {{ text('checkAgain') }}
      </button>
    </div>

    <div v-else-if="viewState === 'ready'" data-testid="section-ready">
      <div class="surface-chip rounded-xl p-4 text-center mb-4">
        <p class="txt-secondary text-xs">{{ text('codeLabel') }}</p>
        <p
          class="txt-primary font-mono text-xl font-semibold tracking-widest mt-1 break-all"
          data-testid="text-code"
        >
          {{ code }}
        </p>
        <p class="txt-secondary text-xs mt-2 break-all" data-testid="text-account">
          {{ text('account', { email: userEmail }) }}
        </p>
      </div>
      <p class="txt-primary text-sm mb-3">{{ text('onlyYourself') }}</p>
      <div v-if="networkNotice" class="alert-warning mb-3" data-testid="notice-network">
        <p class="alert-warning-text text-xs font-normal">{{ text(networkNotice) }}</p>
      </div>
      <div class="flex flex-col gap-2 mt-5">
        <button
          type="button"
          class="w-full btn-primary px-4 py-2.5 text-sm font-medium"
          data-testid="btn-allow"
          :disabled="busy"
          @click="decide(true)"
        >
          {{ text('allow') }}
        </button>
        <button
          type="button"
          class="w-full btn-secondary px-4 py-2.5 text-sm font-medium"
          data-testid="btn-deny"
          :disabled="busy"
          @click="decide(false)"
        >
          {{ text('deny') }}
        </button>
      </div>
      <p class="text-xs txt-secondary text-center mt-4">{{ text('scopeNote') }}</p>
    </div>

    <div v-else-if="viewState === 'connected'" data-testid="section-connected">
      <CheckCircleIcon
        class="w-10 h-10 mx-auto mb-3 text-[var(--status-success-text)]"
        aria-hidden="true"
      />
      <p class="txt-primary text-sm text-center font-medium mb-1" role="status">
        {{ text('connectedTitle') }}
      </p>
      <p class="txt-secondary text-sm text-center mb-4">{{ text('connectedBody') }}</p>
      <CommandLine id="start" text="kilo" />
    </div>

    <div v-else data-testid="section-ended">
      <div class="alert-warning" role="alert" :data-testid="`notice-${viewState}`">
        <p class="alert-warning-text text-sm mb-1">{{ endedTitle }}</p>
        <p class="alert-warning-text text-xs font-normal">{{ endedBody }}</p>
      </div>
      <button
        v-if="viewState === 'error'"
        type="button"
        class="w-full btn-primary px-4 py-2.5 text-sm font-medium mt-4"
        data-testid="btn-retry"
        @click="evaluate"
      >
        {{ text('retry') }}
      </button>
    </div>

    <button
      v-if="viewState === 'ready' || viewState === 'blocked'"
      type="button"
      class="block mx-auto mt-3 h-9 px-3 rounded-xl icon-ghost text-xs font-medium"
      data-testid="btn-not-you"
      @click="useAnotherAccount"
    >
      {{ text('notYou') }}
    </button>
  </ConnectCard>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircleIcon } from '@heroicons/vue/24/outline'
import CommandLine from '@/components/common/CommandLine.vue'
import ConnectCard from '@/components/common/ConnectCard.vue'
import { useCodingConnect } from '@/coding-connect/useCodingConnect'

/**
 * /connect/coding — the person opens this page from the address that
 * `kilo auth login` prints, compares the code with the one in the terminal,
 * and allows or denies. The key goes to the terminal; this page never sees it.
 */
const { t } = useI18n()
const {
  viewState,
  errorKey,
  networkNotice,
  busy,
  code,
  userEmail,
  signupOpen,
  plansHref,
  blocker,
  evaluate,
  decide,
  checkAgain,
  toAuth,
  useAnotherAccount,
} = useCodingConnect()

const text = (key: string, values: Record<string, string> = {}): string =>
  t(`apps.kiloCode.login.${key}`, values)

const waitingFor = computed(() => {
  if (viewState.value === 'loading') return text('loading')
  return viewState.value === 'approved' ? text('approved') : ''
})
const endedTitle = computed(() =>
  text(viewState.value === 'error' ? 'errorTitle' : `${viewState.value}Title`)
)
const endedBody = computed(() =>
  text(viewState.value === 'error' ? errorKey.value : `${viewState.value}Body`)
)
</script>
