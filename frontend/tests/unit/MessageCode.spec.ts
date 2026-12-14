import { describe, it, expect, vi, beforeAll } from 'vitest'
import { mount } from '@vue/test-utils'
import MessageCode from '@/components/MessageCode.vue'
import { ensureHighlighter } from '@/composables/useHighlight'

describe('MessageCode', () => {
  // Ensure highlight.js is loaded before all tests
  beforeAll(async () => {
    await ensureHighlighter()
  })

  it('should render code content', () => {
    const wrapper = mount(MessageCode, {
      props: {
        content: 'const x = 42;',
        language: 'typescript',
        filename: 'example.ts',
      },
    })

    expect(wrapper.text()).toContain('const x = 42;')
  })

  it('should display language label', () => {
    const wrapper = mount(MessageCode, {
      props: {
        content: 'print("hello")',
        language: 'python',
      },
    })

    expect(wrapper.text()).toContain('python')
  })

  it('should display filename', () => {
    const wrapper = mount(MessageCode, {
      props: {
        content: 'const x = 42;',
        filename: 'test.ts',
      },
    })

    expect(wrapper.text()).toContain('test.ts')
  })

  it.each(['text', 'markdown', 'Plaintext', undefined])(
    'wraps long lines of prose blocks (%s) instead of scrolling',
    (language) => {
      const wrapper = mount(MessageCode, { props: { content: 'a long sentence', language } })
      const body = wrapper.get('[data-testid="code-block-body"]')

      expect(body.attributes('data-wrap')).toBe('true')
      expect(body.classes()).toEqual(
        expect.arrayContaining(['whitespace-pre-wrap', 'wrap-break-word'])
      )
    }
  )

  it('keeps the lines of real code and scrolls them', () => {
    const wrapper = mount(MessageCode, { props: { content: 'x = 1', language: 'python' } })
    const body = wrapper.get('[data-testid="code-block-body"]')

    expect(body.attributes('data-wrap')).toBe('false')
    expect(body.classes()).toContain('overflow-x-auto')
    expect(body.classes()).not.toContain('whitespace-pre-wrap')
  })

  it('puts no whitespace around the code inside <pre>', () => {
    const wrapper = mount(MessageCode, { props: { content: 'ROLE', language: 'text' } })
    const pre = wrapper.get('[data-testid="code-block-body"]').element

    expect(pre.textContent).toBe('ROLE')
  })

  it('should have copy button', () => {
    const wrapper = mount(MessageCode, {
      props: {
        content: 'const x = 42;',
      },
    })

    const copyButton = wrapper.find('button')
    expect(copyButton.exists()).toBe(true)
  })

  it('should copy code to clipboard on click', async () => {
    const mockWriteText = vi.fn()
    Object.defineProperty(navigator, 'clipboard', {
      value: {
        writeText: mockWriteText,
      },
      writable: true,
    })

    const wrapper = mount(MessageCode, {
      props: {
        content: 'const x = 42;',
      },
    })

    const copyButton = wrapper.find('button')
    await copyButton.trigger('click')

    expect(mockWriteText).toHaveBeenCalledWith('const x = 42;')
  })

  it('should show copied state after copy', async () => {
    const mockWriteText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', {
      value: {
        writeText: mockWriteText,
      },
      writable: true,
    })

    const wrapper = mount(MessageCode, {
      props: {
        content: 'const x = 42;',
      },
    })

    const copyButton = wrapper.find('button')
    await copyButton.trigger('click')
    await wrapper.vm.$nextTick()

    expect(wrapper.text()).toContain('Copied')
  })
})
