type Translate = (key: string, values?: Record<string, string>) => string

const MANAGED_ACCOUNT_CHANGE = 'admin.managed_account_change'

/**
 * The sentence of an `admin.managed_account_change` row: who changed which
 * account its sign-in manages, and how (`App\Model\ManagedAccountAction`).
 * The account is the email saved with the row, so it still reads after the
 * account was deleted. Empty for every other row.
 */
export function managedAccountAuditSentence(
  action: string,
  subject: unknown,
  who: string,
  translate: Translate
): string {
  if (action !== MANAGED_ACCOUNT_CHANGE || !subject || typeof subject !== 'object') return ''
  const saved = subject as { action?: unknown; email?: unknown; via?: unknown }
  const change = typeof saved.action === 'string' ? saved.action : ''
  const changeKey = `people.audit.managedChange.${change}`
  const changeLabel = change ? translate(changeKey) : ''
  const sentence = translate('people.audit.sentence.managedAccount', {
    who,
    change:
      changeLabel && changeLabel !== changeKey
        ? changeLabel
        : change || translate('people.audit.action.admin_managed_account_change'),
    account:
      typeof saved.email === 'string' && saved.email.trim() !== ''
        ? saved.email.trim()
        : translate('people.audit.anItem'),
  })

  return saved.via === 'api_key'
    ? `${sentence} ${translate('people.audit.managedViaApiKey')}`
    : sentence
}
