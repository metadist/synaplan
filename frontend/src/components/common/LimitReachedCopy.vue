<script setup lang="ts">
/**
 * The title and the sentence of the limit dialog.
 *
 * Which pair is shown depends on what ran out. A euro budget is named as a
 * budget, with its amount: the server sends that case with the offer to add
 * to it (`topupAvailable`), and it sends it under the action "messages",
 * which is not what was counted. Any other limit names its action and its
 * count. Without billing there is nothing to upgrade to: the person who
 * runs the server decides, and a plan with 0 of an action never had any to
 * use up.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useConfigStore } from '@/stores/config'
import { formatPlanPrice } from '@/utils/formatPrice'

const props = defineProps<{
  limitType: 'lifetime' | 'hourly' | 'monthly'
  actionType: string
  currentLimit: number
  /** The limit with its thousands separators, or ∞, as the dialog shows it elsewhere. */
  limitText: string
  topupAvailable: boolean
}>()

const { t } = useI18n()
const config = useConfigStore()

const copyKey = computed(() => {
  if (config.billing.enabled && props.topupAvailable) return 'limitReached.budget'
  if (config.billing.enabled || props.limitType === 'hourly') {
    return `limitReached.${props.limitType}`
  }
  return props.currentLimit === 0
    ? 'limitReached.selfHosted.none'
    : 'limitReached.selfHosted.usedUp'
})

const actionLabel = computed(() =>
  t(`config.usage.actions.${props.actionType.toLowerCase()}`, props.actionType)
)
</script>

<template>
  <h2 class="text-2xl font-bold txt-primary text-center mb-2">{{ $t(`${copyKey}.title`) }}</h2>
  <p class="text-sm txt-secondary text-center mb-6">
    {{
      $t(`${copyKey}.description`, {
        action: actionLabel,
        limit: limitText,
        budget: formatPlanPrice(currentLimit, 'EUR'),
      })
    }}
  </p>
</template>
