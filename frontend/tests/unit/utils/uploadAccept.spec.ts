import { describe, it, expect, vi } from 'vitest'
import { chatAccept, pickerAccept, unreadUploads } from '@/utils/uploadAccept'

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

describe('unreadUploads', () => {
  it('names each stored file that could not be read, with its sentence', () => {
    const lines = unreadUploads({
      files: [
        { filename: 'ok.eml' },
        { filename: 'empty.eml', status: 'error' },
        {
          filename: 'secret.eml',
          status: 'error',
          error: 'This mail is encrypted, so it cannot be read.',
        },
      ],
    })

    expect(lines).toEqual(['secret.eml: This mail is encrypted, so it cannot be read.'])
  })
})
