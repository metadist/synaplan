import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { ref } from 'vue'

const setup = vi.fn()
const isAdmin = ref(false)
const isPro = ref(true)

vi.mock('@/services/api/codingClientApi', () => ({
  codingClientApi: { setup: () => setup() },
}))
vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({
    get isAdmin() {
      return isAdmin.value
    },
    get isPro() {
      return isPro.value
    },
  }),
}))

import KiloCodeAppPanel from '@/components/apps/panels/KiloCodeAppPanel.vue'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')
const model = (id: string, name: string) => ({
  id,
  name,
  provider: 'TensorX',
  contextWindow: 1048576,
  workingWindow: 256000,
  maxOutput: 64000,
  vision: false,
})
const SETUP = {
  command: 'kilo auth login https://web.example',
  apiBaseUrl: 'https://web.example/v1',
  model: 'z-ai/glm-5.3',
  models: [
    model('moonshotai/kimi-k2.6', 'Kimi K2.6'),
    model('z-ai/glm-5.3', 'GLM 5.3'),
    model('z-ai/glm-5.3-flash', 'GLM 5.3 Flash'),
  ],
}

async function mountPanel() {
  const i18n = createI18n({
    legacy: false,
    locale: 'en',
    messages: { en: asI18nSchema({ apps: en.apps, common: en.common }) },
  })
  const wrapper = mount(KiloCodeAppPanel, {
    global: {
      plugins: [i18n],
      stubs: { RouterLink: { props: ['to'], template: '<a :href="to"><slot /></a>' } },
    },
  })
  await flushPromises()
  return wrapper
}

describe('KiloCodeAppPanel', () => {
  beforeEach(() => {
    isAdmin.value = false
    isPro.value = true
    setup.mockReset().mockResolvedValue(SETUP)
  })

  it('leads from nothing to coding with three commands', async () => {
    const wrapper = await mountPanel()

    expect(wrapper.get('[data-testid="text-kilo-install"]').text()).toBe(
      'npm install -g @kilocode/cli'
    )
    expect(wrapper.get('[data-testid="text-kilo-connect"]').text()).toBe(SETUP.command)
    expect(wrapper.get('[data-testid="text-kilo-start"]').text()).toBe('kilo')
    expect(wrapper.get('[data-testid="section-kilo-steps"]').text()).toContain('GLM 5.3')
    expect(wrapper.find('[data-testid="notice-kilo-plan"]').exists()).toBe(false)
  })

  it('copies the command of this Synaplan', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    const wrapper = await mountPanel()

    await wrapper.get('[data-testid="btn-copy-kilo-connect"]').trigger('click')
    await flushPromises()

    expect(writeText).toHaveBeenCalledWith(SETUP.command)
    expect(wrapper.get('[data-testid="btn-copy-kilo-connect"]').text()).toBe('Copied!')
    vi.unstubAllGlobals()
  })

  it('lists the default model first, with its windows', async () => {
    const wrapper = await mountPanel()
    const rows = wrapper.findAll('[data-testid^="row-coding-model-"]')

    expect(rows.map((row) => row.attributes('data-testid'))).toEqual([
      'row-coding-model-z-ai/glm-5.3',
      'row-coding-model-moonshotai/kimi-k2.6',
      'row-coding-model-z-ai/glm-5.3-flash',
    ])
    expect(rows[0].text()).toContain('1,048,576')
    expect(rows[0].text()).toContain('256,000')
    expect(rows[0].find('[data-testid="badge-main-model"]').exists()).toBe(true)
    expect(rows[1].find('[data-testid="badge-main-model"]').exists()).toBe(false)
  })

  it('keeps a long list short until someone asks for all of it', async () => {
    const more = Array.from({ length: 20 }, (_, index) => model(`m-${index}`, `Model ${index}`))
    setup.mockResolvedValue({ ...SETUP, models: [...SETUP.models, ...more] })
    const wrapper = await mountPanel()
    const rows = () => wrapper.findAll('[data-testid^="row-coding-model-"]').length

    expect(rows()).toBe(8)
    expect(wrapper.get('[data-testid="btn-all-coding-models"]').text()).toContain('23')

    await wrapper.get('[data-testid="btn-all-coding-models"]').trigger('click')
    expect(rows()).toBe(23)
    expect(wrapper.find('[data-testid="btn-all-coding-models"]').exists()).toBe(false)
  })

  it('connects an editor with one command and no installed Kilo Code', async () => {
    const wrapper = await mountPanel()

    expect(wrapper.get('[data-testid="text-kilo-editor"]').text()).toBe(
      'npx -y @kilocode/cli auth login https://web.example'
    )
    expect(wrapper.get('[data-testid="section-kilo-editor"]').text()).toContain('GLM 5.3')
  })

  it('names the values of the form, and the window the form does not ask for', async () => {
    const wrapper = await mountPanel()

    expect(wrapper.get('[data-testid="text-kilo-fieldBaseUrl"]').text()).toBe(SETUP.apiBaseUrl)
    expect(wrapper.get('[data-testid="text-kilo-fieldModel"]').text()).toBe('z-ai/glm-5.3')
    expect(wrapper.get('[data-testid="text-kilo-limit"]').text()).toBe(
      '"limit": {"context":1048576,"input":256000,"output":64000}'
    )
  })

  it('leaves out the working window where it is the whole window', async () => {
    const whole = {
      ...model('z-ai/glm-5.3', 'GLM 5.3'),
      contextWindow: 131072,
      workingWindow: 131072,
    }
    setup.mockResolvedValue({ ...SETUP, models: [whole] })
    const wrapper = await mountPanel()

    expect(wrapper.get('[data-testid="text-kilo-limit"]').text()).toBe(
      '"limit": {"context":131072,"output":64000}'
    )
  })

  it('says it when no model can drive a coding agent, and shows an admin where to add one', async () => {
    setup.mockResolvedValue({ ...SETUP, model: null, models: [] })
    const member = await mountPanel()
    expect(member.find('[data-testid="section-kilo-no-model"]').exists()).toBe(true)
    expect(member.find('[data-testid="section-kilo-steps"]').exists()).toBe(false)
    expect(member.find('[data-testid="link-kilo-add-model"]').exists()).toBe(false)

    isAdmin.value = true
    const admin = await mountPanel()
    expect(admin.get('[data-testid="link-kilo-add-model"]').attributes('href')).toBe('/admin/setup')
  })

  it('tells an account without a plan before it runs the command', async () => {
    isPro.value = false
    const wrapper = await mountPanel()

    expect(wrapper.find('[data-testid="notice-kilo-plan"]').exists()).toBe(true)
  })

  it('offers another try after a failed request', async () => {
    setup.mockRejectedValueOnce(new Error('offline'))
    const wrapper = await mountPanel()

    await wrapper.get('[data-testid="btn-kilo-retry"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-testid="section-kilo-steps"]').exists()).toBe(true)
  })
})
