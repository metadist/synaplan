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
 * fill, a gradient, or a color in a style attribute or a style block.
 */
const src = fileURLToPath(new URL('../../../src/', import.meta.url))

const COMMENT = /<!--[\s\S]*?-->|(?<=^|\s)\/\*[\s\S]*?\*\/|(?<=^|\s)\/\/.*$/gm
const CLASS = /^((?:[^\s:[\]]+(?:\[[^\]]*\])?:)*)!?((?:bg|text|txt)-.+?)!?$/
const FILL = /^bg-(?!gradient|linear|clip|cover|center|no-repeat)/
const INK = /^(?:txt-|text-(?!xs$|sm$|base$|lg$|\d?xl$|left$|center$|right$|\[\d))/
const WHITE = /^text-(?:white|\[#fff(?:fff)?\])(?:\/\d+)?$/
/** From 80 % on a fill counts as solid. */
const BRAND =
  /^bg-(?:brand(?:-hover|-light)?|\[var\(--brand(?:-hover|-light)?\)\]|\(--brand(?:-hover|-light)?\))(?:\/(?:[89]\d|100))?$/

type Use = { state: string; utility: string }

/** What an element shows in a state such as `hover:`: its own class for it, else the plain one. */
const shownIn = (state: string, uses: Use[]): string | undefined =>
  (uses.find((use) => use.state === state) ?? uses.find((use) => use.state === ''))?.utility

function isWhiteOnBrand(classes: string): boolean {
  const uses = classes
    .split(/\s+/)
    .flatMap((name) => [...name.matchAll(new RegExp(CLASS, 'g'))])
    .map(([, state, utility]) => ({ state, utility }))
  const fills = uses.filter(({ utility }) => FILL.test(utility))
  const inks = uses.filter(({ utility }) => INK.test(utility))
  return ['', ...uses.map(({ state }) => state)].some(
    (state) => BRAND.test(shownIn(state, fills) ?? '') && WHITE.test(shownIn(state, inks) ?? '')
  )
}

/** Class strings that put white ink on a solid brand fill. */
const whiteOnBrand = (text: string): string[] =>
  text
    .replace(COMMENT, ' ')
    .split(/["'\x60]/)
    .filter(isWhiteOnBrand)
    .map((classes) => classes.replace(/\s+/g, ' ').trim())

describe('ink on a brand fill', () => {
  it.each([
    'class="px-2 bg-brand text-white"',
    'class="text-white/80 bg-[var(--brand)]"',
    `:class="on ? 'bg-brand text-white' : 'txt-secondary'"`,
    'class="hover:bg-[var(--brand)] hover:text-white"',
    'class="text-white bg-red-500 hover:bg-brand"',
    'class="bg-brand-hover text-white"',
    'class="bg-brand/90 text-white"',
    'class="bg-(--brand) text-[#fff]"',
  ])('is found in %s', (markup) => {
    expect(whiteOnBrand(markup)).toHaveLength(1)
  })

  it.each([
    'class="bg-brand text-on-brand"',
    'class="bg-brand/10 text-white"',
    'class="hover:bg-brand focus:text-white"',
    'class="text-white bg-red-500 hover:bg-brand hover:text-on-brand"',
    'class="bg-brand text-on-brand hover:bg-red-500 hover:text-white"',
    '<!-- no "text-white on bg-brand" here -->',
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
