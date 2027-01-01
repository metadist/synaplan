import { beforeEach, describe, expect, it, vi } from 'vitest'
import { showOfficeActions } from '@/components/chat/messageAttachmentFiles'
import type { MessageFile } from '@/stores/history'

const features = vi.hoisted(() => ({}) as Record<string, boolean>)

vi.mock('@/services/api/httpClient', () => ({ getConfigSync: () => ({ features }) }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => false }))

const file = (filename: string, id = 7): MessageFile =>
  ({ id, filename, fileType: filename.split('.').pop() }) as MessageFile

describe('showOfficeActions', () => {
  beforeEach(() => {
    features.officeConvertEnabled = false
    features.officeEditorEnabled = false
  })

  it('needs something the menu can offer for the file', () => {
    expect(showOfficeActions(file('offer.docx'), null)).toBe(false)
    expect(showOfficeActions(file('scan.pdf'), null)).toBe(true)

    features.officeConvertEnabled = true
    expect(showOfficeActions(file('offer.docx'), null)).toBe(true)
    expect(showOfficeActions(file('offer.docx', 0), null)).toBe(false)
  })

  it('shows the editor on a server that has no conversion, but not to a guest', () => {
    features.officeEditorEnabled = true
    expect(showOfficeActions(file('offer.docx'), null)).toBe(true)
    expect(showOfficeActions(file('notes.txt'), null)).toBe(false)
    expect(showOfficeActions(file('offer.docx'), 'guest-1')).toBe(false)
  })
})
