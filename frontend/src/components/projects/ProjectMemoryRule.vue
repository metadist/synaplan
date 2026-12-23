<template>
  <p
    class="flex items-start gap-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2.5 text-sm txt-primary"
    data-testid="text-project-memory-rule"
  >
    <LockClosedIcon class="mt-0.5 h-4 w-4 flex-shrink-0 txt-secondary" aria-hidden="true" />
    {{ $t('projects.ai.memoryRule') }}
  </p>
</template>

<script setup lang="ts">
import { LockClosedIcon } from '@heroicons/vue/24/outline'

/** What a project's chats draw on: the project, never the person's own memories. */
</script>
