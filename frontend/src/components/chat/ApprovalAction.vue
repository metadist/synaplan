<script setup lang="ts">
import { computed } from 'vue'
import { useApprovalAction, type AskedAction } from '@/composables/useApprovalAction'

/**
 * The action of an approval and everything it was given. The values are what
 * the person approves, so they show as they stand: no Markdown, no links.
 */
const props = defineProps<{ action: AskedAction }>()

const { actionTitle, actionFields, actionDetails } = useApprovalAction()

/** A value that may scroll: the keyboard has to reach it. */
const isLong = (value: string) => value.length > 200 || value.split('\n').length > 8

const title = computed(() => actionTitle(props.action))
const fields = computed(() => actionFields(props.action))
const details = computed(() => actionDetails(props.action))
</script>

<template>
  <div class="space-y-2">
    <p v-if="title" class="txt-primary font-semibold break-words" data-testid="approval-title">
      {{ title }}
    </p>
    <dl
      v-if="fields.length > 0"
      class="space-y-2 text-sm max-h-[60vh] overflow-y-auto"
      data-testid="approval-fields"
    >
      <div v-for="field in fields" :key="field.name" :data-testid="`approval-field-${field.name}`">
        <dt class="text-xs txt-secondary break-words">{{ field.label }}</dt>
        <dd v-if="field.values.length === 0" class="txt-secondary">
          {{ $t('approvals.emptyField') }}
        </dd>
        <dd
          v-for="(value, index) in field.values"
          :key="index"
          class="whitespace-pre-wrap break-words max-h-42 overflow-y-auto"
          :class="[
            value === '' ? 'txt-secondary' : 'txt-primary',
            { 'font-mono text-xs': field.name === 'code' },
          ]"
          :tabindex="isLong(value) ? 0 : undefined"
        >
          {{ value === '' ? $t('approvals.emptyField') : value }}
        </dd>
      </div>
    </dl>
    <p
      v-if="details"
      class="txt-primary whitespace-pre-wrap break-words max-h-64 overflow-y-auto"
      :class="title ? 'text-sm' : 'font-medium'"
      data-testid="approval-preview"
    >
      {{ details }}
    </p>
  </div>
</template>
