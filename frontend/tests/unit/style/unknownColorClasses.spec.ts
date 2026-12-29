// @vitest-environment node
import { readFileSync, readdirSync } from 'node:fs'
import { createRequire } from 'node:module'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { compile } from 'tailwindcss'
import { describe, expect, it } from 'vitest'

/**
 * Tailwind drops a color class whose name is not in the theme without a word:
 * `bg-primary/10` is valid HTML, draws nothing, and nobody sees the tint that
 * was meant. The theme is the `@theme` blocks of style.css, so this asks
 * Tailwind itself, with that file, for the CSS of every color class in src/.
 */
const src = fileURLToPath(new URL('../../../src/', import.meta.url))
const requireFrom = createRequire(import.meta.url)

/** A color class as it stands in the source: its variants, then the utility with its opacity. */
const COLOR_CLASS =
  /(?<=^|[\s"'`])([^\s"'`]*:)?!?((?:bg|text|ring|border|from|via|to|fill|stroke|outline|divide|accent|caret|shadow|decoration|placeholder)-[a-z][\w-]*(?:\/(?:[\w.]+|\[[^\]\s]+\]|\([^)\s]+\)))?)!?(?=[\s"'`]|$)/gm

/** What looks like a color class and is not one. */
const OTHER_WORDS = new Set(['border-box', 'stroke-width', 'to-confirm'])
const OTHER_NAMES = /^text-(?:project|smart-search)-/

const files = readdirSync(src, { recursive: true, encoding: 'utf8' })
  .filter((name) => /\.(?:vue|ts|css)$/.test(name) && !/^(?:generated|i18n|mocks)\//.test(name))
  .map((name) => ({ name, text: readFileSync(join(src, name), 'utf8') }))

const styles = files.flatMap(({ name, text }) =>
  name.endsWith('.css')
    ? [text]
    : [...text.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map(([, css]) => css)
)

/** Classes the app writes itself, such as `bg-chat` or `text-gradient`. */
const houseClasses = new Set(
  styles.flatMap((css) =>
    [...css.matchAll(/(?:\.|@utility )([a-z][\w-]*)/gi)].map(([, name]) => name)
  )
)

/**
 * Styles, comments, test ids and icon names hold look-alikes. A comment starts
 * after a space: the one in `accept="image/*"` is none.
 */
const NOT_A_CLASS =
  /<style[^>]*>[\s\S]*?<\/style>|<!--[\s\S]*?-->|(?<=^|\s)\/\*[\s\S]*?\*\/|(?<=^|\s)\/\/.*$|[\w-]*test-?id="[^"]*"|\bmdi:[\w-]+/gim

type Use = { utility: string; variants?: string }

const colorClassesOf = (text: string): Use[] =>
  [...text.split(NOT_A_CLASS).join(' ').matchAll(COLOR_CLASS)]
    .map(([, variants, utility]) => ({ utility, variants }))
    .filter(({ utility }) => !OTHER_WORDS.has(utility) && !OTHER_NAMES.test(utility))

/** The classes in the CSS Tailwind writes for these utilities, with the theme of the app. */
async function drawnBy(utilities: string[]): Promise<Set<string>> {
  const own = readFileSync(join(src, 'style.css'), 'utf8')
  const { build } = await compile(own.replace(/@import '(?!tailwindcss)[^;]*;/g, ''), {
    base: src,
    loadStylesheet: async () => {
      const path = requireFrom.resolve('tailwindcss/index.css')
      return { path, base: dirname(path), content: readFileSync(path, 'utf8') }
    },
  })
  const names = build(utilities).matchAll(/\.((?:[\w-]|\\.)+)/g)
  return new Set([...names].map(([, name]) => name.replaceAll('\\', '')))
}

describe('CSS variables', () => {
  it('are defined somewhere, or read with a fallback', () => {
    const texts = files.map(({ name, text }) => ({
      name,
      text: text.replace(/\/\*[\s\S]*?\*\//g, ''),
    }))
    // `--x: …` in CSS and in a style object, `[--x:…]` as a class, setProperty('--x', …).
    const defined = new Set(
      texts.flatMap(({ text }) =>
        [...text.matchAll(/(?<![\w-])(--[\w-]+)['"]?\s*:|setProperty\(\s*['"\x60](--[\w-]+)/g)].map(
          ([, written, set]) => written ?? set
        )
      )
    )
    const unknown = texts.flatMap(({ name, text }) =>
      [...text.matchAll(/var\((--[\w-]+)\s*\)/g)]
        .filter(([, variable]) => !defined.has(variable))
        .map(([, variable]) => `${name}: ${variable}`)
    )

    expect(defined, 'finds the tokens of the theme').toContain('--bg-card')
    expect(unknown, 'A color from these draws nothing. Take a token from style.css.').toEqual([])
  })
})

describe('color classes', () => {
  it.each([
    ['class="bg-nope/10"', 'bg-nope/10'],
    ['class="flex dark:bg-nope/[0.08] p-2"', 'bg-nope/[0.08]'],
    [':class="{ \'group-hover/f:ring-nope\': on }"', 'ring-nope'],
    ['<input accept="image/*" class="text-nope" /> /* end */', 'text-nope'],
  ])('are found in %s', (markup, utility) => {
    expect(colorClassesOf(markup).map((use) => use.utility)).toEqual([utility])
  })

  it('all have a color in the theme', async () => {
    const uses = files
      .filter(({ name }) => !name.endsWith('.css'))
      .flatMap(({ name, text }) => colorClassesOf(text).map((use) => ({ name, ...use })))
      // A class the app writes itself takes no variant: Tailwind does not know it.
      .filter(({ utility, variants }) => variants || !houseClasses.has(utility))
    const drawn = await drawnBy([...new Set(uses.map(({ utility }) => utility)), 'ring-brand/50'])
    const unknown = uses.filter(({ utility }) => !drawn.has(utility))

    expect(drawn, 'Tailwind reads the theme').toContain('ring-brand/50')
    expect(
      [...new Set(unknown.map(({ name, utility }) => `${name}: ${utility}`))],
      'These draw nothing. Use a name from @theme in style.css, or a token as in bg-[var(--bg-card)]. If it is no class, add it to OTHER_WORDS.'
    ).toEqual([])
  })
})

/** Any class with a variant or an opacity: `hover:txt-primary`, `md:p-2`, `txt-secondary/60`. */
const MODIFIED_CLASS =
  /(?<=^|[\s"'`])((?:[^\s"'`]*:)?)!?([a-z][\w-]*)((?:\/(?:\d+|\[[^\]\s]+\]))?)!?(?=[\s"'`]|$)/gm

/** Ids of commands that look like a variant with a class. */
const COMMAND = /^command:$/

/** Classes of the app itself that carry a variant or an opacity. */
const modifiedHouseClassesOf = (text: string): string[] =>
  [...text.split(NOT_A_CLASS).join(' ').matchAll(MODIFIED_CLASS)]
    .filter(([, variants, name, opacity]) => {
      const isHouseClass = name.includes('-') && houseClasses.has(name)
      return (variants || opacity) && isHouseClass && !COMMAND.test(variants)
    })
    .map(([, , name, opacity]) => name + opacity)

describe('classes of the app with a variant or an opacity', () => {
  it.each([
    ['class="p-2 hover:scroll-thin"', 'scroll-thin'],
    [":class=\"on ? 'dark:group-hover/f:scroll-thin' : ''\"", 'scroll-thin'],
    ['class="scroll-thin/60 flex"', 'scroll-thin/60'],
    ['class="txt-brand/[0.6]"', 'txt-brand/[0.6]'],
  ])('are found in %s', (markup, found) => {
    expect(modifiedHouseClassesOf(markup)).toEqual([found])
  })

  it('are written as @utility, so that they draw', async () => {
    const uses = files
      .filter(({ name }) => !name.endsWith('.css'))
      .flatMap(({ name, text }) =>
        modifiedHouseClassesOf(text).map((utility) => ({ name, utility }))
      )
    // Asked with a variant: a plain class of style.css is in the CSS either way.
    const drawn = await drawnBy([
      ...new Set(uses.map(({ utility }) => `hover:${utility}`)),
      'hover:type-card',
      'hover:scroll-thin',
    ])
    const dead = uses.filter(({ utility }) => !drawn.has(`hover:${utility}`))

    expect(drawn, 'a @utility takes a variant').toContain('hover:type-card')
    expect(drawn, 'a plain class takes none').not.toContain('hover:scroll-thin')
    expect(
      [...new Set(dead.map(({ name, utility }) => `${name}: ${utility}`))],
      'Only a @utility of style.css takes a variant such as hover:, and none takes an opacity. Leave the variant out, or turn the class into a @utility there.'
    ).toEqual([])
  })
})
