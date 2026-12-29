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
      <span :class="step.declined ? 'min-w-0' : 'flex-shrink-0'">{{ verb }}</span>{{ ' ' }}
      <span v-if="subject" class="truncate txt-primary">{{ subject }}</span>{{ ' ' }}
      <span v-if="step.unknown" class="min-w-0 text-red-600 dark:text-red-400"
        >· {{ t('chat.run.unknown') }}</span
      >
      <span v-else-if="step.failed" class="flex-shrink-0 text-red-600 dark:text-red-400">{{
        t('chat.run.failed')
      }}</span>
      <span v-if="step.declined" class="flex-shrink-0">· {{ t('chat.run.declined') }}</span>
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
        <template v-if="step.declined">
          <p class="text-xs" data-testid="run-tool-declined">{{ t('chat.run.notApproved') }}</p>
          <p
            v-if="step.note"
            class="text-xs whitespace-pre-wrap break-words"
            data-testid="run-tool-note"
          >
            {{ t('chat.run.yourNote') }} <span class="txt-primary">{{ step.note }}</span>
          </p>
        </template>
        <pre
          v-else-if="result.text"
          class="code-block rounded-xl px-3 py-2 text-xs txt-primary whitespace-pre-wrap break-words max-h-60 overflow-y-auto"
          data-testid="run-tool-result"
          tabindex="0"
          >{{ result.text }}</pre>
        <p v-else class="text-xs">{{ t('chat.run.noResult') }}</p>
        <RefusalLink
          v-if="result.link"
          :link="result.link"
          class="self-start"
          data-testid="link-run-tool-result"
        />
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
import {
  toolResultText,
  toolSubject,
  toolVerbKey,
  type RunToolStep,
} from '@/services/chat/run/runSteps'
import RefusalLink from './RefusalLink.vue'
import { CHEVRON, TOGGLE } from './runStepText'

/**
 * One tool call of a chat run: what it did in words, and on opening what
 * went in and what came back. Both are shown as plain text, never rendered;
 * only the link our own refusals end with is one to click. A declined call
 * has no result: it says so, with what the person wrote about it.
 */
const props = defineProps<{
  step: RunToolStep
}>()

const { t } = useI18n()
const open = ref(false)

const result = computed(() => toolResultText(props.step))
const verb = computed(() => t(`chat.run.${toolVerbKey(props.step)}`))
/** What the call was about: a query, a page, a made file; any other tool shows which tool it was. */
const subject = computed(() =>
  toolSubject(props.step, (key, parts) => t(`chat.run.table.${key}`, parts))
)
</script>
