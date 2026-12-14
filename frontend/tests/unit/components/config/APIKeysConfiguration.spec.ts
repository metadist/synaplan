import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'

import APIKeysConfiguration from '@/components/config/APIKeysConfiguration.vue'
import { ApiError } from '@/services/api/httpClient'

const { listApiKeys, createApiKey, auth } = vi.hoisted(() => ({
  listApiKeys: vi.fn(),
  createApiKey: vi.fn(),
  auth: { isPro: true },
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/channels/api' }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success: vi.fn(), error: vi.fn() }),
}))

vi.mock('@/composables/useDialog', () => ({
  useDialog: () => ({ confirm: vi.fn() }),
}))

vi.mock('@/services/api/httpClient', () => ({
  getConfigSync: () => ({ features: { computeEnabled: false } }),
  ApiError: class ApiError extends Error {
    constructor(
      public readonly status: number,
      message: string,
      public readonly code?: string
    ) {
      super(message)
    }
  },
}))

vi.mock('@/composables/useAuth', () => ({
  useAuth: () => ({ isPro: auth.isPro }),
}))

vi.mock('@/services/api/apiKeysApi', () => ({
  listApiKeys,
  createApiKey,
  updateApiKey: vi.fn(),
  revokeApiKey: vi.fn(),
}))

const SECRET = 'sk_live_once_only_do_not_lose'

describe('APIKeysConfiguration — one-time key dialog', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval'] })
    auth.isPro = true
    listApiKeys.mockResolvedValue({ api_keys: [] })
    createApiKey.mockResolvedValue({
      success: true,
      message: 'created',
      api_key: {
        id: 7,
        name: 'Claude',
        key: SECRET,
        key_prefix: 'sk_live_…',
        scopes: ['api'],
        created: 1_700_000_000,
        status: 'active',
        last_used: null,
      },
    })
    const app = document.createElement('div')
    app.id = 'app'
    document.body.appendChild(app)
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    document.getElementById('app')?.remove()
    vi.useRealTimers()
    vi.clearAllMocks()
  })

  const mountPage = async () => {
    wrapper = mount(APIKeysConfiguration, {
      attachTo: document.getElementById('app')!,
      global: {
        stubs: {
          PageHeader: { template: '<div />' },
          ApiModelIds: { template: '<div />' },
          RouterLink: { template: '<a><slot /></a>' },
        },
      },
    })
    await flushPromises()
    return wrapper
  }

  const openDialog = async () => {
    const page = await mountPage()
    await page.get('[data-testid="input-key-name"]').setValue('Claude')
    await page.get('[data-testid="btn-create"]').trigger('click')
    await flushPromises()
    return page
  }

  const dialog = () => document.querySelector('[data-testid="modal-api-key-created-dialog"]')

  it('keeps the new key on screen until the dialog is closed', async () => {
    await openDialog()

    expect(dialog()?.getAttribute('role')).toBe('dialog')
    expect(dialog()?.getAttribute('aria-modal')).toBe('true')
    expect(document.activeElement).toBe(document.querySelector('[data-testid="btn-copy"]'))
    expect(dialog()?.textContent).toContain(SECRET)
    expect(document.body.textContent).not.toContain('close automatically')

    await vi.advanceTimersByTimeAsync(60_000)

    expect(dialog()?.textContent).toContain(SECRET)
  })

  const click = async (testId: string) => {
    document.querySelector<HTMLElement>(`[data-testid="${testId}"]`)?.click()
    await flushPromises()
  }

  it('closes from Close, Escape, and the backdrop', async () => {
    const page = await openDialog()

    await click('btn-close')
    expect(dialog()).toBeNull()

    await page.get('[data-testid="input-key-name"]').setValue('Claude again')
    await page.get('[data-testid="btn-create"]').trigger('click')
    await flushPromises()
    expect(dialog()?.textContent).toContain(SECRET)

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(dialog()).toBeNull()

    await page.get('[data-testid="input-key-name"]').setValue('Claude once more')
    await page.get('[data-testid="btn-create"]').trigger('click')
    await flushPromises()
    expect(dialog()).not.toBeNull()

    await click('modal-api-key-created')
    expect(dialog()).toBeNull()
    expect(document.body.textContent).not.toContain(SECRET)
  })

  it('keeps Tab inside the dialog', async () => {
    await openDialog()
    const close = document.querySelector<HTMLElement>('[data-testid="btn-close"]')
    close?.focus()

    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab' }))

    expect(document.activeElement).toBe(document.querySelector('[data-testid="btn-copy"]'))
  })

  it('says to confirm the email address when the server refuses an unverified one', async () => {
    createApiKey.mockRejectedValue(new ApiError(403, 'server sentence', 'API_ADDRESS_UNVERIFIED'))
    const page = await openDialog()

    expect(dialog()).toBeNull()
    expect(page.text()).toContain('Confirm your email address first')
    expect(page.text()).not.toContain('server sentence')
  })

  it('offers plans instead of a key form on a free account', async () => {
    auth.isPro = false
    const page = await mountPage()

    expect(page.find('[data-testid="section-plan-required"]').exists()).toBe(true)
    expect(page.find('[data-testid="section-create-key"]').exists()).toBe(false)
    expect(page.text()).toContain('API keys are part of a paid plan.')
    expect(page.get('[data-testid="link-see-plans"]').text()).toContain('See plans')
    expect(page.find('[data-testid="section-empty"]').exists()).toBe(false)
    expect(page.find('[data-testid="section-keys-table"]').exists()).toBe(false)
  })

  it('keeps existing keys on a free account so they can be turned off, not back on', async () => {
    auth.isPro = false
    listApiKeys.mockResolvedValue({
      api_keys: [
        {
          id: 3,
          name: 'Old key',
          key_prefix: 'sk_abcde...',
          status: 'inactive',
          scopes: [],
          created: 1_700_000_000,
          last_used: 0,
        },
      ],
    })
    const page = await mountPage()

    expect(page.find('[data-testid="section-keys-table"]').exists()).toBe(true)
    expect(page.find('[data-testid="btn-activate"]').exists()).toBe(false)
    expect(page.find('[data-testid="btn-delete"]').exists()).toBe(true)
  })

  it('marks keys from before scopes as legacy and says what to do', async () => {
    const key = (id: number, name: string, scopes: string[]) => ({
      id,
      name,
      key_prefix: 'sk_abcde...',
      status: 'active',
      scopes,
      created: 1_700_000_000,
      last_used: 0,
    })
    listApiKeys.mockResolvedValue({
      api_keys: [key(4, 'Nextcloud', ['legacy']), key(5, 'Scripts', ['api'])],
    })
    const page = await mountPage()

    const rows = page.findAll('[data-testid="item-api-key"]')
    expect(rows[0].find('[data-testid="badge-legacy-key"]').exists()).toBe(true)
    expect(rows[1].find('[data-testid="badge-legacy-key"]').exists()).toBe(false)
    expect(page.find('[data-testid="text-legacy-hint"]').exists()).toBe(true)
  })

  it('shows no legacy hint without a legacy key', async () => {
    listApiKeys.mockResolvedValue({
      api_keys: [
        {
          id: 5,
          name: 'Scripts',
          key_prefix: 'sk_abcde...',
          status: 'active',
          scopes: ['api'],
          created: 1_700_000_000,
          last_used: 0,
        },
      ],
    })
    const page = await mountPage()

    expect(page.find('[data-testid="text-legacy-hint"]').exists()).toBe(false)
  })
})
