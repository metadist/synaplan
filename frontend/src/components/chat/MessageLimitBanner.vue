<template>
  <div class="mt-2 surface-card border border-[var(--status-warning)] rounded-xl p-4 fade-in">
    <div class="flex items-start gap-3">
      <div
        class="w-10 h-10 rounded-full bg-[var(--status-warning-muted)] flex items-center justify-center flex-shrink-0"
      >
        <Icon icon="mdi:clock-alert-outline" class="w-5 h-5 text-[var(--status-warning-text)]" />
      </div>
      <div class="flex-1 min-w-0">
        <div class="font-semibold txt-primary text-sm mb-1">
          {{ $t('limitReached.messageBlocked') }}
        </div>
        <div class="text-xs txt-secondary mb-3">
          {{ $t('limitReached.messageBlockedDesc', { action }) }}
        </div>
        <div class="flex flex-wrap gap-2">
          <button
            v-if="canUpgrade"
            type="button"
            class="btn-primary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
            @click="$router.push('/subscription')"
          >
            <Icon icon="mdi:crown" class="w-4 h-4" />
            {{ $t('limitReached.upgradeNow') }}
          </button>
          <button
            v-if="canRetry"
            type="button"
            class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
            @click="emit('retry')"
          >
            <Icon icon="mdi:refresh" class="w-4 h-4" />
            {{ $t('limitReached.retryLater') }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { Icon } from '@iconify/vue'

/** Under a question a limit kept from being answered: why, and what the person can do. */
defineProps<{ action: string; canUpgrade: boolean; canRetry: boolean }>()
const emit = defineEmits<{ retry: [] }>()
</script>
