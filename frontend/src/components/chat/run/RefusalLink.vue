<template>
  <RouterLink
    :to="link.to"
    class="rounded text-xs font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
  >
    {{ link.label }}
  </RouterLink>
</template>

<script setup lang="ts">
import { RouterLink } from 'vue-router'
import type { RefusalLinkTarget } from '@/services/chat/run/runSteps'

/** The link one of our own refusals ends with: to the page where it can be changed. */
defineProps<{
  link: RefusalLinkTarget
}>()
</script>
