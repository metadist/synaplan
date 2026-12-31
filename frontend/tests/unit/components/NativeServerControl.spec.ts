import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'

const { logout, saveServer, reload } = vi.hoisted(() => ({
  logout: vi.fn(async () => {}),
  saveServer: vi.fn(async (): Promise<{ ok: boolean; error?: string }> => ({ ok: true })),
  reload: vi.fn(),
}))

vi.mock('@iconify/vue', () => ({ Icon: { template: '<i />' } }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ logout }) }))
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: vi.fn() }) }))
vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))
vi.mock('@/services/api/nativeAuth', () => ({ clearAllNativeTokens: vi.fn(async () => {}) }))
vi.mock('@/services/api/nativeServer', () => ({
  isNativeServerControlAvailable: () => true,
  getNativeServerUrl: () => 'https://one.example.com',
  getNativeDefaultServerUrl: () => 'https://one.example.com',
  saveNativeServerUrl: saveServer,
  resetNativeServerUrl: vi.fn(),
  reloadNativeApp: reload,
}))

import NativeServerControl from '@/components/NativeServerControl.vue'

const DRAFT = 'synaplan_input_u2_chat_7'
const FOLDERS = 'synaplan:files:pending-folders:u2'

async function switchServer() {
  const wrapper = mount(NativeServerControl, { global: { mocks: { $t: (key: string) => key } } })
  await flushPromises()
  await wrapper.get('[data-testid="input-app-server-url"]').setValue('https://two.example.com')
  await wrapper.get('[data-testid="btn-app-server-save"]').trigger('click')
  await flushPromises()
}

describe('changing the server of the app', () => {
  beforeEach(() => {
    localStorage.setItem(DRAFT, JSON.stringify({ message: 'Half', timestamp: Date.now() }))
    localStorage.setItem(FOLDERS, JSON.stringify(['Divorce']))
    localStorage.setItem('theme', 'dark')
  })

  afterEach(() => {
    localStorage.clear()
    vi.clearAllMocks()
  })

  it('leaves nothing somebody typed for the account with the same number there', async () => {
    await switchServer()

    expect(localStorage.getItem(DRAFT)).toBeNull()
    expect(localStorage.getItem(FOLDERS)).toBeNull()
    expect(localStorage.getItem('theme')).toBe('dark')
    expect(logout).toHaveBeenCalledWith(true)
    expect(reload).toHaveBeenCalledOnce()
  })

  it('keeps everything when the new server does not answer', async () => {
    saveServer.mockResolvedValueOnce({ ok: false, error: 'unreachable' })
    await switchServer()

    expect(localStorage.getItem(DRAFT)).not.toBeNull()
    expect(localStorage.getItem(FOLDERS)).not.toBeNull()
    expect(logout).not.toHaveBeenCalled()
  })
})
