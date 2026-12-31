import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import WidgetCustomFieldsPanel from '@/components/widgets/WidgetCustomFieldsPanel.vue'

const { saveCustomFieldValues } = vi.hoisted(() => ({ saveCustomFieldValues: vi.fn() }))

vi.mock('@/services/api/widgetSessionsApi', () => ({ saveCustomFieldValues }))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error: vi.fn() }) }))

const panel = () =>
  mount(WidgetCustomFieldsPanel, {
    props: {
      customFields: [{ id: 'plan', name: 'Plan', type: 'text' }],
      widgetId: 'wdg_1',
      sessionId: 'sess_1',
    },
    global: {
      plugins: [
        createI18n({ legacy: false, locale: 'en', messages: { en: {} }, missingWarn: false }),
      ],
      stubs: { Icon: true },
    },
  })

describe('WidgetCustomFieldsPanel', () => {
  beforeEach(() => saveCustomFieldValues.mockReset().mockResolvedValue({ success: true }))

  it('saves what was typed when the chat is closed before the delay is over', async () => {
    const wrapper = panel()
    await wrapper.find('input').setValue('pro')
    expect(saveCustomFieldValues).not.toHaveBeenCalled()

    wrapper.unmount()

    expect(saveCustomFieldValues).toHaveBeenCalledExactlyOnceWith(
      'wdg_1',
      'sess_1',
      { plan: 'pro' },
      true
    )
  })

  it('sends nothing on closing when nothing was changed', () => {
    panel().unmount()

    expect(saveCustomFieldValues).not.toHaveBeenCalled()
  })
})
