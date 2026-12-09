<template>
  <form class="flex flex-col gap-4" data-testid="setup-step-admin" @submit.prevent="submit">
    <div>
      <h2 class="text-xl font-bold txt-primary">{{ $t('setup.admin.title') }}</h2>
      <p class="text-sm txt-secondary mt-1">{{ $t('setup.admin.description') }}</p>
    </div>

    <label class="flex flex-col gap-1.5">
      <span class="text-sm font-medium txt-primary">{{ $t('setup.admin.tokenLabel') }}</span>
      <input
        v-model="setupToken"
        type="text"
        autocomplete="off"
        autocapitalize="characters"
        spellcheck="false"
        required
        :placeholder="fromEnvironment ? undefined : TOKEN_PLACEHOLDER"
        class="w-full px-3 py-2.5 rounded-xl surface-chip txt-primary placeholder:txt-secondary text-sm font-mono"
        data-testid="setup-admin-token"
      />
      <span class="text-xs txt-secondary" data-testid="setup-admin-token-hint">{{
        fromEnvironment ? $t('setup.admin.tokenHintEnvironment') : $t('setup.admin.tokenHint')
      }}</span>
      <code class="text-xs txt-secondary break-all" data-testid="setup-admin-token-command">{{
        fromEnvironment ? tokenVariable : TOKEN_COMMAND
      }}</code>
    </label>

    <label class="flex flex-col gap-1.5">
      <span class="text-sm font-medium txt-primary">{{ $t('setup.admin.emailLabel') }}</span>
      <input
        v-model="email"
        type="email"
        autocomplete="username"
        required
        :placeholder="$t('setup.admin.emailPlaceholder')"
        class="w-full px-3 py-2.5 rounded-xl surface-chip txt-primary placeholder:txt-secondary text-sm"
        data-testid="setup-admin-email"
      />
    </label>

    <label class="flex flex-col gap-1.5">
      <span class="text-sm font-medium txt-primary">{{ $t('setup.admin.passwordLabel') }}</span>
      <div class="relative">
        <input
          v-model="password"
          :type="showPassword ? 'text' : 'password'"
          autocomplete="new-password"
          required
          class="w-full px-3 py-2.5 pr-11 rounded-xl surface-chip txt-primary text-sm"
          data-testid="setup-admin-password"
        />
        <button
          type="button"
          class="absolute right-2 top-1/2 -translate-y-1/2 h-8 w-8 rounded-xl icon-ghost flex items-center justify-center"
          :aria-label="$t('setup.admin.togglePassword')"
          @click="showPassword = !showPassword"
        >
          <EyeSlashIcon v-if="showPassword" class="w-4 h-4" />
          <EyeIcon v-else class="w-4 h-4" />
        </button>
      </div>
      <span class="text-xs txt-secondary">{{ $t('setup.admin.passwordHint') }}</span>
    </label>

    <label class="flex flex-col gap-1.5">
      <span class="text-sm font-medium txt-primary">{{ $t('setup.admin.confirmLabel') }}</span>
      <input
        v-model="confirmation"
        :type="showPassword ? 'text' : 'password'"
        autocomplete="new-password"
        required
        class="w-full px-3 py-2.5 rounded-xl surface-chip txt-primary text-sm"
        data-testid="setup-admin-confirm"
      />
    </label>

    <p
      v-if="message"
      class="text-sm text-[var(--status-error-text)] bg-[var(--status-error-muted)] rounded-lg px-3 py-2"
      data-testid="setup-admin-error"
    >
      {{ message }}
    </p>

    <button
      type="submit"
      class="btn-primary w-full py-2.5 rounded-xl text-sm font-semibold"
      :disabled="busy"
      data-testid="setup-admin-submit"
    >
      {{ busy ? $t('setup.admin.submitting') : $t('setup.admin.submit') }}
    </button>
  </form>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { EyeIcon, EyeSlashIcon } from '@heroicons/vue/24/outline'
import { createFirstAdmin, type SetupState } from '@/services/api/setupApi'
import { ApiError } from '@/services/api/httpClient'
import { getErrorMessage } from '@/utils/errorMessage'

const props = withDefaults(
  defineProps<{
    /** Where the operator finds the token: the server log, or a variable. */
    tokenSource?: SetupState['tokenSource']
    /** The variable that shows the token's value; a hosting panel may rename it. */
    tokenVariable?: SetupState['tokenVariable']
  }>(),
  { tokenSource: 'log', tokenVariable: 'SETUP_TOKEN' }
)

const emit = defineEmits<{
  created: []
  stale: []
}>()

const { t } = useI18n()

const setupToken = ref('')
const email = ref('')
const password = ref('')
const confirmation = ref('')
const showPassword = ref(false)
const busy = ref(false)
const serverError = ref('')
const localError = ref('')

const message = computed(() => localError.value || serverError.value)

const fromEnvironment = computed(() => 'environment' === props.tokenSource)

/** Shown as is: a shell command reads the same in every language. */
const TOKEN_COMMAND = 'docker compose exec backend php bin/console app:setup:token'
/** The shape of a token the server prints; a supplied one looks different. */
const TOKEN_PLACEHOLDER = 'XXXX-XXXX-XXXX-XXXX-XXXX'

/**
 * Mirrors the server-side rule in SetupAdminRequest so a typo costs a keystroke
 * instead of a round trip. The server stays authoritative — this only spares the
 * common mistakes.
 */
const PASSWORD_RULE = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,64}$/

async function submit(): Promise<void> {
  localError.value = ''
  serverError.value = ''

  if (password.value !== confirmation.value) {
    localError.value = t('setup.admin.errorMismatch')
    return
  }
  if (!PASSWORD_RULE.test(password.value)) {
    localError.value = t('setup.admin.errorWeak')
    return
  }

  busy.value = true
  try {
    await createFirstAdmin(email.value.trim(), password.value, setupToken.value.trim())
    emit('created')
  } catch (err) {
    serverError.value = describe(err)
    if (err instanceof ApiError && 'SETUP_ALREADY_COMPLETED' === err.code) {
      // The wizard is looking at a state the server has moved past. Reloading it
      // swaps this form for the "already set up, sign in" card, which is the
      // only thing left to do here.
      emit('stale')
    }
  } finally {
    busy.value = false
  }
}

/**
 * This form is the first screen an installation ever shows, and the three
 * conflicts it can hit are written for an operator reading a log — one of them
 * names a console command — and are only ever English. Say what happened in the
 * visitor's own language instead, and keep the server's text for everything
 * unforeseen, where it is better than nothing.
 */
function describe(err: unknown): string {
  if (err instanceof ApiError) {
    if ('SETUP_TOKEN_INVALID' === err.code) {
      return fromEnvironment.value
        ? t('setup.admin.errorTokenEnvironment', { variable: props.tokenVariable })
        : t('setup.admin.errorToken')
    }
    if ('SETUP_IN_PROGRESS' === err.code) return t('setup.admin.errorInProgress')
    if ('SETUP_ALREADY_COMPLETED' === err.code) return t('setup.admin.errorAlreadyDone')
    if ('SETUP_WIZARD_DISABLED' === err.code) return t('setup.admin.errorDisabled')
  }

  return getErrorMessage(err) || t('setup.admin.errorGeneric')
}
</script>
