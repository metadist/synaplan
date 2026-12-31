<template>
  <p
    class="mt-0.5 flex flex-wrap items-center gap-x-3 text-xs txt-secondary"
    data-testid="text-project-only-you"
  >
    <span class="inline-flex items-center gap-1.5">
      <EyeSlashIcon class="h-3.5 w-3.5 flex-shrink-0" aria-hidden="true" />
      {{ $t('projects.privacy.onlyYou') }}
    </span>
    <button
      type="button"
      class="-mx-1 -my-1 rounded px-1 py-1 text-left font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50"
      :disabled="busy"
      :aria-label="$t('projects.privacy.showOf', { name })"
      data-testid="btn-project-show-to-all"
      @click="emit('show')"
    >
      {{ $t('projects.privacy.show') }}
    </button>
  </p>
</template>

<script setup lang="ts">
import { EyeSlashIcon } from '@heroicons/vue/24/outline'

/** Says under a file or an item of a shared project that the others do not see it, and shows it to them. */
defineProps<{
  /** What the button is about, for a screen reader. */
  name: string
  busy?: boolean
}>()
const emit = defineEmits<{ show: [] }>()
</script>
