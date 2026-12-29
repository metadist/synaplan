// @vitest-environment node
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

/**
 * The brand is a deep blue in the light theme, a light blue in the dark one
 * and near white in OLED. White ink on it reads in the light theme only, so a
 * solid brand fill takes `text-on-brand`, which turns with the brand.
 *
 * This reads one class string at a time. It does not see ink on a child of the
 * fill, a gradient or a fill in a style attribute.
 */
const src = fileURLToPath(new URL('../../../src/', import.meta.url))

const VARIANTS = String.raw`(?<![\w\]:/-])((?:[^\s"'\x60:]+:)*)`
const BRAND_FILL = new RegExp(
  VARIANTS +
    String.raw`!?bg-(?:brand(?:-hover|-light)?|\[var\(--brand(?:-hover|-light)?\)\])(?![\w/-])`,
  'g'
)
const WHITE_INK = new RegExp(VARIANTS + String.raw`!?text-white(?![\w-])`, 'g')

const before = (text: string, at: number) =>
  Math.max(...[...`"'\``].map((quote) => text.lastIndexOf(quote, at)))
const after = (text: string, at: number) =>
  Math.min(...[...`"'\``].map((quote) => text.indexOf(quote, at)).filter((end) => end >= 0))

/** Whether both hold at once: in the same state, or one of them in every state. */
const meet = (fill: string, ink: string) => fill === ink || fill === '' || ink === ''

/** Class strings that put white ink on a solid brand fill. */
function whiteOnBrand(text: string): string[] {
  return [...text.matchAll(BRAND_FILL)].flatMap((fill) => {
    const classes = text.slice(before(text, fill.index) + 1, after(text, fill.index))
    const inks = [...classes.matchAll(WHITE_INK)].filter((ink) => meet(fill[1], ink[1]))
    return inks.length > 0 ? [classes.replace(/\s+/g, ' ')] : []
  })
}

describe('ink on a brand fill', () => {
  it.each([
    'class="px-2 bg-brand text-white"',
    'class="text-white/80 bg-[var(--brand)]"',
    `:class="on ? 'bg-brand text-white' : 'txt-secondary'"`,
    'class="hover:bg-[var(--brand)] hover:text-white"',
    'class="text-white bg-red-500 hover:bg-brand"',
    'class="bg-brand-hover text-white"',
  ])('is found in %s', (markup) => {
    expect(whiteOnBrand(markup)).toHaveLength(1)
  })

  it.each([
    'class="bg-brand text-on-brand"',
    'class="bg-brand/10 text-white"',
    'class="hover:bg-brand focus:text-white"',
    `:class="on ? 'bg-brand text-on-brand' : 'bg-red-500 text-white'"`,
  ])('is left alone in %s', (markup) => {
    expect(whiteOnBrand(markup)).toEqual([])
  })

  it('turns with the brand everywhere', () => {
    const found = readdirSync(src, { recursive: true, encoding: 'utf8' })
      .filter((name) => /\.(?:vue|ts)$/.test(name) && !/^(?:generated|i18n|mocks)\//.test(name))
      .flatMap((name) =>
        whiteOnBrand(readFileSync(join(src, name), 'utf8')).map((classes) => `${name}: ${classes}`)
      )

    expect(found, 'White is unreadable on the brand in dark and OLED. Use text-on-brand.').toEqual(
      []
    )
  })
})
