import { beforeEach, describe, expect, it, vi } from 'vitest'
import { canEditInOffice } from '@/composables/useOfficeEditorFeature'

const { features, isNativeApp } = vi.hoisted(() => ({
  features: { officeEditorEnabled: true } as Record<string, boolean>,
  isNativeApp: vi.fn(() => false),
}))

vi.mock('@/services/api/httpClient', () => ({ getConfigSync: () => ({ features }) }))
vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp }))

describe('canEditInOffice', () => {
  beforeEach(() => {
    features.officeEditorEnabled = true
    isNativeApp.mockReturnValue(false)
  })

  it.each(['offer.docx', 'OFFER.DOCX', 'old.doc', 'sheet.xlsx', 'talk.pptx', 'letter.odt'])(
    'offers it for %s',
    (name) => expect(canEditInOffice(name)).toBe(true)
  )

  it.each(['scan.pdf', 'notes.txt', 'photo.jpg', ''])(
    'does not offer it for "%s"',
    (name) => expect(canEditInOffice(name)).toBe(false)
  )

  it('needs the editor to be set up, and a browser', () => {
    features.officeEditorEnabled = false
    expect(canEditInOffice('offer.docx')).toBe(false)

    features.officeEditorEnabled = true
    isNativeApp.mockReturnValue(true)
    expect(canEditInOffice('offer.docx')).toBe(false)
  })
})
