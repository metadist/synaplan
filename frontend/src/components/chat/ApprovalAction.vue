<script setup lang="ts">
import { computed } from 'vue'
import { useApprovalAction, type AskedAction } from '@/composables/useApprovalAction'
import ApprovalValue from './ApprovalValue.vue'

/**
 * The action of an approval and everything it was given. The values are what
 * the person approves, so they show as they stand: no Markdown, no links.
 */
const props = defineProps<{ action: AskedAction }>()

const { actionTitle, actionFields, actionDetails } = useApprovalAction()

const title = computed(() => actionTitle(props.action))
const fields = computed(() => actionFields(props.action))
const details = computed(() => actionDetails(props.action))
</script>

<template>
  <div class="space-y-2">
    <p v-if="title" class="txt-primary font-semibold break-words" data-testid="approval-title">
      {{ title }}
    </p>
    <dl v-if="fields.length > 0" class="space-y-2 text-sm" data-testid="approval-fields">
      <div v-for="field in fields" :key="field.name" :data-testid="`approval-field-${field.name}`">
        <dt class="text-xs txt-secondary break-words">{{ field.label }}</dt>
        <dd v-if="field.values.length === 0" class="txt-secondary">
          {{ $t('approvals.emptyField') }}
        </dd>
        <dd
          v-for="(value, index) in field.values"
          :key="index"
          :class="[
            value === '' ? 'txt-secondary' : 'txt-primary',
            { 'font-mono text-xs': field.name === 'code' },
          ]"
        >
          <template v-if="value === ''">{{ $t('approvals.emptyField') }}</template>
          <ApprovalValue v-else :value="value" />
        </dd>
      </div>
    </dl>
    <div
      v-if="details"
      class="txt-primary"
      :class="title ? 'text-sm' : 'font-medium'"
      data-testid="approval-preview"
    >
      <ApprovalValue :value="details" />
    </div>
  </div>
</template>
