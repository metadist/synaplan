<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="modal-overlay fixed inset-0 z-50 flex items-end sm:items-center justify-center p-4 bg-black/50"
      data-testid="saved-task-steps-editor"
      @click.self="emit('close')"
    >
      <div
        class="modal-panel surface-card w-full max-w-3xl overflow-y-auto scroll-thin p-4 sm:p-6 space-y-4"
        role="dialog"
        aria-modal="true"
        :aria-label="$t('workflows.stepsTitle')"
      >
        <div class="flex items-start justify-between gap-3">
          <div>
            <h2 class="text-lg font-semibold txt-primary">{{ $t('workflows.stepsTitle') }}</h2>
            <p class="text-sm txt-secondary mt-1">{{ $t('workflows.stepsSubtitle') }}</p>
          </div>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
            @click="emit('close')"
          >
            {{ $t('workflows.close') }}
          </button>
        </div>

        <p v-if="!steps.length" class="text-sm txt-secondary">{{ $t('workflows.empty') }}</p>

        <div class="space-y-3">
          <StepRow
            v-for="(step, index) in steps"
            :key="step.id"
            :step="step"
            :index="index"
            :total="steps.length"
            :earlier-steps="steps.slice(0, index)"
            :tools="tools"
            :notion="notionStep"
            @change="onChange(index, $event)"
            @move="move(index, $event)"
            @remove="remove(index)"
          />
        </div>

        <StepPicker v-model="picked" :tools="tools" :notion="notionStep === 'ready'" />
        <div
          v-if="toolsFailed"
          class="flex flex-wrap items-center gap-3"
          role="status"
          data-testid="steps-tools-failed"
        >
          <p class="text-sm txt-secondary">{{ $t('workflows.toolsLoadFailed') }}</p>
          <button
            type="button"
            class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
            data-testid="btn-steps-tools-retry"
            @click="loadTools"
          >
            {{ $t('common.retry') }}
          </button>
        </div>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
          data-testid="btn-add-step"
          :disabled="!picked"
          @click="addPicked"
        >
          {{ $t('workflows.addStep') }}
        </button>

        <p v-if="error" class="text-sm text-red-600 dark:text-red-400">{{ error }}</p>

        <div class="flex flex-wrap gap-2">
          <button
            type="button"
            class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium"
            data-testid="btn-save-steps"
            :disabled="saving"
            @click="save"
          >
            {{ $t('workflows.saveSteps') }}
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import { savedTasksApi, type SavedTask } from '@/services/api/savedTasksApi'
import { toolsApi, type RegistryTool } from '@/services/api/toolsApi'
import StepPicker from './StepPicker.vue'
import StepRow from './StepRow.vue'
import { loadNotionStepState, type NotionStepState } from './notionStep'
import {
  NOTION_STEP_KIND,
  emptyStep,
  graphFromSteps,
  renumberSteps,
  stepsFromGraph,
  type AuthoredStep,
} from './stepTypes'

/** A Saved Task step can only run custom HTTP and MCP tools (backend `ToolCallRunner`). */
const STEP_TOOL_SOURCES = ['custom', 'mcp']

const props = defineProps<{
  open: boolean
  task: SavedTask
}>()

const emit = defineEmits<{
  close: []
  updated: [task: SavedTask]
}>()

const { t } = useI18n()
const dialog = useDialog()
const { success, error: showError } = useNotification()
const steps = ref<AuthoredStep[]>([])
const tools = ref<RegistryTool[]>([])
const toolsFailed = ref(false)
const notionStep = ref<NotionStepState>('unknown')
const picked = ref('chat')
const saving = ref(false)
const error = ref('')

let toolLoads = 0

/**
 * Only the newest load counts: one from an earlier opening may answer later.
 * 404 means tools are turned off for this account, not that they are missing.
 */
const loadTools = async () => {
  const load = ++toolLoads
  toolsFailed.value = false
  try {
    const all = await toolsApi.list()
    if (load !== toolLoads) return
    tools.value = all.filter((tool) => STEP_TOOL_SOURCES.includes(tool.source))
  } catch (err) {
    if (load !== toolLoads) return
    tools.value = []
    toolsFailed.value = !(err instanceof ApiError && err.status === 404)
  }
}

watch(
  () => [props.open, props.task.id] as const,
  ([open]) => {
    if (!open) return
    steps.value = stepsFromGraph(props.task.graph)
    error.value = ''
    // Asked again on every opening: until the answer is in, the step is not on offer.
    notionStep.value = 'unknown'
    if (picked.value === NOTION_STEP_KIND) picked.value = 'chat'
    void loadNotionStepState().then((state) => {
      notionStep.value = state
    })
    void loadTools()
  },
  { immediate: true }
)

const capabilityFromPick = (key: string): { capability: string; tool?: string } => {
  if (key.startsWith('tool:')) {
    return { capability: 'tool_call', tool: key.slice(5) }
  }
  return { capability: key }
}

const addPicked = () => {
  const chosen = capabilityFromPick(picked.value)
  const previous = steps.value[steps.value.length - 1]
  const step = emptyStep(chosen.capability, steps.value.length, {
    previousStepId: previous?.id,
    triggerType: props.task.triggerType,
  })
  if (chosen.tool) step.params.tool = chosen.tool
  steps.value = [...steps.value, step]
}

const onChange = (index: number, step: AuthoredStep) => {
  const next = [...steps.value]
  next[index] = step
  steps.value = next
}

const move = (index: number, delta: number) => {
  const target = index + delta
  if (target < 0 || target >= steps.value.length) return
  const next = [...steps.value]
  const [row] = next.splice(index, 1)
  next.splice(target, 0, row)
  steps.value = renumberSteps(next)
}

const remove = async (index: number) => {
  const ok = await dialog.confirm({
    title: t('workflows.deleteStep'),
    message: t('workflows.deleteStepConfirm', { n: index + 1 }),
    danger: true,
  })
  if (!ok) return
  steps.value = renumberSteps(steps.value.filter((_, i) => i !== index))
}

const save = async () => {
  saving.value = true
  error.value = ''
  try {
    const updated = await savedTasksApi.update(props.task.id, {
      graph: graphFromSteps(steps.value, props.task.triggerType, props.task.graph),
    })
    success(t('workflows.saved'))
    emit('updated', updated)
    emit('close')
  } catch (err) {
    const message = err instanceof Error ? err.message : t('workflows.saveFailed')
    error.value = message
    showError(t('workflows.saveFailed'))
  } finally {
    saving.value = false
  }
}
</script>
