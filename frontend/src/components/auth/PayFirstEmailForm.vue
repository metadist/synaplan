<template>
  <form class="flex flex-col gap-3" data-testid="start-form" @submit.prevent="startPayment(plan)">
    <label class="text-sm font-medium txt-primary" :for="inputId">
      {{ $t('auth.start.emailLabel') }}
    </label>
    <input
      :id="inputId"
      v-model="email"
      type="email"
      required
      autocomplete="email"
      class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
      data-testid="start-email"
    />
    <p class="text-xs txt-secondary">{{ $t('auth.start.emailHint') }}</p>

    <p
      v-if="message"
      class="text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="start-message"
    >
      {{ message }}
    </p>

    <button
      type="submit"
      class="btn-primary px-4 py-2.5 text-sm font-medium"
      :disabled="busy"
      data-testid="start-continue"
    >
      {{ $t('auth.start.continue') }}
    </button>
  </form>
</template>

<script setup lang="ts">
/**
 * The address the account of a pay-first purchase is made for, and the
 * button to the payment page. Shown under the plan cards once a plan is
 * picked, on the start page and on the plan step of the register page.
 */
import { onUnmounted, useId, watch } from 'vue'
import { usePayFirstStart } from '@/composables/usePayFirstStart'

const props = defineProps<{
  plan: string
}>()

const inputId = `start-email-${useId()}`
const { email, busy, message, startPayment, cancel } = usePayFirstStart()

// A payment page that is still being asked for belongs to the plan it was
// asked for: another plan, or a form that goes away, drops it.
watch(() => props.plan, cancel)
onUnmounted(cancel)
</script>
