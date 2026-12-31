// @vitest-environment node
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/**
 * Safari on an iPhone zooms the page into a focused field whose font is below
 * 16px. `style.css` makes every field 16px on a touch screen by raising the size
 * tokens inside it. A size written as a plain value gets around that rule.
 *
 * This reads static `class` attributes and the style block of the same file. It
 * does not see a class that is bound with `:class`.
 */
const src = fileURLToPath(new URL('../../../src/', import.meta.url))

const CSS_COMMENT = /\/\*[\s\S]*?\*\//g
/** A comment is a match of its own, so a field inside it is not read as a field. */
const COMMENT_OR_FIELD = /<!--[\s\S]*?-->|<(?:input|textarea|select)\b(?:"[^"]*"|'[^']*'|[^>"'])*>/g
const CLASSES = /(?<![:\w-])class="([^"]*)"/
/** These show no keyboard and no text, so Safari does not zoom into them. */
const NO_TEXT = /(?<![:\w-])type="(?:checkbox|radio|range|file|color|hidden)"/
const MIN_PX = 16

function pixels(size: string): number | null {
  const match = /^([\d.]+)(px|rem)$/.exec(size.trim())
  if (!match) return null
  return Number(match[1]) * (match[2] === 'rem' ? 16 : 1)
}

const isSmall = (size: string): boolean => (pixels(size) ?? MIN_PX) < MIN_PX

/** The fixed small font sizes that reach a field of this component on touch. */
function smallFieldFonts(source: string): string[] {
  const fields = [...source.matchAll(COMMENT_OR_FIELD)]
    .map(([tag]) => tag)
    .filter((tag) => !tag.startsWith('<!--') && !NO_TEXT.test(tag))
    .map((tag) => (CLASSES.exec(tag)?.[1] ?? '').split(/\s+/))

  const utilities = fields
    .filter((classes) => !classes.some((name) => name.startsWith('pointer-coarse:text-base')))
    .flat()
    .filter((name) => isSmall(/(?:^|:)text-\[([^\]]+)\]/.exec(name)?.[1] ?? ''))

  const styles = [...source.matchAll(/<style\b[^>]*>([\s\S]*?)<\/style>/g)].map(([, css]) => css)
  const rules = [
    ...styles
      .join('\n')
      .replace(CSS_COMMENT, '')
      .matchAll(/([^{};]+)\{([^{}]*)\}/g),
  ]
    .filter(([, , body]) => isSmall(/(?:^|[;\s])font-size:\s*([^;}]+)/.exec(body)?.[1] ?? ''))
    .map(([, selector]) => selector.trim())
    .filter((selector) =>
      fields.flat().some((name) => name && selector.split(/[\s,>:]+/).includes(`.${name}`))
    )

  return [...utilities, ...rules]
}

describe('fields on a touch screen', () => {
  it('get a 16px font on 20px lines from the shared style', () => {
    const css = readFileSync(join(src, 'style.css'), 'utf8').replace(CSS_COMMENT, '')
    const rule = /@media \(pointer: coarse\) \{\s*(input[^{]+)\{([^}]*)\}/.exec(css)

    expect(rule?.[1].replace(/\s+/g, ' ').trim()).toMatch(/, textarea, select$/)
    const body = rule?.[2] ?? ''
    for (const size of ['xs', 'sm']) {
      expect(body).toContain(`--text-${size}: max(1rem, 16px);`)
      expect(body).toContain(`--text-${size}--line-height: 1.25;`)
    }
    expect(body).toMatch(/\sfont-size: max\(1rem, 16px\);/)
  })

  it('have no smaller size that the shared style cannot reach', () => {
    const found = readdirSync(src, { recursive: true, encoding: 'utf8' })
      .filter((file) => file.endsWith('.vue'))
      .flatMap((file) =>
        smallFieldFonts(readFileSync(join(src, file), 'utf8')).map((size) => `${file}: ${size}`)
      )

    expect(found, 'use text-sm, or var(--text-sm) in a style block').toEqual([])
  })

  it.each([
    ['<input class="text-[13px]" />', ['text-[13px]']],
    ['<input class="md:text-[0.8rem]" />', ['md:text-[0.8rem]']],
    ['<input class="text-[13px] pointer-coarse:text-base/5" />', []],
    ['<input class="text-[17px] text-sm" />', []],
    ['<!-- <input class="text-[13px]" /> -->', []],
    ['<input type="checkbox" class="text-[13px]" />', []],
    ['<input class="f" /><style scoped>.f { font-size: 0.875rem; }</style>', ['.f']],
    ['<input class="f" /><style scoped>.f { font-size: var(--text-sm); }</style>', []],
    ['<input class="f" /><p class="g" /><style>.g { font-size: 12px; }</style>', []],
  ])('reads %s', (source, expected) => {
    expect(smallFieldFonts(source)).toEqual(expected)
  })
})
