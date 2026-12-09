<template>
  <article class="space-y-4" data-testid="section-project-mail">
    <dl
      class="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm"
      data-testid="list-project-mail-head"
    >
      <template v-for="row in mail.head" :key="row.label">
        <dt class="txt-secondary">{{ headLabel(row.label) }}</dt>
        <dd class="min-w-0 break-words txt-primary">{{ headValue(row) }}</dd>
      </template>
    </dl>

    <ul
      v-if="attachments.length > 0"
      class="flex flex-wrap gap-2"
      :aria-label="$t('projects.files.attachments', attachments.length)"
      data-testid="list-project-mail-attachments"
    >
      <li v-for="file in attachments" :key="file.id">
        <button
          type="button"
          class="pill inline-flex max-w-full items-center gap-1.5 px-3 py-1.5 text-xs"
          data-testid="btn-project-mail-attachment"
          @click="emit('open', file.id)"
        >
          <PaperClipIcon class="h-3.5 w-3.5 flex-shrink-0" aria-hidden="true" />
          <span class="truncate">{{ file.name }}</span>
        </button>
      </li>
    </ul>

    <!-- The mail's text as the server reduced it. Never markup: this is an interpolation, not v-html. -->
    <p
      class="whitespace-pre-wrap break-words text-sm txt-primary"
      data-testid="text-project-mail-body"
    >
      {{ mail.body }}
    </p>
  </article>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { PaperClipIcon } from '@heroicons/vue/24/outline'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { mailSentAt } from '@/utils/projectFiles'

/**
 * A mail as a file: its headers, its attachments as chips and its text.
 * The server stores a mail as `Label: value` lines, an empty line, then the
 * body as plain text; the browser never gets the mail's HTML.
 */
const props = defineProps<{
  text: string
  attachments: ProjectSourceItem[]
}>()

const emit = defineEmits<{ open: [fileId: number] }>()

const { t, te, locale } = useI18n()

const HEADERS = ['From', 'To', 'Cc', 'Date', 'Subject']

const mail = computed(() => {
  const normal = props.text.replace(/\r\n/g, '\n')
  const cut = normal.indexOf('\n\n')
  const block = cut < 0 ? normal : normal.slice(0, cut)
  const head: { label: string; value: string }[] = []
  for (const line of block.split('\n')) {
    const match = line.match(/^([A-Za-z-]+): (.+)$/)
    if (match && HEADERS.includes(match[1])) head.push({ label: match[1], value: match[2].trim() })
  }
  // A text without a head block is shown whole, so nothing is lost.
  if (head.length === 0) return { head, body: normal.trim() }
  return { head, body: cut < 0 ? '' : normal.slice(cut + 2).trim() }
})

function headLabel(label: string): string {
  const key = `projects.files.mail.${label.toLowerCase()}`
  return te(key) ? t(key) : label
}

/** The server keeps the date in UTC; the reader sees it in their own time. */
function headValue(row: { label: string; value: string }): string {
  const sent = row.label === 'Date' ? mailSentAt(row.value) : null
  return sent
    ? sent.toLocaleString(locale.value, { dateStyle: 'medium', timeStyle: 'short' })
    : row.value
}
</script>
