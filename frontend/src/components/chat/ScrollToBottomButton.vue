<template>
  <!-- A strip without height above the composer, so the button can ask for the
       width of the chat instead of the window. In a narrow chat the middle is
       where an approval card has its buttons; the right edge is free there.
       No z-index: the composer comes after it, so its menus open over it. -->
  <div class="@container absolute inset-x-0 bottom-full" data-testid="chat-jump-anchor">
    <Transition
      enter-active-class="transition-opacity duration-150 ease-out"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition-opacity duration-100 ease-in"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <button
        v-if="visible"
        type="button"
        class="surface-card hover-surface absolute right-4 bottom-0 mb-3 flex h-11 w-11 items-center justify-center !rounded-full shadow-md txt-primary touch-manipulation focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--brand)] @3xl:right-auto @3xl:left-1/2 @3xl:-translate-x-1/2"
        :aria-label="t('scrollToBottom')"
        data-testid="btn-scroll-to-bottom"
        @click="emit('jump')"
      >
        <ArrowDownIcon class="h-5 w-5" aria-hidden="true" />
      </button>
    </Transition>
  </div>
</template>

<script setup lang="ts">
import { ArrowDownIcon } from '@heroicons/vue/24/outline'
import { useI18n } from 'vue-i18n'

defineProps<{
  visible: boolean
}>()

const emit = defineEmits<{
  jump: []
}>()

const { t } = useI18n()
</script>
