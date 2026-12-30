<template>
  <span
    v-if="!target.person"
    class="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg surface-chip"
    aria-hidden="true"
  >
    <SparklesIcon class="h-4 w-4 txt-brand" />
  </span>
  <span v-else class="flex h-8 w-8 flex-shrink-0 items-center justify-center">
    <UserAvatar :person="target.person" size="sm" />
  </span>
  <span class="min-w-0 flex-1">
    <span
      class="block truncate text-sm font-medium"
      :class="selected ? 'text-[var(--brand)]' : 'txt-primary'"
      >@{{ target.handle }}</span
    >
    <span class="block text-xs txt-secondary">
      {{ $t(target.person ? 'chat.together.mentionPerson' : 'chat.together.mentionAi') }}
    </span>
  </span>
</template>

<script setup lang="ts">
import { SparklesIcon } from '@heroicons/vue/24/outline'
import UserAvatar from '@/components/common/UserAvatar.vue'
import type { MentionTarget } from '@/composables/useMentionTargets'

/** A person, or the AI, in the list an "@" opens. */
defineProps<{ target: MentionTarget; selected: boolean }>()
</script>
