<template>
  <div class="my-3 flex justify-center px-4">
    <p
      class="flex max-w-xl items-start gap-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2 text-sm txt-secondary"
      role="status"
      data-testid="project-full-notice"
    >
      <InformationCircleIcon class="mt-0.5 h-5 w-5 flex-shrink-0" aria-hidden="true" />
      <span class="min-w-0">{{ $t('projects.composer.projectFull') }}</span>
    </p>
  </div>
</template>

<script setup lang="ts">
import { InformationCircleIcon } from '@heroicons/vue/24/outline'

/**
 * The one line a project chat shows when a file found the project full: the
 * file stays in the chat and is not in the project. The server marks one
 * message per chat, so the line appears once, under that message.
 */
</script>
