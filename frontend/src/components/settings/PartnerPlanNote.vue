<template>
  <section
    v-if="manager"
    class="surface-card rounded-lg p-6"
    data-testid="section-partner-plan"
    aria-labelledby="partner-plan-title"
  >
    <h2 id="partner-plan-title" class="type-section txt-primary mb-2 flex items-center gap-2">
      <BuildingOffice2Icon class="w-5 h-5" aria-hidden="true" />
      {{ $t('profile.partnerPlan.title', { partner: manager.name }) }}
    </h2>
    <p class="txt-secondary text-sm">
      {{ $t('profile.partnerPlan.body', { partner: manager.name }) }}
    </p>
    <p v-if="manager.ownPlan" class="txt-secondary text-sm mt-2" data-testid="text-own-plan">
      {{ $t('profile.partnerPlan.ownPlan') }}
      <router-link to="/subscription" class="underline" data-testid="link-own-plan">
        {{ $t('profile.partnerPlan.ownPlanLink') }}
      </router-link>
    </p>
    <a
      v-if="manager.accountUrl"
      class="btn-secondary mt-4 inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
      :href="manager.accountUrl"
      target="_blank"
      rel="noopener noreferrer"
      data-testid="link-partner-account"
    >
      {{ $t('profile.partnerPlan.link', { partner: manager.name }) }}
      <ArrowTopRightOnSquareIcon class="w-4 h-4" aria-hidden="true" />
    </a>
  </section>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { ArrowTopRightOnSquareIcon, BuildingOffice2Icon } from '@heroicons/vue/24/outline'
import { planManager } from '@/composables/usePartnerPlan'

/** Says who sets the plan, for an account whose partner pays. */
const manager = computed(() => planManager())
</script>
