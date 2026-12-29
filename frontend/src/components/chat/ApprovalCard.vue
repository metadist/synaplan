<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useApprovalAction } from '@/composables/useApprovalAction'
import { useDialog } from '@/composables/useDialog'
import type { Approval } from '@/services/api/approvalsApi'

const props = defineProps<{
  approval: Approval
  canAlwaysAllow?: boolean
  showOpenContext?: boolean
}>()

const emit = defineEmits<{
  approved: [id: number]
  rejected: [id: number, reason: string]
  alwaysAllow: [id: number]
  openContext: [id: number]
}>()

const { t } = useI18n()
const { actionTitle, actionDetails } = useApprovalAction()
const dialog = useDialog()
const router = useRouter()

const isMcpTool = computed(() => props.approval.tool.startsWith('mcp:'))

// A built-in action gets a heading in the person's language; the line under it
// drops the raw name the server puts in front.
const title = computed(() => actionTitle(props.approval))
const details = computed(() => actionDetails(props.approval))
const connection = computed(() => props.approval.connection ?? null)

const openPermissions = () => {
  if (connection.value) void router.push(connection.value.permissions_path)
}

const expiresIn = computed(() => {
  const remaining = props.approval.expiresAt * 1000 - Date.now()
  if (remaining <= 0) return t('approvals.expired')
  const hours = Math.max(1, Math.round(remaining / 3600000))
  return t('approvals.expiresInHours', { hours }, hours)
})

const isPublishReview = computed(() => props.approval.tool === 'agent.publish')

const canDecide = computed(() => !isPublishReview.value || props.approval.canDecide === true)

const showAlwaysAllow = computed(
  () =>
    canDecide.value &&
    !isPublishReview.value &&
    props.canAlwaysAllow === true &&
    props.approval.canAlwaysAllow === true &&
    props.approval.sideEffect !== 'destructive'
)

// The button says what the click covers, and the line under it what it leaves
// out or where to take it back. The server offers it only where it is kept.
const alwaysAllowText = computed((): { label: string; hint: string | null } => {
  // A skill its owner decides on: their choice on the Skills page.
  if (props.approval.alwaysAllowScope === 'skill') {
    return { label: 'approvals.alwaysAllowSkill', hint: 'approvals.alwaysAllowSkillHint' }
  }
  // An MCP tool: Auto on its connection, for every chat and agent.
  if (isMcpTool.value) {
    return { label: 'approvals.alwaysAllowConnection', hint: null }
  }
  // Any other tool: the person's chats, except where an agent answers.
  return { label: 'approvals.alwaysAllowChats', hint: 'approvals.alwaysAllowChatsHint' }
})

// A connection's destructive tool set to Approve asks here; the person decides
// on the card. Other destructive tools are never approved from a card.
const showApprove = computed(
  () => canDecide.value && (isMcpTool.value || props.approval.sideEffect !== 'destructive')
)

const showReject = computed(() => canDecide.value)

const onApprove = () => {
  emit('approved', props.approval.id)
}

const onAlwaysAllow = () => {
  emit('alwaysAllow', props.approval.id)
}

const onReject = async () => {
  const reason = await dialog.prompt({
    title: isPublishReview.value ? t('approvals.sendBack') : t('approvals.reject'),
    message: isPublishReview.value ? t('approvals.sendBackReason') : t('approvals.rejectReason'),
    placeholder: t('approvals.rejectReasonPlaceholder'),
  })
  if (reason === null) return
  emit('rejected', props.approval.id, reason)
}
</script>

<template>
  <section class="surface-card p-4 space-y-3" data-testid="approval-card">
    <p v-if="isPublishReview" class="txt-primary text-sm" data-testid="approval-share-assistant">
      {{
        canDecide
          ? $t('approvals.shareAssistant', { name: approval.preview || '' })
          : $t('approvals.shareAssistantWaiting', { name: approval.preview || '' })
      }}
    </p>
    <p v-else class="text-sm txt-secondary">{{ $t('approvals.nothingCreatedYet') }}</p>
    <div v-if="approval.resolvedRequest" class="space-y-1" data-testid="approval-request">
      <p class="text-xs txt-secondary">{{ $t('approvals.requestHeading') }}</p>
      <p class="txt-primary font-medium break-words">
        {{ approval.resolvedRequest.method }} {{ approval.resolvedRequest.url }}
      </p>
      <pre
        v-if="approval.resolvedRequest.body"
        class="text-xs txt-primary whitespace-pre-wrap break-words surface-chip p-2 rounded-xl"
        >{{ approval.resolvedRequest.body }}</pre>
    </div>
    <template v-else-if="!isPublishReview">
      <p v-if="title" class="txt-primary font-semibold" data-testid="approval-title">
        {{ title }}
      </p>
      <p
        v-if="details"
        class="txt-primary whitespace-pre-wrap break-words max-h-64 overflow-y-auto"
        :class="title ? 'text-sm' : 'font-medium'"
        data-testid="approval-preview"
      >
        {{ details }}
      </p>
    </template>
    <p
      v-if="isPublishReview && !canDecide"
      class="text-sm txt-secondary"
      data-testid="approval-waiting-other-admin"
    >
      {{ $t('approvals.waitingForAnotherAdmin') }}
    </p>
    <p v-if="connection" class="text-xs txt-secondary" data-testid="approval-connection">
      {{ $t('approvals.onConnection', { connection: connection.name }) }}
    </p>
    <p v-if="!isPublishReview" class="text-xs txt-secondary" data-testid="approval-expires">
      {{ expiresIn }}
    </p>
    <div class="flex flex-wrap gap-2">
      <button
        v-if="showApprove"
        type="button"
        class="btn-primary px-4 py-2.5 rounded-xl text-sm font-medium"
        data-testid="approval-approve"
        @click="onApprove"
      >
        {{ $t('approvals.approve') }}
      </button>
      <button
        v-if="showReject"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        data-testid="approval-reject"
        @click="onReject"
      >
        {{ isPublishReview ? $t('approvals.sendBack') : $t('approvals.reject') }}
      </button>
      <button
        v-if="showAlwaysAllow"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        data-testid="approval-always-allow"
        @click="onAlwaysAllow"
      >
        {{ $t(alwaysAllowText.label) }}
      </button>
      <button
        v-if="connection"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        data-testid="approval-change-permission"
        @click="openPermissions"
      >
        {{ $t('approvals.changePermission') }}
      </button>
      <button
        v-if="showOpenContext"
        type="button"
        class="btn-secondary px-4 py-2.5 rounded-xl text-sm font-medium"
        data-testid="approval-open-context"
        @click="emit('openContext', approval.id)"
      >
        {{ $t('approvals.openContext') }}
      </button>
    </div>
    <p
      v-if="showAlwaysAllow && alwaysAllowText.hint"
      class="text-xs txt-secondary"
      data-testid="approval-always-allow-hint"
    >
      {{ $t(alwaysAllowText.hint) }}
    </p>
  </section>
</template>
