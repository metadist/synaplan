<template>
  <div v-if="signIn" class="min-w-0" data-testid="sales-partner-sign-in">
    <span
      class="status-pill"
      :class="signIn.enabled ? 'status-pill--success' : 'status-pill--neutral'"
      :data-enabled="signIn.enabled ? 'true' : 'false'"
    >
      {{
        signIn.enabled ? $t('salesPartners.admin.signIn.on') : $t('salesPartners.admin.signIn.off')
      }}
    </span>
    <span class="block text-xs txt-secondary mt-1">
      {{
        signIn.listed
          ? $t('salesPartners.admin.signIn.listed')
          : $t('salesPartners.admin.signIn.unlisted')
      }}
    </span>
    <span v-if="signIn.managerRole" class="block text-xs txt-secondary break-all">
      {{ $t('salesPartners.admin.signIn.managerRole', { role: signIn.managerRole }) }}
    </span>
  </div>
  <span v-else class="txt-secondary text-sm" data-testid="sales-partner-sign-in-none">
    {{ $t('salesPartners.admin.signIn.none') }}
  </span>
</template>

<script setup lang="ts">
import type { SalesPartner } from '@/services/api/salesPartnersApi'

/**
 * A partner's own sign-in: none, or on / off, whether the sign-in page lists
 * it, and the directory role that makes an account a manager when one is named.
 */
defineProps<{ signIn: SalesPartner['signIn'] }>()
</script>
