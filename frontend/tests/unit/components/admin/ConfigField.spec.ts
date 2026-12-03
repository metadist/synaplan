import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia } from 'pinia'

const { mockRoute } = vi.hoisted(() => ({
  mockRoute: { query: {} as Record<string, string> },
}))

vi.mock('vue-router', () => ({
  useRoute: () => mockRoute,
}))
import ConfigField from '@/components/admin/ConfigField.vue'
import { i18n, type SupportedLanguage } from '@/i18n'
import type { ConfigFieldSchema, ConfigValue } from '@/services/api/adminConfigApi'

const booleanSchema: ConfigFieldSchema = {
  tab: 'auth',
  section: 'access',
  type: 'boolean',
  sensitive: false,
  description: 'Allow visitors to create their own account.',
  default: 'true',
  source: 'database',
}

const mountField = (value: Partial<ConfigValue> = {}) =>
  mount(ConfigField, {
    props: {
      fieldKey: 'REGISTRATION_ENABLED',
      schema: booleanSchema,
      value: { value: 'true', isSet: false, isMasked: false, ...value } as ConfigValue,
    },
    // The field asks the provider catalog store for a help hint.
    global: { plugins: [createPinia()] },
  })

const toggle = (wrapper: ReturnType<typeof mountField>) => wrapper.get('button[role="switch"]')

describe('ConfigField — boolean pinned by an environment variable', () => {
  it('lets an unpinned switch be toggled and reports the change', async () => {
    const wrapper = mountField()

    expect(toggle(wrapper).attributes('disabled')).toBeUndefined()
    await toggle(wrapper).trigger('click')

    expect(wrapper.emitted('update')).toEqual([['REGISTRATION_ENABLED', 'false']])
    expect(wrapper.find('[data-testid="config-field-env-override-hint"]').exists()).toBe(false)
  })

  it('locks the switch and names the variable that pins it', () => {
    const wrapper = mountField({ envOverride: true, effectiveValue: 'false' })

    expect(toggle(wrapper).attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-testid="config-field-env-override-hint"]').text()).toContain(
      'REGISTRATION_ENABLED'
    )
  })

  it('names the CONFIG_* variable when the pin is not the field key itself', () => {
    const wrapper = mount(ConfigField, {
      props: {
        fieldKey: 'BRAND_NAME',
        schema: {
          tab: 'branding',
          section: 'identity',
          type: 'text',
          sensitive: false,
          description: 'Displayed brand name.',
          default: 'Synaplan',
          source: 'database',
        },
        value: {
          value: 'Synaplan',
          isSet: false,
          isMasked: false,
          envOverride: true,
          effectiveValue: 'VS-AP',
          envVar: 'CONFIG_BRANDING_BRAND_NAME',
        },
      },
    })

    const hint = wrapper.get('[data-testid="config-field-env-override-hint"]').text()
    expect(hint).toContain('CONFIG_BRANDING_BRAND_NAME')
    expect(hint).toContain('VS-AP')
    expect(wrapper.get('input').attributes('disabled')).toBeDefined()
  })

  /**
   * The stored row usually still holds the shipped default, so showing it would
   * put an "Enabled" switch directly above a hint reading "Currently: Disabled".
   */
  it('shows what the instance actually does, not the inert stored value', () => {
    const wrapper = mountField({ value: 'true', envOverride: true, effectiveValue: 'false' })

    expect(toggle(wrapper).attributes('aria-checked')).toBe('false')
    expect(wrapper.text()).not.toContain('common.enabled')
  })

  it('keeps showing the stored value while nothing pins the field', () => {
    const wrapper = mountField({ value: 'false' })

    expect(toggle(wrapper).attributes('aria-checked')).toBe('false')
  })
})

describe('ConfigField — select pinned by an environment variable', () => {
  const selectSchema: ConfigFieldSchema = {
    tab: 'auth',
    section: 'access',
    type: 'select',
    sensitive: false,
    description: 'How a visitor gets an account.',
    default: 'open',
    source: 'database',
    options: ['open', 'admission'],
  }

  const mountSelect = (value: Partial<ConfigValue> = {}) =>
    mount(ConfigField, {
      props: {
        fieldKey: 'REGISTRATION_MODE',
        schema: selectSchema,
        value: { value: 'open', isSet: false, isMasked: false, ...value } as ConfigValue,
      },
    })

  beforeEach(() => {
    i18n.global.locale.value = 'en'
  })

  it('shows the pinned mode, locks the select, and names that mode', () => {
    const wrapper = mountSelect({ value: 'open', envOverride: true, effectiveValue: 'admission' })
    const select = wrapper.get('select')

    expect(select.attributes('disabled')).toBeDefined()
    expect((select.element as HTMLSelectElement).value).toBe('admission')
    expect(wrapper.get('[data-testid="config-field-env-override-hint"]').text()).toContain(
      'Admission — a plan or an invitation code'
    )
    expect(wrapper.get('[data-testid="config-field-env-override-hint"]').text()).not.toContain(
      'Disabled'
    )
  })

  it('keeps an unpinned select editable', async () => {
    const wrapper = mountSelect()
    const select = wrapper.get('select')

    expect(select.attributes('disabled')).toBeUndefined()
    await select.setValue('admission')

    expect(wrapper.emitted('update')).toBeUndefined()
    expect(wrapper.text()).toContain('Unsaved changes')
  })
})

describe('ConfigField — text pinned by an environment variable', () => {
  const textSchema: ConfigFieldSchema = {
    tab: 'channels',
    section: 'mcp',
    type: 'text',
    sensitive: false,
    description: 'MCP address of the paired cloud.',
    default: '',
    source: 'database',
  }

  const mountAddress = (value: Partial<ConfigValue> = {}) =>
    mount(ConfigField, {
      props: {
        fieldKey: 'PLATFORM_LINKS_OIDC_CLOUD_MCP_URL',
        schema: textSchema,
        value: { value: '', isSet: false, isMasked: false, ...value } as ConfigValue,
      },
      global: { plugins: [createPinia()] },
    })

  it('shows the pinned address, locks the field, and does not call it disabled', () => {
    const wrapper = mountAddress({
      envOverride: true,
      effectiveValue: 'http://opencloud-mcp:8090/mcp',
    })
    const input = wrapper.get('input')

    expect(input.attributes('disabled')).toBeDefined()
    expect((input.element as HTMLInputElement).value).toBe('http://opencloud-mcp:8090/mcp')
    const hint = wrapper.get('[data-testid="config-field-env-override-hint"]').text()
    expect(hint).toContain('PLATFORM_LINKS_OIDC_CLOUD_MCP_URL')
    expect(hint).toContain('http://opencloud-mcp:8090/mcp')
    expect(hint).not.toContain('Disabled')
  })
})

describe('ConfigField — clearing a saved value', () => {
  const textSchema: ConfigFieldSchema = {
    tab: 'branding',
    section: 'colors',
    type: 'text',
    sensitive: false,
    description: 'Primary accent color as a hex value.',
    default: '#003fc7',
    source: 'database',
  }

  const mountText = (value: Partial<ConfigValue> = {}) =>
    mount(ConfigField, {
      props: {
        fieldKey: 'BRAND_PRIMARY_COLOR',
        schema: textSchema,
        value: { value: '#7ec8ff', isSet: true, isMasked: false, ...value } as ConfigValue,
      },
    })

  let previousLocale: SupportedLanguage

  beforeEach(() => {
    previousLocale = i18n.global.locale.value as SupportedLanguage
    i18n.global.locale.value = 'en'
  })

  afterEach(() => {
    i18n.global.locale.value = previousLocale
  })

  it('offers a clear action that removes the saved value', async () => {
    const wrapper = mountText()

    await wrapper.get('[data-testid="config-field-clear"]').trigger('click')

    expect(wrapper.emitted('update')).toEqual([['BRAND_PRIMARY_COLOR', '']])
  })

  it('hides clear when nothing has been saved', () => {
    const wrapper = mountText({ value: '#003fc7', isSet: false })

    expect(wrapper.find('[data-testid="config-field-clear"]').exists()).toBe(false)
  })

  it('treats saving an emptied field as a clear', async () => {
    const wrapper = mountText()

    await wrapper.get('input').setValue('')
    await wrapper.get('button.btn-primary').trigger('click')

    expect(wrapper.emitted('update')).toEqual([['BRAND_PRIMARY_COLOR', '']])
  })

  it('does not offer clear on a boolean switch', () => {
    const wrapper = mountField({ value: 'true', isSet: true })

    expect(wrapper.find('[data-testid="config-field-clear"]').exists()).toBe(false)
  })
})

describe('ConfigField — locale overlay for backend schema copy', () => {
  const mountOverlay = (
    fieldKey: string,
    schema: ConfigFieldSchema,
    value: Partial<ConfigValue> = {}
  ) =>
    mount(ConfigField, {
      props: {
        fieldKey,
        schema,
        value: { value: 'true', isSet: true, isMasked: false, ...value } as ConfigValue,
      },
    })

  let previousLocale: SupportedLanguage

  beforeEach(() => {
    previousLocale = i18n.global.locale.value as SupportedLanguage
    i18n.global.locale.value = 'en'
  })

  afterEach(() => {
    i18n.global.locale.value = previousLocale
  })

  it('shows the translated description when a locale key exists', () => {
    const wrapper = mountOverlay('COMPUTE_ENABLED', {
      tab: 'processing',
      section: 'compute',
      type: 'boolean',
      sensitive: false,
      description: 'English schema fallback that must not appear.',
      default: 'false',
      source: 'database',
    })

    expect(wrapper.text()).toContain(
      'Let the AI do short file work (Python or Node) on copies of files you chose.'
    )
    expect(wrapper.text()).not.toContain('English schema fallback that must not appear.')
  })

  it('names a feature switch in words and keeps the config key', () => {
    const wrapper = mountOverlay('FEATURE_DESKTOP_AGENT_ENABLED', {
      tab: 'features',
      section: 'platforms',
      type: 'boolean',
      sensitive: false,
      description: 'English schema fallback that must not appear.',
      default: 'true',
      source: 'database',
    })

    expect(wrapper.get('[data-testid="config-field-title"]').text()).toBe('Synaplan Desktop')
    expect(wrapper.text()).toContain('FEATURE_DESKTOP_AGENT_ENABLED')
    expect(wrapper.text()).toContain('waiting tasks are not picked up')
    expect(wrapper.text()).toContain('There is no installer yet')
    expect(wrapper.text()).not.toContain('English schema fallback that must not appear.')
  })

  it('falls back to the schema description when no locale key exists', () => {
    const wrapper = mountOverlay('REGISTRATION_ENABLED', booleanSchema, {
      value: 'true',
      isSet: false,
    })

    expect(wrapper.text()).toContain('Allow visitors to create their own account.')
  })

  it('translates select option labels when locale keys exist', () => {
    const wrapper = mountOverlay(
      'COMPUTE_REQUIRE_TIER',
      {
        tab: 'processing',
        section: 'compute',
        type: 'select',
        sensitive: false,
        description: 'Minimum isolation',
        default: 'docker',
        source: 'database',
        options: ['docker', 'gvisor', 'microvm'],
      },
      { value: 'docker' }
    )

    const labels = wrapper.findAll('option').map((opt) => opt.text())
    expect(labels).toEqual([
      'Standard (plain Docker)',
      'Strong isolation (gVisor)',
      'Virtual machine (microVM)',
    ])
  })
})

describe('ConfigField — search deep link', () => {
  afterEach(() => {
    mockRoute.query = {}
  })

  it('rings the field a search result points at', () => {
    mockRoute.query = { highlight: 'REGISTRATION_ENABLED' }

    expect(mountField().find('[data-testid="config-field-highlighted"]').exists()).toBe(true)
  })

  it('leaves every other field unmarked', () => {
    mockRoute.query = { highlight: 'MAILER_DSN' }

    expect(mountField().find('[data-testid="config-field-highlighted"]').exists()).toBe(false)
  })
})

/**
 * A page of secret settings must never read as a sign-in form to the browser:
 * a password manager would otherwise fill the saved account password into the
 * first secret field (and the account e-mail into the text field before it)
 * on every load, and handleInput would offer that password for saving.
 */
describe('ConfigField — never a sign-in form for the password manager', () => {
  const mountWithType = (type: ConfigFieldSchema['type'], fieldKey: string) =>
    mount(ConfigField, {
      props: {
        fieldKey,
        schema: { ...booleanSchema, type, default: '' },
        value: { value: '', isSet: false, isMasked: false } as ConfigValue,
      },
    })

  it('tells the browser a secret is a new credential, never a saved one', () => {
    const input = mountWithType('password', 'WHATSAPP_ACCESS_TOKEN').get('input')

    expect(input.attributes('type')).toBe('password')
    expect(input.attributes('autocomplete')).toBe('new-password')
    expect(input.attributes('data-1p-ignore')).toBeDefined()
    expect(input.attributes('data-lpignore')).toBe('true')
    expect(input.attributes('data-bwignore')).toBeDefined()
  })

  it('switches autofill off on text and e-mail settings', () => {
    expect(mountWithType('text', 'M365_TENANT').get('input').attributes('autocomplete')).toBe('off')
    expect(mountWithType('email', 'GMAIL_USERNAME').get('input').attributes('autocomplete')).toBe(
      'off'
    )
  })
})
