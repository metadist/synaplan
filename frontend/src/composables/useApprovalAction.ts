import { useI18n } from 'vue-i18n'
import type { Approval } from '@/services/api/approvalsApi'

export type AskedAction = Pick<Approval, 'tool' | 'preview' | 'title' | 'fields'>
export type AskedField = NonNullable<Approval['fields']>[number]

/** The preview is "<title of the tool> — <details>"; the title of a built-in action is "email_me" or "File work". */
const TITLE_END = ' — '

/**
 * What a person calls an action that asks for approval, and what it was given.
 *
 * The server names both in the language of the account (`title`, `fields`), the
 * same way as in the mails. An approval a chat stream just brought and one
 * stored without its arguments have the preview only.
 */
export function useApprovalAction() {
  const { t, te } = useI18n()

  /** The name of the action, or null where only the preview says it. */
  const actionTitle = ({ tool, title }: AskedAction): string | null => {
    if (title) return title
    const key = `approvals.skillTitle.${tool.replace(/^skill:/, '')}`
    return (tool.startsWith('skill:') || tool === 'code_run') && te(key) ? t(key) : null
  }

  const actionFields = ({ fields }: AskedAction): AskedField[] => fields ?? []

  /** What the action does as one text, where the server did not list it. */
  const actionDetails = (action: AskedAction): string => {
    if (action.fields) return ''
    const preview = action.preview || ''
    if (actionTitle(action) === null) return preview || action.tool
    const end = preview.indexOf(TITLE_END)
    return end < 0 ? '' : preview.slice(end + TITLE_END.length)
  }

  return { actionTitle, actionFields, actionDetails }
}
