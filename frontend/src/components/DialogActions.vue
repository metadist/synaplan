<script setup lang="ts">
import type { DialogState } from '@/composables/useDialog'

/** The buttons of a dialog. */
defineProps<{
  dialog: DialogState
  confirmDisabled: boolean
}>()

const emit = defineEmits<{
  cancel: []
  extra: []
  confirm: []
}>()
</script>

<template>
  <!-- Three choices do not fit one line of a phone; stacked they stay equally wide. -->
  <div
    class="flex gap-3 justify-end pt-2"
    :class="dialog.extraText ? 'max-sm:flex-col' : 'max-sm:flex-wrap'"
  >
    <button
      v-if="dialog.type !== 'alert'"
      class="px-4 py-2 rounded-xl border border-light-border/30 dark:border-dark-border/20 txt-secondary hover:bg-black/5 dark:hover:bg-white/5 transition-all text-sm font-medium"
      data-testid="btn-dialog-cancel"
      @click="emit('cancel')"
    >
      {{ dialog.cancelText }}
    </button>
    <button
      v-if="dialog.extraText"
      class="btn-danger px-4 py-2 rounded-xl text-sm font-medium"
      data-testid="btn-dialog-extra"
      @click="emit('extra')"
    >
      {{ dialog.extraText }}
    </button>
    <button
      :class="[
        'px-4 py-2 rounded-xl text-sm font-medium transition-all disabled:opacity-50 disabled:cursor-not-allowed',
        dialog.danger ? 'bg-red-500 hover:bg-red-600 text-white' : 'btn-primary',
      ]"
      :disabled="confirmDisabled"
      data-testid="btn-dialog-confirm"
      @click="emit('confirm')"
    >
      {{ dialog.confirmText }}
    </button>
  </div>
</template>
