import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import {
  reportErrorKey,
  submitContentReport,
  type ReportReason,
} from '@/services/api/moderationApi'

/** The "Report" dialog of one chat message. */
export function useMessageReport() {
  const { t } = useI18n()
  const { error: showErrorToast, success: showSuccessToast } = useNotification()
  const open = ref(false)
  const submitting = ref(false)
  const messageId = ref<number | null>(null)

  function openFor(id: number) {
    messageId.value = id
    open.value = true
  }

  function close() {
    open.value = false
    messageId.value = null
  }

  async function submit(data: { reason: ReportReason; details: string }) {
    if (messageId.value === null) {
      return
    }
    submitting.value = true
    try {
      const result = await submitContentReport({
        contentType: 'message',
        contentId: messageId.value,
        reason: data.reason,
        details: data.details || null,
      })
      close()
      showSuccessToast(
        t(
          result.kind === 'shared_content'
            ? 'moderation.report.shared.success'
            : 'moderation.report.ai.success'
        )
      )
    } catch (err: unknown) {
      showErrorToast(t(reportErrorKey(err)))
    } finally {
      submitting.value = false
    }
  }

  return { open, submitting, openFor, close, submit }
}
