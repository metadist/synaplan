import { useHistoryStore, type MediaJobInfo, type Message } from '@/stores/history'
import { useUsageTaximeterStore } from '@/stores/usageTaximeter'
import { chatErrorSuggestsOtherModel } from '@/utils/chatErrorDisplay'
import { applyMediaJobUpdateToMessage } from '@/utils/messageMapper'

/**
 * An answer's background media render (an image or a video that keeps
 * rendering after the turn ended): its progress, its failure, and its result.
 */
export function useMessageMediaJobs() {
  const history = useHistoryStore()
  const taximeter = useUsageTaximeterStore()

  function onUpdate(message: Message, job: MediaJobInfo): void {
    const becameFailed = job.state === 'failed' && message.mediaJob?.state !== 'failed'
    message.mediaJob = job
    if (!becameFailed) return
    if (job.errorReason && !message.errorReason) {
      message.errorReason = job.errorReason
      message.canRetryModel = chatErrorSuggestsOtherModel(job.errorReason)
    }
    if (job.error && !message.errorMessage) {
      message.errorMessage = job.error
    }
    if (message.backendMessageId) {
      void history.reconcileMessage(message.id, message.backendMessageId)
    }
  }

  function onCompleted(message: Message, payload: { url: string; type: string }): void {
    // Shared with the realtime media jobs store so the poll and push completion
    // paths produce an identical result (state done, media part appended).
    applyMediaJobUpdateToMessage(message, {
      job_id: message.mediaJob?.jobId ?? '',
      type: payload.type,
      state: 'done',
      file: { url: payload.url, type: payload.type },
    })

    // The worker bills a render around its completion: the poll can see "done"
    // moments before the billing row lands. refreshAfterSettlement pulls fresh
    // day totals with a short bounded retry and reconciles the message so the
    // session model list picks up the render's model and cost without a reload.
    const backendMessageId = message.backendMessageId
    taximeter.refreshAfterSettlement(
      backendMessageId
        ? () => {
            void history.reconcileMessage(message.id, backendMessageId).then(() => {
              if (taximeter.active) {
                taximeter.seedFromHistory(history.messages)
              }
            })
          }
        : undefined
    )

    if (!taximeter.active && backendMessageId) {
      void history.reconcileMessage(message.id, backendMessageId)
    }
  }

  return { onUpdate, onCompleted }
}
