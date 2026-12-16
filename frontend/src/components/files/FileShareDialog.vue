<template>
  <Teleport to="#app">
    <Transition name="modal">
      <div
        v-if="isOpen"
        class="modal-overlay fixed inset-0 z-[110] flex items-center justify-center bg-black/50 backdrop-blur-sm p-4"
        data-testid="modal-file-share"
        @click.self="close"
      >
        <div
          ref="panel"
          class="modal-panel surface-elevated w-full max-w-lg p-6 overflow-y-auto scroll-thin"
          role="dialog"
          aria-modal="true"
          aria-labelledby="file-share-title"
        >
          <div class="flex items-start justify-between gap-3 mb-1">
            <h2 id="file-share-title" class="text-lg font-semibold txt-primary min-w-0 break-words">
              {{ $t('files.share.title', { name: filename }) }}
            </h2>
            <button
              ref="closeButton"
              type="button"
              class="icon-ghost shrink-0"
              data-testid="btn-file-share-close"
              :aria-label="$t('common.close')"
              @click="close"
            >
              <XMarkIcon class="w-5 h-5" />
            </button>
          </div>
          <p class="text-sm txt-secondary">{{ $t('files.share.hint') }}</p>

          <p v-if="loading" class="mt-5 text-sm txt-secondary" data-testid="file-share-loading">
            {{ $t('files.share.loading') }}
          </p>

          <p
            v-else-if="loadFailed"
            class="mt-5 text-sm text-red-600 dark:text-red-400"
            data-testid="file-share-error"
          >
            {{ $t('files.share.loadFailed') }}
          </p>

          <div v-else-if="activeUrl" class="mt-5 space-y-3" data-testid="file-share-active">
            <label for="file-share-url" class="block text-sm font-medium txt-primary">
              {{ $t('files.share.activeLabel') }}
            </label>
            <div class="flex flex-col sm:flex-row gap-2">
              <input
                id="file-share-url"
                ref="urlInput"
                :value="activeUrl"
                readonly
                class="flex-1 min-w-0 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:ring-2 focus:ring-[var(--brand)] focus:outline-none"
                data-testid="file-share-url"
                @focus="($event.target as HTMLInputElement).select()"
              />
              <button
                type="button"
                class="btn-secondary px-4 py-2.5 text-sm font-medium shrink-0"
                data-testid="btn-file-share-copy"
                @click="copy"
              >
                {{ $t('files.share.copy') }}
              </button>
            </div>
            <p class="text-sm txt-secondary" data-testid="file-share-expiry">
              {{ expiryLine }}
            </p>
            <div class="flex justify-end pt-2">
              <button
                type="button"
                class="btn-danger px-4 py-2.5 rounded-xl text-sm font-medium"
                :disabled="busy"
                data-testid="btn-file-share-revoke"
                @click="revoke"
              >
                {{ $t('files.share.revoke') }}
              </button>
            </div>
          </div>

          <div v-else class="mt-5 space-y-3" data-testid="file-share-none">
            <ContentBlockedNotice v-if="blocked" kind="file" />
            <label for="file-share-days" class="block text-sm font-medium txt-primary">
              {{ $t('files.share.validFor') }}
            </label>
            <div class="flex flex-col sm:flex-row gap-2">
              <select
                id="file-share-days"
                ref="daysSelect"
                v-model.number="days"
                :disabled="blocked"
                class="flex-1 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:ring-2 focus:ring-[var(--brand)] focus:outline-none"
                data-testid="file-share-days"
              >
                <option v-for="option in DAY_OPTIONS" :key="option" :value="option">
                  {{ $t('files.share.days', option) }}
                </option>
              </select>
              <button
                type="button"
                class="btn-primary px-4 py-2.5 text-sm font-medium shrink-0"
                :disabled="busy || blocked"
                data-testid="btn-file-share-create"
                @click="create"
              >
                {{ $t('files.share.create') }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, toRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { useDialog } from '@/composables/useDialog'
import { useModalFocus } from '@/composables/useModalFocus'
import { useNotification } from '@/composables/useNotification'
import { getShareInfo, shareFile, unshareFile } from '@/services/filesService'
import { useConfigStore } from '@/stores/config'
import { ApiError } from '@/services/api/httpClient'
import { CONTENT_BLOCKED } from '@/services/api/moderationApi'
import ContentBlockedNotice from '@/components/feedback/ContentBlockedNotice.vue'

/**
 * The public link of one file: anyone with the address downloads the file
 * without signing in, until it ends or the owner revokes it.
 */
const props = defineProps<{
  isOpen: boolean
  fileId: number | null
  filename: string
}>()

const emit = defineEmits<{
  close: []
  changed: []
}>()

const DAY_OPTIONS = [1, 7, 30] as const

const { t, locale } = useI18n()
const { confirm } = useDialog()
const { error: showError, success: showSuccess } = useNotification()
const config = useConfigStore()

const loading = ref(false)
const loadFailed = ref(false)
const busy = ref(false)
/** An operator removed this file from sharing after a report. */
const blocked = ref(false)
const days = ref<number>(7)
const path = ref<string | null>(null)
const expiresAt = ref<number | null>(null)
const panel = ref<HTMLElement | null>(null)
const closeButton = ref<HTMLButtonElement | null>(null)
const urlInput = ref<HTMLInputElement | null>(null)
const daysSelect = ref<HTMLSelectElement | null>(null)
const confirmingRevoke = ref(false)

/**
 * The server gives the path on the origin that serves the API. A relative
 * API base (the app and the API on one origin) gets this page's origin, so
 * the copied link works outside the app.
 */
const activeUrl = computed(() => {
  if (!path.value) return null
  const base = config.apiBaseUrl.replace(/\/$/, '')
  const origin = /^https?:\/\//i.test(base) ? base : window.location.origin + base
  return origin + path.value
})

const expiryLine = computed(() =>
  expiresAt.value === null
    ? t('files.share.noEnd')
    : t('files.share.validUntil', {
        date: new Date(expiresAt.value * 1000).toLocaleString(locale.value, {
          dateStyle: 'medium',
          timeStyle: 'short',
        }),
      })
)

/** The share state as the server gives it, from the generated schema. */
type ShareState = Pick<
  Awaited<ReturnType<typeof getShareInfo>>,
  'is_public' | 'share_url' | 'expires_at'
> & { is_expired?: boolean }

const show = (link: ShareState) => {
  const live = link.is_public && !link.is_expired && !!link.share_url
  path.value = live ? link.share_url : null
  expiresAt.value = live ? link.expires_at : null
}

const load = async () => {
  if (props.fileId === null) return
  loading.value = true
  loadFailed.value = false
  try {
    const info = await getShareInfo(props.fileId)
    show(info)
    blocked.value = info.share_blocked === true
  } catch {
    loadFailed.value = true
  } finally {
    loading.value = false
  }
}

watch(
  () => [props.isOpen, props.fileId] as const,
  ([open]) => {
    if (open) {
      path.value = null
      blocked.value = false
      days.value = 7
      void load()
    }
  },
  { immediate: true }
)

const create = async () => {
  if (props.fileId === null || busy.value) return
  busy.value = true
  try {
    show(await shareFile(props.fileId, days.value))
    showSuccess(t('files.share.created'))
    emit('changed')
    // The Create button is gone now; focus goes to the link it made.
    await nextTick()
    urlInput.value?.focus()
  } catch (err) {
    if (err instanceof ApiError && err.code === CONTENT_BLOCKED) {
      blocked.value = true
      // The form is switched off now; focus stays in the dialog, on the one button left.
      await nextTick()
      closeButton.value?.focus()
      return
    }
    showError(t('files.share.createFailed'))
  } finally {
    busy.value = false
  }
}

const copy = async () => {
  if (!activeUrl.value) return
  try {
    await navigator.clipboard.writeText(activeUrl.value)
    showSuccess(t('files.share.copied'))
  } catch {
    showError(t('files.share.copyFailed'))
  }
}

const revoke = async () => {
  if (props.fileId === null || busy.value) return
  confirmingRevoke.value = true
  const ok = await confirm({
    title: t('files.share.revokeTitle'),
    message: t('files.share.revokeMessage', { name: props.filename }),
    confirmText: t('files.share.revoke'),
    danger: true,
  }).finally(() => {
    confirmingRevoke.value = false
  })
  if (!ok) return
  busy.value = true
  try {
    await unshareFile(props.fileId)
    path.value = null
    expiresAt.value = null
    showSuccess(t('files.share.revoked'))
    emit('changed')
    // The Revoke button is gone now; focus goes to the form that replaced it.
    await nextTick()
    daysSelect.value?.focus()
  } catch {
    showError(t('files.share.revokeFailed'))
  } finally {
    busy.value = false
  }
}

const close = () => emit('close')

// The revoke confirmation opens on top and owns the keyboard while it is open.
useModalFocus(panel, toRef(props, 'isOpen'), close, { paused: () => confirmingRevoke.value })

watch(
  () => props.isOpen,
  async (isOpen) => {
    if (!isOpen) return
    await nextTick()
    closeButton.value?.focus()
  }
)
</script>
