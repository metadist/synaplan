<template>
  <div
    v-if="written.length > 0 || open.length > 0 || takenBack"
    ref="line"
    tabindex="-1"
    class="flex gap-0 md:gap-4 px-3 md:px-4 pb-2 focus:outline-none"
    data-testid="project-board-line"
  >
    <div class="hidden md:block w-10 flex-shrink-0" aria-hidden="true"></div>
    <div class="flex min-w-0 max-w-[min(100%,60rem)] flex-col gap-1 text-sm txt-secondary">
      <p v-if="takenBack" role="status" data-testid="project-board-undone">
        {{ $t('projects.board.undone') }}
      </p>
      <p
        v-else-if="written.length > 0"
        class="flex items-start gap-x-2"
        role="status"
        data-testid="project-board-written"
      >
        <ClipboardDocumentCheckIcon class="mt-0.5 h-4 w-4 flex-shrink-0" aria-hidden="true" />
        <span class="min-w-0 break-words">
          {{ writtenText }}
          <button
            v-if="canUndo"
            type="button"
            class="-my-1 rounded px-1 py-1 text-sm font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50"
            :disabled="busy"
            data-testid="btn-project-board-undo"
            @click="undo"
          >
            {{ $t('projects.board.undo') }}
          </button>
        </span>
      </p>
      <p
        v-for="change in open"
        :key="change.item.id"
        class="flex items-start gap-x-2"
        data-testid="project-board-proposal"
      >
        <QuestionMarkCircleIcon class="mt-0.5 h-4 w-4 flex-shrink-0" aria-hidden="true" />
        <span class="min-w-0 break-words">
          {{ question(change) }}
          <span class="whitespace-nowrap">
            <button
              type="button"
              class="-my-1 rounded px-1 py-1 text-sm font-medium txt-brand hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50"
              :disabled="busy"
              data-testid="btn-project-board-yes"
              @click="decide(change, true)"
            >
              {{ $t(change.action === 'proposed' ? 'projects.board.add' : 'projects.board.yes') }}
            </button>
            <button
              type="button"
              class="-my-1 ml-1 rounded px-1 py-1 text-sm font-medium txt-secondary hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50"
              :disabled="busy"
              data-testid="btn-project-board-no"
              @click="decide(change, false)"
            >
              {{ $t('projects.board.no') }}
            </button>
          </span>
        </span>
      </p>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ClipboardDocumentCheckIcon, QuestionMarkCircleIcon } from '@heroicons/vue/24/outline'
import { useNotification } from '@/composables/useNotification'
import type { BoardChange } from '@/services/api/projectBoardApi'
import { useChatsStore } from '@/stores/chats'
import { useProjectBoardStore, useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { boardClockText } from '@/utils/projectBoardDay'
import { proposedChangeText } from '@/utils/projectBoardText'

/**
 * The line under an answer in a project chat: what the AI put on the
 * project's board from the message before it, with one "Undo", and what
 * it only proposes, each with a yes and a no. The board is read a few
 * seconds after the answer, so the line appears on its own.
 */
const props = defineProps<{
  /** The stored id of the answer; missing while it is still written. */
  messageId?: number
  streaming?: boolean
}>()

/** After a fresh answer the board is read in the background: look again at these seconds. */
const LOOK_AGAIN_AFTER = [3, 8, 20]

const { t, locale } = useI18n()
const { success, error: notifyError } = useNotification()
const chats = useChatsStore()
const projectChats = useProjectChatsStore()
const projects = useProjectsStore()
const board = useProjectBoardStore()
const boardSwitch = useProjectBoardSwitch()

const busy = ref(false)
const takenBack = ref(false)
/** Proposed changes the person said yes to here: they now read as changed. */
const accepted = ref<string[]>([])
const timers: number[] = []
const line = ref<HTMLElement | null>(null)

/** The control that was used is gone: the keyboard stays on this line. */
async function keepFocus(): Promise<void> {
  await nextTick()
  if (document.activeElement === document.body) line.value?.focus()
}

/** The project list was read, projects exist here, and it said the board is on. */
const boardOn = computed(
  () =>
    projects.loaded &&
    projects.available &&
    boardSwitch.onIn(projects.projectOfChat(chats.activeChatId))
)

/** The chat's project, while the board is on for this person: nothing is asked otherwise. */
const projectId = computed(() =>
  !boardOn.value || chats.activeChatId == null
    ? undefined
    : projectChats.projectIdOfChat.get(chats.activeChatId)
)
const changes = computed(() => (props.messageId ? board.changesOf(props.messageId) : []))

/** Written and still there: not taken back, not dropped since. */
const written = computed(() =>
  changes.value.filter(
    (change) =>
      !change.undone &&
      change.item.state !== 'dropped' &&
      (change.action !== 'proposed' || change.item.state !== 'proposed') &&
      (change.action !== 'suggested' || accepted.value.includes(change.item.id))
  )
)
/** Waits for the person's yes or no. */
const open = computed(() =>
  changes.value.filter(
    (change) =>
      !change.undone &&
      ((change.action === 'proposed' && change.item.state === 'proposed') ||
        (change.action === 'suggested' &&
          change.item.proposedChange != null &&
          change.item.state !== 'dropped'))
  )
)

/** Undo is offered while an item is still as this answer left it. */
const canUndo = computed(() => written.value.some((change) => change.canUndo))

/** A plan adds many things at once: the line names the first ones and counts the rest. */
const NAMED = 3

const writtenText = computed(() => {
  const titles = (actions: string[]): string => {
    const all = written.value
      .filter((change) => actions.includes(change.action))
      .map((change) => change.item.title)
    const named = all.slice(0, NAMED).join(', ')
    const more = all.length - NAMED
    return more > 0 ? t('projects.board.andMore', { items: named, count: more }) : named
  }
  const added = titles(['added', 'accepted', 'proposed'])
  const updated = titles(['updated', 'suggested'])
  return [
    added ? t('projects.board.added', { items: added }) : '',
    updated ? t('projects.board.updated', { items: updated }) : '',
  ]
    .filter(Boolean)
    .join(' · ')
})

function question(change: BoardChange): string {
  const title = change.item.title
  if (change.action === 'proposed') return t('projects.board.addQuestion', { title })
  const fields = change.item.proposedChange ?? {}
  if (fields.state === 'done') return t('projects.board.doneQuestion', { title })
  if (fields.state === 'dropped') return t('projects.board.cancelledQuestion', { title })
  const format = new Intl.DateTimeFormat(locale.value, { dateStyle: 'medium' })
  const { title: newTitle, ...rest } = fields
  const shown = newTitle === title ? rest : fields
  const to = proposedChangeText(
    shown,
    (day) => format.format(day),
    (time) => boardClockText(time, locale.value),
    (rhythm) => t(`projects.items.rhythm.${rhythm}`),
    (what) => t(`projects.items.gone.${what}`)
  )
  return to
    ? t('projects.board.changeQuestion', { title, to })
    : t('projects.board.changeQuestionPlain', { title })
}

function clearTimers(): void {
  for (const timer of timers.splice(0)) window.clearTimeout(timer)
}

function load(): void {
  if (props.messageId && projectId.value) board.load(projectId.value, props.messageId)
}

watch(
  () => [props.messageId, props.streaming, projectId.value] as const,
  ([id, streaming], previous) => {
    if (!id || streaming || !projectId.value) return
    load()
    // The answer just ended here: the board is read after it.
    if (previous && (previous[1] === true || previous[0] === undefined)) {
      clearTimers()
      for (const seconds of LOOK_AGAIN_AFTER) {
        timers.push(
          window.setTimeout(() => {
            if (changes.value.length === 0) load()
          }, seconds * 1000)
        )
      }
    }
  },
  { immediate: true }
)

onUnmounted(clearTimers)

async function undo(): Promise<void> {
  if (!props.messageId || !projectId.value || busy.value) return
  busy.value = true
  try {
    const result = await board.undo(projectId.value, props.messageId)
    takenBack.value = result.restored > 0 && written.value.length === 0 && open.value.length === 0
    if (result.kept > 0) success(t('projects.board.undoKept', { count: result.kept }, result.kept))
  } catch {
    if (projectId.value && !(await projects.stillThere(projectId.value))) return
    notifyError(t('projects.board.failed'))
  } finally {
    busy.value = false
  }
  await keepFocus()
}

async function decide(change: BoardChange, yes: boolean): Promise<void> {
  if (!props.messageId || !projectId.value || busy.value) return
  busy.value = true
  try {
    const decision =
      change.action === 'proposed'
        ? { state: yes ? ('open' as const) : ('dropped' as const) }
        : { proposedChange: yes ? ('accept' as const) : ('reject' as const) }
    await board.decide(projectId.value, change.item.id, decision)
    if (yes && change.action === 'suggested') accepted.value = [...accepted.value, change.item.id]
  } catch {
    if (projectId.value && !(await projects.stillThere(projectId.value))) return
    notifyError(t('projects.board.failed'))
    load()
  } finally {
    busy.value = false
  }
  await keepFocus()
}
</script>
