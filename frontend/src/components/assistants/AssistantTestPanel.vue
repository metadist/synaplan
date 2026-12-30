<template>
  <!--
    Beside the form it has the height of a chat window. 12rem is the page header
    above it, so the input is in the window before anything is scrolled.
  -->
  <aside
    ref="panelRef"
    class="surface-card rounded-xl p-5 flex flex-col min-h-[20rem] lg:h-[calc(100dvh-12rem-var(--keyboard-inset-height,0px))] lg:max-h-[40rem] lg:sticky lg:top-4 lg:self-start"
    data-testid="section-test-panel"
  >
    <h2 class="txt-primary font-medium">{{ $t('assistants.tryDraft') }}</h2>
    <p class="txt-secondary text-sm mt-1 mb-3">{{ $t('assistants.tryDraftHint') }}</p>
    <p v-if="usingDefaultChat" class="text-xs txt-secondary mb-2" data-testid="text-model-fallback">
      {{ $t('assistants.usingDefaultChat') }}
    </p>
    <div
      ref="listRef"
      class="flex-1 min-h-0 -mx-2 px-2 space-y-2 overflow-y-auto wrap-anywhere scroll-thin mb-3 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
      role="group"
      tabindex="0"
      :aria-label="$t('assistants.tryDraft')"
      data-testid="list-test-messages"
      @wheel.passive="$event.deltaY < 0 && leaveToReader()"
      @touchmove.passive="leaveToReader"
      @pointerdown="leaveToReader"
      @keydown.up="leaveToReader"
      @keydown.page-up="leaveToReader"
      @keydown.home="leaveToReader"
    >
      <div v-if="lines.length === 0" class="space-y-3" data-testid="section-test-suggestions">
        <p v-if="greeting" class="text-sm txt-primary">{{ greeting }}</p>
        <button
          v-for="(message, index) in suggestions"
          :key="message.text"
          type="button"
          class="btn-secondary px-4 py-2.5 rounded-xl text-sm text-left w-full"
          :disabled="sending"
          :data-testid="`btn-test-suggestion-${index}`"
          @click="run(message)"
        >
          <span class="line-clamp-3">{{ message.text }}</span>
        </button>
      </div>
      <p
        v-for="(line, index) in lines"
        :key="index"
        class="text-sm txt-primary whitespace-pre-wrap"
      >
        {{ line }}
      </p>
      <p
        v-if="liveReply"
        class="text-sm txt-primary whitespace-pre-wrap"
        data-testid="text-test-live"
      >
        {{ liveReply }}
      </p>
    </div>
    <form class="flex gap-2" @submit.prevent="send">
      <input
        ref="draftInputRef"
        v-model="draft"
        type="text"
        class="flex-1 min-w-0 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        :placeholder="$t('assistants.tryDraftPlaceholder')"
        data-testid="input-test-message"
      />
      <button
        type="submit"
        class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium"
        :disabled="sending || !draft.trim()"
        data-testid="btn-test-send"
      >
        {{ $t('assistants.send') }}
      </button>
    </form>
  </aside>
</template>

<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import { useAgentPublishing } from '@/composables/useAgentPublishing'
import { useAuthStore } from '@/stores/auth'
import { chatApi } from '@/services/api/chatApi'
import { useAgentsStore } from '@/stores/agents'
import { testMessages, type TestMessage } from '@/utils/agentTriggerText'
import { createSmoothStream, type SmoothStream } from '@/utils/smoothStream'
import { consumeVisibleAnswer } from '@/utils/processingTimeline'

const store = useAgentsStore()
const authStore = useAuthStore()
const { flushEdits } = useAgentPublishing()
const { testRequest, testRequests } = useAgentBuilder()
const MAX_SUGGESTIONS = 4
const panelRef = ref<HTMLElement | null>(null)
const draft = ref('')
const draftInputRef = ref<HTMLInputElement | null>(null)
const sending = ref(false)
const lines = ref<string[]>([])
const liveReply = ref('')
const listRef = ref<HTMLElement | null>(null)
let followsAnswer = false
let replySmoother: SmoothStream | null = null

onUnmounted(() => {
  replySmoother?.cancel()
})

/** The reader moves the list: up, by touch, or with the pointer on text or scrollbar. */
function leaveToReader(): void {
  followsAnswer = false
}

// Like the chat: a new answer is followed until its first line reaches the top.
// From there it is read at the reader's own pace, so nothing scrolls any more.
watch(
  [() => lines.value.length, liveReply],
  () => {
    const list = listRef.value
    const newest = list?.lastElementChild
    if (!list || !newest || !followsAnswer) return
    const end = list.scrollHeight - list.clientHeight
    const start =
      list.scrollTop + newest.getBoundingClientRect().top - list.getBoundingClientRect().top
    list.scrollTop = Math.min(end, start)
    if (liveReply.value && start < end) followsAnswer = false
  },
  { flush: 'post' }
)

const usingDefaultChat = computed(() => {
  const chat = store.current?.draft?.models.chat
  return chat == null || chat === ''
})

const greeting = computed(() => store.current?.draft?.behaviour.greeting ?? '')
const suggestions = computed(() => testMessages(store.current?.draft).slice(0, MAX_SUGGESTIONS))

function send(): void {
  const text = draft.value.trim()
  if (run({ text, searches: false })) draft.value = ''
}

/** Tries what the person asked for on the card at the top, or puts the cursor here. */
async function tryRequested(): Promise<void> {
  panelRef.value?.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' })
  if (!testRequest.value) {
    draftInputRef.value?.focus({ preventScroll: true })
    return
  }
  const agentId = store.current?.id
  // The test answers from the saved draft, so what was just typed is saved first.
  try {
    await flushEdits()
  } catch {
    // The store or the field of the instructions said what went wrong.
    return
  }
  if (store.current?.id === agentId) run(testRequest.value)
}

watch(testRequests, () => void tryRequested())
// The answers belong to the agent they came from.
watch(
  () => store.current?.id,
  () => {
    lines.value = []
  }
)

/** False when nothing was sent. */
function run({ text: message, searches }: TestMessage): boolean {
  const userId = authStore.user?.id
  const agentId = store.current?.id
  if (!userId || !agentId || !message || sending.value) {
    return false
  }
  followsAnswer = true
  // Submitting focuses the send button, which is then disabled while the reply
  // streams — keep the caret in the field so the next message can just be typed.
  draftInputRef.value?.focus({ preventScroll: true })
  lines.value.push(message)
  sending.value = true
  liveReply.value = ''
  replySmoother?.cancel()
  let reply = ''
  let insideThink = false
  let pendingThink = ''
  const smoother = createSmoothStream({
    onRender: (text) => {
      liveReply.value = text
    },
  })
  replySmoother = smoother
  chatApi.streamMessage({
    userId,
    message,
    agentId,
    draft: true,
    incognito: true,
    history: [],
    ...(searches ? { webSearch: true } : {}),
    onUpdate: (data) => {
      if (data.status === 'data' && data.chunk) {
        const visible = consumeVisibleAnswer(data.chunk, insideThink, pendingThink)
        insideThink = visible.insideThink
        pendingThink = visible.pending
        reply += visible.text
        smoother.push(reply)
      }
      if (data.status === 'complete' || data.status === 'error') {
        smoother.flush()
        if (reply) {
          lines.value.push(reply)
        }
        liveReply.value = ''
        sending.value = false
        smoother.cancel()
        if (replySmoother === smoother) replySmoother = null
      }
    },
  })
  return true
}
</script>
