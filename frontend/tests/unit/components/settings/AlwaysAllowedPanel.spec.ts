import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import AlwaysAllowedPanel from '@/components/settings/AlwaysAllowedPanel.vue'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')

const alwaysAllowed = vi.fn()
const revokeAlwaysAllowed = vi.fn()
const success = vi.fn()
const error = vi.fn()

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error }),
}))

vi.mock('@/services/api/approvalsApi', () => ({
  approvalsApi: {
    alwaysAllowed: (...args: unknown[]) => alwaysAllowed(...args),
    revokeAlwaysAllowed: (...args: unknown[]) => revokeAlwaysAllowed(...args),
  },
}))

async function mountPanel() {
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: asI18nSchema(en) } })
  const wrapper = mount(AlwaysAllowedPanel, { global: { plugins: [i18n] } })
  await flushPromises()
  return wrapper
}

describe('AlwaysAllowedPanel', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('names each allowed action and takes one back', async () => {
    const folder = { scope: 'chat_run', tool: 'skill:save_to_folder' }
    const custom = { scope: 'sales-agent', tool: 'custom:crm_update' }
    alwaysAllowed.mockResolvedValue([folder, custom])
    revokeAlwaysAllowed.mockResolvedValue([custom])

    const wrapper = await mountPanel()
    const rows = wrapper.findAll('[data-testid="always-allowed-entry"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Save files to your connected folder')
    expect(rows[0].text()).toContain('In your chats')
    expect(rows[1].text()).toContain('custom:crm_update')
    expect(rows[1].text()).toContain('Agent sales-agent')

    await rows[0].find('[data-testid="btn-always-allowed-revoke"]').trigger('click')
    await flushPromises()

    expect(revokeAlwaysAllowed).toHaveBeenCalledWith(folder)
    expect(wrapper.findAll('[data-testid="always-allowed-entry"]')).toHaveLength(1)
    expect(success).toHaveBeenCalledOnce()
  })

  it('says that nothing is allowed when the list is empty', async () => {
    alwaysAllowed.mockResolvedValue([])

    const wrapper = await mountPanel()

    expect(wrapper.find('[data-testid="always-allowed-empty"]').exists()).toBe(true)
  })

  it('keeps the entry and says so when taking it back fails', async () => {
    alwaysAllowed.mockResolvedValue([{ scope: 'chat_run', tool: 'skill:save_to_folder' }])
    revokeAlwaysAllowed.mockRejectedValue(new Error('offline'))

    const wrapper = await mountPanel()
    await wrapper.find('[data-testid="btn-always-allowed-revoke"]').trigger('click')
    await flushPromises()

    expect(wrapper.findAll('[data-testid="always-allowed-entry"]')).toHaveLength(1)
    expect(error).toHaveBeenCalledOnce()
  })

  it('stays hidden when approvals are off', async () => {
    alwaysAllowed.mockRejectedValue(new Error('Not found'))

    const wrapper = await mountPanel()

    expect(wrapper.find('[data-testid="section-always-allowed"]').exists()).toBe(false)
  })
})
