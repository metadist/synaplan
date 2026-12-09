import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { i18n } from '@/i18n/instance'
import { useDialog } from '@/composables/useDialog'

type Locale = typeof i18n.global.locale.value

describe('useDialog default buttons', () => {
  let previous: Locale

  beforeEach(() => {
    previous = i18n.global.locale.value
    i18n.global.setLocaleMessage('tr', {
      common: { confirm: 'Onayla', cancel: 'İptal', ok: 'Tamam' },
    })
    i18n.global.locale.value = 'tr' as Locale
  })

  afterEach(() => {
    useDialog().close()
    i18n.global.locale.value = previous
  })

  it('labels confirm and choice in the UI language when the caller passes none', () => {
    const { dialog, confirm, choose } = useDialog()

    void confirm({ title: 'Remove', message: 'Sure?' })
    expect(dialog.value.confirmText).toBe('Onayla')
    expect(dialog.value.cancelText).toBe('İptal')
    useDialog().close()

    void choose({ title: 'Pick', message: 'Which?' })
    expect(dialog.value.confirmText).toBe('Onayla')
    expect(dialog.value.cancelText).toBe('İptal')
  })

  it('labels prompt and alert in the UI language, and keeps texts the caller passes', () => {
    const { dialog, prompt, alert } = useDialog()

    void prompt({ title: 'Reject', message: 'Why?' })
    expect(dialog.value.confirmText).toBe('Tamam')
    expect(dialog.value.cancelText).toBe('İptal')
    useDialog().close()

    void alert({ title: 'Done', message: 'Saved.', confirmText: 'Devam' })
    expect(dialog.value.confirmText).toBe('Devam')
  })
})
