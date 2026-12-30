import { describe, it, expect, vi } from 'vitest'
import { chatAccept, notStored, pickerAccept } from '@/utils/uploadAccept'

vi.mock('@/composables/useMailFilesFeature', () => ({
  withMailEndings: (accept: string) => `${accept},.eml,.msg`,
}))

describe('chat pickers', () => {
  it('offer a mail in the file selection modal too, keeping its wider list', () => {
    expect(pickerAccept()).toContain('.eml,.msg')
    expect(pickerAccept()).toContain('.csv')
    expect(chatAccept()).toContain('.eml,.msg')
  })
})

describe('notStored', () => {
  const file = (name: string) => new File(['x'], name)

  it('keeps the refused files of a selection and lets the stored ones go', () => {
    const selected = [file('a.pdf'), file('b.exe'), file('c.pdf')]

    expect(notStored(selected, [{ filename: 'b.exe' }])).toEqual([selected[1]])
    expect(notStored(selected, [])).toEqual([])
  })

  it('keeps as many files of one name as were refused', () => {
    const selected = [file('scan.pdf'), file('scan.pdf'), file('scan.pdf')]

    expect(notStored(selected, [{ filename: 'scan.pdf' }])).toHaveLength(1)
    expect(notStored(selected, [{ filename: 'scan.pdf' }, { filename: 'scan.pdf' }])).toHaveLength(
      2
    )
  })
})
