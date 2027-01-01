<template>
  <div class="h-dvh flex flex-col bg-chat" data-testid="page-document-edit">
    <header
      class="flex items-center gap-2 px-3 py-2 surface-card !rounded-none border-b border-light-border/30 dark:border-dark-border/20"
    >
      <button
        type="button"
        class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
        :aria-label="$t('files.editor.close')"
        :title="$t('files.editor.close')"
        data-testid="btn-editor-close"
        @click="leave"
      >
        <ArrowLeftIcon class="h-5 w-5" />
      </button>
      <h1 class="min-w-0 flex-1 truncate text-sm font-medium txt-primary" :title="fileName">
        {{ fileName }}
      </h1>
      <span
        v-if="isSaving"
        class="text-xs txt-secondary"
        role="status"
        data-testid="text-editor-saving"
      >
        {{ $t('common.saving') }}
      </span>
      <template v-if="session">
        <button
          type="button"
          class="btn-secondary px-3 py-1.5 text-xs font-medium inline-flex items-center gap-1.5"
          :disabled="isSaving"
          :aria-label="$t('files.download')"
          data-testid="btn-editor-download"
          @click="download('file')"
        >
          <ArrowDownTrayIcon class="h-4 w-4" />
          <span class="hidden sm:inline">{{ $t('files.download') }}</span>
        </button>
        <button
          v-if="isOfficeConvertEnabled()"
          type="button"
          class="btn-secondary px-3 py-1.5 text-xs font-medium inline-flex items-center gap-1.5"
          :disabled="isSaving"
          :aria-label="$t('files.downloadPdf')"
          data-testid="btn-editor-pdf"
          @click="download('pdf')"
        >
          <Icon icon="mdi:file-pdf-box" class="h-4 w-4" />
          <span class="hidden sm:inline">{{ $t('files.downloadPdf') }}</span>
        </button>
      </template>
    </header>

    <main class="relative min-h-0 flex-1">
      <!-- Collabora takes the access from a form, so it never stands in an address. -->
      <form ref="form" method="post" :action="editorAddress" :target="FRAME_NAME" class="hidden">
        <input type="hidden" name="access_token" :value="session?.accessToken" />
        <input type="hidden" name="access_token_ttl" :value="session?.accessTokenTtl" />
      </form>
      <!-- color-scheme: Collabora follows the theme of the page around it. -->
      <iframe
        v-if="session && !problem"
        ref="frame"
        :name="FRAME_NAME"
        :title="$t('files.editor.frameTitle', { name: fileName })"
        class="h-full w-full border-0"
        :style="{ colorScheme: isDark ? 'dark' : 'light' }"
        allow="clipboard-read *; clipboard-write *; fullscreen *"
        data-testid="frame-editor"
      />
      <div
        v-if="problem"
        class="absolute inset-0 flex items-center justify-center p-4"
        data-testid="section-editor-problem"
      >
        <div class="surface-card max-w-md p-6 text-center">
          <p class="text-sm txt-primary" role="alert">{{ $t(`files.editor.${problem}`) }}</p>
          <div class="mt-5 flex flex-wrap justify-center gap-2">
            <button
              type="button"
              class="btn-secondary px-4 py-2.5 text-sm font-medium"
              data-testid="btn-editor-back"
              @click="leave"
            >
              {{ $t('common.back') }}
            </button>
            <button
              v-if="canRetry"
              type="button"
              class="btn-primary px-4 py-2.5 text-sm font-medium"
              data-testid="btn-editor-retry"
              @click="retry"
            >
              {{ $t('common.retry') }}
            </button>
          </div>
        </div>
      </div>
      <div
        v-else-if="state === 'loading'"
        class="absolute inset-0 flex items-center justify-center bg-chat"
        role="status"
        data-testid="section-editor-loading"
      >
        <p class="text-sm txt-secondary">{{ $t('files.editor.loading') }}</p>
      </div>
    </main>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { ArrowDownTrayIcon, ArrowLeftIcon } from '@heroicons/vue/24/outline'
import { useCollaboraFrame, type CollaboraAccess } from '@/composables/useCollaboraFrame'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { isOfficeConvertEnabled } from '@/composables/useOfficeConvertFeature'
import { useTheme } from '@/composables/useTheme'
import { ApiError } from '@/services/api/httpClient'
import * as filesService from '@/services/filesService'

type Problem =
  'notYours' | 'notFound' | 'followsCloud' | 'unsupported' | 'unreachable' | 'failed' | 'ended'

const FRAME_NAME = 'synaplan-office-editor'
/** A large presentation on a busy server takes a while. After this the browser most likely cannot reach it. */
const LOAD_TIMEOUT_MS = 60 * 1000
const PROBLEM_BY_STATUS: Record<number, Problem> = {
  403: 'notYours',
  404: 'notFound',
  409: 'followsCloud',
  422: 'unsupported',
  503: 'unreachable',
}

const props = defineProps<{ fileId: number }>()

const router = useRouter()
const { t, locale } = useI18n()
const { isDark } = useTheme()
const { confirm } = useDialog()
const { error: showError } = useNotification()

const session = ref<filesService.EditSession | null>(null)
const problem = ref<Problem | null>(null)
const form = ref<HTMLFormElement | null>(null)
const frame = ref<HTMLIFrameElement | null>(null)

const fileName = computed(() => session.value?.fileName ?? '')
const origin = computed(() => (session.value ? new URL(session.value.editorUrl).origin : ''))
const editorAddress = computed(() => {
  if (!session.value) return ''
  const address = new URL(session.value.editorUrl)
  address.searchParams.set('lang', locale.value)
  return address.toString()
})
const canRetry = computed(
  () => problem.value !== null && ['unreachable', 'failed', 'ended'].includes(problem.value)
)

const { state, isUnstored, isSaving, save, keepAccess, restart } = useCollaboraFrame({
  frame,
  origin,
  renew: async () => accessOf(await filesService.openEditSession(props.fileId)),
  onClose: () => void leave(),
})

let loadTimer: ReturnType<typeof setTimeout> | undefined
let mayLeave = false
let isLeaving = false

function accessOf(from: filesService.EditSession): CollaboraAccess {
  return { token: from.accessToken, expiresAt: from.accessTokenTtl }
}

async function open(): Promise<void> {
  clearTimeout(loadTimer)
  problem.value = null
  session.value = null
  restart()
  try {
    session.value = await filesService.openEditSession(props.fileId)
  } catch (error) {
    problem.value = (error instanceof ApiError && PROBLEM_BY_STATUS[error.status]) || 'failed'
    return
  }
  await nextTick()
  // The person went back before the answer was there.
  if (!frame.value) return
  form.value?.submit()
  keepAccess(accessOf(session.value))
  loadTimer = setTimeout(() => {
    if (state.value === 'loading') problem.value = 'unreachable'
  }, LOAD_TIMEOUT_MS)
}

/** Opens the document as it is stored, so what the editor could not save is gone then. */
async function retry(): Promise<void> {
  if (await isSavedOrGivenUp()) await open()
}

watch(state, (now) => {
  if (now === 'failed') problem.value = 'failed'
  if (now === 'closed') problem.value = 'ended'
})

/** Back to the chat or the list the person came from. */
function goBack(): void {
  mayLeave = true
  if (window.history.state?.back) router.back()
  else void router.push({ name: 'files' })
}

async function leave(): Promise<void> {
  if (isLeaving) return
  isLeaving = true
  if (await isSavedOrGivenUp()) goBack()
  isLeaving = false
}

async function isSavedOrGivenUp(): Promise<boolean> {
  if (await save()) return true
  return confirm({
    title: t('files.editor.leaveTitle'),
    message: t('files.editor.leaveMessage'),
    confirmText: t('files.editor.leaveConfirm'),
    danger: true,
  })
}

async function download(kind: 'file' | 'pdf'): Promise<void> {
  if (!(await save())) {
    showError(t('files.editor.saveFailed'))
    return
  }
  try {
    if (kind === 'file') await filesService.downloadFile(props.fileId, fileName.value)
    else {
      const name = fileName.value.replace(/\.[^.]+$/, '')
      await filesService.exportFile(props.fileId, 'pdf', `${name}.pdf`)
    }
  } catch {
    showError(t(kind === 'file' ? 'files.downloadFailed' : 'files.exportFailed'))
  }
}

/** A closed or reloaded tab waits for nobody, so the browser asks while the save is on its way. */
function onBeforeUnload(event: BeforeUnloadEvent): void {
  if (!isUnstored.value) return
  event.preventDefault()
  void save()
}

async function mayGo(): Promise<boolean> {
  return mayLeave || (await isSavedOrGivenUp())
}

onBeforeRouteLeave(mayGo)
/** Another file in the address: the page stays, this editor goes. */
onBeforeRouteUpdate(mayGo)
onMounted(() => {
  window.addEventListener('beforeunload', onBeforeUnload)
  void open()
})
onUnmounted(() => {
  window.removeEventListener('beforeunload', onBeforeUnload)
  clearTimeout(loadTimer)
})
</script>
