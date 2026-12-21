<template>
  <a
    v-if="manager?.accountUrl"
    class="v2-drawer-account txt-primary"
    :href="manager.accountUrl"
    target="_blank"
    rel="noopener noreferrer"
    data-testid="btn-mobile-more-partner-account"
  >
    <ArrowUturnLeftIcon class="w-5 h-5" />
    <span class="truncate">{{ $t('nav.partnerAccount', { partner: manager.name }) }}</span>
  </a>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { ArrowUturnLeftIcon } from '@heroicons/vue/24/outline'
import { planManager } from '@/composables/usePartnerPlan'

/** The way back to the partner that pays for this account, in the phone drawer. */
const manager = computed(() => planManager())
</script>
