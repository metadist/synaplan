// @vitest-environment node
import { describe, expect, it } from 'vitest'
import { lineCount, measureSource } from './sourceMetrics'

/**
 * The measurement behind the frontend size ratchet: how a function is found,
 * how long it is in lines of code, and the key it is frozen under.
 */
describe('sourceMetrics', () => {
  it('counts a function from its first to its last line and keys a nested one by its parents', () => {
    const code = [
      'export function streamAnswer() {',
      '  const onUpdate = (payload: string) => {',
      '    return payload',
      '  }',
      '  return onUpdate',
      '}',
    ].join('\n')

    expect(measureSource(code, 'stream.ts').functionLines).toEqual({
      streamAnswer: 6,
      'streamAnswer.onUpdate': 3,
    })
  })

  it('names an object method and an anonymous callback after their property', () => {
    const code = [
      'export const handlers = {',
      '  complete() {',
      '    return 1',
      '  },',
      '  error: function () {',
      '    return 2',
      '  },',
      '}',
      'streamMessage({ onUpdate: (payload: string) => payload })',
    ].join('\n')

    expect(Object.keys(measureSource(code, 'handlers.ts').functionLines)).toEqual([
      'complete',
      'error',
      'onUpdate',
    ])
  })

  it('names a callback passed to a call or constructor after the variable it initialises, else after the callee', () => {
    const code = [
      "export const useChatsStore = defineStore('chats', () => {",
      '  onMounted(() => {})',
      '  return new Promise((resolve) => resolve({}))',
      '})',
    ].join('\n')

    expect(Object.keys(measureSource(code, 'chats.ts').functionLines)).toEqual([
      'useChatsStore',
      'useChatsStore.onMounted',
      'useChatsStore.Promise',
    ])
  })

  it('numbers a repeated name in source order', () => {
    const code = ['watch(a, () => {})', 'watch(b, () => {})', 'watch(c, () => {})'].join('\n')

    expect(Object.keys(measureSource(code, 'watchers.ts').functionLines)).toEqual([
      'watch',
      'watch#2',
      'watch#3',
    ])
  })

  it('reads both script blocks of a .vue file and leaves the template alone', () => {
    const code = [
      '<template>',
      '  <button @click="() => save()">Save</button>',
      '</template>',
      '<script lang="ts">',
      'export function helper() {',
      '  return 1',
      '}',
      '</script>',
      '<script setup lang="ts">',
      'const save = () => {',
      '  helper()',
      '}',
      '</script>',
    ].join('\n')

    expect(measureSource(code, 'SaveButton.vue')).toEqual({
      lines: 13,
      functionLines: { helper: 3, save: 3 },
    })
  })

  it('leaves a line that holds only a comment out of a file and out of a function', () => {
    const code = [
      '/**',
      ' * An intro.',
      ' */',
      'export function total() {',
      '  // A block note.',
      '  const sum = 1 + 2 // a line with code and a comment counts',
      '',
      '  /* A comment',
      '     of two lines. */',
      '  return `',
      '  // text inside a string is code',
      '  ${sum}`',
      '}',
    ].join('\n')

    expect(measureSource(code, 'total.ts')).toEqual({ lines: 7, functionLines: { total: 7 } })
  })

  it('leaves the comments of a template, a style and the space between the blocks out of a component', () => {
    const code = [
      '<!-- A note above the template. -->',
      '<template>',
      '  <!-- A note',
      '       of two lines. -->',
      '  <p title="<!-- text -->">// text</p>',
      '  <!-- a note --> <span />',
      '</template>',
      '<script setup lang="ts">',
      '/** An intro. */',
      'const save = () => {',
      '  // A block note.',
      '  return 1',
      '}',
      '</script>',
      '<style scoped>',
      '/* A note. */',
      ".a::after { content: '/* text */'; }",
      '</style>',
    ].join('\n')

    expect(measureSource(code, 'A.vue')).toEqual({ lines: 12, functionLines: { save: 3 } })
  })

  it('counts the lines of a file with or without a final newline', () => {
    expect(lineCount('')).toBe(0)
    expect(lineCount('one\ntwo')).toBe(2)
    expect(lineCount('one\ntwo\n')).toBe(2)
  })
})
