import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import ApiKeyScopeChoices from '@/components/config/ApiKeyScopeChoices.vue'
import { noScopeChoices, type ScopeChoices } from '@/components/config/apiKeyScopes'

const i18n = createI18n({ legacy: false, locale: 'en', missingWarn: false, fallbackWarn: false })

const mountChoices = (props: { computeEnabled?: boolean; hubEnabled?: boolean } = {}) =>
  mount(ApiKeyScopeChoices, {
    props: {
      modelValue: noScopeChoices(),
      computeEnabled: props.computeEnabled ?? false,
      hubEnabled: props.hubEnabled ?? true,
    },
    global: { plugins: [i18n] },
  })

const lastUpdate = (wrapper: ReturnType<typeof mountChoices>): ScopeChoices => {
  const events = wrapper.emitted('update:modelValue') ?? []
  return events[events.length - 1][0] as ScopeChoices
}

describe('ApiKeyScopeChoices', () => {
  it('reports the hub grant the person picks, without touching the other choices', async () => {
    const wrapper = mountChoices()

    await wrapper.get('[data-testid="select-scope-hub"]').setValue('read')

    expect(lastUpdate(wrapper)).toEqual({ ...noScopeChoices(), hub: 'read' })
  })

  it('reports a checked area and offers the MCP server next to the hub', async () => {
    const wrapper = mountChoices()

    await wrapper.get('[data-testid="checkbox-scope-mcp-server"]').setValue(true)

    expect(lastUpdate(wrapper)).toEqual({ ...noScopeChoices(), mcpServer: true })
  })

  it('hides the hub while it is switched off and file work while it is unavailable', () => {
    const wrapper = mountChoices({ hubEnabled: false, computeEnabled: false })

    expect(wrapper.find('[data-testid="select-scope-hub"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="checkbox-scope-compute-run"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="checkbox-scope-iam-read"]').exists()).toBe(true)
  })

  it('says so when nothing is chosen', () => {
    const wrapper = mountChoices()

    expect(wrapper.find('[data-testid="text-scope-none-chosen"]').exists()).toBe(true)
  })

  it('warns about full access and locks the other choices while it is ticked', async () => {
    const wrapper = mountChoices()
    await wrapper.setProps({ modelValue: { ...noScopeChoices(), fullAccess: true } })

    expect(wrapper.find('[data-testid="text-scope-full-access-warning"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="text-scope-none-chosen"]').exists()).toBe(false)
    const api = wrapper.get('[data-testid="checkbox-scope-api"]').element as HTMLInputElement
    const hub = wrapper.get('[data-testid="select-scope-hub"]').element as HTMLSelectElement
    expect(api.disabled).toBe(true)
    expect(hub.disabled).toBe(true)
  })

  it('reports full access when it is ticked', async () => {
    const wrapper = mountChoices()

    await wrapper.get('[data-testid="checkbox-scope-full-access"]').setValue(true)

    expect(lastUpdate(wrapper)).toEqual({ ...noScopeChoices(), fullAccess: true })
  })
})
