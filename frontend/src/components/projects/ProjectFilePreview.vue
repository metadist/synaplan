<template>
  <ArtifactPanel
    v-if="file && kind === 'page' && page"
    :artifact="page"
    :filename="baseName"
    @close="emit('close')"
  />
  <DocumentPreviewModal
    v-else-if="file && kind === 'pdf'"
    open
    :file="{ id: file.id, filename: file.name }"
    @close="emit('close')"
  />
  <Teleport v-else-if="file" :to="teleportTarget">
    <div
      class="modal-overlay fixed inset-0 z-[10000] flex items-center justify-center bg-black/50 p-2 sm:p-4"
      data-testid="modal-project-file-preview"
      @click.self="emit('close')"
    >
      <div
        ref="panel"
        class="modal-panel surface-card flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl shadow-2xl focus:outline-none"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
      >
        <div
          class="flex items-center justify-between gap-3 border-b border-light-border/10 p-4 dark:border-dark-border/10"
        >
          <h3 :id="titleId" class="min-w-0 truncate text-base font-semibold txt-primary">
            {{ file.name }}
          </h3>
          <button
            type="button"
            class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
            :aria-label="$t('common.close')"
            data-testid="btn-project-file-preview-close"
            @click="emit('close')"
          >
            <XMarkIcon class="h-5 w-5" aria-hidden="true" />
          </button>
        </div>

        <div class="min-h-0 flex-1 overflow-y-auto p-4 scroll-thin sm:p-6">
          <img
            v-if="kind === 'image'"
            :src="mediaSrc(downloadUrl)"
            :alt="file.name"
            class="mx-auto max-h-[70vh] max-w-full rounded-lg object-contain"
            data-testid="img-project-file-preview"
          />
          <MessageVideo v-else-if="kind === 'video'" :url="downloadUrl" class="!my-0" />
          <MessageAudio v-else-if="kind === 'audio'" :url="downloadUrl" class="!my-0" />
          <p v-else-if="loading" class="text-sm txt-secondary" role="status">
            {{ $t('common.loading') }}
          </p>
          <p
            v-else-if="failed"
            class="text-sm text-red-600 dark:text-red-400"
            role="alert"
            data-testid="text-project-file-preview-failed"
          >
            {{ $t('projects.files.openFailed') }}
          </p>
          <ProjectMailView
            v-else-if="kind === 'mail'"
            :text="text"
            :attachments="attachments"
            @open="(id) => emit('open', id)"
          />
          <p
            v-else-if="text !== ''"
            class="whitespace-pre-wrap break-words text-sm txt-primary"
            data-testid="text-project-file-preview"
          >
            {{ text }}
          </p>
          <p v-else class="text-sm txt-secondary" data-testid="text-project-file-preview-empty">
            {{ $t('projects.files.noText') }}
          </p>
        </div>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, useId, watch } from 'vue'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import ArtifactPanel from '@/components/chat/ArtifactPanel.vue'
import DocumentPreviewModal from '@/components/files/DocumentPreviewModal.vue'
import MessageAudio from '@/components/MessageAudio.vue'
import MessageVideo from '@/components/MessageVideo.vue'
import ProjectMailView from './ProjectMailView.vue'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import { getApiBaseUrl, httpClient } from '@/services/api/httpClient'
import { useMediaSrc } from '@/services/api/mediaAuth'
import { getFileContent } from '@/services/filesService'
import { useEscapeKey } from '@/composables/useEscapeKey'
import { useFullscreenTeleportTarget } from '@/composables/useFullscreenTeleportTarget'
import { useNotification } from '@/composables/useNotification'
import { useI18n } from 'vue-i18n'
import type { ChatArtifact } from '@/utils/chatArtifacts'
import { extensionOf, previewKindOf } from '@/utils/projectFiles'

/**
 * Opens one file of a project. A web page or an SVG opens only in the closed
 * frame of `ArtifactPanel` (no same origin, its own policy), a mail as
 * headers, chips and text, an office file or PDF in the document preview.
 */
const props = defineProps<{
  file: ProjectSourceItem | null
  /** The files that were attached to this mail. */
  attachments: ProjectSourceItem[]
}>()

const emit = defineEmits<{ close: []; open: [fileId: number] }>()

const { t } = useI18n()
const { mediaSrc } = useMediaSrc()
const { teleportTarget } = useFullscreenTeleportTarget()
const { error: showError } = useNotification()

const titleId = `project-file-preview-${useId()}`
const panel = ref<HTMLElement | null>(null)
const text = ref('')
const page = ref<ChatArtifact | null>(null)
const loading = ref(false)
const failed = ref(false)

const kind = computed(() => (props.file ? previewKindOf(props.file) : 'text'))
const downloadUrl = computed(() => `${getApiBaseUrl()}/api/v1/files/${props.file?.id}/download`)
const baseName = computed(() => (props.file?.name ?? '').replace(/\.[^.]+$/, ''))
const isOpen = computed(() => props.file !== null && kind.value !== 'page' && kind.value !== 'pdf')

useEscapeKey(() => emit('close'), isOpen)

async function loadPage(file: ProjectSourceItem): Promise<void> {
  const blob = await httpClient<Blob>(`/api/v1/files/${file.id}/download`, { responseType: 'blob' })
  const code = await blob.text()
  if (props.file?.id !== file.id) return
  page.value = { language: extensionOf(file.name) === 'svg' ? 'svg' : 'html', code, index: 0 }
}

async function loadText(file: ProjectSourceItem): Promise<void> {
  const content = await getFileContent(file.id)
  if (props.file?.id === file.id) text.value = content.extracted_text ?? ''
}

/** What had the keyboard before the file opened: it gets it back. */
let opener: HTMLElement | null = null

watch(
  () => props.file?.id,
  async (_id, before) => {
    const file = props.file
    if (before === undefined) {
      opener = document.activeElement instanceof HTMLElement ? document.activeElement : null
    }
    text.value = ''
    page.value = null
    failed.value = false
    if (!file) {
      await nextTick()
      if (opener?.isConnected) opener.focus({ preventScroll: true })
      opener = null
      return
    }
    const how = previewKindOf(file)
    if (how === 'pdf') return
    if (how === 'image' || how === 'video' || how === 'audio') {
      await nextTick()
      panel.value?.focus()
      return
    }
    loading.value = true
    try {
      if (how === 'page') await loadPage(file)
      else await loadText(file)
    } catch {
      failed.value = true
      // The closed frame has no place for a sentence, so a page that cannot be opened says it in a toast.
      if (how === 'page') {
        showError(t('projects.files.openFailed'))
        emit('close')
      }
    } finally {
      loading.value = false
    }
    await nextTick()
    panel.value?.focus()
  },
  { immediate: true }
)
</script>
