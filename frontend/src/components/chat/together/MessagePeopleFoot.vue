<template>
  <div
    v-if="line"
    ref="root"
    tabindex="-1"
    class="flex max-w-full flex-wrap items-center gap-x-3 gap-y-1 text-sm txt-secondary outline-none print:hidden"
    role="status"
    data-testid="message-people-foot"
  >
    <span class="inline-flex min-w-0 items-center gap-1.5">
      <ClockIcon v-if="waits" class="h-4 w-4 shrink-0" aria-hidden="true" />
      <span class="break-words">{{ line }}</span>
    </span>
    <button
      v-if="canTakeBack"
      type="button"
      class="btn-secondary px-3 py-1.5 text-xs font-medium"
      :aria-disabled="takingBack"
      data-testid="btn-message-take-back"
      @click="takeBack"
    >
      {{ $t('chat.together.takeBack') }}
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { ClockIcon } from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'
import { useMessagePeople } from '@/composables/useMessagePeople'
import { useNotification } from '@/composables/useNotification'
import { chatApi } from '@/services/api'
import { useHistoryStore, type Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'
import { hasAnswer, isOwnTurn, personOf } from '@/utils/messagePeople'

/**
 * Where a message stands when no answer follows it: it waits for the ones
 * before it, it gets none, or its person stopped it. Under an answer that is
 * being written it says that only its person can go on.
 */
const props = defineProps<{ message: Message }>()

const { t } = useI18n()
const { nameOf, readerId } = useMessagePeople()
const { error: showError } = useNotification()
const history = useHistoryStore()
const shared = useSharedChatStore()

const waits = computed(() => props.message.people?.waiting === true)
const own = computed(() => isOwnTurn(props.message, readerId.value))

const line = computed(() => {
  const people = props.message.people
  if (!people) return ''
  if (props.message.role === 'assistant') {
    const name = nameOf(personOf(people))
    return people.asksPerson && name ? t('chat.together.onlyCanAnswer', { name }) : ''
  }
  if (people.waiting) return t('chat.together.waiting')
  if (people.unanswered) return t('chat.together.unanswered')
  if (people.stopped && !hasAnswer(history.messages, props.message)) {
    return t('chat.together.stopped')
  }
  return ''
})

const canTakeBack = computed(
  () => shared.active && waits.value && own.value && Boolean(props.message.people?.trackId)
)

// Somebody at the keyboard stays at this message when its button leaves.
const root = ref<HTMLElement | null>(null)
watch(canTakeBack, async (can) => {
  if (can || !root.value?.contains(document.activeElement)) return
  await nextTick()
  root.value?.focus({ preventScroll: true })
})

const takingBack = ref(false)
async function takeBack(): Promise<void> {
  const trackId = props.message.people?.trackId
  if (!trackId || shared.chatId === null || takingBack.value) return
  takingBack.value = true
  try {
    await chatApi.stopStream(trackId, shared.chatId)
    shared.lookNow()
  } catch {
    showError(t('chat.together.takeBackFailed'))
  } finally {
    takingBack.value = false
  }
}
</script>
