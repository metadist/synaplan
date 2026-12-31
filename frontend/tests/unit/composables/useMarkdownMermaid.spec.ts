import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Config } from 'dompurify'

const sanitize = vi.fn<(input: string, options: Config) => string>((input) => input)
const addHook = vi.fn<(name: string, hook: (node: Element) => void) => void>()
const removeHook = vi.fn<(name: string) => void>()

vi.mock('dompurify', () => ({ default: { sanitize, addHook, removeHook } }))

const { sanitizeMermaidSvg } = await import('@/composables/useMarkdownMermaid')
const { keepFromLoading } = await import('@/utils/answerAddresses')

// happy-dom does not switch foreignObject children to the XHTML namespace the
// way browsers do, so DOMPurify's real output differs there. These tests pin
// the options; the rendered labels are checked in the browser.
describe('sanitizeMermaidSvg', () => {
  beforeEach(() => {
    sanitize.mockClear()
    addHook.mockClear()
    removeHook.mockClear()
  })

  it('keeps foreignObject labels as an HTML integration point', () => {
    sanitizeMermaidSvg('<svg></svg>')

    const options = sanitize.mock.calls[0]?.[1]
    if (!options) throw new Error('sanitize was not called')
    expect(options.ADD_TAGS).toContain('foreignObject')
    expect(options.HTML_INTEGRATION_POINTS).toEqual({ foreignobject: true })
  })

  it('keeps the SVG and HTML profiles and forbids form controls and style sheets', () => {
    sanitizeMermaidSvg('<svg></svg>')

    const options = sanitize.mock.calls[0]?.[1]
    if (!options) throw new Error('sanitize was not called')
    expect(options.USE_PROFILES).toEqual({ svg: true, svgFilters: true, html: true })
    expect(options.FORBID_TAGS).toEqual(
      expect.arrayContaining(['form', 'input', 'button', 'textarea', 'select', 'style'])
    )
  })

  it('takes out what a diagram would load, and leaves the hook to nobody else', () => {
    sanitize.mockImplementationOnce((input) => {
      expect(addHook).toHaveBeenCalledWith('afterSanitizeAttributes', keepFromLoading)
      expect(removeHook).not.toHaveBeenCalled()
      return input
    })
    sanitizeMermaidSvg('<svg></svg>')
    expect(removeHook).toHaveBeenCalledWith('afterSanitizeAttributes')

    sanitize.mockImplementationOnce(() => {
      throw new Error('broken')
    })
    expect(() => sanitizeMermaidSvg('<svg></svg>')).toThrow('broken')
    expect(removeHook).toHaveBeenCalledTimes(2)
  })

  it('returns the sanitized markup', () => {
    sanitize.mockReturnValueOnce('<svg>clean</svg>')

    expect(sanitizeMermaidSvg('<svg>dirty</svg>')).toBe('<svg>clean</svg>')
  })
})
