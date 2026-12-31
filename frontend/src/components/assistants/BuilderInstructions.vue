<template>
  <section class="surface-card rounded-xl p-5 space-y-3" data-testid="section-builder-instructions">
    <h2 class="txt-primary font-medium">{{ $t('assistants.instructions') }}</h2>
    <p class="txt-secondary text-sm">{{ $t('assistants.instructionsHint') }}</p>
    <textarea
      v-model="text"
      rows="10"
      class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
      :placeholder="$t('assistants.instructionsPlaceholder')"
      data-testid="input-assistant-instructions"
      @input="onInput"
      @change="onChange"
    />
  </section>
</template>

<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  instructionsUnsaved,
  onSaveInstructions,
  trackInstructionSave,
} from '@/composables/useAgentPublishing'
import { useNotification } from '@/composables/useNotification'
import { promptsApi } from '@/services/api/promptsApi'
import { emptyAgentDraft } from '@/services/api/agentsApi'
import { derivedTexts } from '@/utils/agentDescribe'
import { useAgentsStore } from '@/stores/agents'

const store = useAgentsStore()
const { t, tm } = useI18n()
const { error } = useNotification()
const AUTOSAVE_MS = 1000
const text = ref('')
let loadedPromptId: number | null = null
let loadedSource: string | null = null
let typing: ReturnType<typeof setTimeout> | undefined
let queue: Promise<unknown> = Promise.resolve()
let running: { text: string; done: Promise<void> } | null = null

/**
 * An empty description or greeting takes the sentence derived from the
 * instructions the user just wrote, so the same thought is never typed twice.
 * Texts the user wrote stay untouched. Opening an agent derives nothing: it
 * would save a change nobody made, and keep a new agent nobody touched.
 */
function applyDerived(): void {
  const agent = store.current
  if (!agent) {
    return
  }
  const draft = agent.draft ?? emptyAgentDraft()
  const greetingTemplate = tm('assistants.generatedGreeting')
  const derived = derivedTexts({
    instructions: text.value,
    description: agent.description ?? '',
    greeting: draft.behaviour.greeting ?? '',
    name: agent.name ?? '',
    greetingTemplate: typeof greetingTemplate === 'string' ? greetingTemplate : '',
  })
  let changed = false
  if (derived.description !== undefined) {
    agent.description = derived.description
    changed = true
  }
  if (derived.greeting !== undefined) {
    agent.draft = { ...draft, behaviour: { ...draft.behaviour, greeting: derived.greeting } }
    changed = true
  }
  if (changed) {
    store.markDirty()
  }
}

async function load(): Promise<void> {
  const promptId = store.current?.promptId
  if (!promptId) {
    return
  }
  const source = store.current?.source ?? null
  if (instructionsUnsaved.value && promptId !== loadedPromptId) saveQuietly()
  const prompt = await promptsApi.getPrompt(promptId)
  if (store.current?.promptId !== promptId) {
    return
  }
  text.value = prompt.prompt
  loadedPromptId = promptId
  loadedSource = source
  instructionsUnsaved.value = false
}

/** One after the other, so that a later text never loses against an earlier one. */
function save(): Promise<void> {
  clearTimeout(typing)
  const promptId = loadedPromptId
  const written = text.value
  if (!promptId) return Promise.resolve()
  if (running?.text === written) return running.done
  const sent = queue.then(() => promptsApi.updatePrompt(promptId, { prompt: written }))
  const done = sent.then(() => {
    if (loadedPromptId === promptId && text.value === written) instructionsUnsaved.value = false
  })
  const mine = { text: written, done }
  running = mine
  queue = done
    .catch(() => undefined)
    .then(() => {
      if (running === mine) running = null
    })
  return done
}

/** While typing: a sentence that is not finished describes no agent, so nothing is derived. */
function saveQuietly(): void {
  trackInstructionSave(save().catch(() => undefined))
}

function onInput(): void {
  instructionsUnsaved.value = true
  clearTimeout(typing)
  typing = setTimeout(saveQuietly, AUTOSAVE_MS)
}

function onChange(): void {
  const promptId = loadedPromptId
  trackInstructionSave(
    save().then(
      () => {
        // Another agent may be open by now: these instructions are not its own.
        if (store.current?.promptId === promptId) applyDerived()
      },
      () => error(t('assistants.saveFailed'))
    )
  )
}

onSaveInstructions(onChange)
onBeforeUnmount(() => {
  onSaveInstructions(null)
  if (instructionsUnsaved.value) saveQuietly()
  instructionsUnsaved.value = false
})

onMounted(() => {
  void load()
})

watch(
  () => [store.current?.promptId, store.current?.source] as const,
  ([id, source]) => {
    if (id && (id !== loadedPromptId || source !== loadedSource)) {
      void load()
    }
  }
)
</script>
