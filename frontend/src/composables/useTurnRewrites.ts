import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { StreamTurnOptions } from '@/components/chat/chatStreamTurns'
import type { StandingChoice } from '@/components/chat/composerHandle'
import type { ModelOption } from '@/composables/useModelSelection'
import { useNotification } from '@/composables/useNotification'
import { chatApi } from '@/services/api'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import {
  attachmentIdsForEdit,
  questionAsSent,
  shouldReloadTranscriptAfterVersionLink,
} from '@/utils/editTranscript'
import { IN_PROGRESS_TURN_ID } from '@/utils/messageMapper'
import { isOwnTurn, questionBefore } from '@/utils/messagePeople'
import { withoutSearchCommand } from '@/utils/pastedContent'

export interface TurnRewriteOptions {
  /** False while the transcript is read-only (a shared conversation, a live call). */
  canRewrite: () => boolean
  isGuest: () => boolean
  /** The model, thinking and folder the composer shows; an edited question and a retry use them. */
  standingChoice: () => StandingChoice
  stream: (text: string, options?: StreamTurnOptions) => Promise<void>
  /** Stops the spoken reply that is still playing. */
  stopAudio: () => void
}

function savedFileIds(message: Message | null): number[] {
  return (message?.files ?? []).map((file) => file.id).filter((id) => Number.isFinite(id) && id > 0)
}

/** The web search the person asked for with a question: sent again or edited, it asks for it again. */
function webChoiceOf(question: Message | null): { webSearch?: true } {
  return question?.webSearch?.enabled ? { webSearch: true } : {}
}

/**
 * The answer Again replaces and the question it answers. A failed turn that
 * never got a saved id (`backendMessageId` 0) is the in-progress bubble or the
 * last answer that shows an error.
 */
function againTarget(messages: Message[], backendMessageId: number, readerId: number | null) {
  const own = messages.filter((m) => isOwnTurn(m, readerId))
  const answer =
    backendMessageId > 0
      ? messages.find((m) => m.backendMessageId === backendMessageId && m.role === 'assistant')
      : (own.find((m) => m.id === IN_PROGRESS_TURN_ID) ??
        [...own].reverse().find((m) => m.role === 'assistant' && !!m.errorReason))
  if (!answer) return null
  const question = questionBefore(messages, messages.indexOf(answer))
  const text = question ? questionAsSent(question.parts) : ''
  if (!question || !text) return null
  return { answer, text, fileIds: savedFileIds(question), web: webChoiceOf(question) }
}

/**
 * Records a new answer or an edited question as a version of the one before,
 * once the server has saved it. The stream returns before that id exists, so
 * the stream calls this from its complete or error handler.
 */
export function useVersionLinks() {
  const { t } = useI18n()
  const { error: showError } = useNotification()
  const chats = useChatsStore()
  const history = useHistoryStore()
  const incognito = useIncognitoStore()

  async function reloadEditedTranscript(editedChatId: number | undefined): Promise<void> {
    if (
      editedChatId == null ||
      !shouldReloadTranscriptAfterVersionLink({
        kind: 'edit',
        incognito: incognito.active,
        editedChatId,
        activeChatId: chats.activeChatId,
      })
    ) {
      return
    }
    await history.loadMessages(editedChatId)
  }

  function recordVersionLink(
    link: { kind: 'again' | 'edit'; previousId: number } | undefined,
    createdId: number | undefined,
    editedChatId: number | undefined
  ): Promise<void> {
    if (!link || !createdId || createdId === link.previousId) return Promise.resolve()
    return (async () => {
      try {
        // Again must not reload: a reload while the next Again is opening
        // replaces that bubble and closes its model list. An edit reloads after
        // the link so the open transcript matches the saved question; a failed
        // link reloads too, so the optimistic wording does not stay.
        await chatApi.linkTurn(createdId, link.kind, link.previousId)
        if (link.kind === 'edit') await reloadEditedTranscript(editedChatId)
      } catch (err) {
        console.error('Failed to record the answer version', err)
        showError(t('chat.versionLinkFailed'))
        if (link.kind === 'edit') await reloadEditedTranscript(editedChatId)
      }
    })()
  }

  return { reloadEditedTranscript, recordVersionLink }
}

/**
 * Asking a turn again: Again (with or without another model), regenerate, a
 * retry after a limit, a failed plan step, and the question edits below.
 */
export function useTurnRewrites(options: TurnRewriteOptions) {
  const { t } = useI18n()
  const router = useRouter()
  const { error: showError } = useNotification()
  const auth = useAuthStore()
  const history = useHistoryStore()

  async function again(backendMessageId: number, modelId?: number): Promise<void> {
    if (!options.canRewrite()) return
    if (!auth.isAuthenticated) {
      showError(t('auth.sessionExpired'))
      await router.push({ name: 'login', query: { reason: 'session_expired' } })
      return
    }
    const target = againTarget(history.messages, backendMessageId, auth.user?.id ?? null)
    if (!target) return
    options.stopAudio()
    history.markSuperseded(target.answer.id)
    // With a model pick, `isAgain` routes straight to that model. Without one
    // the backend classifies again, so the planner can build a fresh plan. The
    // question's files go along, so a file analysis still has its attachment,
    // and so does its web search: the question does not show its /search any more.
    const previousId = target.answer.backendMessageId
    await options.stream(target.text, {
      ...(modelId ? { modelId, isAgain: true } : {}),
      ...target.web,
      fileIds: target.fileIds,
      linkVersion: previousId ? { kind: 'again', previousId } : undefined,
    })
  }

  async function regenerate(message: Message, model: ModelOption): Promise<void> {
    if (!options.canRewrite()) return
    const index = history.messages.findIndex((m) => m.id === message.id)
    if (index <= 0) return
    const question = questionBefore(history.messages, index)
    const text = question ? questionAsSent(question.parts) : ''
    if (!text) return
    options.stopAudio()
    history.markSuperseded(message.id)
    await options.stream(text, { modelId: model.id, isAgain: true, ...webChoiceOf(question) })
  }

  /** A question a limit kept from being answered: it is in the transcript with its own files. */
  async function retry(message: Message): Promise<void> {
    const text = questionAsSent(message.parts)
    if (!options.canRewrite() || !text) return
    history.clearMessageError(message.id)
    await options.stream(text, {
      ...options.standingChoice(),
      ...webChoiceOf(message),
      fileIds: savedFileIds(message),
      asksAi: true,
    })
  }

  /**
   * A plan step's follow-up prompt, sent with the files of the plan's
   * question. The notes it is written in take no commands.
   */
  async function followUpStep(prompt: string): Promise<void> {
    if (!options.canRewrite() || !auth.isAuthenticated || options.isGuest()) return
    const text = withoutSearchCommand(prompt.trim())
    if (!text) return
    const plan =
      history.messages.find((m) => m.isStreaming && m.taskPlan) ??
      [...history.messages].reverse().find((m) => m.taskPlan && isOwnTurn(m, auth.user?.id ?? null))
    const index = plan ? history.messages.indexOf(plan) : -1
    const question = index >= 0 ? questionBefore(history.messages, index) : null
    await options.stream(text, { fileIds: savedFileIds(question), asksAi: true })
  }

  /**
   * One failed plan step again with another model; the rest of the turn stays.
   * The planner worded it, so it takes no commands either.
   */
  async function retryStep(payload: { prompt: string; modelId: number }): Promise<void> {
    if (!options.canRewrite() || !auth.isAuthenticated || options.isGuest()) return
    if (!payload.prompt || !payload.modelId) return
    options.stopAudio()
    await options.stream(withoutSearchCommand(payload.prompt), {
      modelId: payload.modelId,
      isAgain: true,
    })
  }

  return {
    again,
    regenerate,
    retry,
    followUpStep,
    retryStep,
    ...useQuestionEdits(options),
  }
}

/** Editing a question, picking a version, and answering a question the answer asked back. */
function useQuestionEdits(options: TurnRewriteOptions) {
  const { t } = useI18n()
  const { error: showError } = useNotification()
  const chats = useChatsStore()
  const history = useHistoryStore()
  const incognito = useIncognitoStore()

  async function reloadActiveChat(): Promise<void> {
    const chatId = chats.activeChatId
    if (chatId) await history.loadMessages(chatId)
  }

  // One version switch at a time: a second click while the first reload runs
  // would load the transcript twice and could land on the wrong version.
  let selectingVersion = false

  async function editQuestion(message: Message, text: string): Promise<void> {
    if (!options.canRewrite()) return
    const previousId = message.backendMessageId
    if (!options.isGuest() && !incognito.active && chats.activeChatId == null) return
    const fileIds = attachmentIdsForEdit(message.files)
    history.applySavedEdit(message.id, text)
    await options.stream(questionAsSent(message.parts, text), {
      ...options.standingChoice(),
      ...webChoiceOf(message),
      ...(fileIds.length > 0 ? { fileIds } : {}),
      linkVersion: previousId ? { kind: 'edit', previousId } : undefined,
    })
  }

  async function selectVersion(messageId: number, kind: 'answer' | 'edit'): Promise<void> {
    if (!options.canRewrite() || selectingVersion) return
    selectingVersion = true
    try {
      await chatApi.selectVersion(messageId, kind)
      await reloadActiveChat()
    } catch (err) {
      console.error('Failed to pick the version', err)
      showError(t('chat.versionSelectFailed'))
    } finally {
      selectingVersion = false
    }
  }

  async function answerAskUser(
    message: Message,
    payload: { nodeId: string; answer: string; skip: boolean }
  ): Promise<void> {
    if (!options.canRewrite() || !message.backendMessageId) return
    try {
      await chatApi.answerAskUser(
        message.backendMessageId,
        payload.nodeId,
        payload.answer,
        payload.skip
      )
      await reloadActiveChat()
    } catch (err) {
      showError(err instanceof Error ? err.message : t('taskPlan.askFailed'))
    }
  }

  return { editQuestion, selectVersion, answerAskUser }
}
