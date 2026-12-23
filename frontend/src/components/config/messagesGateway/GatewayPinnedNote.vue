<script setup lang="ts">
/**
 * Says that the deployment's environment decides a setting, and which
 * variable does. The control next to it is locked.
 */
import { Icon } from '@iconify/vue'

defineProps<{
  setting: string
  variable: string
}>()
</script>

<template>
  <p
    class="text-xs mt-1.5 flex items-start gap-1.5 text-[var(--status-warning-text)]"
    :data-testid="`note-gateway-pinned-${setting}`"
  >
    <Icon icon="heroicons:lock-closed" class="w-4 h-4 flex-shrink-0" />
    <span>{{ $t('messagesGateway.settings.pinned', { variable }) }}</span>
  </p>
</template>
