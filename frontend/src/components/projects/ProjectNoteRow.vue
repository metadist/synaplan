<template>
  <li
    ref="row"
    class="rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 px-3 py-2.5"
    :data-testid="`item-project-board-${item.id}`"
    :data-state="item.state"
  >
    <form
      v-if="draft"
      class="space-y-2"
      data-testid="form-project-note-edit"
      @submit.prevent="submit"
      @keydown.esc.stop.prevent="close"
    >
      <label class="block space-y-1">
        <span class="text-xs font-medium txt-secondary">{{ $t('projects.notes.text') }}</span>
        <input
          v-model="draft.title"
          type="text"
          autocomplete="off"
          :class="FIELD"
          :readonly="busy"
          :aria-invalid="tooLong.title !== ''"
          :aria-describedby="tooLong.title ? `${hintId}-title` : undefined"
          data-testid="input-project-note-title"
        />
      </label>
      <p
        v-if="tooLong.title"
        :id="`${hintId}-title`"
        class="text-sm text-[var(--status-error-text)]"
        role="alert"
        data-testid="text-project-note-title-problem"
      >
        {{ tooLong.title }}
      </p>
      <label class="block space-y-1">
        <span class="text-xs font-medium txt-secondary">{{ $t('projects.notes.detail') }}</span>
        <textarea
          v-model="draft.detail"
          rows="2"
          :class="FIELD"
          :readonly="busy"
          :aria-invalid="tooLong.detail !== ''"
          :aria-describedby="tooLong.detail ? `${hintId}-detail` : undefined"
          data-testid="input-project-note-detail"
        ></textarea>
      </label>
      <p
        v-if="tooLong.detail"
        :id="`${hintId}-detail`"
        class="text-sm text-[var(--status-error-text)]"
        role="alert"
        data-testid="text-project-note-detail-problem"
      >
        {{ tooLong.detail }}
      </p>
      <div class="flex justify-end gap-2">
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium"
          :disabled="busy"
          data-testid="btn-project-note-cancel"
          @click="close"
        >
          {{ $t('common.cancel') }}
        </button>
        <button
          type="submit"
          class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
          :disabled="busy || !valid"
          data-testid="btn-project-note-save"
        >
          {{ $t('common.save') }}
        </button>
      </div>
    </form>

    <div v-else class="flex items-start gap-x-3">
      <div class="min-w-0 flex-1">
        <p class="break-words text-sm txt-primary" data-testid="text-project-item-title">
          {{ item.title }}
        </p>
        <p v-if="item.detail" class="whitespace-pre-line break-words text-sm txt-secondary">
          {{ item.detail }}
        </p>
        <p class="mt-0.5 break-words text-xs txt-secondary" data-testid="text-project-note-source">
          {{ said }}
          <template v-if="item.sourceChat">
            <span aria-hidden="true"> · </span>
            <button
              type="button"
              class="rounded text-left hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
              :aria-label="$t('projects.notes.openChat', { title: chatTitle })"
              data-testid="btn-project-note-chat"
              @click="emit('openChat', item.sourceChat.id)"
            >
              {{ $t('projects.notes.chat', { title: chatTitle }) }}
            </button>
          </template>
          <template v-else-if="item.sourceFile">
            <span aria-hidden="true"> · </span>
            <button
              type="button"
              class="max-w-full rounded text-left [overflow-wrap:anywhere] hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)]"
              :aria-label="$t('projects.notes.openFile', { name: item.sourceFile.name })"
              data-testid="btn-project-note-file"
              @click="emit('openFile', item.sourceFile.id)"
            >
              {{ $t('projects.notes.chat', { title: item.sourceFile.name }) }}
            </button>
          </template>
        </p>
        <ProjectOnlyYou v-if="onlyMine" :name="item.title" :busy="busy" @show="emit('show')" />
        <p
          v-if="proposal"
          class="mt-1 text-sm txt-secondary"
          data-testid="text-project-item-proposal"
        >
          {{ proposal }}
          <span class="whitespace-nowrap">
            <button
              type="button"
              :class="[LINK, 'txt-brand']"
              :disabled="busy"
              data-testid="btn-project-item-yes"
              @click="emit('answer', true)"
            >
              {{ $t('projects.board.yes') }}
            </button>
            <button
              type="button"
              :class="[LINK, 'ml-1 txt-secondary']"
              :disabled="busy"
              data-testid="btn-project-item-no"
              @click="emit('answer', false)"
            >
              {{ $t('projects.board.no') }}
            </button>
          </span>
        </p>
      </div>
      <div class="flex flex-shrink-0 items-center gap-x-1">
        <button
          v-if="proposed"
          type="button"
          :class="[LINK, 'txt-brand']"
          :disabled="busy"
          data-testid="btn-project-item-add"
          @click="emit('answer', true)"
        >
          {{ $t('projects.board.add') }}
        </button>
        <button
          v-else
          type="button"
          :class="ICON"
          :disabled="busy"
          :aria-label="$t('projects.notes.edit', { title: item.title })"
          :title="$t('projects.notes.edit', { title: item.title })"
          data-testid="btn-project-note-edit"
          @click="open"
        >
          <PencilIcon class="h-5 w-5" aria-hidden="true" />
        </button>
        <button
          v-if="!keeps"
          type="button"
          :class="ICON"
          :disabled="busy"
          :aria-label="removeLabel"
          :title="removeLabel"
          data-testid="btn-project-item-remove"
          @click="proposed ? emit('answer', false) : emit('remove')"
        >
          <XMarkIcon class="h-5 w-5" aria-hidden="true" />
        </button>
      </div>
    </div>
  </li>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { PencilIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import ProjectOnlyYou from './ProjectOnlyYou.vue'
import { useBoardNow } from '@/composables/useBoardNow'
import {
  NOTE_DETAIL_MAX,
  NOTE_TITLE_MAX,
  type BoardItem,
  type NoteFields,
} from '@/services/api/projectBoardApi'
import { boardDayText } from '@/utils/projectBoardDay'

/**
 * One note of a project: what it says, who said it, when and in which chat.
 * It is corrected in place; a note or a change the AI proposed waits here
 * for a yes.
 */
const props = defineProps<{
  item: BoardItem
  /** The note waits for the server. */
  busy?: boolean
  /** The person cannot remove it: another member wrote it. */
  keeps?: boolean
  /** The others in the project do not see it. */
  onlyMine?: boolean
  /** Whoever else wrote it is not named. */
  nameless?: boolean
  /** Stores a correction; false when it was not stored. */
  save: (fields: NoteFields) => Promise<boolean>
}>()
const emit = defineEmits<{
  answer: [yes: boolean]
  remove: []
  openChat: [chatId: number]
  openFile: [fileId: number]
  show: []
}>()

const FIELD =
  'w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'
const LINK =
  '-my-1 rounded px-1 py-1 text-sm font-medium hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50'
const ICON =
  'icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg disabled:opacity-50'

const { t, locale } = useI18n()
const now = useBoardNow()
const row = ref<HTMLElement | null>(null)
const draft = ref<{ title: string; detail: string } | null>(null)
const hintId = useId()

/** Says how long a text is that does not fit. It is not cut: a pasted text would lose its end unseen. */
function tooLongText(text: string, max: number): string {
  // Counted as the server counts, by character: an emoji is one.
  const count = [...text.trim()].length
  return count > max ? t('projects.notes.characters', { max, count }) : ''
}

const tooLong = computed(() => ({
  title: tooLongText(draft.value?.title ?? '', NOTE_TITLE_MAX),
  detail: tooLongText(draft.value?.detail ?? '', NOTE_DETAIL_MAX),
}))
const valid = computed(
  () => draft.value?.title.trim() !== '' && !tooLong.value.title && !tooLong.value.detail
)

const proposed = computed(() => props.item.state === 'proposed')
const chatTitle = computed(() => props.item.sourceChat?.title || t('chat.newChat'))

const said = computed(() => {
  const day = boardDayText(new Date(props.item.createdAt), locale.value, now.value)
  if (props.item.sourceFile) return t('projects.notes.fromFile', { day })
  const by = props.nameless ? null : props.item.addedBy
  if (by) return t('projects.notes.by', { name: by.name ?? t('chat.together.formerMember'), day })
  // From a file the reader cannot see, or somebody else's on a server that names nobody.
  if (props.item.mine === false || props.item.sourceFileHidden) return day
  // Read out of a pasted text: not the person's own words.
  return t(props.item.sourceKind === 'file' ? 'projects.notes.fromText' : 'projects.notes.byYou', {
    day,
  })
})

const proposal = computed(() => {
  const fields = props.item.proposedChange
  if (!fields || proposed.value) return ''
  // Only what would change: a title that stays is not news.
  const to = [
    fields.title === props.item.title ? '' : fields.title,
    fields.detail === props.item.detail ? '' : fields.detail,
  ].filter((text) => typeof text === 'string' && text !== '')
  return to.length > 0
    ? t('projects.items.proposedChange', { to: to.join(' · ') })
    : t('projects.items.proposedPlain')
})

const removeLabel = computed(() =>
  t(proposed.value ? 'projects.items.reject' : 'projects.items.remove', {
    title: props.item.title,
  })
)

async function focusOn(testid: string): Promise<void> {
  await nextTick()
  row.value?.querySelector<HTMLElement>(`[data-testid="${testid}"]`)?.focus()
}

function open(): void {
  draft.value = { title: props.item.title, detail: props.item.detail ?? '' }
  void focusOn('input-project-note-title')
}

function close(): void {
  if (props.busy) return
  draft.value = null
  void focusOn('btn-project-note-edit')
}

async function submit(): Promise<void> {
  if (!draft.value || props.busy || !valid.value) return
  const title = draft.value.title.trim()
  const detail = draft.value.detail.trim()
  const same = title === props.item.title && detail === (props.item.detail ?? '')
  // What was not stored stays in the form.
  if (!same && !(await props.save({ title, detail: detail === '' ? null : detail }))) return
  close()
}
</script>
