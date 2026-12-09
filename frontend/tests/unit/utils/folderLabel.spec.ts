import { describe, expect, it } from 'vitest'
import { folderLabel } from '@/utils/folderLabel'

describe('folderLabel', () => {
  it("shows the server's label", () => {
    expect(folderLabel('TASKPROMPT:w_3f9a1c2b7d4e5f', 'Support widget', 'Folder')).toBe(
      'Support widget'
    )
  })

  it('shows a folder a person named by its own name', () => {
    expect(folderLabel('Contracts', null, 'Folder')).toBe('Contracts')
    expect(folderLabel('0', undefined, 'Folder')).toBe('0')
  })

  it('never shows a machine key, even without a label', () => {
    expect(folderLabel('TASKPROMPT:agent:offer-writer', null, 'Folder')).toBe('Folder')
    expect(folderLabel('TASKPROMPT:smoke-rag-2cc0c3e2', undefined, 'Folder')).toBe('Folder')
    expect(folderLabel('WIDGET:wdg_ab12', '', 'Folder')).toBe('Folder')
  })
})
