<template>
  <div
    class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]"
    data-testid="section-assistant-builder"
  >
    <div class="space-y-4 min-w-0">
      <DescribedNotice />
      <BuilderActivate />
      <div
        v-if="otherFieldErrors.length > 0"
        class="rounded-lg border border-red-600/30 dark:border-red-400/30 px-3 py-2 space-y-1"
        data-testid="notice-save-errors"
      >
        <p class="txt-primary text-sm font-medium">{{ $t('assistants.couldNotSaveField') }}</p>
        <p
          v-for="entry in otherFieldErrors"
          :key="entry.path"
          class="text-sm text-red-600 dark:text-red-400"
        >
          {{ entry.message }}
        </p>
      </div>
      <TemplateChecklist />
      <BuilderBasics />
      <BuilderInstructions />
      <BuilderTriggers />
      <details
        class="space-y-4"
        :open="moreOpen"
        data-testid="details-builder-more"
        @toggle="moreOpen = ($event.target as HTMLDetailsElement).open"
      >
        <summary class="surface-card rounded-xl p-5 cursor-pointer">
          <span class="txt-primary font-medium">{{ $t('assistants.moreSettings') }}</span>
          <span class="block txt-secondary text-sm">{{ $t('assistants.moreSettingsHint') }}</span>
        </summary>
        <BuilderKnowledge />
        <BuilderToolsSkills />
        <BuilderModels />
        <AssistantPublishSection @delete="emit('delete')" />
      </details>
    </div>
    <AssistantTestPanel />
  </div>
</template>

<script setup lang="ts">
import { computed, watch } from 'vue'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import { useAgentsStore } from '@/stores/agents'
import BuilderActivate from './BuilderActivate.vue'
import DescribedNotice from './DescribedNotice.vue'
import TemplateChecklist from './TemplateChecklist.vue'
import BuilderBasics from './BuilderBasics.vue'
import BuilderInstructions from './BuilderInstructions.vue'
import BuilderModels from './BuilderModels.vue'
import BuilderKnowledge from './BuilderKnowledge.vue'
import BuilderToolsSkills from './BuilderToolsSkills.vue'
import BuilderTriggers from './BuilderTriggers.vue'
import AssistantTestPanel from './AssistantTestPanel.vue'
import AssistantPublishSection from './AssistantPublishSection.vue'

const emit = defineEmits<{
  delete: []
}>()

const INLINE_ERROR_PATHS = new Set(['name', 'description', 'behaviour.greeting'])

const store = useAgentsStore()
const { moreOpen } = useAgentBuilder()

const otherFieldErrors = computed(() =>
  Object.entries(store.fieldErrors)
    .filter(([path]) => !INLINE_ERROR_PATHS.has(path))
    .map(([path, message]) => ({ path, message }))
)

// A message about a folded setting leads nowhere while the setting is not there.
watch(
  otherFieldErrors,
  (errors) => {
    if (errors.some(({ path }) => !path.startsWith('triggers'))) moreOpen.value = true
  },
  { immediate: true }
)
</script>
