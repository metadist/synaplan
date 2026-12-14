<template>
  <div v-if="offered" class="flex gap-0 md:gap-4 px-3 md:px-4 pb-3" data-testid="run-keep-going">
    <div class="hidden md:block w-10 flex-shrink-0" aria-hidden="true" />
    <button
      type="button"
      class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2 disabled:opacity-50"
      :disabled="starting"
      data-testid="btn-run-keep-going"
      @click="keepGoing"
    >
      <PlayIcon class="w-4 h-4" aria-hidden="true" />
      {{ $t('chat.run.keepGoing') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { PlayIcon } from '@heroicons/vue/24/outline'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import { isLive } from '@/services/chat/run/runCard'
import { guestSession, isGuestTrialUsedUp } from '@/services/chat/run/runSource'
import { useChatRunsStore } from '@/stores/chatRuns'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore } from '@/stores/history'

/**
 * "Keep going" below an answer whose run was stopped, was interrupted or
 * gave up. It is offered only under the last message of the chat and only
 * while nothing else is being written there. Pressing it starts a new run
 * that goes on in the same answer; nothing is charged before that. For a
 * guest it costs one free message, so it leaves once they are used up.
 */
const props = defineProps<{
  /** The message's id on this page. */
  messageId: string
  /** The message's id on the server, once it is known. */
  storedMessageId?: number | null
  /** The chat is writing an answer right now. */
  busy: boolean
}>()

const { t } = useI18n()
const runs = useChatRunsStore()
const history = useHistoryStore()
const guest = useGuestStore()
const { error: showError } = useNotification()

const starting = ref(false)

const card = computed(() => runs.forMessage(props.messageId, props.storedMessageId))
const ended = computed(() => card.value !== null && !isLive(card.value.status))
const last = computed(() => history.messages[history.messages.length - 1]?.id === props.messageId)
const usedUp = computed(() => guestSession() !== null && guest.limitReached)
const offered = computed(
  () =>
    ended.value && last.value && !props.busy && !usedUp.value && card.value?.continuable === true
)

// A run this page saw end over the stream has not been asked whether it can go on.
watch(
  () => (ended.value && last.value && card.value?.continuable === null ? card.value.id : null),
  (id) => {
    if (id !== null) {
      runs.settle(id).catch(() => {
        // Without the answer the button stays away; the chat reads fine.
      })
    }
  },
  { immediate: true }
)

async function keepGoing(): Promise<void> {
  const run = card.value
  if (run === null || starting.value) return
  starting.value = true
  try {
    await runs.keepGoing(run.id)
  } catch (error) {
    const gone = error instanceof ApiError && error.status === 409
    const trialUsedUp = isGuestTrialUsedUp(error)
    showError(
      t(
        gone
          ? 'chat.run.keepGoingGone'
          : trialUsedUp
            ? 'chat.run.keepGoingUsedUp'
            : 'chat.run.keepGoingFailed'
      )
    )
  } finally {
    starting.value = false
  }
}
</script>
