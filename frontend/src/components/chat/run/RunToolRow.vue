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
          v-if="result.text"
          class="code-block rounded-xl px-3 py-2 text-xs txt-primary whitespace-pre-wrap break-words max-h-60 overflow-y-auto"
          data-testid="run-tool-result"
          tabindex="0"
          >{{ result.text }}</pre>
        <p v-else class="text-xs">{{ t('chat.run.noResult') }}</p>
        <RouterLink
          v-if="result.link"
          :to="result.link.to"
          class="self-start rounded text-xs font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
          data-testid="link-run-tool-result"
        >
          {{ result.link.label }}
        </RouterLink>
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
import { RouterLink } from 'vue-router'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'
import {
  toolResultText,
  toolSubject,
  toolVerbKey,
  type RunToolStep,
} from '@/services/chat/run/runSteps'
import { CHEVRON, TOGGLE } from './runStepText'

/**
 * One tool call of a chat run: what it did in words, and on opening what
 * went in and what came back. Both are shown as plain text, never rendered;
 * only the link our own refusals end with is one to click.
 */
const props = defineProps<{
  step: RunToolStep
}>()

const { t } = useI18n()
const open = ref(false)

const result = computed(() => toolResultText(props.step))
const verb = computed(() => t(`chat.run.did.${toolVerbKey(props.step.tool)}`))
/** What the call was about: a query, a page, a made file; any other tool shows which tool it was. */
const subject = computed(() =>
  toolSubject(props.step, (key, parts) => t(`chat.run.table.${key}`, parts))
)
</script>
