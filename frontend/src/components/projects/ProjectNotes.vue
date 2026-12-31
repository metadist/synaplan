<template>
  <div ref="root" class="space-y-4" data-testid="section-project-notes">
    <p class="text-sm txt-secondary">{{ $t('projects.notes.intro') }}</p>

    <form v-if="!board.failed.value" data-testid="form-project-note" @submit.prevent="submit">
      <div class="flex gap-2">
        <input
          ref="field"
          v-model="line.text"
          type="text"
          autocomplete="off"
          enterkeyhint="done"
          class="min-w-0 flex-1 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          :placeholder="$t('projects.notes.placeholder')"
          :aria-label="$t('projects.notes.label')"
          :aria-invalid="line.problem !== null"
          :aria-describedby="line.problem ? problemId : undefined"
          :readonly="line.adding"
          data-testid="input-project-note"
          @input="forget"
        />
        <button
          type="submit"
          class="btn-primary flex-shrink-0 px-4 py-2.5 text-sm font-medium disabled:opacity-50"
          :disabled="line.adding || line.text.trim() === ''"
          data-testid="btn-project-note-add"
        >
          {{ $t('projects.board.add') }}
        </button>
      </div>
      <!-- Always there: a screen reader only announces a region it already knows. -->
      <p
        class="break-words text-sm txt-secondary"
        :class="status && 'mt-2'"
        role="status"
        data-testid="text-project-note-status"
      >
        {{ status }}
      </p>
      <p
        v-if="line.problem"
        :id="problemId"
        class="mt-2 text-sm text-[var(--status-error-text)]"
        role="alert"
        data-testid="text-project-note-problem"
      >
        {{ $t(`projects.notes.problem.${line.problem}`, { max: NOTE_TITLE_MAX }) }}
      </p>
    </form>

    <p v-if="board.loading.value" class="text-sm txt-secondary" role="status">
      {{ $t('projects.items.loading') }}
    </p>

    <div v-else-if="board.failed.value" class="flex flex-col items-start gap-3">
      <p class="text-sm text-red-600 dark:text-red-400" role="alert">
        {{ $t('projects.items.loadFailed') }}
      </p>
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium"
        data-testid="btn-project-notes-retry"
        @click="board.load()"
      >
        {{ $t('projects.items.retry') }}
      </button>
    </div>

    <EmptyState
      v-else-if="proposed.length === 0 && kept.length === 0 && board.rest.value === null"
      :title="$t('projects.notes.empty')"
      :hint="$t('projects.notes.emptyHint')"
      :icon="DocumentTextIcon"
      test-id="text-project-notes-empty"
    />

    <template v-else>
      <div
        v-for="group in groups"
        :key="group.key"
        :data-testid="`group-project-notes-${group.key}`"
      >
        <h3 class="mb-2 text-xs font-semibold uppercase tracking-wide txt-secondary">
          {{ $t(`projects.notes.group.${group.key}`)
          }}<template v-if="group.complete"> · {{ group.notes.length }}</template>
        </h3>
        <ProjectRows
          v-slot="{ row: note }"
          :rows="group.notes"
          :wanted="wanted"
          :partial="!group.complete"
          class="flex flex-col gap-2"
        >
          <ProjectNoteRow
            :item="note"
            :busy="board.busy.value.has(note.id)"
            :keeps="!owns && note.mine === false && note.state !== 'proposed'"
            :only-mine="board.onlyMine(note)"
            :nameless="nameless"
            :save="(fields) => edit(note, fields)"
            @answer="(yes) => keepingFocus(note, () => board.answer(note, yes))"
            @remove="keepingFocus(note, () => board.remove(note))"
            @show="keepingFocus(note, () => board.showToAll(note))"
            @open-chat="(chatId) => emit('openChat', chatId)"
            @open-file="(fileId) => emit('openFile', fileId)"
          />
        </ProjectRows>
      </div>
      <ProjectItemsRest :board="board" />
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, toRef, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { DocumentTextIcon } from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import ProjectItemsRest from './ProjectItemsRest.vue'
import ProjectNoteRow from './ProjectNoteRow.vue'
import ProjectRows from './ProjectRows.vue'
import { useBoardRowFocus } from '@/composables/useBoardRowFocus'
import { useBoardSpot } from '@/composables/useBoardSpot'
import type { ProjectItems } from '@/composables/useProjectItems'
import { useProjectNotes } from '@/composables/useProjectNotes'
import { useProjectsStore } from '@/stores/projects'
import { ownsProject } from '@/utils/projectAccess'
import { NOTE_TITLE_MAX, type BoardItem, type NoteFields } from '@/services/api/projectBoardApi'

/**
 * What the AI keeps in mind for every chat of a project, as a list a person
 * can read, add to, correct and shorten. A note the AI proposed waits on
 * top for a yes.
 */
const props = defineProps<{ projectId: string; board: ProjectItems }>()
const emit = defineEmits<{ openChat: [chatId: number]; openFile: [fileId: number] }>()

const { t } = useI18n()
const root = ref<HTMLElement | null>(null)
const field = ref<HTMLInputElement | null>(null)
const problemId = useId()
const projects = useProjectsStore()
const project = computed(() => projects.projectById(props.projectId))
/** While sharing is switched off, the page says nothing about others. */
const nameless = computed(() => project.value?.sharing === false)
/** A note goes only by whoever wrote it, or by the owner of the project. */
const owns = computed(() => project.value === undefined || ownsProject(project.value))

const { line, proposed, kept, add, forget } = useProjectNotes(
  toRef(() => props.projectId),
  props.board
)

/** Of a long list the kept notes may still be on their way; the proposed ones are there first. */
const groups = computed(() =>
  [
    { key: 'proposed', notes: proposed.value, complete: true },
    { key: 'kept', notes: kept.value, complete: props.board.rest.value === null },
  ].filter((group) => group.notes.length > 0)
)

/** The note a person asked for or changed last, by its id: a long group opens for it. */
const wanted = ref<string[]>([])
useBoardSpot((item) => {
  wanted.value = [item.id]
})

const status = computed(() => {
  if (line.value.adding) return t('projects.items.quick.adding')
  return line.value.added === '' ? '' : t('projects.items.quick.added', { items: line.value.added })
})

async function submit(): Promise<void> {
  // The button is about to be disabled and would drop the focus.
  field.value?.focus()
  await add()
}

const keep = useBoardRowFocus(root, () => field.value)

function keepingFocus(note: BoardItem, change: () => Promise<void>): Promise<void> {
  forget()
  return keep(note, async () => {
    await change()
    // A yes moves it to the kept ones.
    wanted.value = [note.id]
  })
}

function edit(note: BoardItem, fields: NoteFields): Promise<boolean> {
  forget()
  return props.board.edit(note, fields)
}
</script>
