<template>
  <span
    class="inline-flex shrink-0 select-none items-center justify-center rounded-full font-semibold"
    :class="SIZES[size]"
    :style="
      person
        ? {
            background: `var(--person-${person.colorIndex + 1}-fill)`,
            color: `var(--person-${person.colorIndex + 1}-ink)`,
          }
        : { background: 'var(--status-neutral-muted)', color: 'var(--status-neutral-text)' }
    "
    aria-hidden="true"
    data-testid="user-avatar"
  >
    <template v-if="person">{{ person.initials }}</template>
    <UserIcon v-else class="h-1/2 w-1/2" />
  </span>
</template>

<script setup lang="ts">
import { UserIcon } from '@heroicons/vue/24/outline'

/**
 * A person as a coloured circle with their initials. The server picks the
 * colour from the account, so a person looks the same for everybody. The name
 * always stands next to it: colour and initials alone tell nobody apart.
 */
withDefaults(
  defineProps<{
    /** Null for an account that is gone. */
    person: { initials: string; colorIndex: number } | null
    size?: 'sm' | 'md'
  }>(),
  { size: 'md' }
)

const SIZES = { sm: 'h-6 w-6 text-xs', md: 'h-10 w-10 text-sm' } as const
</script>
