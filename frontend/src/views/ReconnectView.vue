<template>
  <div
    class="app-screen bg-light-bg dark:bg-dark-bg flex items-start justify-center px-4 py-12"
    data-testid="page-reconnect"
  >
    <div class="w-full max-w-md my-auto" data-testid="section-card">
      <div class="text-center mb-8">
        <img :src="logoSrc" :alt="config.branding.name" class="h-12 mx-auto" />
      </div>

      <div
        class="surface-card p-8 text-center"
        role="status"
        aria-live="polite"
        data-testid="section-content"
      >
        <div
          class="w-16 h-16 mx-auto mb-6 rounded-full bg-primary/10 flex items-center justify-center"
        >
          <ArrowPathIcon
            v-if="checking || !tried"
            class="w-8 h-8 animate-spin"
            style="color: var(--brand)"
          />
          <SignalSlashIcon v-else class="w-8 h-8" style="color: var(--brand)" />
        </div>

        <h1 class="text-2xl font-bold txt-primary mb-3">{{ $t('auth.reconnect.title') }}</h1>

        <template v-if="tried">
          <p class="txt-secondary mb-8" data-testid="text-reconnect">
            {{ $t('auth.reconnect.body', { name: config.branding.name }) }}
          </p>

          <div class="flex flex-col gap-3">
            <Button
              class="w-full"
              :disabled="checking"
              data-testid="btn-reconnect-try"
              @click="tryNow"
            >
              {{ checking ? $t('auth.reconnect.checking') : $t('auth.reconnect.tryNow') }}
            </Button>
            <Button
              variant="secondary"
              class="w-full"
              data-testid="btn-reconnect-sign-in"
              @click="signIn()"
            >
              {{ $t('auth.reconnect.signIn') }}
            </Button>
          </div>
        </template>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ArrowPathIcon, SignalSlashIcon } from '@heroicons/vue/24/outline'
import Button from '@/components/Button.vue'
import { useBrandLogo } from '@/composables/useBrandLogo'
import { useSessionReconnect } from '@/composables/useSessionReconnect'
import { useTheme } from '@/composables/useTheme'
import { useConfigStore } from '@/stores/config'

/**
 * Shown in place of the sign-in form when this device holds a session that
 * cannot be checked right now (see router/sessionReconnect.ts). Until the
 * first try has answered it shows the spinner only, so a check that was just
 * slow does not flash a "no connection" message.
 */
const config = useConfigStore()
const { logoSrc } = useBrandLogo(useTheme().isDark)
const { checking, tried, tryNow, signIn } = useSessionReconnect()
</script>
