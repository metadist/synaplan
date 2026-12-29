<template>
  <div class="flex flex-col gap-1 min-w-0" data-testid="run-step-group">
    <button
      type="button"
      class="group inline-flex items-center gap-1.5 self-start max-w-full rounded-lg px-1.5 py-0.5 -mx-1.5 text-left"
      :class="TOGGLE"
      :aria-expanded="open"
      data-testid="btn-run-group"
      @click="open = !open"
    >
      <span v-if="verb" class="flex-shrink-0">{{ t(`chat.run.${verb}`) }}</span>{{ ' ' }}
      <span v-if="summary" class="truncate txt-primary">{{ summary }}</span>{{ ' ' }}
      <span v-if="failed > 0" class="flex-shrink-0 text-red-600 dark:text-red-400"
        >{{ summary ? '· ' : '' }}{{ t('chat.run.count.failed', failed) }}</span
      >{{ ' ' }}
      <span v-if="unknown > 0" class="flex-shrink-0 text-red-600 dark:text-red-400"
        >{{ summary || failed > 0 ? '· ' : '' }}{{ t('chat.run.count.unknown', unknown) }}</span
      >{{ ' ' }}
      <span v-if="declined > 0" class="min-w-0"
        >{{ summary || failed > 0 || unknown > 0 ? '· ' : ''
        }}{{ t('chat.run.count.declined', declined) }}</span
      >
      <ChevronDownIcon
        class="w-3.5 h-3.5 flex-shrink-0 transition-all"
        :class="[CHEVRON, { 'rotate-180': open }]"
        aria-hidden="true"
      />
    </button>
    <ol v-if="open" class="flex flex-col gap-1 pl-3 min-w-0 processing-enter">
      <li v-for="tool in tools" :key="tool.seq" class="min-w-0">
        <RunToolRow :step="tool" />
      </li>
    </ol>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'
import { groupVerbKey, toolCounts, type RunToolStep } from '@/services/chat/run/runSteps'
import RunToolRow from './RunToolRow.vue'
import { CHEVRON, TOGGLE } from './runStepText'

/** Tool calls the run made one after the other, folded into one line: "Explored 2 searches, 1 page", "Worked on 1 search, 2 new files". */
const props = defineProps<{
  tools: RunToolStep[]
}>()

const { t } = useI18n()
const open = ref(false)

const verb = computed(() => groupVerbKey(props.tools))
const summary = computed(() =>
  toolCounts(props.tools)
    .map(({ kind, count }) => t(`chat.run.count.${kind}`, count))
    .join(', ')
)
const failed = computed(() => props.tools.filter((tool) => tool.failed && !tool.unknown).length)
const unknown = computed(() => props.tools.filter((tool) => tool.unknown).length)
const declined = computed(() => props.tools.filter((tool) => tool.declined).length)
</script>
