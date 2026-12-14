<template>
  <span v-if="moment" class="inline-flex flex-col" data-testid="user-last-active">
    <time :datetime="moment.toISOString()" :title="formatDateTime(moment)" class="txt-primary">
      {{ formatRelativeTime(moment) }}
    </time>
    <span v-if="channel" class="text-xs txt-secondary">{{ channel }}</span>
  </span>
  <span
    v-else-if="at === null"
    class="txt-secondary"
    :title="$t('admin.users.lastActiveNeverHint')"
    data-testid="user-last-active-never"
  >
    {{ $t('admin.users.lastActiveNever') }}
  </span>
  <span v-else class="txt-secondary">—</span>
</template>

<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDateFormat } from '@/composables/useDateFormat'

const props = defineProps<{
  /** Unix time; null when the account was never active, absent when the server does not say. */
  at?: number | null
  via?: string | null
}>()

const { t, te } = useI18n()
const { formatDateTime, formatRelativeTime } = useDateFormat()

const moment = computed(() => (typeof props.at === 'number' ? new Date(props.at * 1000) : null))
const channel = computed(() => {
  const key = `admin.users.lastActiveVia.${props.via ?? ''}`
  return props.via && te(key) ? t(key) : ''
})
</script>
