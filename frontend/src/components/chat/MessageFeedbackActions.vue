<template>
  <button
    v-if="showFalsePositive"
    type="button"
    class="icon-ghost relative inline-flex h-8 w-8 items-center justify-center disabled:cursor-not-allowed"
    :disabled="falsePositiveDisabled"
    :aria-label="t('feedback.falsePositive.button')"
    :title="t('feedback.falsePositive.button')"
    data-testid="btn-message-false-positive"
    @click="emit('false-positive')"
  >
    <!-- Dim the glyph, not the button: .icon-ghost pins its own opacity. -->
    <HandThumbDownIcon
      :class="['w-4 h-4 stroke-2', falsePositiveDisabled && 'opacity-50']"
      aria-hidden="true"
    />
    <LockClosedIcon
      v-if="guest"
      class="w-3 h-3 text-amber-600 dark:text-amber-400 absolute -top-0.5 -right-0.5"
      aria-hidden="true"
    />
  </button>
  <button
    v-if="showReport"
    type="button"
    class="icon-ghost inline-flex h-8 w-8 items-center justify-center"
    :aria-label="t('moderation.report.button')"
    :title="t('moderation.report.button')"
    data-testid="btn-message-report"
    @click="emit('report')"
  >
    <FlagIcon class="w-4 h-4 stroke-2" aria-hidden="true" />
  </button>
</template>

<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { FlagIcon, HandThumbDownIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

/**
 * "Not correct" and "Report" as plain icons in a reply's action row. Both
 * open their own dialog, so a click never acts on its own; Report stays one
 * tap away (Apple guideline 1.2).
 */
defineProps<{
  showFalsePositive: boolean
  showReport: boolean
  falsePositiveDisabled: boolean
  guest?: boolean
}>()

const emit = defineEmits<{
  'false-positive': []
  report: []
}>()

const { t } = useI18n()
</script>
