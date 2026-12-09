<script setup lang="ts">
import { computed } from 'vue'
import type { LivePhase } from '@/services/liveVoice/machine'
import type { LiveTerminalAction } from '@/services/liveVoice/terminal'

/**
 * What a live conversation has to say in words: the budget warning while it
 * runs, and why it ended. Mute and End are the composer's own buttons.
 */
const props = defineProps<{
  phase: LivePhase
  warnBanner: string
  terminalMessage: string
  terminalActionLabel: string
  terminalAction: LiveTerminalAction
  closeLabel: string
}>()

const emit = defineEmits<{
  dismiss: []
  action: []
}>()

const ended = computed(() => props.phase === 'ended')

function onKeydown(event: KeyboardEvent) {
  if (event.key !== 'Escape' || !ended.value) return
  event.preventDefault()
  emit('dismiss')
}
</script>

<template>
  <section
    class="surface-card rounded-xl border border-light-border/30 p-3 md:p-4 dark:border-dark-border/20"
    role="region"
    data-testid="panel-live-voice"
    @keydown="onKeydown"
  >
    <p v-if="!ended" class="text-sm txt-primary" role="status" data-testid="live-voice-budget-warn">
      {{ warnBanner }}
    </p>

    <div v-else data-testid="live-voice-terminal">
      <p class="text-sm txt-primary">{{ terminalMessage }}</p>
      <div class="mt-3 flex flex-wrap gap-2">
        <button
          v-if="terminalAction !== 'close'"
          type="button"
          class="btn-primary px-4 py-2.5 text-sm font-medium"
          data-testid="btn-live-voice-terminal-action"
          @click="emit('action')"
        >
          {{ terminalActionLabel }}
        </button>
        <button
          type="button"
          class="px-4 py-2.5 text-sm font-medium"
          :class="terminalAction === 'close' ? 'btn-primary' : 'btn-secondary'"
          data-testid="btn-live-voice-terminal-close"
          @click="emit('dismiss')"
        >
          {{ closeLabel }}
        </button>
      </div>
    </div>
  </section>
</template>
