<template>
  <div
    class="mt-1.5 border-t border-light-border/20 pt-1.5 dark:border-dark-border/20"
    data-testid="section-model-locked"
  >
    <div class="flex items-center justify-between gap-2 px-2.5 pb-1">
      <p class="text-xs font-medium txt-secondary">
        {{ $t('chatInput.modelDropdown.lockedHeading') }}
      </p>
      <router-link
        v-if="anyToBuy"
        :to="PLANS_PAGE"
        class="rounded text-xs font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
        data-testid="link-model-locked-plans"
        @click="emit('navigate')"
      >
        {{ $t('chatInput.modelDropdown.seePlans') }}
      </router-link>
    </div>

    <component
      :is="toBuy(model) ? RouterLink : 'div'"
      v-for="model in models"
      :key="model.id"
      v-bind="rowAttrs(model)"
      :class="['dropdown-item locked-option', !toBuy(model) && 'cursor-default']"
      :data-testid="`locked-model-${model.id}`"
    >
      <ServiceIcon :service="model.service" :size="18" class="flex-shrink-0" />
      <span class="min-w-0 flex-1">
        <span class="locked-option__name block truncate font-medium txt-secondary">{{
          model.name
        }}</span>
        <span class="locked-option__meta block truncate txt-secondary">{{
          withReleaseMonth(model.service, model.released, locale)
        }}</span>
      </span>
      <span class="status-pill status-pill--neutral shrink-0" data-testid="locked-model-plan">
        <LockClosedIcon class="h-3 w-3" aria-hidden="true" />
        {{ model.availableOn }}
      </span>
    </component>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { withReleaseMonth } from '@/utils/modelRelease'
import { LockClosedIcon } from '@heroicons/vue/24/outline'
import ServiceIcon from '@/components/icons/ServiceIcon.vue'
import { isPurchaseAllowed } from '@/services/api/nativeServer'
import type { LockedChatModel } from '@/services/api/configApi'
import { useConfigStore } from '@/stores/config'

/**
 * The chat models a higher plan would open, below the models the account can
 * pick: each with the plan that would open it. They are not options of the
 * listbox. A row whose plan the plans page of this client sells to the account
 * opens that page, and so does the heading link while one row does; the other
 * rows only inform.
 */
const props = defineProps<{
  models: LockedChatModel[]
}>()

const emit = defineEmits<{
  navigate: []
}>()

const PLANS_PAGE = '/subscription'

const { t, locale } = useI18n()
const config = useConfigStore()

// The rule of the limit dialog: no plans page on a custom server in the
// native app, and none where billing is off.
const canUpgrade = computed(() => isPurchaseAllowed() && config.billing.enabled)

// A row links only when the plans page of this client sells the plan it names
// to this account: the app lists the store's plans, the web Stripe's.
const toBuy = (model: LockedChatModel): boolean => canUpgrade.value && model.purchasable
const anyToBuy = computed(() => props.models.some(toBuy))

const rowAttrs = (model: LockedChatModel): Record<string, unknown> => {
  const names = { model: model.name, plan: model.availableOn }
  if (!toBuy(model)) {
    return { title: t('chatInput.modelDropdown.lockedInfo', names) }
  }
  return {
    to: PLANS_PAGE,
    'aria-label': t('chatInput.modelDropdown.lockedOption', names),
    onClick: () => emit('navigate'),
  }
}
</script>

<style scoped>
/* The compact two-line row of the model picker (ModelDropdown.vue). */
.locked-option {
  gap: 0.625rem;
  padding: 0.3125rem 0.625rem;
  border-radius: 0.625rem;
}
.locked-option + .locked-option {
  margin-top: 1px;
}
.locked-option__name {
  font-size: 0.8125rem;
  line-height: 1.125rem;
}
.locked-option__meta {
  font-size: 0.6875rem;
  line-height: 0.875rem;
}
</style>
