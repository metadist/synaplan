import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

vi.mock('@/components/widgets/ChatWidget.vue', () => ({
  default: defineComponent({
    inheritAttrs: false,
    render: () => h('p', 'chat'),
  }),
}))

const HOST_LANGUAGE = 'de-AT'

async function openWidget(widgetId = 'wdg_unit_test'): Promise<HTMLElement> {
  const { default: SynaplanWidget } = await import('@/widget')
  await SynaplanWidget.init({
    widgetId,
    apiUrl: 'http://localhost',
    isPreview: true,
    lazy: false,
  })

  return vi.waitFor(() => {
    const root = document
      .querySelector('#synaplan-widget-host')
      ?.shadowRoot?.querySelector<HTMLElement>('#synaplan-widget-root')
    expect(root?.textContent).toBe('chat')
    return root!
  })
}

async function removeWidget(): Promise<void> {
  const { default: SynaplanWidget } = await import('@/widget')
  SynaplanWidget.destroy()
}

describe('the embedded widget and the language of the host page', () => {
  beforeEach(() => {
    vi.resetModules()
    localStorage.clear()
    document.documentElement.lang = HOST_LANGUAGE
  })

  afterEach(async () => {
    await removeWidget()
    localStorage.clear()
    document.documentElement.removeAttribute('lang')
    window.history.replaceState(null, '', '/')
  })

  it('marks its own root and leaves the page and its storage alone', async () => {
    const root = await openWidget()

    expect(root.lang).toBe('en')
    expect(document.documentElement.lang).toBe(HOST_LANGUAGE)
    expect(localStorage.getItem('language')).toBeNull()
  })

  it('keeps a value the host page stores under its own language key', async () => {
    localStorage.setItem('language', HOST_LANGUAGE)

    await openWidget()

    expect(localStorage.getItem('language')).toBe(HOST_LANGUAGE)
  })

  it('follows a supported language of the host page without writing anything', async () => {
    localStorage.setItem('language', 'tr')

    const root = await openWidget()

    expect(root.lang).toBe('tr')
    expect(localStorage.getItem('language')).toBe('tr')
    expect(localStorage.getItem('synaplan_widget_language')).toBeNull()
  })

  it('remembers ?lang= under its own key and uses it on the next page', async () => {
    localStorage.setItem('language', 'es')
    window.history.replaceState(null, '', '/?lang=fr')

    expect((await openWidget()).lang).toBe('fr')
    expect(document.documentElement.lang).toBe(HOST_LANGUAGE)
    expect(localStorage.getItem('language')).toBe('es')
    expect(localStorage.getItem('synaplan_widget_language')).toBe('fr')

    await removeWidget()
    vi.resetModules()
    window.history.replaceState(null, '', '/')

    expect((await openWidget('wdg_second')).lang).toBe('fr')
    expect(document.documentElement.lang).toBe(HOST_LANGUAGE)
    expect(localStorage.getItem('language')).toBe('es')
  })
})
