import { describe, expect, it } from 'vitest'
import { unsentTextIn } from '@/utils/unsentText'

describe('unsentTextIn', () => {
  it('collects what was typed, once, and leaves out what cannot be typed', () => {
    const root = document.createElement('div')
    root.innerHTML = `
      <textarea id="a"></textarea><input type="text" id="b" /><input type="text" id="c" />
      <input type="checkbox" value="x" /><input type="text" value="fixed" readonly />`
    root.querySelector<HTMLTextAreaElement>('#a')!.value = '  A long question  '
    root.querySelector<HTMLInputElement>('#b')!.value = 'Buy tiles'
    root.querySelector<HTMLInputElement>('#c')!.value = 'Buy tiles'
    expect(unsentTextIn(root)).toEqual(['A long question', 'Buy tiles'])
    expect(unsentTextIn(null)).toEqual([])
  })
})
