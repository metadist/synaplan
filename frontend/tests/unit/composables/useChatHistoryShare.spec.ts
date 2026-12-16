import { beforeEach, describe, expect, it, vi } from 'vitest'
import { openChatShare, useChatShareDialog } from '@/composables/useChatHistory'

let iamSharing = false

vi.mock('@/composables/useIamFeature', () => ({ isIamSharingEnabled: () => iamSharing }))

describe('openChatShare', () => {
  const dialog = useChatShareDialog()

  beforeEach(() => {
    iamSharing = false
    dialog.shareModalOpen.value = false
    dialog.iamShareOpen.value = false
    dialog.shareModalChatId.value = null
    dialog.shareModalChatTitle.value = ''
    dialog.iamShareResourceId.value = ''
  })

  it('opens the public link dialog where sharing with people is off', () => {
    openChatShare(42, 'Keys and costs')

    expect(dialog.shareModalOpen.value).toBe(true)
    expect(dialog.iamShareOpen.value).toBe(false)
    expect(dialog.shareModalChatId.value).toBe(42)
    expect(dialog.shareModalChatTitle.value).toBe('Keys and costs')
  })

  it('opens sharing with people where that is on, and keeps the chat for the public link', () => {
    iamSharing = true

    openChatShare(42, 'Keys and costs')

    expect(dialog.iamShareOpen.value).toBe(true)
    expect(dialog.iamShareResourceId.value).toBe('42')
    expect(dialog.shareModalOpen.value).toBe(false)
    expect(dialog.shareModalChatId.value).toBe(42)
    expect(dialog.shareModalChatTitle.value).toBe('Keys and costs')
  })
})
