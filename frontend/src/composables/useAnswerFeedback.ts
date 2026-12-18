import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import {
  checkContradictionsBatch,
  previewFalsePositive,
  regenerateCorrection,
  type Contradiction,
} from '@/services/api/feedbackApi'
import type { Message } from '@/stores/history'
import {
  saveAnswerFeedback,
  type FeedbackClassification,
  type FeedbackText,
} from '@/components/chat/answerFeedbackSave'

interface PendingSave extends FeedbackText {
  classification: FeedbackClassification
  messageId: number | null
  relatedMemoryIds: number[]
}

/** The text of the person's message before the answer with this id. */
function questionBefore(messages: Message[], messageId: number): string {
  const answerAt = messages.findIndex((m) => m.backendMessageId === messageId)
  for (let i = answerAt - 1; i >= 0; i--) {
    const message = messages[i]
    if (message.role === 'user') {
      return message.parts
        .filter((p) => p.type === 'text' && p.content)
        .map((p) => (p.content ?? '').trim())
        .filter(Boolean)
        .join('\n')
    }
  }
  return ''
}

function feedbackToasts() {
  const { t } = useI18n()
  const notification = useNotification()
  return {
    fail(err: unknown): void {
      notification.error(err instanceof Error ? err.message : t('feedback.falsePositive.error'))
    },
    needSummary(): void {
      notification.error(t('feedback.falsePositive.needSummaryFirst'))
    },
    saved(text: FeedbackText, kind: FeedbackClassification): void {
      if (kind === 'feedback') {
        notification.success(t('feedback.falsePositive.success'))
        return
      }
      notification.success(
        t(
          text.correction.trim()
            ? 'feedback.falsePositive.memoryUpdated'
            : 'feedback.falsePositive.memoryDeleted'
        )
      )
    },
  }
}
type FeedbackToasts = ReturnType<typeof feedbackToasts>

function feedbackDialog() {
  const state = {
    open: ref(false),
    segments: ref<string[]>([]),
    fullText: ref(''),
    messageId: ref<number | null>(null),
    userMessage: ref(''),
    submitting: ref(false),
    previewLoading: ref(false),
    step: ref<'select' | 'confirm'>('select'),
    summaryOptions: ref<string[]>([]),
    correctionOptions: ref<string[]>([]),
    classification: ref<FeedbackClassification>('feedback'),
    relatedMemoryIds: ref<number[]>([]),
  }
  /** Changes on every open and close, so a late answer for an old dialog is dropped. */
  let session = 0
  function reset(): void {
    session++
    state.open.value = false
    state.segments.value = []
    state.fullText.value = ''
    state.messageId.value = null
    state.userMessage.value = ''
    state.step.value = 'select'
    state.summaryOptions.value = []
    state.correctionOptions.value = []
    state.classification.value = 'feedback'
    state.relatedMemoryIds.value = []
    state.previewLoading.value = false
  }
  return { state, reset, current: () => session }
}
type FeedbackDialog = ReturnType<typeof feedbackDialog>['state']
type Session = () => number

/** The server's reading of the marked text: memory or feedback, with suggestions. */
async function previewInto(
  dialog: FeedbackDialog,
  current: Session,
  toasts: FeedbackToasts,
  text: string
) {
  if (!text.trim() || dialog.previewLoading.value) return
  const asked = current()
  dialog.previewLoading.value = true
  try {
    const result = await previewFalsePositive({
      text,
      userMessage: dialog.userMessage.value || undefined,
    })
    if (asked !== current()) return
    dialog.classification.value = result.classification
    dialog.summaryOptions.value = result.summaryOptions
    dialog.correctionOptions.value = result.correctionOptions
    dialog.relatedMemoryIds.value = result.relatedMemoryIds ?? []
    dialog.step.value = 'confirm'
  } catch (err) {
    if (asked === current()) toasts.fail(err)
  } finally {
    if (asked === current()) dialog.previewLoading.value = false
  }
}

/** A new correction for the summary, added on top of the options. */
async function regenerateInto(
  dialog: FeedbackDialog,
  current: Session,
  toasts: FeedbackToasts,
  data: FeedbackText
) {
  if (!data.summary.trim()) {
    toasts.needSummary()
    return
  }
  if (dialog.previewLoading.value) return
  const asked = current()
  dialog.previewLoading.value = true
  try {
    const result = await regenerateCorrection({
      falseClaim: data.summary.trim(),
      oldCorrection: data.correction.trim() || undefined,
    })
    if (asked === current() && result.correction) {
      dialog.correctionOptions.value = [result.correction, ...dialog.correctionOptions.value]
    }
  } catch (err) {
    if (asked === current()) toasts.fail(err)
  } finally {
    if (asked === current()) dialog.previewLoading.value = false
  }
}

/** Asks which stored items to delete when a save contradicts them. */
function feedbackContradiction(submitting: FeedbackDialog['submitting'], toasts: FeedbackToasts) {
  const open = ref(false)
  const contradictions = ref<Contradiction[]>([])
  const pending = ref<PendingSave | null>(null)

  function ask(save: PendingSave, found: Contradiction[]): void {
    pending.value = save
    contradictions.value = found
    open.value = true
  }

  function close(): void {
    open.value = false
    contradictions.value = []
    pending.value = null
    submitting.value = false
  }

  async function resolve(data: {
    action: 'save' | 'cancel'
    itemsToDelete: Contradiction[]
  }): Promise<void> {
    if (submitting.value) return
    const waiting = pending.value
    if (!waiting || data.action === 'cancel') {
      close()
      return
    }
    submitting.value = true
    try {
      await saveAnswerFeedback(waiting, {
        classification: waiting.classification,
        messageId: waiting.messageId,
        itemsToDelete: data.itemsToDelete,
        relatedMemoryIds: waiting.relatedMemoryIds,
      })
      toasts.saved(waiting, waiting.classification)
      close()
    } catch (err) {
      toasts.fail(err)
    } finally {
      submitting.value = false
    }
  }

  return { open, contradictions, pending, ask, close, resolve }
}

/**
 * "Not correct" on an answer: the person picks what was wrong, the server
 * suggests a summary and a correction, and a save that contradicts stored
 * memories or feedback asks first which of them to delete.
 */
export function useAnswerFeedback(messages: () => Message[]) {
  const toasts = feedbackToasts()
  const { state: dialog, reset, current } = feedbackDialog()
  const contradiction = feedbackContradiction(dialog.submitting, toasts)

  function openFor(text: string, id?: number): void {
    reset()
    const parts = text
      .split(/\n{2,}/)
      .map((segment) => segment.trim())
      .filter(Boolean)
    dialog.fullText.value = text.trim()
    dialog.segments.value = parts.length > 0 ? parts : [text.trim()]
    dialog.messageId.value = id ?? null
    dialog.userMessage.value = id ? questionBefore(messages(), id) : ''
    dialog.open.value = true
  }

  /** Saves, or first asks about stored items the new text contradicts. */
  async function save(data: FeedbackText): Promise<void> {
    const text = { summary: data.summary.trim(), correction: data.correction.trim() }
    if ((!text.summary && !text.correction) || dialog.submitting.value) return

    const asked = current()
    const kind = dialog.classification.value
    const messageId = dialog.messageId.value
    const relatedMemoryIds = dialog.relatedMemoryIds.value
    dialog.submitting.value = true
    try {
      const check = await checkContradictionsBatch(text)
      if (check.hasContradictions && check.contradictions.length > 0) {
        // Closed while the check ran: the person let the save go.
        if (asked !== current()) return
        reset()
        contradiction.ask(
          { ...text, classification: kind, messageId, relatedMemoryIds },
          check.contradictions
        )
        return
      }
      await saveAnswerFeedback(text, { classification: kind, messageId, relatedMemoryIds })
      toasts.saved(text, kind)
      if (asked === current()) reset()
    } catch (err) {
      toasts.fail(err)
    } finally {
      dialog.submitting.value = false
    }
  }

  return {
    ...dialog,
    contradictionOpen: contradiction.open,
    contradictions: contradiction.contradictions,
    pending: contradiction.pending,
    openFor,
    close: reset,
    preview: (text: string) => previewInto(dialog, current, toasts, text),
    back: () => {
      dialog.step.value = 'select'
    },
    save,
    regenerate: (data: FeedbackText) => regenerateInto(dialog, current, toasts, data),
    closeContradiction: contradiction.close,
    resolveContradiction: contradiction.resolve,
  }
}
