<template>
  <div
    v-if="writers.length > 0"
    class="mx-auto flex w-full max-w-[70rem] items-center gap-2 px-4 pb-2 text-xs txt-secondary"
    data-testid="together-line"
  >
    <span v-if="writers.length > 1" class="flex shrink-0 -space-x-1">
      <UserAvatar
        v-for="one in writers.slice(0, SHOWN)"
        :key="one.userId"
        :person="one"
        size="sm"
      />
    </span>
    <p class="min-w-0">
      <span v-if="writers.length > 1" class="sr-only sm:not-sr-only sm:mr-1 txt-primary">
        {{ $t('chat.together.writers', { names }) }}
      </span>
      <span v-if="shared.others.length > 0" class="mr-1 txt-primary" data-testid="together-ask-ai">
        {{ $t('chat.together.askAi', { handle: aiHandle }) }}
      </span>
      <span>{{ $t('chat.together.notUsed') }}</span>
    </p>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import UserAvatar from '@/components/common/UserAvatar.vue'
import { useMentionTargets } from '@/composables/useMentionTargets'
import { useSharedChatStore } from '@/stores/sharedChat'

/** Above the composer of a chat several people write in: who they are, how to ask the AI, and what is not used here. */
const SHOWN = 4

const { t } = useI18n()
const shared = useSharedChatStore()
const { aiHandle } = useMentionTargets()

const writers = computed(() =>
  shared.active ? shared.members.filter((one) => one.role !== 'former') : []
)
const names = computed(() => {
  const all = writers.value.map((one) => one.name)
  const more = all.length - SHOWN
  return more > 0
    ? t('chat.together.andMore', { names: all.slice(0, SHOWN).join(', '), count: more })
    : all.join(', ')
})
</script>
