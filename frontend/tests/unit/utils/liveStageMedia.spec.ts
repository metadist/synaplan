import { describe, expect, it } from 'vitest'
import type { Message, Part } from '@/stores/history'
import { liveStageMedia } from '@/utils/liveStageMedia'

const message = (id: string, role: Message['role'], parts: Part[]): Message =>
  ({ id, role, parts, timestamp: new Date(0) }) as Message

const question = (id: string): Message => message(id, 'user', [{ type: 'text', content: 'q' }])
const image = (url: string): Part => ({ type: 'image', url })

describe('liveStageMedia', () => {
  it('leaves out a picture the chat held before the conversation', () => {
    const messages = [question('u1'), message('a1', 'assistant', [image('/old.png')])]

    expect(liveStageMedia(messages, new Set(['u1', 'a1']))).toEqual([])
  })

  it('shows every picture and video of one question, in order', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png'), image('/two.png')]),
      message('a2', 'assistant', [{ type: 'video', url: '/clip.mp4', poster: '/clip.jpg' }]),
    ]

    const shown = liveStageMedia(messages, new Set())

    expect(shown.map((item) => item.url)).toEqual(['/one.png', '/two.png', '/clip.mp4'])
    expect(shown[2]).toMatchObject({ type: 'video', poster: '/clip.jpg' })
    expect(new Set(shown.map((item) => item.id)).size).toBe(3)
  })

  it('keeps the old pictures while the user talks on', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      message('a2', 'assistant', [{ type: 'text', content: 'Sure.' }]),
    ]

    expect(liveStageMedia(messages, new Set()).map((item) => item.url)).toEqual(['/one.png'])
  })

  it('keeps the old pictures until the new one is ready', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      message('a2', 'assistant', [{ type: 'text', content: 'Working on it' }]),
    ]

    expect(liveStageMedia(messages, new Set()).map((item) => item.url)).toEqual(['/one.png'])
  })

  it('replaces the old pictures once new ones are ready', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [image('/one.png')]),
      question('u2'),
      message('a2', 'assistant', [image('/new.png')]),
    ]

    expect(liveStageMedia(messages, new Set()).map((item) => item.url)).toEqual(['/new.png'])
  })

  it('leaves out audio and parts without a url', () => {
    const messages = [
      question('u1'),
      message('a1', 'assistant', [{ type: 'audio', url: '/a.mp3' }, { type: 'image' }]),
    ]

    expect(liveStageMedia(messages, new Set())).toEqual([])
  })
})
