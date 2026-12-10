<template>
  <RunToolRow v-if="step.kind === 'tool'" :step="step" />

  <p
    v-else-if="step.kind === 'said'"
    class="txt-primary whitespace-pre-wrap break-words py-0.5"
    data-testid="run-step-said"
  >
    {{ step.text }}
  </p>

  <p
    v-else-if="step.kind === 'summarized'"
    class="flex items-center gap-2 text-xs py-0.5"
    data-testid="run-step-summarized"
  >
    <span class="h-px flex-1 bg-current opacity-30" aria-hidden="true" />
    {{ t('chat.run.summarized') }}
    <span class="h-px flex-1 bg-current opacity-30" aria-hidden="true" />
  </p>

  <ul
    v-else-if="step.kind === 'asked'"
    class="flex flex-col gap-0.5 py-0.5 min-w-0"
    data-testid="run-step-asked"
  >
    <li v-for="(pair, at) in step.answers" :key="at" class="break-words">
      {{ pair.question }}
      <span class="txt-primary">{{
        pair.answer ??
        t(step.byMessage ? 'chat.run.question.byMessage' : 'chat.run.question.leftToAi')
      }}</span>
    </li>
  </ul>

  <div v-else class="flex flex-col gap-1 min-w-0" :data-testid="`run-step-${step.kind}`">
    <component
      :is="foldable ? 'button' : 'div'"
      :type="foldable ? 'button' : undefined"
      class="group inline-flex items-center gap-1.5 self-start max-w-full rounded-lg px-1.5 py-0.5 -mx-1.5 text-left"
      :class="foldable ? TOGGLE : ''"
      :aria-expanded="foldable ? open : undefined"
      @click="foldable && (open = !open)"
    >
      <span class="truncate">{{ label }}</span>
      <ChevronDownIcon
        v-if="foldable"
        class="w-3.5 h-3.5 flex-shrink-0 transition-all"
        :class="[CHEVRON, { 'rotate-180': open }]"
        aria-hidden="true"
      />
    </component>
    <template v-if="open">
      <RunPlan v-if="step.kind === 'plan'" :items="step.items" class="pl-3 processing-enter" />
      <p
        v-else
        class="pl-3 border-l border-light-border/30 dark:border-dark-border/20 text-[13px] leading-relaxed whitespace-pre-wrap break-words processing-enter"
        data-testid="run-step-thought-text"
      >
        {{ step.kind === 'thought' ? step.text : '' }}
      </p>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ChevronDownIcon } from '@heroicons/vue/24/outline'
import type { RunStep } from '@/services/chat/run/runSteps'
import RunPlan from './RunPlan.vue'
import RunToolRow from './RunToolRow.vue'
import { CHEVRON, TOGGLE, useTook } from './runStepText'

/** One step of a chat run: a thought, a sentence the run wrote, a tool call, its plan. */
const props = defineProps<{
  step: RunStep
}>()

const { t } = useI18n()
const took = useTook()
const open = ref(false)

const foldable = computed(
  () => props.step.kind === 'plan' || (props.step.kind === 'thought' && props.step.text !== '')
)

const label = computed(() => {
  if (props.step.kind === 'plan') return t('chat.run.plan')
  if (props.step.kind === 'thought') return t('chat.run.thought', { duration: took(props.step.ms) })
  return ''
})
</script>
