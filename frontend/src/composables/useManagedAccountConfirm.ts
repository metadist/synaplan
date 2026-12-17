import { useI18n } from 'vue-i18n'
import { useDialog, type DialogOptions } from '@/composables/useDialog'
import { ApiError } from '@/services/api/httpClient'
import { MANAGED_ACCOUNT_ERROR } from '@/services/api/managedAccount'

/**
 * An account its sign-in manages (single sign-on) is changed only after the
 * administrator ticks a box: the next sign-in may overwrite the change.
 *
 * An action that already asks adds the warning and the box to its own dialog
 * with `gate(user.managed)`. `run` then sends the confirmation with the
 * request. When the server refuses a change the page did not know was to a
 * managed account (an older list, the moderation queue), `run` asks once and
 * sends it again. It resolves to `null` when the administrator cancels.
 */
export function useManagedAccountConfirm() {
  const { t } = useI18n()
  const { confirm } = useDialog()

  function gate(managed?: boolean | null): Pick<DialogOptions, 'acknowledge' | 'notice'> {
    if (!managed) return {}
    return {
      notice: t('admin.users.managed.notice'),
      acknowledge: t('admin.users.managed.acknowledge'),
    }
  }

  function ask(): Promise<boolean> {
    return confirm({
      title: t('admin.users.managed.title'),
      message: t('admin.users.managed.message'),
      confirmText: t('admin.users.managed.confirm'),
      ...gate(true),
    })
  }

  async function run<T>(
    userId: number,
    confirmed: boolean,
    change: (confirmManaged?: number) => Promise<T>
  ): Promise<T | null> {
    try {
      return await change(confirmed ? userId : undefined)
    } catch (err) {
      if (confirmed || !(err instanceof ApiError) || err.code !== MANAGED_ACCOUNT_ERROR) {
        throw err
      }
    }
    return (await ask()) ? change(userId) : null
  }

  return { gate, run }
}
