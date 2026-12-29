// @vitest-environment node
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { contrastRatio } from '@/utils/brandingTheme'

const css = readFileSync(fileURLToPath(new URL('../../../src/style.css', import.meta.url)), 'utf8')
const valuesOf = (name: string): string[] =>
  [...css.matchAll(new RegExp(`--${name}:\\s*(#[0-9a-f]{6});`, 'g'))].map((match) => match[1])

describe('the colours of people', () => {
  it.each([1, 2, 3, 4, 5, 6, 7, 8])('person %i is readable in both themes', (number) => {
    const fills = valuesOf(`person-${number}-fill`)
    const inks = valuesOf(`person-${number}-ink`)
    expect(fills).toHaveLength(2)
    expect(inks).toHaveLength(2)
    fills.forEach((fill, theme) => {
      expect(contrastRatio(fill, inks[theme])).toBeGreaterThanOrEqual(7)
    })
  })

  it('tells the eight apart', () => {
    const fills = [1, 2, 3, 4, 5, 6, 7, 8].map((number) => valuesOf(`person-${number}-fill`)[0])
    expect(new Set(fills).size).toBe(8)
  })
})
