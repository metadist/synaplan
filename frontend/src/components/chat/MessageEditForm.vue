<template>
  <div class="space-y-2" data-testid="message-edit-form">
    <textarea
      ref="field"
      v-model="draft"
      class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
      rows="3"
      :aria-label="t('chatMessage.edit')"
      data-testid="input-message-edit"
      @paste="keepCommandOut"
      @beforeinput="keepCommandOut"
    />
    <div class="flex gap-2">
      <button
        type="button"
        class="btn-primary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
        data-testid="btn-message-edit-save"
        @click="save"
      >
        {{ t('chatMessage.editSave') }}
      </button>
      <button
        type="button"
        class="btn-secondary inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium"
        data-testid="btn-message-edit-cancel"
        @click="emit('cancel')"
      >
        {{ t('chatMessage.editCancel') }}
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { insertedText, insertsWebSearch, withoutSearchCommand } from '@/utils/pastedContent'

const props = defineProps<{ text: string }>()
const emit = defineEmits<{ save: [text: string]; cancel: [] }>()

const { t } = useI18n()
const field = ref<HTMLTextAreaElement | null>(null)
const draft = ref(props.text)

// The button that opened the form is gone, so typing has to go somewhere:
// into the field, after the last word.
onMounted(() => {
  const end = draft.value.length
  field.value?.focus()
  field.value?.setSelectionRange(end, end)
})

/** What is pasted never asks for the web: at the start of the message it goes in without /search. */
function keepCommandOut(event: Event): void {
  const area = field.value
  if (!area || !event.cancelable || !insertsWebSearch(event)) return
  event.preventDefault()
  const text = withoutSearchCommand(insertedText(event))
  area.setRangeText(text, area.selectionStart, area.selectionEnd, 'end')
  draft.value = area.value
}

function save(): void {
  const text = draft.value.trim()
  if (text !== '') emit('save', text)
}
</script>
