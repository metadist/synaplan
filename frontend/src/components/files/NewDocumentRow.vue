<template>
  <div
    id="new-document-row"
    class="mt-3 pt-3 border-t border-light-border/20 dark:border-dark-border/5 flex flex-col gap-2"
    data-testid="new-document-row"
  >
    <div
      class="grid grid-cols-3 gap-2 sm:flex sm:flex-wrap"
      role="radiogroup"
      :aria-label="$t('files.newDocument.kindLabel')"
      @keydown="onKindKey"
    >
      <button
        v-for="option in KINDS"
        :key="option.kind"
        type="button"
        role="radio"
        :aria-checked="kind === option.kind"
        :tabindex="kind === option.kind ? 0 : -1"
        :disabled="busy"
        class="flex flex-col sm:flex-row items-center justify-center gap-1 sm:gap-1.5 rounded-xl px-2 sm:px-4 py-2 min-h-[44px] text-xs sm:text-sm text-center txt-primary transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] disabled:opacity-50"
        :class="
          kind === option.kind
            ? 'bg-[var(--brand-alpha-light)] ring-2 ring-[var(--brand)]'
            : 'surface-card hover:bg-[var(--brand-alpha-light)]'
        "
        :data-testid="`btn-new-document-kind-${option.kind}`"
        @click="kind = option.kind"
      >
        <Icon :icon="option.icon" class="w-4 h-4 shrink-0" aria-hidden="true" />
        <span class="min-w-0 leading-tight">{{ $t(`files.newDocument.kind.${option.kind}`) }}</span>
      </button>
    </div>
    <div class="flex flex-col sm:flex-row sm:items-center gap-2">
      <input
        ref="nameInput"
        v-model="name"
        type="text"
        :maxlength="MAX_NAME_LENGTH"
        :disabled="busy"
        :placeholder="defaultName"
        :aria-label="$t('files.newDocument.nameLabel')"
        class="min-w-0 flex-1 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:ring-2 focus:ring-[var(--brand)] focus:outline-none disabled:opacity-50"
        data-testid="input-new-document-name"
        @keyup.enter="create"
        @keyup.esc="close"
      />
      <div class="flex items-center gap-2 sm:shrink-0">
        <button
          type="button"
          :disabled="busy"
          class="btn-primary px-4 py-2.5 text-sm font-medium flex items-center gap-1.5 disabled:opacity-40 disabled:cursor-not-allowed"
          data-testid="btn-new-document-create"
          @click="create"
        >
          <Icon
            :icon="busy ? 'mdi:loading' : 'heroicons:pencil-square'"
            :class="['w-4 h-4', busy && 'animate-spin']"
            aria-hidden="true"
          />
          {{ $t('files.newDocument.create') }}
        </button>
        <button
          type="button"
          :disabled="busy"
          class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50"
          data-testid="btn-new-document-cancel"
          @click="close"
        >
          {{ $t('common.cancel') }}
        </button>
      </div>
    </div>
    <p class="text-xs txt-secondary flex items-start gap-1.5">
      <Icon icon="heroicons:information-circle" class="w-3.5 h-3.5 mt-0.5 shrink-0" />
      <span>{{ $t('files.newDocument.hint') }}</span>
    </p>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { Icon } from '@iconify/vue'
import { useFileRefusal } from '@/composables/useFileRefusal'
import { createOfficeDocument, type OfficeDocumentKind } from '@/services/api/officeDocumentsApi'
import { previewIconForName } from '@/services/filePreview'

/**
 * Makes an empty Word, Excel or PowerPoint file in the folder uploads go to,
 * and opens it in the office editor. Without a name it gets the one the
 * field shows.
 */
const props = defineProps<{
  /** The folder of the library, or '' for none. */
  folder: string
}>()

const emit = defineEmits<{
  close: []
}>()

/** As the server allows (`NewOfficeDocument::MAX_NAME_LENGTH`). */
const MAX_NAME_LENGTH = 100
const KINDS: { kind: OfficeDocumentKind; icon: string }[] = (['docx', 'xlsx', 'pptx'] as const).map(
  (kind) => ({ kind, icon: previewIconForName(`new.${kind}`) })
)
const STEPS: Record<string, number> = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }

const { t } = useI18n()
const router = useRouter()
const { sayRequest } = useFileRefusal()

/** True while the file is being made. The toolbar keeps the row open until then. */
const busy = defineModel<boolean>('busy', { default: false })
const kind = ref<OfficeDocumentKind>('docx')
const name = ref('')
let isGone = false
const nameInput = ref<HTMLInputElement>()
const defaultName = computed(() => t(`files.newDocument.defaultName.${kind.value}`))

onMounted(() => nextTick(() => nameInput.value?.focus()))
// Before it is gone: an event after that reaches nobody.
onBeforeUnmount(() => {
  isGone = true
  busy.value = false
})

/** As in every group of radio buttons: Tab reaches the chosen one, the arrows choose. */
function onKindKey(event: KeyboardEvent): void {
  const step = STEPS[event.key]
  if (!step) return
  event.preventDefault()
  const chosen = KINDS.findIndex((option) => option.kind === kind.value)
  const next = (chosen + step + KINDS.length) % KINDS.length
  kind.value = KINDS[next].kind
  const radios = (event.currentTarget as HTMLElement).querySelectorAll<HTMLElement>(
    '[role="radio"]'
  )
  radios[next]?.focus()
}

function close(): void {
  if (!busy.value) emit('close')
}

async function create(): Promise<void> {
  if (busy.value) return
  busy.value = true
  try {
    const file = await createOfficeDocument(
      kind.value,
      name.value.trim() || defaultName.value,
      props.folder
    )
    // The person left the library meanwhile: the file is there, and they are not taken away from where they are.
    if (isGone) return
    emit('close')
    await router.push({ name: 'file-edit', params: { id: file.id } })
  } catch (error) {
    if (!isGone) sayRequest(error, 'files.newDocument.failed')
  } finally {
    busy.value = false
  }
}
</script>
