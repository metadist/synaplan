import { computed, onBeforeUnmount } from 'vue'
import { useI18n } from 'vue-i18n'
import { isApprovalsEnabled } from '@/composables/useApprovalsFeature'
import { useNotification } from '@/composables/useNotification'
import type { Approval } from '@/services/api/approvalsApi'
import { useApprovalsStore } from '@/stores/approvals'
import { useChatRunsStore } from '@/stores/chatRuns'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useRealtimeStore } from '@/stores/realtime'
import type { StreamUpdatePayload } from '@/types/chatStream'
import { approvalDecisionErrorKey } from '@/utils/approvalDecisionError'
import { placeApprovals } from '@/utils/approvalPlacement'

/** The approval a `waiting_approval` task update carries, or null for any other update. */
function approvalFromStream(data: StreamUpdatePayload, chatId: number | null): Approval | null {
  if (data.status !== 'task_update' || data.metadata?.state !== 'waiting_approval') {
    return null
  }
  const approvalId = data.metadata.approval_id
  if (typeof approvalId !== 'number' || approvalId < 1) {
    return null
  }
  const rawClass = data.metadata.side_effect
  const sideEffect =
    rawClass === 'read' || rawClass === 'write' || rawClass === 'destructive' ? rawClass : 'read'
  return {
    id: approvalId,
    tool: typeof data.metadata.tool === 'string' ? data.metadata.tool : '',
    preview: typeof data.metadata.preview === 'string' ? data.metadata.preview : '',
    status: 'pending',
    expiresAt: typeof data.metadata.expires_at === 'number' ? data.metadata.expires_at : 0,
    created: Math.floor(Date.now() / 1000),
    requestedBy: {
      kind: 'chat',
      chatId,
      messageId: data.messageId ?? null,
    },
    sideEffect,
    // The server says whether always allow keeps anything: the load right after answers it.
    canAlwaysAllow: false,
    canDecide: true,
  }
}

/** The chat run whose answer this message is, or null. */
function runOf(message: Message): string | null {
  return useChatRunsStore().forMessage(message.id, message.backendMessageId)?.id ?? null
}

/**
 * Approvals of the open chat: the pending cards placed in their answer
 * bubbles, the approve / reject / always-allow actions, and the approval
 * a running stream asks for.
 */
export function useChatApprovals() {
  const { t } = useI18n()
  const { error: showErrorToast, success: showSuccessToast } = useNotification()
  const approvalsStore = useApprovalsStore()
  const realtimeStore = useRealtimeStore()
  const chatsStore = useChatsStore()
  const historyStore = useHistoryStore()
  let unmounted = false

  const pending = computed(() =>
    approvalsStore.pending.filter(
      (row) => row.requestedBy.kind === 'chat' && row.requestedBy.chatId === chatsStore.activeChatId
    )
  )

  /** Each pending approval of this chat, keyed by the answer bubble it sits in. */
  const byMessage = computed(() => placeApprovals(historyStore.messages, pending.value, runOf))

  /**
   * Q1: the decided approval continues this thread. Only a healthy socket can
   * be trusted to deliver the `approval.chat_continued` event: while realtime
   * is connecting, reconnecting, or never connected, the event may be missed,
   * so fall back to waiting for the worker outcome, then reload once — the
   * reload is cheap and idempotent either way.
   */
  async function settle(id: number): Promise<void> {
    if (unmounted) {
      return
    }
    if (realtimeStore.state === 'connected') {
      return // the approval.chat_continued event reloads the thread
    }
    const chatId = chatsStore.activeChatId
    if (chatId == null) {
      return
    }
    await approvalsStore.waitForOutcome(id)
    // The wait can take seconds: a person who opened another chat meanwhile
    // must not get the decided chat's thread loaded into the one in view.
    if (unmounted || chatsStore.activeChatId !== chatId) {
      return
    }
    await historyStore.loadMessages(chatId)
  }

  async function decide(
    id: number,
    send: () => Promise<unknown>,
    toastKey: 'approvals.approvedToast' | 'approvals.rejectedToast'
  ): Promise<void> {
    try {
      await send()
      showSuccessToast(t(toastKey))
      void settle(id)
    } catch (err) {
      showErrorToast(t(approvalDecisionErrorKey(err)))
    }
  }

  const approve = (id: number) =>
    decide(id, () => approvalsStore.approve(id), 'approvals.approvedToast')
  const reject = (id: number, reason: string) =>
    decide(id, () => approvalsStore.reject(id, reason), 'approvals.rejectedToast')
  const alwaysAllow = (id: number) =>
    decide(id, () => approvalsStore.approve(id, true), 'approvals.approvedToast')

  // Q1: a decided chat approval appends a follow-up message to the thread —
  // from this card or from the Approvals inbox (J-TL-2). Reload the open chat
  // when its thread continued elsewhere.
  const stopContinuationListen = approvalsStore.onChatContinued((continuation) => {
    if (unmounted) {
      return
    }
    if (continuation.chatId !== chatsStore.activeChatId) {
      return
    }
    void historyStore.loadMessages(continuation.chatId)
  })

  onBeforeUnmount(() => {
    unmounted = true
    stopContinuationListen()
  })

  /** A running stream paused on a tool that waits for the user's decision. */
  function ingestRequired(data: StreamUpdatePayload): void {
    if (!isApprovalsEnabled()) {
      return
    }
    const row = approvalFromStream(data, chatsStore.activeChatId)
    if (row === null) {
      return
    }
    approvalsStore.addFromStream(row)
    void approvalsStore.load('pending')
  }

  return { byMessage, approve, reject, alwaysAllow, ingestRequired }
}
