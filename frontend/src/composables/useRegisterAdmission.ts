import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { usePlanCards } from '@/composables/usePlanCards'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { subscriptionApi, type SubscriptionPlan } from '@/services/api/subscriptionApi'
import { useConfigStore } from '@/stores/config'
import { isSellableLevel } from '@/utils/accountLevels'

/**
 * The plan-or-invitation step shown before the register form when this
 * install is in admission mode. Open mode never shows it. The native app
 * asks for a code only: paid plans are bought through the store, not here.
 */
export function useRegisterAdmission() {
  const config = useConfigStore()
  const route = useRoute()
  const { cardOf } = usePlanCards()

  const admissionMode = computed(() => config.auth.registrationMode === 'admission')
  const admissionChoice = ref<{ plan: string | null; code: string } | null>(null)
  /** The seats for sale as the plans API sends them. */
  const sellable = ref<SubscriptionPlan[]>([])
  // Cards are made from the plans each time the language changes, so their lines follow it.
  const admissionPlans = computed(() => sellable.value.map(cardOf))

  const showIdentity = computed(() => !admissionMode.value || admissionChoice.value !== null)
  const initialPlan = computed(() => {
    if (isNativeApp()) return null
    const plan = String(route.query.plan || '').toUpperCase()
    return isSellableLevel(plan) ? plan : null
  })
  const admissionChoiceLabel = computed(() => {
    const choice = admissionChoice.value
    if (!choice) return ''
    if (choice.code) return choice.code
    return admissionPlans.value.find((plan) => plan.id === choice.plan)?.name || choice.plan || ''
  })

  function onAdmissionContinue(choice: { plan: string | null; code: string }) {
    admissionChoice.value = choice.plan
      ? { plan: choice.plan, code: '' }
      : { plan: null, code: choice.code }
  }

  async function loadAdmissionPlans(): Promise<void> {
    if (!admissionMode.value || isNativeApp()) return
    try {
      const response = await subscriptionApi.getPlans()
      if (!response.stripeConfigured) return
      sellable.value = response.plans.filter((plan) => isSellableLevel(plan.id))
    } catch {
      sellable.value = []
    }
  }

  return {
    admissionMode,
    admissionChoice,
    admissionPlans,
    showIdentity,
    initialPlan,
    admissionChoiceLabel,
    onAdmissionContinue,
    loadAdmissionPlans,
  }
}
