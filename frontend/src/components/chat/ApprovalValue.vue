<script setup lang="ts">
import { computed, ref } from 'vue'

/**
 * One value a person approves, word for word: no Markdown, no links. A long
 * one starts cut and says so. A box that scrolls would not do: where the
 * scrollbar is hidden, its text seems to end where the box does.
 */
const props = defineProps<{ value: string }>()

const SHOWN_LINES = 8
const SHOWN_CHARS = 500

const whole = ref(false)
const start = computed(() =>
  [...props.value.split('\n').slice(0, SHOWN_LINES).join('\n')].slice(0, SHOWN_CHARS).join('')
)
const isLong = computed(() => start.value.length < props.value.length)
</script>

<template>
  <span class="whitespace-pre-wrap break-words">{{ whole ? value : start }}</span>
  <template v-if="isLong">
    <span v-if="!whole" class="txt-secondary" data-testid="approval-value-cut"> …</span>
    <button
      type="button"
      class="btn-secondary mt-1 flex items-center px-3 py-2 rounded-xl text-xs font-medium"
      :aria-expanded="whole"
      data-testid="btn-approval-value-whole"
      @click="whole = !whole"
    >
      {{ whole ? $t('approvals.showLess') : $t('approvals.showWhole') }}
    </button>
  </template>
</template>
