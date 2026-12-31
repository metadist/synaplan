<template>
  <div class="flex flex-col gap-2 sm:flex-row sm:items-stretch">
    <div class="min-w-0 flex-1">
      <p v-if="label" class="text-xs font-medium txt-secondary mb-1">{{ label }}</p>
      <code
        class="block px-3 py-2.5 rounded-xl surface-chip txt-primary font-mono text-sm break-all select-all"
        :data-testid="`text-${id}`"
        >{{ text }}</code
      >
    </div>
    <button
      type="button"
      class="w-full sm:w-auto sm:self-end shrink-0 btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center justify-center gap-2"
      :aria-label="copied ? undefined : $t('common.copyNamed', { name: label ?? text })"
      :data-testid="`btn-copy-${id}`"
      @click="onCopy"
    >
      <CheckIcon v-if="copied" class="w-4 h-4" aria-hidden="true" />
      <ClipboardDocumentIcon v-else class="w-4 h-4" aria-hidden="true" />
      <span aria-live="polite">{{ copied ? $t('common.copied') : $t('common.copy') }}</span>
    </button>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckIcon, ClipboardDocumentIcon } from '@heroicons/vue/24/outline'
import { useCopyText } from '@/composables/useCopyText'
import { useNotification } from '@/composables/useNotification'

/** One line to paste somewhere else, such as a command, with its copy button. */
const props = defineProps<{
  /** Names the test ids `text-…` and `btn-copy-…`. */
  id: string
  text: string
  label?: string
}>()

const { t } = useI18n()
const { error: showError } = useNotification()
const { copiedId, copy } = useCopyText()

const copied = computed(() => copiedId.value === props.id)

async function onCopy(): Promise<void> {
  if (!(await copy(props.id, props.text))) showError(t('common.copyFailed'))
}
</script>
