<template>
  <ol class="flex flex-col gap-1" :aria-label="t('chat.run.plan')" data-testid="run-plan">
    <li
      v-for="(item, index) in items"
      :key="index"
      class="flex items-start gap-2 min-w-0"
      :data-state="item.state"
      data-testid="run-plan-item"
    >
      <CheckIcon
        v-if="item.state === 'done'"
        class="w-4 h-4 mt-0.5 txt-brand flex-shrink-0"
        aria-hidden="true"
      />
      <ChevronRightIcon
        v-else-if="item.state === 'in_progress'"
        class="w-4 h-4 mt-0.5 txt-primary flex-shrink-0"
        aria-hidden="true"
      />
      <span v-else class="w-4 h-4 mt-0.5 flex items-center justify-center flex-shrink-0">
        <span class="w-2 h-2 rounded-full border border-current txt-tertiary" aria-hidden="true" />
      </span>
      <span class="sr-only">{{ t(`chat.run.planState.${item.state}`) }}</span>
      <span
        class="min-w-0 break-words"
        :class="
          item.state === 'in_progress'
            ? 'txt-primary font-medium'
            : item.state === 'done'
              ? 'txt-secondary'
              : 'txt-tertiary'
        "
        >{{ item.text }}</span
      >
    </li>
  </ol>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { CheckIcon, ChevronRightIcon } from '@heroicons/vue/24/outline'
import type { RunPlanItem } from '@/services/chat/run/runCard'

/** The plan a chat run keeps: what is done, what it works on, what comes. */
defineProps<{
  items: RunPlanItem[]
}>()

const { t } = useI18n()
</script>
