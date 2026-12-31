<template>
  <li
    class="flex flex-wrap items-start gap-x-3 gap-y-1 rounded-xl surface-card border sm:flex-nowrap border-light-border/30 dark:border-dark-border/20 px-3 py-2.5"
    :class="selected && 'outline outline-2 -outline-offset-2 outline-[var(--brand)]'"
    :data-testid="`item-project-file-${file.id}`"
    :data-state="shownState"
  >
    <input
      v-if="!fixed"
      type="checkbox"
      class="checkbox-brand mt-1 flex-shrink-0"
      :checked="selected"
      :aria-label="$t('projects.files.select', { name: file.name })"
      data-testid="input-project-file-select"
      @change="emit('toggle', file.id)"
    />
    <!-- Beside files that can be picked, the names stay in one line. -->
    <span v-else-if="indented" class="w-5 flex-shrink-0 max-sm:hidden" aria-hidden="true" />

    <img
      v-if="thumbSrc"
      :src="thumbSrc"
      alt=""
      class="mt-0.5 h-9 w-9 flex-shrink-0 rounded-lg object-cover"
      loading="lazy"
      data-testid="img-project-file-thumb"
    />
    <span
      v-else
      class="mt-0.5 flex h-9 w-9 flex-shrink-0 items-center justify-center"
      aria-hidden="true"
      data-testid="icon-project-file-kind"
    >
      <component :is="kindIcon" class="h-5 w-5 txt-secondary" />
    </span>

    <div class="min-w-0 flex-1">
      <button
        type="button"
        class="block max-w-full truncate rounded text-left text-sm font-medium txt-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-[var(--brand)]"
        :title="title"
        data-testid="btn-project-file-open"
        @click="emit('open', file.id)"
      >
        {{ title }}
      </button>
      <p
        class="text-xs txt-secondary"
        :class="file.addedBy ? '[overflow-wrap:anywhere]' : 'truncate'"
        data-testid="text-project-file-meta"
      >
        {{ metaLine }}
      </p>
      <ProjectOnlyYou v-if="onlyMine" :name="title" :busy="busy" @show="emit('show', file.id)" />
      <p v-if="linkHref" class="truncate text-xs txt-secondary">
        <a
          :href="linkHref"
          target="_blank"
          rel="noopener noreferrer"
          class="hover:underline"
          data-testid="link-project-file-url"
          >{{ file.sourceUrl }}</a
        >
      </p>

      <p
        v-if="shownState === 'reading'"
        class="mt-0.5 flex items-center gap-1.5 text-xs txt-secondary"
        role="status"
        data-testid="text-project-file-reading"
      >
        <Icon icon="mdi:loading" class="h-3.5 w-3.5 animate-spin" aria-hidden="true" />
        {{ $t('projects.files.reading') }}
      </p>
      <p
        v-else-if="shownState === 'unread'"
        class="mt-0.5 flex items-center gap-1.5 text-xs txt-secondary"
        data-testid="text-project-file-unread"
      >
        <ClockIcon class="h-3.5 w-3.5" aria-hidden="true" />
        {{ $t('projects.files.unread') }}
      </p>
      <div
        v-else-if="shownState === 'failed'"
        class="mt-0.5"
        role="alert"
        data-testid="text-project-file-failed"
      >
        <p class="text-xs font-medium text-red-600 dark:text-red-400">
          {{ $t('projects.files.failed') }}
        </p>
        <p class="break-words text-xs txt-secondary">{{ failureText }}</p>
      </div>
      <p
        v-else-if="file.summary"
        class="mt-0.5 text-xs txt-secondary line-clamp-2"
        data-testid="text-project-file-summary"
      >
        {{ $t('projects.files.readLine', { summary: file.summary }) }}
      </p>
      <p
        v-if="leftOutLine"
        class="mt-0.5 break-words text-xs txt-secondary"
        data-testid="text-project-file-left-out"
      >
        {{ leftOutLine }}
      </p>
    </div>

    <div class="flex flex-shrink-0 basis-full items-center justify-end gap-1 sm:basis-auto">
      <button
        v-if="!fixed && shownState === 'unread'"
        type="button"
        class="btn-secondary min-h-9 px-3 py-1.5 text-xs font-medium"
        :disabled="busy"
        data-testid="btn-project-file-read"
        @click="emit('read', file.id)"
      >
        {{ $t('projects.files.readNow') }}
      </button>
      <button
        v-else-if="!fixed && canRetry"
        type="button"
        class="btn-secondary min-h-9 px-3 py-1.5 text-xs font-medium"
        :disabled="busy"
        data-testid="btn-project-file-retry"
        @click="emit('read', file.id)"
      >
        {{ $t('projects.files.retry') }}
      </button>
      <FileRowActions :actions="actions" />
    </div>
  </li>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import {
  ClockIcon,
  DocumentTextIcon,
  EnvelopeIcon,
  FilmIcon,
  GlobeAltIcon,
  LinkIcon,
  MusicalNoteIcon,
  PaperClipIcon,
  PhotoIcon,
} from '@heroicons/vue/24/outline'
import ProjectOnlyYou from './ProjectOnlyYou.vue'
import FileRowActions, { type FileRowAction } from '@/components/files/FileRowActions.vue'
import { useFileRefusal } from '@/composables/useFileRefusal'
import { useProjectFileMeta } from '@/composables/useProjectFileMeta'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { getApiBaseUrl } from '@/services/api/httpClient'
import { useMediaSrc } from '@/services/api/mediaAuth'
import { missingLineOf, previewKindOf } from '@/utils/projectFiles'

const props = defineProps<{
  file: ProjectSourceItem
  /** The sender of the mail this file was attached to. */
  mailFrom?: string | null
  /** When the mail this file was attached to was sent, as its head says. */
  mailDate?: string | null
  selected?: boolean
  busy?: boolean
  /** The person reads it and changes nothing: somebody else added it. */
  fixed?: boolean
  /** Other rows of the list have a box to pick them. */
  indented?: boolean
  /** The others in the project do not see it. */
  onlyMine?: boolean
}>()

const emit = defineEmits<{
  toggle: [fileId: number]
  open: [fileId: number]
  read: [fileId: number]
  download: [fileId: number]
  move: [fileId: number, button: HTMLElement | null]
  remove: [fileId: number]
  show: [fileId: number]
}>()

const { t } = useI18n()
const refusal = useFileRefusal()
const { mediaSrc } = useMediaSrc()
const { title, metaLine } = useProjectFileMeta(props)

const kind = computed(() => previewKindOf(props.file))

const kindIcon = computed(() => {
  if (props.file.kind === 'link') return LinkIcon
  if (props.file.kind === 'text') return DocumentTextIcon
  if (kind.value === 'mail') return EnvelopeIcon
  if (kind.value === 'image') return PhotoIcon
  if (kind.value === 'video') return FilmIcon
  if (kind.value === 'audio') return MusicalNoteIcon
  if (kind.value === 'page') return GlobeAltIcon
  return PaperClipIcon
})

const thumbSrc = computed(() =>
  props.file.thumbUrl ? mediaSrc(`${getApiBaseUrl()}${props.file.thumbUrl}`) : null
)

/** Only a web address is made clickable; anything else stays plain text. */
const linkHref = computed(() => {
  const url = props.file.sourceUrl
  return url && /^https?:\/\//i.test(url) ? url : null
})

/** While a row is read again it shows "Reading…" instead of its last state. */
const shownState = computed(() =>
  props.busy && (props.file.state === 'unread' || props.file.state === 'failed')
    ? 'reading'
    : props.file.state
)

/** The stored reason in the page's language; the reader's own words are English. */
const failureText = computed(
  () => refusal.ofStored(props.file.failure) ?? t('files.failure.unknown')
)
const leftOutLine = computed(() => missingLineOf(props.file, t))

/** An encrypted mail stays sealed and a missing file stays away, however often it is read. */
const canRetry = computed(
  () =>
    shownState.value === 'failed' &&
    props.file.failure !== 'mail_encrypted' &&
    props.file.failure !== 'file_missing'
)

const actions = computed<FileRowAction[]>(() => {
  const id = props.file.id
  const list: FileRowAction[] = [
    {
      id: 'preview',
      title: t('projects.files.open'),
      testid: 'btn-project-file-preview',
      onSelect: () => emit('open', id),
    },
  ]
  if (props.file.kind === 'file') {
    list.push({
      id: 'download',
      title: t('projects.files.download'),
      testid: 'btn-project-file-download',
      onSelect: () => emit('download', id),
    })
  }
  if (props.fixed) return list
  list.push(
    {
      id: 'move',
      title: t('projects.files.moveTo'),
      testid: 'btn-project-file-move',
      disabled: props.busy,
      onSelect: (event) =>
        emit('move', id, event.currentTarget instanceof HTMLElement ? event.currentTarget : null),
    },
    {
      id: 'delete',
      title: t(props.file.addedBy ? 'projects.files.takeOut' : 'projects.files.remove'),
      testid: 'btn-project-file-remove',
      disabled: props.busy,
      onSelect: () => emit('remove', id),
    }
  )
  return list
})
</script>
