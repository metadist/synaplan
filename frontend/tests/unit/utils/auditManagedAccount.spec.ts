import { describe, expect, it } from 'vitest'
import { i18n } from '@/i18n'
import { managedAccountAuditSentence } from '@/utils/auditManagedAccount'

function translate(key: string, values?: Record<string, string>): string {
  return values ? i18n.global.t(key, values) : i18n.global.t(key)
}

/**
 * A change to an account its sign-in manages names the account and the
 * change in the Audit tab, from what the row saved, so a deleted account
 * still reads.
 */
describe('managedAccountAuditSentence', () => {
  it('names the account and the change', () => {
    expect(
      managedAccountAuditSentence(
        'admin.managed_account_change',
        { action: 'delete', email: 'ada@example.org', via: 'confirmed' },
        'admin@synaplan.com',
        translate
      )
    ).toBe('admin@synaplan.com: Deleted — ada@example.org (signs in with single sign-on).')
  })

  it('says when a script made the change with an API key', () => {
    expect(
      managedAccountAuditSentence(
        'admin.managed_account_change',
        { action: 'level', email: 'ada@example.org', via: 'api_key' },
        'Ops',
        translate
      )
    ).toBe('Ops: Level changed — ada@example.org (signs in with single sign-on). By API key.')
  })

  it('shows a change this build does not know as it is', () => {
    expect(
      managedAccountAuditSentence(
        'admin.managed_account_change',
        { action: 'main_group', email: 'ada@example.org' },
        'Ops',
        translate
      )
    ).toBe('Ops: main_group — ada@example.org (signs in with single sign-on).')
  })

  it('leaves every other row to the general sentence', () => {
    expect(
      managedAccountAuditSentence('share.grant', { email: 'x@example.org' }, 'Ops', translate)
    ).toBe('')
    expect(
      managedAccountAuditSentence('admin.managed_account_change', null, 'Ops', translate)
    ).toBe('')
  })
})
