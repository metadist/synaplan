import { useI18n } from 'vue-i18n'
import type { Approval } from '@/services/api/approvalsApi'

type AskedAction = Pick<Approval, 'tool' | 'preview'>

/** The server stores "<title of the tool> — <details>"; the title of a built-in action is "email_me" or "File work". */
const TITLE_END = ' — '

/**
 * What a person calls an action that asks for approval, for the card and the
 * Approvals page. `ApprovalActionName` names the built-in actions the same way
 * in the mails.
 */
export function useApprovalAction() {
  const { t, te } = useI18n()

  /** The name of a built-in action in the person's language, or null for a tool that brings its own title. */
  const actionTitle = ({ tool }: AskedAction): string | null => {
    const key = `approvals.skillTitle.${tool.replace(/^skill:/, '')}`
    return (tool.startsWith('skill:') || tool === 'code_run') && te(key) ? t(key) : null
  }

  /** What the action does, without the name that `actionTitle` already says. */
  const actionDetails = (action: AskedAction): string => {
    const preview = action.preview || ''
    if (actionTitle(action) === null) return preview || action.tool
    const end = preview.indexOf(TITLE_END)
    return end < 0 ? '' : preview.slice(end + TITLE_END.length)
  }

  /** Name and details in one line. */
  const actionLine = (action: AskedAction): string =>
    [actionTitle(action), actionDetails(action)].filter(Boolean).join(TITLE_END)

  return { actionTitle, actionDetails, actionLine }
}
