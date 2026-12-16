import { describe, expect, it } from 'vitest'
import { withoutProjectChats } from '@/composables/useChatHistory'

describe('withoutProjectChats', () => {
  it('leaves project chats to their project and keeps every other chat in order', () => {
    const chats = [
      { id: 1, title: 'Open question' },
      { id: 2, title: 'Flat purchase' },
      { id: 3, title: 'Guest list' },
      { id: 4, title: 'Holiday' },
    ]
    const projectIdOfChat = new Map<number, string>([
      [2, 'project-flat'],
      [3, 'project-party'],
    ])

    expect(withoutProjectChats(chats, projectIdOfChat).map((chat) => chat.id)).toEqual([1, 4])
  })

  it('shows a chat again once it has left its project', () => {
    const chats = [{ id: 2, title: 'Flat purchase' }]

    expect(withoutProjectChats(chats, new Map()).map((chat) => chat.id)).toEqual([2])
  })
})
