<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { NoSymbolIcon } from '@heroicons/vue/24/outline'

/**
 * Says why sharing is refused: an operator removed this chat or file from
 * sharing after a content report, and it cannot be shared again.
 */
defineProps<{ kind: 'chat' | 'file' }>()

const { t } = useI18n()
</script>

<template>
  <div
    class="rounded-xl p-3.5 flex items-start gap-3 bg-[var(--status-error-muted)]"
    role="alert"
    data-testid="notice-content-blocked"
  >
    <NoSymbolIcon
      class="w-5 h-5 shrink-0 mt-0.5 text-[var(--status-error-text)]"
      aria-hidden="true"
    />
    <div class="text-sm text-[var(--status-error-text)] space-y-1">
      <p class="font-medium">{{ t('moderation.blocked.title') }}</p>
      <p>{{ t(`moderation.blocked.${kind}`) }}</p>
    </div>
  </div>
</template>
