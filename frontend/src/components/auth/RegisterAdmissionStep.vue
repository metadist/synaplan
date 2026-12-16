<script setup lang="ts">
/**
 * The plan-or-invitation step in front of the register form. Each plan
 * card says what the plan includes. Where pay first is on, a picked plan
 * goes straight to the payment page with an email address: the account is
 * made after the payment, so there is no password, no confirmation mail
 * and no sign-in in between. An invitation code continues to the register
 * form, as does a plan where pay first is off.
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import PlanCards from '@/components/auth/PlanCards.vue'
import PayFirstEmailForm from '@/components/auth/PayFirstEmailForm.vue'
import type { PlanCard } from '@/composables/usePlanCards'
import { getConfigSync } from '@/services/api/httpClient'

const props = defineProps<{
  plans: PlanCard[]
  native: boolean
  initialPlan: string | null
}>()

const emit = defineEmits<{
  continue: [choice: { plan: string | null; code: string }]
}>()

const { t } = useI18n()
const selectedPlan = ref<string | null>(props.native ? null : props.initialPlan)
const code = ref('')

const payFirst = getConfigSync().auth?.payFirst === true

/** A picked plan is paid for on this step: pay first is on and the plan is one of the cards. */
const paysHere = computed(
  () =>
    payFirst &&
    selectedPlan.value !== null &&
    props.plans.some((plan) => plan.id === selectedPlan.value)
)

watch(code, (value) => {
  if (value.trim() !== '') selectedPlan.value = null
})

/**
 * Where pay first is on, a plan is paid for on this step and never goes on
 * to the register form, also while the cards are still loading or when they
 * did not load. An invitation code always goes on.
 */
const canContinue = computed(
  () => code.value.trim() !== '' || (!payFirst && selectedPlan.value !== null)
)

function pickPlan(id: string) {
  selectedPlan.value = id
  code.value = ''
}

function submit() {
  if (!canContinue.value) return
  emit('continue', {
    plan: selectedPlan.value,
    code: code.value.trim(),
  })
}
</script>

<template>
  <div data-testid="section-admission">
    <p v-if="native" class="text-sm txt-secondary mb-4 leading-relaxed">
      {{ t('auth.admission.nativeNote') }}
    </p>

    <template v-else-if="plans.length > 0">
      <PlanCards
        :plans="plans"
        :model-value="selectedPlan"
        :label="t('auth.admission.plansLabel')"
        @update:model-value="pickPlan"
      />
      <p class="mt-2 pl-1 text-xs txt-secondary">{{ t('auth.planCards.everyPlan') }}</p>
      <PayFirstEmailForm v-if="paysHere && selectedPlan" :plan="selectedPlan" class="mt-4" />
    </template>

    <p v-if="!native && plans.length > 0" class="my-4 text-center text-xs txt-secondary">
      {{ t('auth.admission.orCode') }}
    </p>

    <div class="relative">
      <Icon
        icon="mdi:ticket-confirmation-outline"
        class="absolute left-3.5 top-1/2 -translate-y-1/2 w-4.5 h-4.5 pointer-events-none txt-secondary"
      />
      <input
        v-model="code"
        type="text"
        autocomplete="off"
        spellcheck="false"
        class="auth-input pl-10 surface-chip txt-primary placeholder:txt-secondary w-full"
        :placeholder="t('auth.admission.codePlaceholder')"
        :aria-label="t('auth.admission.codeLabel')"
        data-testid="input-invitation-code"
      />
    </div>
    <p class="text-xs txt-secondary mt-2 pl-1">{{ t('auth.admission.codeHint') }}</p>

    <button
      v-if="!paysHere"
      type="button"
      class="auth-submit-btn btn-primary mt-4"
      :disabled="!canContinue"
      data-testid="btn-admission-continue"
      @click="submit"
    >
      {{ t('auth.admission.continue') }}
    </button>
  </div>
</template>

<style scoped>
.auth-input {
  width: 100%;
  padding-top: 0.75rem;
  padding-bottom: 0.75rem;
  border-radius: 0.75rem;
  font-size: 0.875rem;
  line-height: 1.25rem;
  border: 0;
}
.auth-input:focus {
  outline: none;
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--brand) 40%, transparent);
}
.auth-submit-btn {
  width: 100%;
  padding: 0.75rem;
  border-radius: 0.75rem;
  font-weight: 600;
  font-size: 0.875rem;
}
.auth-submit-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
