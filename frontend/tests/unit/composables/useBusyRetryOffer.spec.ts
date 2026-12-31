import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { busyGuard, busyRefused } from '@/composables/useBusyRetryOffer'
import { useNotification } from '@/composables/useNotification'
import { useChatsStore } from '@/stores/chats'
import { useIncognitoStore } from '@/stores/incognito'

const t = (key: string) => key

/** A composer that keeps its draft trimmed, as the real one does beside a pasted block. */
function fakeInput(draft: string, sendable = true) {
  const input = {
    draft,
    setInputText: vi.fn((text: string) => {
      input.draft = text.trim()
    }),
    submitText: vi.fn(async () => true),
    sendAlone: vi.fn(() => sendable),
    draftText: () => input.draft,
  }
  return input
}

const latestNote = () => useNotification().notifications.value.at(-1)!

describe('busy refused offer', () => {
  it('restores an empty composer and resends from the same chat only', async () => {
    const input = fakeInput('')
    const { notifications, remove } = useNotification()
    const before = notifications.value.length

    busyRefused('Hello', t, input, () => true)
    expect(input.setInputText).toHaveBeenCalledWith('Hello')
    const note = notifications.value[notifications.value.length - 1]
    expect(note.message).toBe('chatError.busyNotSent')
    note.action?.onClick()
    expect(input.submitText).toHaveBeenCalledWith('Hello')
    remove(note.id)
    expect(notifications.value.length).toBe(before)
  })

  it.each([
    ['next draft', 'chatError.busyKeptDraft', []],
    ['', 'chatError.busyNotSent', [['Hello']]],
  ])('refuses to resend into another chat, with %j in the composer', (draft, message, restored) => {
    const input = fakeInput(draft)

    busyRefused('Hello', t, input, () => false)
    expect(input.setInputText.mock.calls).toEqual(restored)
    const note = latestNote()
    expect(note.message).toBe(message)
    note.action?.onClick()
    expect(input.submitText).not.toHaveBeenCalled()
    expect(input.sendAlone).not.toHaveBeenCalled()
    expect(latestNote().id).toBe(note.id)
    useNotification().remove(note.id)
  })

  it('sends the text the composer still holds from there, also when it stands there trimmed', () => {
    const input = fakeInput('')

    busyRefused(' Hello\n', t, input, () => true)
    const note = latestNote()
    note.action?.onClick()
    expect(input.submitText).toHaveBeenCalledExactlyOnceWith(' Hello\n')
    expect(input.sendAlone).not.toHaveBeenCalled()
    useNotification().remove(note.id)
  })

  it.each([
    ['written before the refusal', 'next draft', 'next draft'],
    ['written while the offer was shown', '', 'next draft'],
  ])('sends past a newer draft %s and leaves it alone', (_when, before, after) => {
    const input = fakeInput(before)

    busyRefused('Hello', t, input, () => true)
    input.draft = after
    input.setInputText.mockClear()
    const note = latestNote()
    note.action?.onClick()

    expect(input.sendAlone).toHaveBeenCalledExactlyOnceWith('Hello')
    expect(input.submitText).not.toHaveBeenCalled()
    expect(input.setInputText).not.toHaveBeenCalled()
    expect(latestNote().id).toBe(note.id)
    useNotification().remove(note.id)
  })

  it('sends the text once on a double click', () => {
    const input = fakeInput('')

    busyRefused('Hello', t, input, () => true)
    const note = latestNote()
    note.action?.onClick()
    input.draft = ''
    note.action?.onClick()

    expect(input.submitText).toHaveBeenCalledOnce()
    expect(input.sendAlone).not.toHaveBeenCalled()
    useNotification().remove(note.id)
  })

  it('keeps the text on offer while nothing can be sent', () => {
    const input = fakeInput('next draft', false)

    busyRefused('Hello', t, input, () => true)
    const first = latestNote()
    first.action?.onClick()
    const second = latestNote()
    expect(second.id).not.toBe(first.id)
    expect(second.message).toBe('chatError.busyKeptDraft')

    second.action?.onClick()
    expect(input.sendAlone.mock.calls).toEqual([['Hello'], ['Hello']])
    for (const note of [first, second, latestNote()]) useNotification().remove(note.id)
  })

  it('says so without a composer to give the text back to', () => {
    const { notifications, remove } = useNotification()

    busyRefused('Hello', t, null, () => true)
    const note = notifications.value[notifications.value.length - 1]
    expect(() => note.action?.onClick()).not.toThrow()
    remove(note.id)
  })

  it('binds a resend to its chat and to its incognito session', async () => {
    setActivePinia(createPinia())
    const chats = useChatsStore()
    const incognito = useIncognitoStore()

    chats.activeChatId = 42
    const chatGuard = busyGuard(42, false)
    expect(chatGuard()).toBe(true)
    chats.activeChatId = 7
    expect(chatGuard()).toBe(false)
    chats.activeChatId = 42

    incognito.startSession()
    const incognitoGuard = busyGuard(undefined, true)
    expect(incognitoGuard()).toBe(true)
    await incognito.endSession()
    expect(incognitoGuard()).toBe(false)
    incognito.startSession()
    expect(incognitoGuard()).toBe(false)
    await incognito.endSession()
  })
})
