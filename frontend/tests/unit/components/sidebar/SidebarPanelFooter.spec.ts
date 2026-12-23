import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'
import SidebarPanelFooter from '@/components/sidebar/SidebarPanelFooter.vue'

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    isAuthenticated: true,
    isAdmin: true,
    isPro: true,
    user: { email: 'admin@synaplan.com' },
  }),
}))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    billing: { enabled: false },
    auth: { registrationEnabled: false },
    apiBaseUrl: '',
  }),
}))
vi.mock('@/stores/smartSearch', () => ({
  useSmartSearchStore: () => ({ open: vi.fn() }),
}))
vi.mock('@/composables/useAuth', () => ({
  useAuth: () => ({ logout: vi.fn(), isImpersonating: false }),
}))
vi.mock('@/services/api/nativeServer', () => ({ isPurchaseAllowed: () => false }))
vi.mock('@/services/api/nativeHaptics', () => ({ triggerHapticImpact: vi.fn() }))
const push = vi.fn()
vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))

const partnerRuntime: {
  features?: Record<string, boolean>
  partnerRole?: unknown
  managedBy?: unknown
} = {}
vi.mock('@/services/api/httpClient', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/httpClient')>()
  return { ...actual, getConfigSync: () => ({ ...actual.getConfigSync(), ...partnerRuntime }) }
})

const i18nFor = (locale: 'en' | 'de') =>
  createI18n({
    legacy: false,
    locale,
    fallbackLocale: 'en',
    messages: {
      en: asI18nSchema(loadAllMessages('en')),
      de: asI18nSchema(loadAllMessages('de')),
    },
  })

async function openMenu(locale: 'en' | 'de' = 'en') {
  document.body.innerHTML = '<div id="app"></div>'
  const wrapper = mount(SidebarPanelFooter, {
    attachTo: '#app',
    global: {
      plugins: [i18nFor(locale)],
      stubs: { RouterLink: { template: '<a><slot /></a>' } },
    },
  })
  await wrapper.get('[data-testid="btn-sidebar-v2-user"]').trigger('click')
  await flushPromises()
  return wrapper
}

const menuLink = (testid: string): HTMLElement => {
  const el = document.querySelector<HTMLElement>(`[data-testid="${testid}"]`)
  if (!el) throw new Error(`menu link ${testid} not rendered`)
  return el
}

describe('SidebarPanelFooter account menu', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    delete partnerRuntime.features
    delete partnerRuntime.partnerRole
    delete partnerRuntime.managedBy
  })

  it('says nothing about a partner for an account that pays for itself', async () => {
    await openMenu()

    expect(menuLink('btn-sidebar-v2-profile').textContent?.trim()).toBe('Profile')
    expect(document.querySelector('[data-testid="text-sidebar-v2-managed-by"]')).toBeNull()
    expect(document.querySelector('[data-testid="btn-sidebar-v2-partner-account"]')).toBeNull()
  })

  it('names the partner under Profile and links back to the partner in a new tab', async () => {
    partnerRuntime.managedBy = {
      name: 'Alpha Schools',
      accountUrl: 'https://portal.alpha.example/account',
    }
    await openMenu()

    expect(menuLink('btn-sidebar-v2-profile').textContent).toContain('Account from Alpha Schools')

    const back = menuLink('btn-sidebar-v2-partner-account')
    expect(back.getAttribute('href')).toBe('https://portal.alpha.example/account')
    expect(back.getAttribute('target')).toBe('_blank')
    expect(back.getAttribute('rel')).toContain('noopener')
    expect(back.textContent).toContain('Back to Alpha Schools')
  })

  it('names the partner without a link when the partner gave no account page', async () => {
    partnerRuntime.managedBy = { name: 'Alpha Schools', accountUrl: null }
    await openMenu('de')

    expect(menuLink('btn-sidebar-v2-profile').textContent).toContain('Konto von Alpha Schools')
    expect(document.querySelector('[data-testid="btn-sidebar-v2-partner-account"]')).toBeNull()
  })

  it('links the sovereign site to teams and the main site to IT, both in a new tab', async () => {
    await openMenu()

    const eu = menuLink('btn-sidebar-v2-website-eu')
    expect(eu.getAttribute('href')).toBe('https://www.synaplan.eu/')
    expect(eu.getAttribute('target')).toBe('_blank')
    expect(eu.getAttribute('rel')).toContain('noopener')
    expect(eu.textContent).toContain('Teams & public sector')
    expect(eu.textContent).toContain('synaplan.eu')

    const tech = menuLink('btn-sidebar-v2-website-tech')
    expect(tech.getAttribute('href')).toBe('https://www.synaplan.com/de')
    expect(tech.getAttribute('target')).toBe('_blank')
    expect(tech.textContent).toContain('IT & developers')
    expect(tech.textContent).toContain('synaplan.com')
  })

  it('labels the two sites by audience in German too', async () => {
    await openMenu('de')

    expect(menuLink('btn-sidebar-v2-website-eu').textContent).toContain('Fachbereiche & Verwaltung')
    expect(menuLink('btn-sidebar-v2-website-tech').textContent).toContain('IT & Entwicklung')
  })

  it('shows the signed-in email in the menu and keeps logout separate', async () => {
    await openMenu()

    const identity = document.querySelector('[data-testid="text-sidebar-v2-signed-in"]')
    expect(identity?.textContent).toContain('admin@synaplan.com')

    const logout = menuLink('btn-sidebar-v2-logout')
    expect(logout.className).toContain('dropdown-item--danger')

    const eu = menuLink('btn-sidebar-v2-website-eu')
    expect(eu.querySelector('.account-menu-well--teams')).not.toBeNull()
    expect(eu.textContent).not.toContain('…')
    expect(eu.className).not.toMatch(/truncate/)
  })

  it('has no partner entry for an account without a partner role', async () => {
    await openMenu()

    expect(document.querySelector('[data-testid="btn-sidebar-v2-my-partners"]')).toBeNull()
    expect(document.querySelector('[data-testid="btn-sidebar-v2-my-customers"]')).toBeNull()
  })

  it('opens My partners for a distributor and My customers for a manager', async () => {
    partnerRuntime.features = { iamPartners: true }
    partnerRuntime.partnerRole = {
      distributor: true,
      manager: { slug: 'alpha', name: 'Alpha Schools' },
    }
    await openMenu()

    const partners = menuLink('btn-sidebar-v2-my-partners')
    expect(partners.textContent).toContain('My partners')
    expect(menuLink('btn-sidebar-v2-my-customers').textContent).toContain('My customers')

    partners.click()
    expect(push).toHaveBeenCalledWith('/distributor')
  })

  it('shows a distributor only My partners', async () => {
    partnerRuntime.features = { iamPartners: true }
    partnerRuntime.partnerRole = { distributor: true, manager: null }
    await openMenu()

    expect(menuLink('btn-sidebar-v2-my-partners').textContent).toContain('My partners')
    expect(document.querySelector('[data-testid="btn-sidebar-v2-my-customers"]')).toBeNull()
  })
})
