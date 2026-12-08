import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import type { ConfigSchema } from '@/services/api/adminConfigApi'

/**
 * A switch in System configuration reaches the server: the click on a
 * section's switch ends as the PUT the backend stores. ConfigField, the
 * section body, useSystemConfig and adminConfigApi run as they ship; httpClient
 * is faked, so the answers below skip its response parsing.
 * AdminSwitchReachesMembersTest picks up from that request on the server.
 */

const { httpClient, reload, success, showError } = vi.hoisted(() => ({
  httpClient: vi.fn(),
  reload: vi.fn(),
  success: vi.fn(),
  showError: vi.fn(),
}))

vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  httpClient,
}))

vi.mock('vue-router', () => ({
  useRoute: () => ({ query: {} }),
}))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error: showError }),
}))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ reload }),
}))

import ConfigSectionBody from '@/components/admin/ConfigSectionBody.vue'
import { useSystemConfig } from '@/composables/useSystemConfig'
import { i18n } from '@/i18n'

const SWITCH = 'FEATURE_SAVEDTASKS_PROBE_ENABLED'

const schema: ConfigSchema = {
  tabs: {
    features: {
      label: 'Features',
      sections: { automation: { label: 'Automation', fields: [SWITCH] } },
    },
  },
  fields: {
    [SWITCH]: {
      tab: 'features',
      section: 'automation',
      type: 'boolean',
      sensitive: false,
      description: 'Let people save tasks.',
      default: 'true',
      source: 'database',
    },
  },
}

function answer(url: string, init?: { method?: string }) {
  if (url === '/api/v1/admin/config/schema') return Promise.resolve({ success: true, schema })
  if (url === '/api/v1/admin/config/values' && init?.method === 'PUT') {
    return Promise.resolve({ success: true, requiresRestart: false })
  }
  if (url === '/api/v1/admin/config/values') {
    return Promise.resolve({
      success: true,
      values: { [SWITCH]: { value: 'true', isSet: true, isMasked: false } },
    })
  }
  return Promise.reject(new Error(`unexpected request ${url}`))
}

async function mountSection() {
  const Harness = defineComponent({
    setup() {
      const config = useSystemConfig()
      return { config }
    },
    render() {
      const section = this.config.resolveSection({ tab: 'features', section: 'automation' })
      return section ? h(ConfigSectionBody, { section, config: this.config }) : h('div')
    },
  })
  const wrapper = mount(Harness, { global: { plugins: [createPinia(), i18n] } })
  await wrapper.vm.config.load()
  await flushPromises()
  return wrapper
}

const putCalls = () =>
  httpClient.mock.calls.filter(
    ([, init]) => (init as { method?: string } | undefined)?.method === 'PUT'
  )

describe('ConfigSectionBody — a switch reaches the server', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    httpClient.mockImplementation(answer)
    reload.mockResolvedValue(undefined)
  })

  it('sends the switch key and its new value when the admin turns it off and on', async () => {
    const wrapper = await mountSection()
    const toggle = wrapper.get(`button[role="switch"][id="${SWITCH}"]`)
    expect(toggle.attributes('aria-checked')).toBe('true')

    await toggle.trigger('click')
    await flushPromises()

    expect(putCalls()).toHaveLength(1)
    expect(putCalls()[0][0]).toBe('/api/v1/admin/config/values')
    expect(JSON.parse(String((putCalls()[0][1] as { body: string }).body))).toEqual({
      key: SWITCH,
      value: 'false',
    })
    expect(toggle.attributes('aria-checked')).toBe('false')
    expect(success).toHaveBeenCalledTimes(1)
    expect(showError).not.toHaveBeenCalled()

    await toggle.trigger('click')
    await flushPromises()

    expect(putCalls()).toHaveLength(2)
    expect(JSON.parse(String((putCalls()[1][1] as { body: string }).body))).toEqual({
      key: SWITCH,
      value: 'true',
    })
  })
})
