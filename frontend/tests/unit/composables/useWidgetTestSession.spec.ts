import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { useWidgetTestSession } from '@/composables/useWidgetTestSession'
import { endWidgetTest } from '@/services/api/widgetTestMode'

vi.mock('@/services/api/widgetTestMode', () => ({ endWidgetTest: vi.fn(async () => undefined) }))

const ended = vi.mocked(endWidgetTest)

function setup() {
  let test!: ReturnType<typeof useWidgetTestSession>
  const wrapper = mount(
    defineComponent({
      setup() {
        test = useWidgetTestSession()
        return () => h('div')
      },
    })
  )
  return { test, wrapper }
}

describe('useWidgetTestSession', () => {
  beforeEach(() => ended.mockClear())

  it('deletes the test when it is closed, once', () => {
    const { test, wrapper } = setup()
    test.startTest('wdg_1', 'sess_1')
    expect(ended).not.toHaveBeenCalled()

    test.endTest()
    test.endTest()
    wrapper.unmount()

    expect(ended.mock.calls).toEqual([['wdg_1', 'sess_1', false]])
  })

  it('deletes the test when the page is left', () => {
    const { test, wrapper } = setup()
    test.startTest('wdg_1', 'sess_1')

    wrapper.unmount()

    expect(ended.mock.calls).toEqual([['wdg_1', 'sess_1', false]])
  })

  it('deletes the test when the browser tab goes, and again when the page came back', () => {
    const { test, wrapper } = setup()
    test.startTest('wdg_1', 'sess_1')

    window.dispatchEvent(new Event('pagehide'))
    test.endTest()

    expect(ended.mock.calls).toEqual([
      ['wdg_1', 'sess_1', true],
      ['wdg_1', 'sess_1', false],
    ])
    wrapper.unmount()
    window.dispatchEvent(new Event('pagehide'))
    expect(ended).toHaveBeenCalledTimes(2)
  })

  it('deletes the earlier test when a new one starts', () => {
    const { test, wrapper } = setup()
    test.startTest('wdg_1', 'sess_1')
    test.startTest('wdg_1', 'sess_2')

    expect(ended.mock.calls).toEqual([['wdg_1', 'sess_1', false]])
    wrapper.unmount()
  })

  it('does not disturb closing when the request fails', async () => {
    ended.mockRejectedValueOnce(new Error('offline'))
    const { test, wrapper } = setup()
    test.startTest('wdg_1', 'sess_1')

    expect(() => test.endTest()).not.toThrow()
    await Promise.resolve()
    wrapper.unmount()
  })
})
