<template>
  <li
    class="rounded-lg border border-light-border/30 dark:border-dark-border/20 p-3 space-y-1"
    :data-testid="`row-${kind}-${trigger.id}`"
  >
    <slot v-if="editing" />
    <template v-else>
      <p class="txt-primary text-sm">{{ sentence }}</p>
      <p
        v-if="filter"
        class="txt-secondary text-sm break-words"
        :data-testid="`text-trigger-filter-${trigger.id}`"
      >
        {{ filter }}
      </p>
      <p v-if="detail" class="txt-secondary text-sm line-clamp-2">{{ detail }}</p>
      <p v-if="next" class="txt-secondary text-sm" :data-testid="`text-row-next-run-${trigger.id}`">
        {{ next }}
      </p>
      <div class="flex flex-wrap items-center gap-2">
        <label class="inline-flex items-center gap-2 text-sm txt-primary">
          <input
            type="checkbox"
            :checked="trigger.enabled !== false"
            @change="emit('toggle', ($event.target as HTMLInputElement).checked)"
          />
          {{ $t('assistants.triggers.on') }}
        </label>
        <span
          v-if="taskLine"
          class="txt-secondary text-sm"
          :data-testid="`text-task-status-${trigger.id}`"
        >
          {{ taskLine }}
        </span>
        <p
          v-if="stillOn"
          class="w-full txt-primary text-sm"
          :data-testid="`hint-off-after-publish-${trigger.id}`"
        >
          {{ $t('assistants.triggers.offAfterPublish') }}
        </p>
        <button
          v-if="editable"
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          :data-testid="`btn-edit-trigger-${trigger.id}`"
          @click="emit('edit')"
        >
          {{ $t('common.edit') }}
        </button>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          :data-testid="`btn-remove-trigger-${trigger.id}`"
          @click="emit('remove')"
        >
          {{ $t('assistants.triggers.remove') }}
        </button>
      </div>
    </template>
  </li>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { TASK_STATUS_KEYS, type TriggerTaskStatus } from '@/composables/useAgentTriggerState'

/** One schedule or event of the open agent: what it says, whether it is on, and its form while it is changed. */
const props = defineProps<{
  kind: 'event' | 'schedule'
  trigger: { id?: string; enabled?: boolean }
  sentence: string
  /** Which of them, when not every one counts. */
  filter?: string
  detail?: string
  /** When it runs next. */
  next?: string
  /** How the saved task behind it is right now; null when no task carries it out. */
  status: TriggerTaskStatus | null
  /** Whether the published version has it on. */
  live: boolean
  editable: boolean
  editing: boolean
}>()

const emit = defineEmits<{
  toggle: [enabled: boolean]
  edit: []
  remove: []
}>()

const { t } = useI18n()
const taskLine = computed(() => (props.status ? t(TASK_STATUS_KEYS[props.status]) : ''))

/**
 * Switched off here, while its task is on: the agent's page changes the task
 * only with a publish. Where the published version has it off already, its
 * owner turned the task on elsewhere, and a publish may have nothing to change.
 */
const stillOn = computed(
  () => props.trigger.enabled === false && props.status === 'on' && props.live
)
</script>
