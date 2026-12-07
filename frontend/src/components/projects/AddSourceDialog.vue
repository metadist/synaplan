<template>
  <Teleport :to="teleportTarget">
    <div
      v-if="open"
      class="modal-overlay fixed inset-0 bg-black/50 z-[10000] flex items-center justify-center p-2 sm:p-4"
      data-testid="modal-project-add-source"
      @click.self="close"
    >
      <div
        ref="panel"
        class="modal-panel surface-card rounded-2xl shadow-2xl max-w-lg w-full overflow-y-auto scroll-thin focus:outline-none"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        tabindex="-1"
        @click.stop
      >
        <div
          class="flex items-center justify-between p-4 sm:p-6 border-b border-light-border/10 dark:border-dark-border/10"
        >
          <h3 :id="titleId" class="text-base sm:text-lg font-semibold txt-primary">
            {{ $t(`projects.files.newMenu.${kind}`) }}
          </h3>
          <button
            type="button"
            class="icon-ghost inline-flex h-9 w-9 items-center justify-center rounded-lg"
            :aria-label="$t('common.close')"
            data-testid="btn-project-add-source-close"
            @click="close"
          >
            <XMarkIcon class="h-5 w-5" aria-hidden="true" />
          </button>
        </div>

        <form class="p-4 sm:p-6 space-y-4" @submit.prevent="submit">
          <div v-if="kind === 'link'" class="space-y-2">
            <label class="block text-sm font-medium txt-primary" :for="urlId">
              {{ $t('projects.files.add.linkLabel') }}
            </label>
            <input
              :id="urlId"
              v-model="url"
              type="url"
              inputmode="url"
              autocomplete="off"
              maxlength="2048"
              placeholder="https://"
              class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
              data-testid="input-project-source-url"
            />
            <p class="text-xs txt-secondary">{{ $t('projects.files.add.linkHint') }}</p>
          </div>

          <div v-else class="space-y-3">
            <div class="space-y-2">
              <label class="block text-sm font-medium txt-primary" :for="textTitleId">
                {{ $t('projects.files.add.textTitleLabel') }}
              </label>
              <input
                :id="textTitleId"
                v-model="textTitle"
                type="text"
                maxlength="200"
                autocomplete="off"
                class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
                data-testid="input-project-source-text-title"
              />
            </div>
            <div class="space-y-2">
              <label class="block text-sm font-medium txt-primary" :for="textBodyId">
                {{ $t('projects.files.add.textLabel') }}
              </label>
              <textarea
                :id="textBodyId"
                v-model="textBody"
                rows="6"
                class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
                data-testid="input-project-source-text"
              ></textarea>
            </div>
          </div>

          <p
            v-if="errorMessage"
            class="text-sm text-red-600 dark:text-red-400"
            role="alert"
            data-testid="text-project-add-source-error"
          >
            {{ errorMessage }}
          </p>

          <div class="flex justify-end gap-2 pt-2">
            <button
              type="button"
              class="btn-secondary px-4 py-2.5 text-sm font-medium"
              data-testid="btn-project-add-source-cancel"
              @click="close"
            >
              {{ $t('common.cancel') }}
            </button>
            <button
              type="submit"
              class="btn-primary px-4 py-2.5 text-sm font-medium"
              :disabled="!canSubmit || busy"
              data-testid="btn-project-add-source-submit"
            >
              {{ busy ? $t('projects.files.add.adding') : $t('projects.files.add.submit') }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </Teleport>
</template>

<script setup lang="ts">
import { computed, nextTick, ref, toRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { XMarkIcon } from '@heroicons/vue/24/outline'
import { useFullscreenTeleportTarget } from '@/composables/useFullscreenTeleportTarget'
import { projectsApi, type AddSourcesResult } from '@/services/api/projectsApi'
import { ApiError } from '@/services/api/httpClient'
import { useEscapeKey } from '@/composables/useEscapeKey'

/** Files come in through the upload; this dialog takes a link or a text. */
type Kind = 'link' | 'text'

const props = defineProps<{
  open: boolean
  projectId: string
  kind: Kind
}>()

const emit = defineEmits<{
  close: []
  added: [result: AddSourcesResult]
}>()

const { t } = useI18n()
const { teleportTarget } = useFullscreenTeleportTarget()

const uid = useId()
const titleId = `project-add-source-title-${uid}`
const urlId = `project-add-source-url-${uid}`
const textTitleId = `project-add-source-text-title-${uid}`
const textBodyId = `project-add-source-text-body-${uid}`

const url = ref('')
const textTitle = ref('')
const textBody = ref('')
const busy = ref(false)
const errorMessage = ref('')
const panel = ref<HTMLElement | null>(null)

const canSubmit = computed(() => {
  if (props.kind === 'link') return /^https?:\/\/\S+$/i.test(url.value.trim())
  return textTitle.value.trim() !== '' && textBody.value.trim() !== ''
})

function reset(): void {
  url.value = ''
  textTitle.value = ''
  textBody.value = ''
  errorMessage.value = ''
  busy.value = false
}

watch(
  () => props.open,
  async (isOpen) => {
    if (!isOpen) return
    reset()
    await nextTick()
    const first = panel.value?.querySelector<HTMLElement>('input, textarea') ?? panel.value
    first?.focus()
  }
)

function close(): void {
  if (!busy.value) emit('close')
}

useEscapeKey(close, toRef(props, 'open'))

async function submit(): Promise<void> {
  if (!canSubmit.value || busy.value) return
  busy.value = true
  errorMessage.value = ''
  try {
    let result: AddSourcesResult
    if (props.kind === 'link') {
      result = await projectsApi.addSource(props.projectId, {
        type: 'link',
        url: url.value.trim(),
      })
    } else {
      result = await projectsApi.addSource(props.projectId, {
        type: 'text',
        title: textTitle.value.trim(),
        text: textBody.value,
      })
    }
    emit('added', result)
  } catch (error) {
    errorMessage.value = errorText(error)
  } finally {
    busy.value = false
  }
}

function errorText(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.status === 429) return t('projects.files.add.errorRate')
    if (error.status === 409) return error.message || t('projects.files.add.errorLimit')
    if (error.status === 422) return error.message || t('projects.files.add.errorInvalid')
  }
  return t('projects.files.add.errorGeneric')
}
</script>
