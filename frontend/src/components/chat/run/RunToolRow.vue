<template>
  <div class="flex flex-col gap-1 min-w-0" data-testid="run-step-tool" :data-tool="step.tool">
    <button
      type="button"
      class="group inline-flex items-center gap-1.5 self-start max-w-full rounded-lg px-1.5 py-0.5 -mx-1.5 text-left"
      :class="TOGGLE"
      :aria-expanded="open"
      data-testid="btn-run-tool"
      @click="open = !open"
    >
      <span class="flex-shrink-0">{{ verb }}</span>{{ ' ' }}
      <span v-if="subject" class="truncate txt-primary">{{ subject }}</span>{{ ' ' }}
      <span v-if="step.failed" class="flex-shrink-0 text-red-600 dark:text-red-400">{{
        t('chat.run.failed')
      }}</span>
      <ChevronDownIcon
        class="w-3.5 h-3.5 flex-shrink-0 transition-all"
        :class="[CHEVRON, { 'rotate-180': open }]"
        aria-hidden="true"
      />
    </button>
    <div
      v-if="open"
      class="flex flex-col gap-2 pl-3 border-l border-light-border/30 dark:border-dark-border/20 min-w-0 processing-enter"
      data-testid="run-tool-detail"
    >
      <section v-if="step.args" class="flex flex-col gap-1 min-w-0">
        <h4 class="text-xs font-medium">{{ t('chat.run.input') }}</h4>
        <pre
          class="code-block rounded-xl px-3 py-2 text-xs txt-primary whitespace-pre-wrap break-words max-h-60 overflow-y-auto"
          data-testid="run-tool-input"
          tabindex="0"
          >{{ step.args }}</pre>
      </section>
      <section class="flex flex-col gap-1 min-w-0">
        <h4 class="text-xs font-medium">{{ t('chat.run.result') }}</h4>
        <pre
          v-if="step.result"
          class="code-block rounded-xl px-3 py-2 text-xs txt-primary whitespace-pre-wrap break-words max-h-60 overflow-y-auto"
          data-testid="run-tool-result"
          tabindex="0"
          >{{ step.result }}</pre>
        <p v-else class="text-xs">{{ t('chat.run.noResult') }}</p>
        <p v-if="step.truncated" class="text-xs" data-testid="run-tool-truncated">
          {{ t('chat.run.truncated') }}
        </p>
      </section>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'
import { toolSubject, toolVerbKey, type RunToolStep } from '@/services/chat/run/runSteps'
import { CHEVRON, TOGGLE } from './runStepText'

/**
 * One tool call of a chat run: what it did in words, and on opening what
 * went in and what came back. Both are shown as plain text, never rendered.
 */
const props = defineProps<{
  step: RunToolStep
}>()

const { t } = useI18n()
const open = ref(false)

const named = computed(() => toolVerbKey(props.step.tool) !== 'tool')
const verb = computed(() => t(`chat.run.did.${toolVerbKey(props.step.tool)}`))
/** A named tool shows what it was about; any other shows which tool it was. */
const subject = computed(() =>
  named.value
    ? toolSubject(props.step, (key, parts) => t(`chat.run.table.${key}`, parts))
    : (props.step.title ?? props.step.tool)
)
</script>
