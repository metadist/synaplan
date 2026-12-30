<template>
  <div class="@container space-y-4" data-testid="form-add-schedule">
    <div class="grid gap-3 @sm:grid-cols-2 @xl:grid-cols-3">
      <label class="block">
        <span class="txt-secondary text-sm">{{ $t('assistants.triggers.scheduleRun') }}</span>
        <select
          v-model="unit"
          class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="select-schedule-unit"
        >
          <option value="hour">{{ $t('assistants.triggers.everyHour') }}</option>
          <option value="day">{{ $t('assistants.triggers.everyDay') }}</option>
          <option value="weekday">{{ $t('assistants.triggers.everyWeekday') }}</option>
          <option value="week">{{ $t('assistants.triggers.everyWeek') }}</option>
          <option value="month">{{ $t('assistants.triggers.everyMonth') }}</option>
        </select>
      </label>
      <label v-if="unit === 'week'" class="block">
        <span class="txt-secondary text-sm">{{ $t('assistants.triggers.onDay') }}</span>
        <select
          v-model="on"
          class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="select-schedule-on"
        >
          <option v-for="day in weekdays" :key="day.value" :value="day.value">
            {{ day.label }}
          </option>
        </select>
      </label>
      <label v-if="unit === 'month'" class="block">
        <span class="txt-secondary text-sm">{{ $t('assistants.triggers.onMonthDay') }}</span>
        <select
          v-model="monthDay"
          class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="select-schedule-month-day"
        >
          <option v-for="day in 31" :key="day" :value="String(day)">{{ day }}</option>
        </select>
      </label>
      <label class="block">
        <span class="txt-secondary text-sm">{{ $t('assistants.triggers.atTime') }}</span>
        <input
          v-model="at"
          type="time"
          class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="input-schedule-at"
        />
      </label>
    </div>
    <p class="txt-secondary text-sm" data-testid="schedule-timezone">{{ timezoneMessage }}</p>
    <label class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.triggers.askItTo') }}</span>
      <textarea
        v-model="instruction"
        rows="3"
        class="mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="input-schedule-instruction"
      />
    </label>
    <DeliveryChoice v-model="delivery" />
    <p class="txt-secondary text-sm">{{ $t('assistants.triggers.scheduleHint') }}</p>
    <details class="txt-secondary text-sm">
      <summary class="cursor-pointer">{{ $t('assistants.triggers.advancedCron') }}</summary>
      <input
        v-model="cron"
        class="mt-2 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
        data-testid="input-schedule-cron"
      />
    </details>
    <div class="flex flex-wrap gap-2">
      <button
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        data-testid="btn-cancel-schedule"
        @click="emit('cancel')"
      >
        {{ $t('common.cancel') }}
      </button>
      <button
        type="button"
        class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
        :disabled="!canSave"
        data-testid="btn-save-schedule"
        @click="onSave"
      >
        {{ schedule ? $t('common.save') : $t('assistants.triggers.addSchedule') }}
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  ensureAccountTimezone,
  type EnsuredAccountTimezone,
} from '@/composables/useAccountTimezone'
import DeliveryChoice from '@/components/config/DeliveryChoice.vue'
import type { SavedTaskDeliveryChoice } from '@/services/api/savedTasksApi'
import { scheduleName, scheduleTime, type TriggerSchedule } from '@/utils/agentTriggerText'

const props = defineProps<{
  /** The schedule to change. Without one, the form makes a new one. */
  schedule?: TriggerSchedule
}>()

const emit = defineEmits<{
  cancel: []
  save: [payload: Record<string, unknown>]
}>()

const { t } = useI18n()
const time = props.schedule ? scheduleTime(props.schedule) : null
const unit = ref<'hour' | 'day' | 'weekday' | 'week' | 'month'>(time?.unit ?? 'week')
const on = ref(time?.unit === 'week' ? time.on : 'monday')
const monthDay = ref(time?.unit === 'month' ? time.on : '1')
const at = ref(time?.at || '08:00')
const instruction = ref(String(props.schedule?.instruction ?? ''))
const delivery = ref<SavedTaskDeliveryChoice>(
  props.schedule?.delivery === 'email' ? 'email' : 'chat'
)
// A cron line none of the choices above stands for is shown as it is.
const cron = ref(props.schedule && !time ? String(props.schedule.cron ?? '') : '')
const resolving = ref(true)
const ensured = ref<EnsuredAccountTimezone | null>(null)

/** A schedule keeps the time zone it was made for. */
const ownZone = String(props.schedule?.tz ?? '')
const zone = computed(() => ownZone || (ensured.value?.tz ?? ''))
const canSave = computed(() => instruction.value.trim() !== '' && zone.value !== '')
const timezoneMessage = computed(() => {
  if (ownZone) return t('assistants.triggers.timezoneHint', { tz: ownZone })
  if (resolving.value) return t('assistants.triggers.timezoneLoading')
  if (!ensured.value) return t('assistants.triggers.timezoneLoadFailed')
  if (ensured.value.source === 'device-unsaved') {
    return t('assistants.triggers.timezoneDeviceUnsaved', { tz: ensured.value.tz })
  }
  return t('assistants.triggers.timezoneHint', { tz: ensured.value.tz })
})

onMounted(() => {
  if (ownZone) return
  void ensureAccountTimezone().then((result) => {
    ensured.value = result
    resolving.value = false
  })
})

const weekdays = computed(() => [
  { value: 'monday', label: t('assistants.triggers.monday') },
  { value: 'tuesday', label: t('assistants.triggers.tuesday') },
  { value: 'wednesday', label: t('assistants.triggers.wednesday') },
  { value: 'thursday', label: t('assistants.triggers.thursday') },
  { value: 'friday', label: t('assistants.triggers.friday') },
  { value: 'saturday', label: t('assistants.triggers.saturday') },
  { value: 'sunday', label: t('assistants.triggers.sunday') },
])

function onSave(): void {
  if (!canSave.value || !zone.value) {
    return
  }
  const asked = instruction.value.trim()
  const before = props.schedule
  const payload: Record<string, unknown> = {
    allowUnattended: false,
    enabled: true,
    ...before,
    id: before?.id ?? `sch-${Math.random().toString(36).slice(2, 8)}`,
    name: before?.name && before.instruction === asked ? before.name : scheduleName(asked),
    tz: zone.value,
    instruction: asked,
    delivery: delivery.value,
  }
  delete payload.cron
  delete payload.every
  if (cron.value.trim()) {
    payload.cron = cron.value.trim()
  } else {
    payload.every = {
      unit: unit.value,
      on: unit.value === 'month' ? monthDay.value : on.value,
      at: at.value,
    }
  }
  emit('save', payload)
}
</script>
