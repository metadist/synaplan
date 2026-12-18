<template>
  <select
    v-model="origin"
    :aria-label="$t('admin.users.origin.filterLabel')"
    class="min-w-full sm:min-w-0 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
    data-testid="select-user-origin"
  >
    <option value="">{{ $t('admin.users.origin.filterAll') }}</option>
    <option v-for="kind in ACCOUNT_ORIGINS" :key="kind" :value="kind">
      {{ $t(`admin.users.origin.kind.${kind}`) }}
    </option>
  </select>
</template>

<script setup lang="ts">
import { ACCOUNT_ORIGINS, type AccountOrigin } from '@/utils/accountOrigins'

/** The origin the list keeps to; empty for every account. */
const origin = defineModel<AccountOrigin | ''>({ required: true })
</script>
