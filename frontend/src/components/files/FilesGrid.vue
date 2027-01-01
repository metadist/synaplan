<template>
  <div data-testid="files-grid">
    <input
      :value="searchQuery"
      type="text"
      :placeholder="$t('files.generated.searchPlaceholder')"
      class="mb-3 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
      data-testid="input-generated-search"
      @input="onSearchInput(($event.target as HTMLInputElement).value)"
    />

    <!-- Kind filter: server-side origin_kind facet (image/video/audio/document/calendar) -->
    <div class="flex flex-wrap gap-1.5 mb-4" data-testid="generated-kind-filter">
      <button
        v-for="option in kindOptions"
        :key="option.value || 'all'"
        type="button"
        class="px-3 py-1.5 rounded-full text-xs font-medium transition-colors border"
        :class="
          kindFilter === option.value
            ? 'bg-[var(--brand)]/15 text-[var(--brand)] border-[var(--brand)]/40'
            : 'txt-secondary hover:txt-primary border-light-border/30 dark:border-dark-border/10 hover:bg-black/5 dark:hover:bg-white/5'
        "
        :data-testid="`btn-kind-${option.value || 'all'}`"
        @click="setKindFilter(option.value)"
      >
        {{ $t(option.labelKey) }}
      </button>
    </div>

    <!-- Loading skeletons -->
    <div
      v-if="loading"
      class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3"
      data-testid="grid-loading"
    >
      <div
        v-for="i in 8"
        :key="i"
        class="rounded-lg border border-light-border/15 dark:border-dark-border/5 overflow-hidden animate-pulse"
      >
        <div class="aspect-video bg-gray-200 dark:bg-gray-700"></div>
        <div class="p-2 space-y-2">
          <div class="h-3 bg-gray-200 dark:bg-gray-700 rounded w-2/3"></div>
        </div>
      </div>
    </div>

    <EmptyState
      v-else-if="files.length === 0"
      bare
      :icon="SparklesIcon"
      :title="$t('files.empty.generatedBody')"
      :action-label="$t('files.empty.generatedAction')"
      to="/"
      test-id="grid-empty"
      action-test-id="btn-generated-empty-action"
    />

    <!-- Gallery -->
    <div
      v-else
      class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-3"
      data-testid="grid-items"
    >
      <div
        v-for="file in files"
        :key="file.id"
        class="group rounded-lg border border-light-border/15 dark:border-dark-border/5 bg-white dark:bg-white/[0.02]"
        data-testid="grid-tile"
      >
        <div class="rounded-t-lg overflow-hidden">
          <FilePreview
            :file="file"
            :playing="activePlayerId === file.id"
            @play="activePlayerId = file.id"
            @preview="openPreview(file)"
          />
        </div>
        <div class="p-2">
          <!--
            The searchable mark sits directly after the filename. The name
            shrinks first, so a long name truncates and the mark stays visible.
            The date keeps the full width underneath.
          -->
          <div class="flex items-center gap-1.5 min-w-0">
            <p
              class="min-w-0 text-xs font-medium leading-4 txt-primary truncate"
              :title="file.filename"
            >
              {{ fileDisplayName(file, translate, locale) }}
            </p>
            <FileVectorPill v-bind="vectorPillOf(file)" />
          </div>
          <FileSentTo :rows="copiesFor(file.id)" />
          <p class="type-meta txt-secondary truncate mt-0.5">{{ file.uploaded_date }}</p>
          <FileProvenanceLine :file="file" />
          <!--
            Every control is the same height as Download, and the icon buttons
            are squares of that height. On a phone the word takes the first
            line and the squares sit under it, so the label stays readable.
          -->
          <div class="flex flex-wrap items-stretch gap-1 mt-1.5 min-w-0">
            <FileOfficeActions
              v-if="showOfficeActions(file)"
              tile
              :file-id="file.id"
              :filename="file.display_name || file.filename"
              @preview="openPreview(file)"
            />
            <FilePushMenu
              size="tile"
              source="generated"
              :targets="cloudTargets"
              :file-id="file.id"
              :file-name="file.display_name || file.filename"
              @copied="reloadCopies"
            />
            <button
              type="button"
              class="btn-primary h-8 max-sm:basis-full sm:flex-1 sm:min-w-8 max-w-full px-2 text-[11px] font-medium flex items-center justify-center gap-1"
              :title="$t('files.generated.download')"
              :data-testid="`btn-generated-download-${file.id}`"
              @click="download(file)"
            >
              <ArrowDownTrayIcon class="w-4 h-4 shrink-0" />
              <span class="truncate">{{ $t('files.generated.download') }}</span>
            </button>
            <button
              v-if="file.chat_id"
              type="button"
              class="btn-secondary shrink-0 w-8 h-8 flex items-center justify-center"
              :title="$t('files.generated.openInChat')"
              :data-testid="`btn-generated-open-${file.id}`"
              @click="openInChat(file)"
            >
              <ChatBubbleLeftRightIcon class="w-4 h-4" />
            </button>
            <button
              type="button"
              class="btn-secondary shrink-0 w-8 h-8 flex items-center justify-center"
              :title="$t('files.share.action')"
              :aria-label="$t('files.share.action')"
              :data-testid="`btn-generated-share-${file.id}`"
              @click="shareTarget = { id: file.id, name: file.display_name || file.filename }"
            >
              <ShareIcon class="w-4 h-4" />
            </button>
            <div
              v-if="vectorStateOf(file) !== 'vectorized' && !isBeingRead(file)"
              class="relative shrink-0"
            >
              <button
                type="button"
                class="btn-secondary w-8 h-8 flex items-center justify-center disabled:opacity-50 disabled:cursor-not-allowed"
                :title="$t('files.describeSortAction')"
                :disabled="isIndexing(file.id)"
                :data-testid="`btn-generated-index-${file.id}`"
                @click.stop="toggleKbMenu(file.id)"
              >
                <Icon
                  :icon="isIndexing(file.id) ? 'mdi:loading' : 'mdi:text-box-search-outline'"
                  class="w-4 h-4"
                  :class="isIndexing(file.id) && 'animate-spin'"
                />
              </button>
              <Transition name="fade">
                <div
                  v-if="kbMenuOpen === file.id"
                  class="absolute right-0 bottom-full mb-1 z-30 w-52 surface-card !rounded-xl border border-light-border/30 dark:border-dark-border/20 shadow-xl py-1.5 overflow-hidden"
                  :data-testid="`menu-generated-index-${file.id}`"
                  @click.stop
                >
                  <div class="px-3 py-1.5 type-label txt-secondary">
                    {{ $t('files.describeSortAction') }}
                  </div>
                  <button
                    class="w-full flex items-center gap-2 px-3 py-2 text-xs txt-primary hover:bg-[var(--brand)]/10 transition-colors text-left"
                    :data-testid="`btn-generated-index-auto-${file.id}`"
                    @click="addToKnowledgeBase(file)"
                  >
                    <Icon icon="mdi:auto-fix" class="w-4 h-4 shrink-0 text-[var(--brand)]" />
                    <span class="truncate">{{ $t('files.generated.autoGroup') }}</span>
                  </button>
                  <button
                    v-for="folder in folders"
                    :key="folder.name"
                    class="w-full flex items-center gap-2 px-3 py-2 text-xs txt-primary hover:bg-[var(--brand)]/10 transition-colors text-left"
                    @click="addToKnowledgeBase(file, folder.name)"
                  >
                    <Icon icon="heroicons:folder-solid" class="w-4 h-4 shrink-0" />
                    <span class="truncate">{{ folder.name }}</span>
                  </button>
                  <div
                    class="border-t border-light-border/20 dark:border-dark-border/10 mt-1.5 px-2 pt-2 pb-2"
                  >
                    <div class="relative">
                      <Icon
                        icon="heroicons:folder-plus"
                        class="absolute left-2.5 top-1/2 -translate-y-1/2 w-4 h-4 text-[var(--brand)] pointer-events-none"
                      />
                      <input
                        v-model="newFolderName"
                        type="text"
                        class="w-full pl-8 pr-2 py-2 text-sm rounded-xl bg-black/[0.04] dark:bg-white/[0.04] border border-black/[0.06] dark:border-white/[0.06] txt-primary focus:outline-none focus:ring-2 focus:ring-[var(--brand)]/30 transition-all"
                        :placeholder="$t('files.folderPicker.newPlaceholder')"
                        @keyup.enter="addToKnowledgeBase(file, newFolderName.trim())"
                        @click.stop
                      />
                    </div>
                  </div>
                </div>
              </Transition>
            </div>
            <button
              type="button"
              class="btn-danger shrink-0 w-8 h-8 rounded-xl flex items-center justify-center disabled:opacity-50 disabled:cursor-not-allowed"
              :title="$t('files.delete')"
              :disabled="isDeleting(file.id)"
              :data-testid="`btn-generated-delete-${file.id}`"
              @click="confirmAndDelete(file)"
            >
              <TrashIcon class="w-4 h-4" />
            </button>
          </div>
        </div>
      </div>
    </div>

    <!-- Pagination -->
    <div
      v-if="!loading && totalPages > 1"
      class="flex items-center justify-between mt-4 pt-4 border-t border-light-border/10 dark:border-dark-border/5"
      data-testid="generated-pagination"
    >
      <span class="text-xs txt-secondary">
        {{ $t('files.page') }} {{ currentPage }} / {{ totalPages }}
      </span>
      <div class="flex gap-2">
        <button
          :disabled="currentPage === 1"
          class="px-3 py-1.5 rounded-xl border border-light-border/30 dark:border-dark-border/8 txt-primary text-sm hover:bg-black/5 dark:hover:bg-white/5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
          data-testid="btn-generated-prev"
          @click="previousPage"
        >
          {{ $t('files.previous') }}
        </button>
        <button
          :disabled="currentPage >= totalPages"
          class="px-3 py-1.5 rounded-xl border border-light-border/30 dark:border-dark-border/8 txt-primary text-sm hover:bg-black/5 dark:hover:bg-white/5 transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
          data-testid="btn-generated-next"
          @click="nextPage"
        >
          {{ $t('files.next') }}
        </button>
      </div>
    </div>
    <DocumentPreviewModal
      :open="previewFile !== null"
      :file="previewFile"
      @close="previewFile = null"
    />
    <FileShareDialog
      :is-open="shareTarget !== null"
      :file-id="shareTarget?.id ?? null"
      :filename="shareTarget?.name ?? ''"
      @close="shareTarget = null"
    />
  </div>
</template>

<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted, watch, defineAsyncComponent } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { Icon } from '@iconify/vue'
import {
  ArrowDownTrayIcon,
  ChatBubbleLeftRightIcon,
  ShareIcon,
  SparklesIcon,
  TrashIcon,
} from '@heroicons/vue/24/outline'
import EmptyState from '@/components/common/EmptyState.vue'
import FilePreview from '@/components/files/FilePreview.vue'
import FileProvenanceLine from '@/components/files/FileProvenanceLine.vue'
import FileOfficeActions from '@/components/files/FileOfficeActions.vue'
import FilePushMenu from '@/components/files/FilePushMenu.vue'
import FileSentTo from '@/components/files/FileSentTo.vue'
import FileShareDialog from '@/components/files/FileShareDialog.vue'
import { useFileCopies } from '@/composables/useFileCopies'
import { useCloudFolderTargets } from '@/composables/useCloudFolderTargets'
import { isOfficeConvertEnabled } from '@/composables/useOfficeConvertFeature'
import { canEditInOffice } from '@/composables/useOfficeEditorFeature'
import { previewKindForFile } from '@/services/filePreview'
import FileVectorPill from '@/components/files/FileVectorPill.vue'
import filesService, { type FileItem, type FileOriginKind } from '@/services/filesService'
import { AI_CREATED_SOURCE_QUERY } from '@/services/fileSources'
import { fileDisplayName, isBeingRead, vectorPillOf, vectorStateOf } from '@/utils/fileDisplayName'
import { useNotification } from '@/composables/useNotification'
import { useFileRefusal } from '@/composables/useFileRefusal'
import { useFilesBeingRead } from '@/composables/useFilesBeingRead'
import { useDialog } from '@/composables/useDialog'
import { useChatsStore } from '@/stores/chats'

const DocumentPreviewModal = defineAsyncComponent(
  () => import('@/components/files/DocumentPreviewModal.vue')
)

const { t, locale } = useI18n()
const translate = (key: string, values?: Record<string, unknown>): string =>
  t(key, (values ?? {}) as never)
const router = useRouter()
const route = useRoute()
const { success: showSuccess, error: showError } = useNotification()
const refusal = useFileRefusal()
const { confirm } = useDialog()
const chatsStore = useChatsStore()
const { targets: cloudTargets } = useCloudFolderTargets()

const files = ref<FileItem[]>([])
const fileIds = computed(() => files.value.map((file) => file.id))
const { forFile: copiesFor, reload: reloadCopies } = useFileCopies(fileIds)
const previewFile = ref<{ id: number; filename: string } | null>(null)
/** The file whose public link is open in the share dialog. */
const shareTarget = ref<{ id: number; name: string } | null>(null)
const loading = ref(false)
// Only one media player is mounted at a time (#1499): tiles show a poster/icon
// by default and mount the real <video>/<audio> only for the tile the user taps.
// This keeps the grid lightweight and stays within the mobile WebView's
// concurrent-media-element limit.
const activePlayerId = ref<number | null>(null)
const currentPage = ref(1)
const totalCount = ref(0)
const itemsPerPage = 30
/** Counts the loads, so only the newest answer is shown. */
let loads = 0
const totalPages = computed(() => Math.max(1, Math.ceil(totalCount.value / itemsPerPage)))

// Kind filter — '' means all kinds; other values map to BORIGINKIND server-side.
const kindFilter = ref<FileOriginKind | ''>('')
const searchQuery = ref(typeof route.query.search === 'string' ? route.query.search : '')
let searchTimer: ReturnType<typeof setTimeout> | null = null
const kindOptions: Array<{ value: FileOriginKind | ''; labelKey: string }> = [
  { value: '', labelKey: 'files.generated.kinds.all' },
  { value: 'image', labelKey: 'files.generated.kinds.image' },
  { value: 'video', labelKey: 'files.generated.kinds.video' },
  { value: 'audio', labelKey: 'files.generated.kinds.audio' },
  { value: 'document', labelKey: 'files.generated.kinds.document' },
  { value: 'calendar', labelKey: 'files.generated.kinds.calendar' },
]

const setKindFilter = (kind: FileOriginKind | '') => {
  if (kindFilter.value === kind) return
  kindFilter.value = kind
  void load(1)
}

const onSearchInput = (value: string) => {
  searchQuery.value = value
  if (searchTimer) clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    const current = typeof route.query.search === 'string' ? route.query.search : ''
    if (current !== value) {
      const query = { ...route.query }
      if (value) query.search = value
      else delete query.search
      void router.replace({ query })
    }
    void load(1)
  }, 300)
}

// Knowledge-base menu + per-file busy state for index/delete actions.
const folders = ref<Array<{ name: string; count: number }>>([])
const kbMenuOpen = ref<number | null>(null)
const newFolderName = ref('')
const indexingIds = ref<number[]>([])
const deletingIds = ref<number[]>([])
const isIndexing = (id: number) => indexingIds.value.includes(id)
const isDeleting = (id: number) => deletingIds.value.includes(id)

const toggleKbMenu = (id: number) => {
  kbMenuOpen.value = kbMenuOpen.value === id ? null : id
  newFolderName.value = ''
}

const closeKbMenu = () => {
  kbMenuOpen.value = null
}

const loadFolders = async () => {
  try {
    folders.value = await filesService.getFileGroups()
  } catch {
    folders.value = []
  }
}

const load = async (page = currentPage.value, quiet = false) => {
  if (quiet && loading.value) return
  const seq = ++loads
  if (!quiet) {
    loading.value = true
    activePlayerId.value = null
  }
  try {
    const list = await filesService.listFiles({
      // Both AI-created media (source='generated') and file-work results
      // (source='compute') belong on this gallery.
      source: AI_CREATED_SOURCE_QUERY,
      search: searchQuery.value.trim() || undefined,
      originKind: kindFilter.value || undefined,
      sort: 'date_desc',
      page,
      limit: itemsPerPage,
    })
    if (seq !== loads) return
    files.value = list.files
    totalCount.value = list.pagination.total
    currentPage.value = list.pagination.page
  } catch {
    if (!quiet && seq === loads) showError(t('files.toast.genericError', { reason: '' }))
  } finally {
    if (seq === loads) loading.value = false
  }
}

useFilesBeingRead(files, () => load(currentPage.value, true))

const nextPage = () => {
  if (currentPage.value < totalPages.value) load(currentPage.value + 1)
}

const previousPage = () => {
  if (currentPage.value > 1) load(currentPage.value - 1)
}

const showOfficeActions = (file: FileItem): boolean => {
  const kind = previewKindForFile(file)
  if ('pdf' === kind) return true
  return (
    (isOfficeConvertEnabled() && 'document' === kind) ||
    canEditInOffice(file.display_name || file.filename)
  )
}

const openPreview = (file: FileItem) => {
  previewFile.value = { id: file.id, filename: file.display_name || file.filename }
}

const download = async (file: FileItem) => {
  try {
    await filesService.downloadFile(file.id, file.display_name || file.filename)
  } catch {
    showError(t('files.downloadFailed'))
  }
}

const openInChat = (file: FileItem) => {
  // Deep-link to the exact conversation the artefact was generated in. The file
  // row carries chat_id (resolved from its originating message); selecting it
  // before navigating ensures ChatView loads that chat instead of the latest.
  if (!file.chat_id) return
  chatsStore.setActiveChat(file.chat_id)
  router.push({ name: 'chat' })
}

// Index the generated artefact into the knowledge base: AI description with
// generation-prompt fallback (backend), filed into the chosen group — or an
// AI-suggested one when no group is picked.
const addToKnowledgeBase = async (file: FileItem, groupKey?: string) => {
  closeKbMenu()
  if (isIndexing(file.id)) return
  if (groupKey !== undefined && groupKey === '') return
  indexingIds.value = [...indexingIds.value, file.id]
  try {
    const res = await filesService.indexPromptFile(file.id, groupKey)
    if (res.success) {
      if (res.pending) {
        showSuccess(t('files.describeSortPending'))
      } else if (res.groupKey) {
        showSuccess(t('files.describeSortDoneGroup', { group: res.groupKey }))
      } else {
        showSuccess(t('files.describeSortDone'))
      }
      await Promise.all([load(), loadFolders()])
    } else {
      showError(t('files.describeSortFailed'))
    }
  } catch (err: unknown) {
    refusal.sayRequest(err, 'files.describeSortFailed')
  } finally {
    indexingIds.value = indexingIds.value.filter((x) => x !== file.id)
  }
}

// Delete the artefact: the backend removes its vector chunks, the stored file
// and the DB row in one call.
const confirmAndDelete = async (file: FileItem) => {
  if (isDeleting(file.id)) return
  const confirmed = await confirm({
    title: t('files.generated.deleteConfirmTitle'),
    message: t('files.generated.deleteConfirmMessage', {
      name: file.display_name || file.filename,
    }),
    confirmText: t('files.delete'),
    danger: true,
  })
  if (!confirmed) return

  deletingIds.value = [...deletingIds.value, file.id]
  try {
    await filesService.deleteFile(file.id)
    showSuccess(t('files.generated.deleted'))
    await Promise.all([load(), loadFolders()])
  } catch {
    showError(t('files.generated.deleteFailed'))
  } finally {
    deletingIds.value = deletingIds.value.filter((x) => x !== file.id)
  }
}

onMounted(() => {
  void load()
  void loadFolders()
  document.addEventListener('click', closeKbMenu)
})

watch(
  () => (typeof route.query.search === 'string' ? route.query.search : ''),
  (value) => {
    if (value === searchQuery.value) return
    searchQuery.value = value
    void load(1)
  }
)

onUnmounted(() => {
  if (searchTimer) clearTimeout(searchTimer)
  document.removeEventListener('click', closeKbMenu)
})
</script>

<style scoped>
.fade-enter-active,
.fade-leave-active {
  transition: opacity 0.15s ease;
}

.fade-enter-from,
.fade-leave-to {
  opacity: 0;
}
</style>
