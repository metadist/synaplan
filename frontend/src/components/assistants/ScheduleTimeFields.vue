<template>
  <div class="grid gap-3 @sm:grid-cols-2 @xl:grid-cols-3">
    <label class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.triggers.scheduleRun') }}</span>
      <select v-model="unit" :class="FIELD" data-testid="select-schedule-unit">
        <option value="hour">{{ $t('assistants.triggers.everyHour') }}</option>
        <option value="day">{{ $t('assistants.triggers.everyDay') }}</option>
        <option value="weekday">{{ $t('assistants.triggers.everyWeekday') }}</option>
        <option value="week">{{ $t('assistants.triggers.everyWeek') }}</option>
        <option value="month">{{ $t('assistants.triggers.everyMonth') }}</option>
      </select>
    </label>
    <label v-if="unit === 'week'" class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.triggers.onDay') }}</span>
      <select v-model="on" :class="FIELD" data-testid="select-schedule-on">
        <option v-for="day in WEEK" :key="day" :value="day">
          {{ $t(`assistants.triggers.${day}`) }}
        </option>
      </select>
    </label>
    <label v-if="unit === 'month'" class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.triggers.onMonthDay') }}</span>
      <select v-model="on" :class="FIELD" data-testid="select-schedule-month-day">
        <option v-for="day in 31" :key="day" :value="String(day)">{{ day }}</option>
      </select>
    </label>
    <label v-if="unit !== 'hour'" class="block">
      <span class="txt-secondary text-sm">{{ $t('assistants.triggers.atTime') }}</span>
      <input v-model="at" type="time" required :class="FIELD" data-testid="input-schedule-at" />
    </label>
    <p
      v-if="unit === 'month' && Number(on) > 28"
      class="col-span-full txt-secondary text-sm"
      data-testid="text-schedule-short-months"
    >
      {{ $t('assistants.triggers.shortMonths') }}
    </p>
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { WEEKDAYS, type ScheduleTime } from '@/utils/agentTriggerText'

const FIELD =
  'mt-1 w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]'
const WEEK = [...WEEKDAYS.slice(1), WEEKDAYS[0]]
const FIRST_DAY = { hour: '', day: '', weekday: '', week: 'monday', month: '1' } as const

/** When a schedule runs, in the choices a person has. The card around it is the `@container`. */
const time = defineModel<ScheduleTime>({ required: true })

const unit = computed({
  get: () => time.value.unit,
  set: (unit: ScheduleTime['unit']) => {
    time.value = { unit, on: FIRST_DAY[unit], at: time.value.at || '08:00' }
  },
})
const on = computed({
  get: () => time.value.on,
  set: (on: string) => {
    time.value = { ...time.value, on }
  },
})
const at = computed({
  get: () => time.value.at,
  set: (at: string) => {
    time.value = { ...time.value, at }
  },
})
</script>
