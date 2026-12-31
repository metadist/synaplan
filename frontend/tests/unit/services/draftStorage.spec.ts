import { beforeEach, describe, expect, it, vi } from 'vitest'
import { DRAFT_MAX_AGE_MS, forgetDrafts, setDraftAccount } from '@/services/draftStorage'

const draft = (message: string, age = 0) => JSON.stringify({ message, timestamp: Date.now() - age })

/** The names in a storage; the one of the test setup cannot be read with Object.keys. */
const names = (storage: Storage) =>
  Array.from({ length: storage.length }, (_, index) => storage.key(index) ?? '')

describe('draftStorage', () => {
  beforeEach(() => {
    setDraftAccount(null)
    localStorage.clear()
    sessionStorage.clear()
  })

  it('takes what a guest typed along into the account, and nowhere else', () => {
    localStorage.setItem('synaplan_input_chat', draft('from a guest'))

    setDraftAccount(2)

    expect(localStorage.getItem('synaplan_input_u2_chat')).toContain('from a guest')
    expect(localStorage.getItem('synaplan_input_chat')).toBeNull()
  })

  it('does not replace a draft the account already has', () => {
    localStorage.setItem('synaplan_input_chat_7', draft('from a guest'))
    localStorage.setItem('synaplan_input_u2_chat_7', draft('my own'))

    setDraftAccount(2)

    expect(localStorage.getItem('synaplan_input_u2_chat_7')).toContain('my own')
  })

  it('leaves the draft of another account alone, and removes it once it is too old', () => {
    localStorage.setItem('synaplan_input_u2_chat_7', draft('recent'))
    localStorage.setItem('synaplan_input_u2_chat_8', draft('old', DRAFT_MAX_AGE_MS + 1000))
    localStorage.setItem('synaplan_input_u2_chat_9', 'not json')

    setDraftAccount(3)

    expect(localStorage.getItem('synaplan_input_u2_chat_7')).toContain('recent')
    expect(localStorage.getItem('synaplan_input_u3_chat_7')).toBeNull()
    expect(localStorage.getItem('synaplan_input_u2_chat_8')).toBeNull()
    expect(localStorage.getItem('synaplan_input_u2_chat_9')).toBeNull()
  })

  it('does not leave a guest draft for the next account when the storage is full', () => {
    localStorage.setItem('synaplan_input_chat', draft('from a guest'))
    const full = vi.spyOn(localStorage, 'setItem').mockImplementation(() => {
      throw new DOMException('full', 'QuotaExceededError')
    })

    setDraftAccount(2)
    full.mockRestore()

    expect(names(localStorage)).toEqual([])
  })

  it('signs in and out in a browser that refuses its storage', () => {
    const refused = vi.spyOn(globalThis, 'localStorage', 'get').mockImplementation(() => {
      throw new DOMException('refused', 'SecurityError')
    })

    try {
      expect(() => {
        setDraftAccount(2)
        forgetDrafts()
        setDraftAccount(null)
      }).not.toThrow()
    } finally {
      refused.mockRestore()
    }
  })

  it('forgets everything typed and nothing else', () => {
    localStorage.setItem('synaplan_input_u2_chat_7', draft('text'))
    localStorage.setItem('synaplan_input_u2_files_files_upload', draft('files'))
    localStorage.setItem('theme', 'dark')
    sessionStorage.setItem('synaplan.runAnswers.r1', '{}')
    sessionStorage.setItem('synaplan-ai-setup-w1', '{}')
    sessionStorage.setItem('csrf_token', 'fake')

    forgetDrafts()

    expect(names(localStorage)).toEqual(['theme'])
    expect(names(sessionStorage)).toEqual(['csrf_token'])
  })
})
