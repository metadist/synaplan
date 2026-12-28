<template>
  <div v-if="calendar.on.value" class="mb-4 space-y-2" data-testid="section-project-calendar-files">
    <button
      type="button"
      class="btn-secondary flex w-full items-center justify-center gap-2 border-dashed px-4 py-2.5 text-sm font-medium"
      data-testid="btn-project-calendar-file"
      @click="input?.click()"
    >
      <CalendarDaysIcon class="h-5 w-5 flex-shrink-0" aria-hidden="true" />
      <!-- Nothing can be dropped with a finger. -->
      <span class="[@media(pointer:coarse)]:hidden">{{ $t('projects.calendarFile.drop') }}</span>
      <span class="hidden [@media(pointer:coarse)]:inline">
        {{ $t('projects.calendarFile.choose') }}
      </span>
    </button>
    <input
      ref="input"
      type="file"
      accept=".ics,text/calendar"
      multiple
      class="sr-only"
      tabindex="-1"
      aria-hidden="true"
      data-testid="input-project-calendar-file"
      @change="onPicked"
    />

    <!-- Always there: a screen reader only announces a region it already knows. -->
    <div role="status" data-testid="text-project-calendar-files">
      <p v-if="calendar.reading.value" class="flex items-center gap-2 text-sm txt-secondary">
        <Icon icon="mdi:loading" class="h-4 w-4 animate-spin" aria-hidden="true" />
        {{ $t('projects.files.reading') }}
      </p>
      <div
        v-for="line in calendar.lines.value"
        :key="line.id"
        class="flex items-start gap-2 text-sm"
        :data-testid="`text-project-calendar-file-${line.outcome}`"
      >
        <p
          class="min-w-0 flex-1 break-words py-1.5"
          :class="refused(line) ? 'text-red-600 dark:text-red-400' : 'txt-secondary'"
        >
          {{ line.name }}: {{ $t(`projects.calendarFile.${line.outcome}`) }}
        </p>
        <button
          type="button"
          class="icon-ghost inline-flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg"
          :aria-label="$t('common.close')"
          data-testid="btn-project-calendar-file-close"
          @click="calendar.dismiss(line.id)"
        >
          <XMarkIcon class="h-5 w-5" aria-hidden="true" />
        </button>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { CalendarDaysIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { useNotification } from '@/composables/useNotification'
import type { CalendarFileLine, ProjectCalendarFiles } from '@/composables/useProjectCalendarFiles'

/**
 * The place on the Calendar tab to drop or choose a calendar file, and what
 * came of the ones added there. Absent where calendar files are off.
 */
const props = defineProps<{ calendar: ProjectCalendarFiles }>()

const { t } = useI18n()
const { error } = useNotification()
const input = ref<HTMLInputElement | null>(null)

const refused = (line: CalendarFileLine): boolean =>
  line.outcome === 'unreadable' || line.outcome === 'tooMany' || line.outcome === 'full'

function onPicked(): void {
  const field = input.value
  if (!field) return
  const files = Array.from(field.files ?? [])
  // A file picker can be told to show other files too.
  if (files.length > 0 && !props.calendar.take({ files, folders: 0 })) {
    error(t('projects.calendarFile.unreadable'))
  }
  // The same file can be chosen again.
  field.value = ''
}
</script>
